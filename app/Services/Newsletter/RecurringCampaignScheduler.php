<?php

namespace App\Services\Newsletter;

use App\Models\Newsletter\Campaign;
use App\Models\Newsletter\ScheduledSend;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns active recurring campaigns into scheduled sends, one batch per occurrence.
 *
 * State lives in recurring_config:
 *   next_scheduled_at  – when the next occurrence is due (ISO 8601, UTC). When
 *                        absent, the first occurrence is the campaign's scheduled_at
 *                        (or created_at).
 *   last_scheduled_at  – when the most recent occurrence was queued for.
 *   occurrences_sent   – how many occurrences have been queued; compared against
 *                        the optional `occurrences` limit.
 *
 * Calendar maths (weekday, day of month) runs in the app timezone so "Monday"
 * means the sender's Monday; stored timestamps are UTC.
 */
class RecurringCampaignScheduler
{
    /** Day names accepted for days_of_week, mapped to Carbon's 0 (Sunday) – 6. */
    private const DAY_NAMES = [
        'sunday' => 0, 'monday' => 1, 'tuesday' => 2, 'wednesday' => 3,
        'thursday' => 4, 'friday' => 5, 'saturday' => 6,
    ];

    /** Upper bound when skipping missed occurrences, so bad config can't spin. */
    private const MAX_CATCH_UP_STEPS = 5000;

    /**
     * Queue the campaign's occurrence if it is due.
     *
     * @return bool true when sends were queued for an occurrence
     */
    public function process(Campaign $campaign, ?CarbonInterface $now = null): bool
    {
        $now = Carbon::instance($now ?? now())->utc();

        if (! $campaign->isRecurring() || $campaign->status !== 'active') {
            return false;
        }

        $config = $campaign->recurring_config;

        $limit = (int) ($config['occurrences'] ?? 0);
        if ($limit > 0 && (int) ($config['occurrences_sent'] ?? 0) >= $limit) {
            Log::info("Recurring campaign #{$campaign->id} reached its {$limit} occurrences");

            return false;
        }

        $due = $this->dueAt($campaign, $now);

        if ($this->isPastEndDate($due, $config)) {
            Log::info("Recurring campaign #{$campaign->id} has no occurrences left before its end date");

            return false;
        }

        if ($due->gt($now)) {
            // Not due yet; make sure the upcoming date is visible on the record.
            if (($config['next_scheduled_at'] ?? null) === null) {
                $config['next_scheduled_at'] = $due->toIso8601String();
                $campaign->update(['recurring_config' => $config]);
            }

            return false;
        }

        $queued = DB::transaction(function () use ($campaign, $due, $now) {
            // Re-read under lock so overlapping runs (queued job + scheduled
            // command) can't queue the same occurrence twice.
            $locked = Campaign::whereKey($campaign->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'active' || ! $locked->isRecurring()) {
                return null;
            }
            if (! $this->dueAt($locked, $now)->equalTo($due)) {
                return null; // another run already advanced the schedule
            }

            $subscriberIds = $locked->getRecipientsQuery()->pluck('newsletter_subscribers.id')->unique();
            $timestamp = $now->toDateTimeString();
            $rows = $subscriberIds->map(fn ($id) => [
                'campaign_id' => $locked->id,
                'subscriber_id' => $id,
                'status' => ScheduledSend::STATUS_PENDING,
                'scheduled_at' => $due->toDateTimeString(),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ])->all();

            $inserted = 0;
            foreach (array_chunk($rows, 500) as $chunk) {
                $inserted += DB::table('newsletter_scheduled_sends')->insertOrIgnore($chunk);
            }

            $config = $locked->recurring_config;
            $config['last_scheduled_at'] = $due->toIso8601String();
            $config['occurrences_sent'] = (int) ($config['occurrences_sent'] ?? 0) + 1;
            $config['next_scheduled_at'] = $this->nextOccurrenceAfterNow($due, $config, $now)->toIso8601String();

            $locked->update([
                'recurring_config' => $config,
                'total_recipients' => (int) $locked->total_recipients + $inserted,
            ]);

            return $inserted;
        });

        if ($queued === null) {
            return false;
        }

        Log::info("Queued {$queued} sends for recurring campaign #{$campaign->id} occurrence at {$due->toIso8601String()}");

        return true;
    }

