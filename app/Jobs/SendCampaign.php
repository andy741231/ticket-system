<?php

namespace App\Jobs;

use App\Models\Newsletter\Campaign;
use App\Models\Newsletter\ScheduledSend;
use App\Models\Newsletter\Subscriber;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendCampaign implements ShouldQueue
{
    use Queueable, InteractsWithQueue, SerializesModels;

    public $timeout = 300;
    public $tries = 3;

    public function __construct(
        public Campaign $campaign
    ) {}

    public function handle(): void
    {
        // Check if campaign is still valid to send
        if (!$this->campaign->canBeSent()) {
            return;
        }

        // Build recipient emails (includes directory-only emails when protected group selected)
        $emails = method_exists($this->campaign, 'getRecipientEmails')
            ? $this->campaign->getRecipientEmails()
            : $this->campaign->getRecipientsQuery()->pluck('email')->unique();

        // Ensure we have Subscriber records for all emails
        $existing = Subscriber::query()->whereIn('email', $emails)->get()->keyBy(fn($s) => strtolower($s->email));
        $recipients = collect();
        foreach ($emails as $email) {
            $key = strtolower($email);
            $subscriber = $existing->get($key);
            if (!$subscriber) {
                // Create a minimal active subscriber record so the mailer pipeline works
                $subscriber = Subscriber::create([
                    'email' => $key,
                    'status' => 'active',
                    'metadata' => ['source' => 'directory']
                ]);
                $existing->put($key, $subscriber);
            }
            $recipients->push($subscriber);
        }

        // One-time campaigns send at most once per subscriber. The unique index now
        // includes scheduled_at (so recurring occurrences can repeat), so handle
        // subscribers already queued for this campaign here instead of relying on
        // insertOrIgnore.
        $recipients = $recipients->unique('id');
        $existing = \DB::table('newsletter_scheduled_sends')
            ->where('campaign_id', $this->campaign->id)
            ->whereIn('subscriber_id', $recipients->pluck('id'))
            ->get(['id', 'subscriber_id', 'status']);

        // "Send now" on a scheduled campaign: its sends already exist for a later
        // time. Pull the pending ones forward instead of treating them as done.
        $pendingIds = $existing->where('status', 'pending')->pluck('id');
        $rescheduledCount = $pendingIds->isEmpty() ? 0 : \DB::table('newsletter_scheduled_sends')
            ->whereIn('id', $pendingIds)
            // scheduled_at is stored in UTC (see ScheduledSend::setScheduledAtAttribute)
            ->update(['scheduled_at' => now()->utc()->toDateTimeString(), 'updated_at' => now()]);

        $alreadyQueued = $existing->pluck('subscriber_id')->flip();
        $recipients = $recipients->reject(fn ($recipient) => $alreadyQueued->has($recipient->id));

        // Create scheduled sends for each recipient
        $scheduledSends = [];
        foreach ($recipients as $recipient) {
            $scheduledSends[] = [
                'campaign_id' => $this->campaign->id,
                'subscriber_id' => $recipient->id,
                'status' => 'pending',
                'scheduled_at' => now()->utc()->toDateTimeString(), // stored in UTC
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        $createdCount = 0;
        $batchSize = 100; // Process in batches to avoid memory issues with large recipient lists
        
        foreach (array_chunk($scheduledSends, $batchSize) as $batch) {
            try {
                // Use insertOrIgnore to skip duplicates
                $result = \DB::table('newsletter_scheduled_sends')->insertOrIgnore($batch);
                $createdCount += $result;
            } catch (\Exception $e) {
                \Log::error('Error creating scheduled sends batch', [
                    'campaign_id' => $this->campaign->id,
                    'error' => $e->getMessage(),
                    'batch_size' => count($batch)
                ]);
                
                // If we can't insert, try individual inserts to find the problematic record
                foreach ($batch as $send) {
                    try {
                        \DB::table('newsletter_scheduled_sends')->insertOrIgnore($send);
                        $createdCount++;
                    } catch (\Exception $e) {
                        \Log::error('Failed to create scheduled send', [
                            'campaign_id' => $this->campaign->id,
                            'subscriber_id' => $send['subscriber_id'] ?? null,
                            'error' => $e->getMessage()
                        ]);
                    }
                }
            }
        }
        
        $queuedCount = $createdCount + $rescheduledCount;

        if ($queuedCount === 0) {
            // No sends were created or pulled forward: revert to draft and surface the error where
            // Campaign::getLastErrorAttribute() reads it (metadata['last_error']).
            $metadata = $this->campaign->metadata ?? [];
            $metadata['last_error'] = [
                'message' => 'Failed to create any scheduled sends. Check logs for details.',
                'time' => now()->toDateTimeString(),
            ];
            $this->campaign->update([
                'status' => 'draft',
                'total_recipients' => 0,
                'metadata' => $metadata,
            ]);
            
            \Log::error('Failed to create any scheduled sends for campaign', [
                'campaign_id' => $this->campaign->id,
                'send_to_all' => $this->campaign->send_to_all,
                'target_groups' => $this->campaign->target_groups,
                'scheduled_sends_count' => count($scheduledSends)
            ]);
            return;
        }

        \Log::info('Updated campaign with recipient count', [
            'campaign_id' => $this->campaign->id,
            'created' => $createdCount,
            'rescheduled' => $rescheduledCount,
            'total_recipients' => $queuedCount
        ]);

        // Check if this is a test send (draft campaign being tested)
        $metadata = $this->campaign->metadata ?? [];
        $isTestSend = $metadata['is_test_send'] ?? false;

        // Update campaign status and recipient count
        // For test sends, status is already 'sending' from sendDraft method
        // Clear any error left by a previous attempt
        unset($metadata['last_error']);
        $this->campaign->update([
            'status' => 'sending',
            'total_recipients' => $queuedCount,
            'metadata' => $metadata ?: null,
        ]);
        
        \Log::info('Campaign status updated', [
            'campaign_id' => $this->campaign->id,
            'is_test_send' => $isTestSend,
            'status' => 'sending'
        ]);

        // Dispatch the ProcessScheduledSends job to process the pending sends
        ProcessScheduledSends::dispatch()
            ->onQueue('default')
            ->delay(now()->addSeconds(5)); // Small delay to ensure all scheduled sends are created

        \Log::info('Dispatched ProcessScheduledSends job', [
            'campaign_id' => $this->campaign->id,
            'scheduled_sends_count' => $queuedCount
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        // Mark campaign as failed
        $this->campaign->update([
            'status' => 'draft',
        ]);

        // Log the error
        \Log::error('Campaign send failed', [
            'campaign_id' => $this->campaign->id,
            'error' => $exception->getMessage(),
        ]);
    }
}
