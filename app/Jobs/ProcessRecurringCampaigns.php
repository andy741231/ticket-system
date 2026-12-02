<?php

namespace App\Jobs;

use App\Models\Newsletter\Campaign;
use App\Services\Newsletter\RecurringCampaignScheduler;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Queues the current occurrence of one recurring campaign if it is due.
 *
 * Dispatched when a recurring campaign is created or edited so a first send
 * that is already due goes out promptly. Later occurrences are picked up by
 * the `campaigns:process-recurring` command, which the scheduler runs every
 * 15 minutes, so this job does not re-dispatch itself.
 */
class ProcessRecurringCampaigns implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $maxExceptions = 3;

    public $timeout = 600;

    protected $campaign;

    public function __construct(Campaign $campaign)
    {
        $this->campaign = $campaign->withoutRelations();
    }

    public function handle(RecurringCampaignScheduler $scheduler): void
    {
        $campaign = $this->campaign->fresh();

        if (! $campaign) {
            return;
        }

        $scheduler->process($campaign);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error("Failed to process recurring campaign #{$this->campaign->id}", [
            'error' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString(),
        ]);
    }
}
