<?php

namespace App\Services\Newsletter;

use App\Models\Newsletter\Campaign;
use App\Models\Newsletter\Media;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes images in a campaign's own upload folder
 * (images/newsletters/campaign-{id}) that its saved content no longer uses.
 *
 * Runs after each save, so files go only once the saved campaign has stopped
 * using them: deleting or replacing an image in the editor, then leaving
 * without saving, keeps the image the saved campaign still shows. Files newer
 * than the grace period are kept, since another open editor tab may have
 * uploaded them and not saved yet.
 *
 * Image library files are never pruned, and neither are files another
 * campaign or template references. A campaign that was ever sent (including a
 * recurring campaign with a delivered occurrence) has nothing pruned, since a
 * delivered email may link to any of its files. Until the library import has
 * completed, or when any of these checks fails, nothing is pruned.
 */
class CampaignImagePruner
{
    private \Closure $libraryPaths;

    private \Closure $importDone;

    private \Closure $everSent;

    private \Closure $references;

    /**
     * @param  \Closure(array<int,string>):array<int,string>|null  $libraryPaths  registered paths among the given ones
     * @param  \Closure():bool|null  $importDone  whether the library import has completed
     * @param  \Closure(Campaign):bool|null  $everSent  whether the campaign was ever sent
     * @param  \Closure(array<int,string>):array<int,array{type:string,id:int}>|null  $references  owners whose content references the paths
     */
    public function __construct(
        private int $graceMinutes = 60,
        ?\Closure $libraryPaths = null,
        ?\Closure $importDone = null,
        ?\Closure $everSent = null,
        ?\Closure $references = null,
    ) {
        $this->libraryPaths = $libraryPaths ?? fn (array $paths) => Media::query()->wherePaths($paths)->pluck('path')->all();
        $this->importDone = $importDone ?? fn () => MediaLibraryState::importCompleted();
        $this->everSent = $everSent ?? fn (Campaign $c) => app(MediaUsageTracker::class)->campaignEverSent($c);
        $this->references = $references ?? fn (array $paths) => app(MediaUsageTracker::class)->findReferences($paths);
    }

    /** @return string[] paths deleted */
    public function prune(Campaign $campaign): array
    {
        $disk = Storage::disk('public');
        $folder = "images/newsletters/campaign-{$campaign->id}";
        if (! $disk->exists($folder)) {
            return [];
        }

        // Everything the campaign can show: builder JSON and the generated HTML.
        // Slashes may be JSON-escaped and names URL-encoded, so compare decoded text.
        $content = is_string($campaign->content) ? $campaign->content : json_encode($campaign->content, JSON_UNESCAPED_SLASHES);
        $raw = str_replace('\\/', '/', ($content ?? '')."\n".($campaign->html_content ?? ''));
        $haystack = $raw."\n".rawurldecode($raw);

        $files = $disk->allFiles($folder);
        if ($files === []) {
            return [];
        }

        $cutoff = now()->subMinutes($this->graceMinutes)->getTimestamp();

        // Fail closed: prune nothing before the library import, for a campaign
        // that was ever sent, or when any check cannot run.
        try {
            if (! ($this->importDone)()) {
                Log::info('Campaign image prune skipped: image library import not completed', ['campaign_id' => $campaign->id]);

                return [];
            }
            if (($this->everSent)($campaign)) {
                return [];
            }
            $protected = array_flip(($this->libraryPaths)($files));

            $candidates = [];
            foreach ($files as $path) {
                if (isset($protected[$path])) {
                    continue;
                }
                // "campaign-12/photo.jpg" so campaign-1 never matches campaign-12's files
                $relative = 'campaign-'.$campaign->id.'/'.ltrim(substr($path, strlen($folder)), '/');
                if (str_contains($haystack, $relative)) {
                    continue;
                }
                if ($disk->lastModified($path) > $cutoff) {
                    continue;
                }
                // Duplicates, recurring instances and templates made from this
                // campaign may still point into its folder.
                $others = array_filter(
                    ($this->references)([$path]),
                    fn (array $ref) => ! ($ref['type'] === 'campaign' && (int) $ref['id'] === (int) $campaign->id)
                );
                if ($others === []) {
                    $candidates[] = $path;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Campaign image prune skipped: image library check failed', ['campaign_id' => $campaign->id, 'error' => $e->getMessage()]);

            return [];
        }

        $deleted = [];
        foreach ($candidates as $path) {
            try {
                $disk->delete($path);
                $deleted[] = $path;
            } catch (\Throwable $e) {
                Log::warning('Could not prune unused campaign image', ['path' => $path, 'error' => $e->getMessage()]);
            }
        }

        return $deleted;
    }
}
