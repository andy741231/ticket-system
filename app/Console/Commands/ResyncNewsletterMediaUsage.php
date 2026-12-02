<?php

namespace App\Console\Commands;

use App\Services\Newsletter\MediaUsageTracker;
use Illuminate\Console\Command;

/**
 * Rebuild image library usage from every campaign's and template's content.
 * Rows for images in sent emails are never removed.
 */
class ResyncNewsletterMediaUsage extends Command
{
    protected $signature = 'newsletter:media-resync';

    protected $description = 'Re-sync newsletter image library usage from all campaigns and templates';

    public function handle(MediaUsageTracker $tracker): int
    {
        $counts = $tracker->syncAll();
        $this->info("Usage synced for {$counts['campaigns']} campaigns and {$counts['templates']} templates.");

        return self::SUCCESS;
    }
}