    /**
     * When the campaign's next occurrence is due (UTC).
     */
    public function dueAt(Campaign $campaign, ?CarbonInterface $now = null): Carbon
    {
        $config = $campaign->recurring_config ?? [];

        $next = $config['next_scheduled_at'] ?? null;
        if ($next) {
            return Carbon::parse($next)->utc();
        }

        $first = Carbon::instance($campaign->scheduled_at ?? $campaign->created_at ?? now())->utc();

        // next_scheduled_at is cleared when the schedule is edited. If an occurrence
        // already went out at or after the first send, the first send has passed:
        // resume at the next future slot of the new schedule rather than re-sending.
        $last = $config['last_scheduled_at'] ?? null;
        if ($last && Carbon::parse($last)->gte($first)) {
            return $this->nextOccurrenceAfterNow(
                Carbon::parse($last)->utc(),
                $config,
                Carbon::instance($now ?? now())->utc()
            );
        }

        return $first;
    }

    /**
     * The first occurrence strictly after $after, per the frequency config.
     */
    public function nextOccurrenceAfter(CarbonInterface $after, array $config): Carbon
    {
        $local = Carbon::instance($after)->setTimezone(config('app.timezone'));

        switch ($config['frequency'] ?? 'weekly') {
            case 'daily':
                $next = $local->copy()->addDay();
                break;

            case 'weekly':
                $days = self::normalizeDaysOfWeek($config['days_of_week'] ?? []);
                if ($days === []) {
                    $next = $local->copy()->addWeek();
                    break;
                }
                $next = $local->copy();
                // At most 7 steps: every weekday is reached within a week.
                for ($i = 0; $i < 7; $i++) {
                    $next->addDay();
                    if (in_array($next->dayOfWeek, $days, true)) {
                        break;
                    }
                }
                break;

            case 'monthly':
                $day = (int) ($config['day_of_month'] ?? $local->day);
                $next = $this->dayOfMonth($local, $day);
                if ($next->lte($local)) {
                    $next = $this->dayOfMonth($local->copy()->startOfMonth()->addMonthNoOverflow(), $day)
                        ->setTimeFrom($local);
                }
                break;

            case 'quarterly':
                $next = $local->copy()->addMonthsNoOverflow(3);
                break;

            default:
                $next = $local->copy()->addWeek();
        }

        return $next->utc();
    }

    /**
     * Accepts day numbers (0 = Sunday) or names and returns unique ints 0–6.
     *
     * @return int[]
     */
    public static function normalizeDaysOfWeek($days): array
    {
        return collect(is_array($days) ? $days : [])
            ->map(function ($day) {
                if (is_numeric($day)) {
                    $day = (int) $day;

                    return $day >= 0 && $day <= 6 ? $day : null;
                }

                return self::DAY_NAMES[strtolower(trim((string) $day))] ?? null;
            })
            ->filter(fn ($day) => $day !== null)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Next occurrence after $from that is in the future. Occurrences missed while
     * the scheduler was down are skipped rather than sent in a burst.
     */
    private function nextOccurrenceAfterNow(Carbon $from, array $config, Carbon $now): Carbon
    {
        $next = $this->nextOccurrenceAfter($from, $config);
        for ($i = 0; $next->lte($now) && $i < self::MAX_CATCH_UP_STEPS; $i++) {
            $next = $this->nextOccurrenceAfter($next, $config);
        }

        return $next;
    }

    /**
     * $date moved to the given day of its month, clamped to the month's length
     * (31 → 30 Apr, 28/29 Feb), keeping the time of day.
     */
    private function dayOfMonth(Carbon $date, int $day): Carbon
    {
        $day = max(1, min($day, $date->daysInMonth));

        return $date->copy()->day($day);
    }

    private function isPastEndDate(Carbon $due, array $config): bool
    {
        if (empty($config['end_date'])) {
            return false;
        }

        $end = Carbon::parse($config['end_date'], config('app.timezone'))->endOfDay()->utc();

        return $due->gt($end);
    }
}
