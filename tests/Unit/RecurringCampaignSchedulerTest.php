<?php

namespace Tests\Unit;

use App\Models\Newsletter\Campaign;
use App\Services\Newsletter\RecurringCampaignScheduler;
use Carbon\Carbon;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/**
 * RecurringCampaignScheduler: occurrence maths and queuing of sends.
 *
 * Runs on an isolated Application with in-memory SQLite (same approach as
 * NewsletterSendErrorSurfaceTest), with time frozen via Carbon::setTestNow.
 */
class RecurringCampaignSchedulerTest extends TestCase
{
    private $previousContainer;

    private $previousFacadeApp;

    private $previousResolver;

    private $previousDispatcher;

    private Application $app;

    private Capsule $capsule;

    private RecurringCampaignScheduler $scheduler;

    private string $previousTimezone;

    protected function setUp(): void
    {
        parent::setUp();
        // Times below are UTC; a booted Laravel app (other tests) leaves PHP's
        // default timezone set to the app's.
        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApp = Facade::getFacadeApplication();
        $this->previousResolver = Model::getConnectionResolver();
        $this->previousDispatcher = Model::getEventDispatcher();

        $this->app = new Application;
        $this->app->instance('config', new Repository([
            'app' => ['key' => 'synthetic-test-app-key', 'timezone' => 'America/Chicago'],
        ]));
        $this->app->instance('log', new class
        {
            public function __call($method, $args) {}
        });

        $this->capsule = new Capsule($this->app);
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->capsule->bootEloquent();
        $this->app->instance('db', $this->capsule->getDatabaseManager());
        $this->app->bind('db.schema', fn () => $this->capsule->getConnection()->getSchemaBuilder());

        Facade::setFacadeApplication($this->app);
        Facade::clearResolvedInstances();

        $this->buildSchema();
        $this->scheduler = new RecurringCampaignScheduler;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->previousTimezone);
        if ($this->previousResolver) {
            Model::setConnectionResolver($this->previousResolver);
        } else {
            Model::unsetConnectionResolver();
        }
        if ($this->previousDispatcher) {
            Model::setEventDispatcher($this->previousDispatcher);
        } else {
            Model::unsetEventDispatcher();
        }
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacadeApp);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    private function buildSchema(): void
    {
        $schema = $this->capsule->getConnection()->getSchemaBuilder();
        $schema->create('newsletter_campaigns', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('subject')->nullable();
            $t->text('html_content')->nullable();
            $t->string('status')->default('draft');
            $t->string('send_type')->default('immediate');
            $t->timestamp('scheduled_at')->nullable();
            $t->json('recurring_config')->nullable();
            $t->json('target_groups')->nullable();
            $t->boolean('send_to_all')->default(false);
            $t->unsignedInteger('total_recipients')->default(0);
            $t->json('metadata')->nullable();
            $t->timestamps();
        });
        $schema->create('newsletter_subscribers', function (Blueprint $t) {
            $t->id();
            $t->string('email');
            $t->string('status')->default('active');
            $t->timestamps();
        });
        $schema->create('newsletter_scheduled_sends', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('campaign_id');
            $t->unsignedBigInteger('subscriber_id');
            $t->string('status')->default('pending');
            $t->timestamp('scheduled_at');
            $t->timestamps();
            // Mirrors the index from the 2026_12_01 migration
            $t->unique(['campaign_id', 'subscriber_id', 'scheduled_at']);
        });

        $db = $this->capsule->getConnection();
        foreach ([1 => 'active', 2 => 'active', 3 => 'unsubscribed'] as $id => $status) {
            $db->table('newsletter_subscribers')->insert(['id' => $id, 'email' => "s{$id}@example.test", 'status' => $status]);
        }
    }

    private function makeCampaign(array $config, string $scheduledAtUtc, string $status = 'active'): Campaign
    {
        $this->capsule->getConnection()->table('newsletter_campaigns')->insert([
            'name' => 'Weekly digest',
            'subject' => 'Digest',
            'html_content' => '<p>Hi</p>',
            'status' => $status,
            'send_type' => 'recurring',
            'send_to_all' => true,
            'scheduled_at' => $scheduledAtUtc,
            'recurring_config' => json_encode($config),
            'created_at' => $scheduledAtUtc,
            'updated_at' => $scheduledAtUtc,
        ]);

        return Campaign::query()->latest('id')->firstOrFail();
    }

    private function sendRows(Campaign $campaign): array
    {
        return $this->capsule->getConnection()->table('newsletter_scheduled_sends')
            ->where('campaign_id', $campaign->id)
            ->orderBy('scheduled_at')->orderBy('subscriber_id')
            ->get(['subscriber_id', 'scheduled_at'])
            ->map(fn ($r) => [$r->subscriber_id, $r->scheduled_at])
            ->all();
    }

    // ----- occurrence maths -------------------------------------------------

    public function test_weekly_next_occurrence_uses_local_weekday_and_keeps_time(): void
    {
        // Tue 2026-12-01 15:00 UTC = 09:00 Chicago. Next Mon/Thu -> Thu 12-03 09:00 Chicago.
        $next = $this->scheduler->nextOccurrenceAfter(
            Carbon::parse('2026-12-01 15:00:00', 'UTC'),
            ['frequency' => 'weekly', 'days_of_week' => [1, 4]]
        );
        $this->assertSame('2026-12-03 15:00:00', $next->format('Y-m-d H:i:s'));
    }

    public function test_weekly_accepts_day_names_from_older_edits_without_looping(): void
    {
        // Campaigns edited before the validation fix stored names, which used to
        // make nextDayOfWeek() loop forever.
        $next = $this->scheduler->nextOccurrenceAfter(
            Carbon::parse('2026-12-01 15:00:00', 'UTC'),
            ['frequency' => 'weekly', 'days_of_week' => ['monday']]
        );
        $this->assertSame('2026-12-07 15:00:00', $next->format('Y-m-d H:i:s'));
    }

    public function test_weekly_with_no_valid_days_falls_back_to_one_week(): void
    {
        $next = $this->scheduler->nextOccurrenceAfter(
            Carbon::parse('2026-12-01 15:00:00', 'UTC'),
            ['frequency' => 'weekly', 'days_of_week' => ['someday', 9]]
        );
        $this->assertSame('2026-12-08 15:00:00', $next->format('Y-m-d H:i:s'));
    }

    public function test_monthly_clamps_day_31_to_short_months(): void
    {
        $config = ['frequency' => 'monthly', 'day_of_month' => 31];
        $jan31 = Carbon::parse('2027-01-31 15:00:00', 'UTC');

        $feb = $this->scheduler->nextOccurrenceAfter($jan31, $config);
        $this->assertSame('2027-02-28 15:00:00', $feb->format('Y-m-d H:i:s'));

        // 09:00 Chicago stays 09:00 local; after the March DST change that is 14:00 UTC.
        $mar = $this->scheduler->nextOccurrenceAfter($feb, $config);
        $this->assertSame('2027-03-31 14:00:00', $mar->format('Y-m-d H:i:s'));
    }

    public function test_normalize_days_of_week(): void
    {
        $this->assertSame([0, 1, 4], RecurringCampaignScheduler::normalizeDaysOfWeek(['Thursday', '1', 0, 'monday', 7, 'x']));
    }

    // ----- queuing sends ----------------------------------------------------

    public function test_due_first_occurrence_queues_active_subscribers_and_advances(): void
    {
        Carbon::setTestNow('2026-12-01 15:05:00');
        $campaign = $this->makeCampaign(['frequency' => 'daily'], '2026-12-01 15:00:00');

        $this->assertTrue($this->scheduler->process($campaign));

        $this->assertSame([
            [1, '2026-12-01 15:00:00'],
            [2, '2026-12-01 15:00:00'],
        ], $this->sendRows($campaign));

        $config = $campaign->fresh()->recurring_config;
        $this->assertSame(1, $config['occurrences_sent']);
        $this->assertSame('2026-12-02T15:00:00+00:00', $config['next_scheduled_at']);
        $this->assertSame(2, $campaign->fresh()->total_recipients);

        // Running again before the next occurrence (the 15-minute command) does nothing.
        $this->assertFalse($this->scheduler->process($campaign->fresh()));
        $this->assertCount(2, $this->sendRows($campaign));
    }

    public function test_second_occurrence_sends_to_the_same_subscribers_again(): void
    {
        Carbon::setTestNow('2026-12-01 15:05:00');
        $campaign = $this->makeCampaign(['frequency' => 'daily'], '2026-12-01 15:00:00');
        $this->scheduler->process($campaign);

        Carbon::setTestNow('2026-12-02 15:01:00');
        $this->assertTrue($this->scheduler->process($campaign->fresh()));

        $this->assertSame([
            [1, '2026-12-01 15:00:00'],
            [2, '2026-12-01 15:00:00'],
            [1, '2026-12-02 15:00:00'],
            [2, '2026-12-02 15:00:00'],
        ], $this->sendRows($campaign));
    }

    public function test_not_due_yet_queues_nothing(): void
    {
        Carbon::setTestNow('2026-12-01 14:00:00');
        $campaign = $this->makeCampaign(['frequency' => 'daily'], '2026-12-01 15:00:00');

        $this->assertFalse($this->scheduler->process($campaign));
        $this->assertSame([], $this->sendRows($campaign));
        $this->assertSame('2026-12-01T15:00:00+00:00', $campaign->fresh()->recurring_config['next_scheduled_at']);
    }

    public function test_occurrence_limit_counts_occurrences_not_recipients(): void
    {
        $campaign = $this->makeCampaign(['frequency' => 'daily', 'occurrences' => 2], '2026-12-01 15:00:00');

        foreach (['2026-12-01 15:01:00', '2026-12-02 15:01:00', '2026-12-03 15:01:00'] as $now) {
            Carbon::setTestNow($now);
            $this->scheduler->process($campaign->fresh());
        }

        // Two occurrences x two subscribers; the third day is past the limit.
        $this->assertCount(4, $this->sendRows($campaign));
        $this->assertSame(2, $campaign->fresh()->recurring_config['occurrences_sent']);
    }

    public function test_missed_occurrences_are_skipped_not_sent_in_a_burst(): void
    {
        $campaign = $this->makeCampaign(['frequency' => 'daily'], '2026-12-01 15:00:00');

        // Scheduler was down for 5 days.
        Carbon::setTestNow('2026-12-06 16:00:00');
        $this->assertTrue($this->scheduler->process($campaign));

        $this->assertCount(2, $this->sendRows($campaign));
        $this->assertSame('2026-12-07T15:00:00+00:00', $campaign->fresh()->recurring_config['next_scheduled_at']);
    }

    public function test_end_date_stops_occurrences(): void
    {
        $campaign = $this->makeCampaign(
            ['frequency' => 'daily', 'end_date' => '2026-12-01'],
            '2026-12-01 15:00:00'
        );

        Carbon::setTestNow('2026-12-01 15:01:00');
        $this->assertTrue($this->scheduler->process($campaign));

        Carbon::setTestNow('2026-12-02 15:01:00');
        $this->assertFalse($this->scheduler->process($campaign->fresh()));
        $this->assertCount(2, $this->sendRows($campaign));
    }

    public function test_editing_the_schedule_after_a_send_resumes_at_next_slot_without_resending(): void
    {
        Carbon::setTestNow('2026-12-01 15:05:00');
        $campaign = $this->makeCampaign(['frequency' => 'daily'], '2026-12-01 15:00:00');
        $this->scheduler->process($campaign);

        // CampaignController::update() clears next_scheduled_at when the schedule
        // changes but keeps the first send (already past) and the bookkeeping.
        $config = $campaign->fresh()->recurring_config;
        $config['frequency'] = 'weekly';
        $config['days_of_week'] = [5]; // Friday
        $config['next_scheduled_at'] = null;
        $campaign->update(['recurring_config' => $config]);

        Carbon::setTestNow('2026-12-01 15:20:00');
        $this->assertFalse($this->scheduler->process($campaign->fresh()));
        $this->assertCount(2, $this->sendRows($campaign));
        $this->assertSame(1, $campaign->fresh()->recurring_config['occurrences_sent']);
        // Fri 2026-12-04, same time of day as the last send
        $this->assertSame('2026-12-04T15:00:00+00:00', $campaign->fresh()->recurring_config['next_scheduled_at']);
    }

    public function test_paused_or_draft_campaigns_are_ignored(): void
    {
        Carbon::setTestNow('2026-12-01 15:05:00');
        $paused = $this->makeCampaign(['frequency' => 'daily'], '2026-12-01 15:00:00', 'paused');
        $draft = $this->makeCampaign(['frequency' => 'daily'], '2026-12-01 15:00:00', 'draft');

        $this->assertFalse($this->scheduler->process($paused));
        $this->assertFalse($this->scheduler->process($draft));
        $this->assertSame([], $this->sendRows($paused));
        $this->assertSame([], $this->sendRows($draft));
    }
}
