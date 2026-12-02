<?php

namespace App\Console\Commands;

use App\Models\Newsletter\Campaign;
use App\Services\Newsletter\RecurringCampaignScheduler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ProcessRecurringCampaigns extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'campaigns:process-recurring';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Queue sends for recurring campaigns whose next occurrence is due';

    public function handle(RecurringCampaignScheduler $scheduler): int
    {
        $this->info('Processing recurring campaigns...');
        $now = now();
        $processed = 0;
        $skipped = 0;
        $failed = 0;

        // End dates and occurrence limits are checked by the scheduler.
        Campaign::query()
            ->where('send_type', 'recurring')
            ->where('status', 'active')
            ->chunkById(50, function ($campaigns) use ($scheduler, $now, &$processed, &$skipped, &$failed) {
                foreach ($campaigns as $campaign) {
                    try {
                        if ($scheduler->process($campaign, $now)) {
                            $processed++;
                            $this->info("Queued an occurrence for campaign #{$campaign->id}");
                        } else {
                            $skipped++;
                        }
                    } catch (\Throwable $e) {
                        Log::error("Failed to process recurring campaign #{$campaign->id}", [
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString(),
                        ]);
                        $failed++;
                    }
                }
            });

        $this->info("Processed {$processed} recurring campaigns, skipped {$skipped}, failed {$failed}.");

        return self::SUCCESS;
    }
}
