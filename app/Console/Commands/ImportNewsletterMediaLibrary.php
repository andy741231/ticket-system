<?php

namespace App\Console\Commands;

use App\Models\Newsletter\Campaign;
use App\Models\Newsletter\Media;
use App\Models\Newsletter\MediaFolder;
use App\Models\User;
use App\Services\Newsletter\MediaLibraryService;
use App\Services\Newsletter\MediaLibraryState;
use App\Services\Newsletter\MediaPath;
use App\Services\Newsletter\MediaUsageTracker;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * One-time (idempotent) import of existing newsletter images into the image
 * library. Files are registered in place; nothing is moved or deleted.
 *
 * Deploy order: php artisan migrate, then php artisan newsletter:media-import.
 */
class ImportNewsletterMediaLibrary extends Command
{
    protected $signature = 'newsletter:media-import
        {--dry-run : Show what would be imported without writing anything}
        {--skip-root : Do not import loose files directly in images/newsletters/}';

    protected $description = 'Register existing newsletter images (logos, campaign folders, loose files) in the image library, in place';

    private const BASE = 'images/newsletters';

    /** @var array<string, array{imported:int, existing:int, skipped:int, failed:int}> */
    private array $rows = [];

    /** @var string[] */
    private array $skipped = [];

    /** @var string[] eligible images that failed to register (they stay unprotected) */
    private array $failed = [];

    private bool $dryRun = false;

    public function handle(MediaLibraryService $library, MediaUsageTracker $tracker): int
    {
        // The same instance can be called more than once in a process
        $this->rows = $this->skipped = $this->failed = [];
        $this->dryRun = (bool) $this->option('dry-run');
        $disk = Storage::disk('public');

        $tablesReady = $this->tablesReady();
        if (! $tablesReady && ! $this->dryRun) {
            $this->error('The image library tables are missing. Run php artisan migrate first.');

            return self::FAILURE;
        }

        if (! $disk->exists(self::BASE)) {
            $this->warn('No '.self::BASE.' directory on the public disk.');
        } else {
            // 1. Logos (raster only)
            $logoFiles = $disk->exists(self::BASE.'/logos') ? $disk->files(self::BASE.'/logos') : [];
            $this->importFiles('Logos', $logoFiles, fn () => $library->logosFolder(), 'logo', null, $library);

            // 2. Campaign folders, 3. skip everything else
            foreach ($disk->directories(self::BASE) as $dir) {
                $base = basename($dir);
                if ($base === 'logos') {
                    continue;
                }
                if (! preg_match('/^campaign-(\d+)$/', $base, $m)) {
                    $count = count($disk->allFiles($dir));
                    $this->skipped[] = "$dir/ (directory not imported, $count ".($count === 1 ? 'file' : 'files').')';
                    $this->tally('(not imported)', 'skipped', $count);

                    continue;
                }
                $files = $disk->allFiles($dir);
                if ($files === []) {
                    continue;
                }
                $id = (int) $m[1];
                [$label, $uploadedBy] = $this->campaignInfo($id);
                $this->importFiles($label, $files, fn () => $library->folderForCampaign($id), 'import', $uploadedBy, $library);
            }

            // 4. Loose files in images/newsletters/
            if (! $this->option('skip-root')) {
                $this->importFiles('Earlier uploads', $disk->files(self::BASE), fn () => $library->rootFolder(), 'import', null, $library);
            }
        }

        $this->table(['Folder', 'Imported', 'Existing', 'Skipped', 'Failed'], collect($this->rows)
            ->map(fn ($r, $name) => [$name, $r['imported'], $r['existing'], $r['skipped'], $r['failed']])->values()->all());

        if ($this->skipped !== []) {
            $this->line('Skipped ('.count($this->skipped).'):');
            foreach (array_slice($this->skipped, 0, 50) as $s) {
                $this->line('  '.$s);
            }
            if (count($this->skipped) > 50) {
                $this->line('  ... and '.(count($this->skipped) - 50).' more');
            }
        }

        if ($this->dryRun) {
            $this->info('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        // The completion marker is what lets automatic cleanups run. Never set
        // it while an image the import should protect is still unregistered.
        if ($this->failed !== []) {
            $this->error(count($this->failed).' '.(count($this->failed) === 1 ? 'image' : 'images').' could not be registered:');
            foreach (array_slice($this->failed, 0, 50) as $f) {
                $this->line('  '.$f);
            }
            if (count($this->failed) > 50) {
                $this->line('  ... and '.(count($this->failed) - 50).' more');
            }
            $this->error('The import was not marked complete, so automatic image cleanups stay off. Fix the cause and run this command again (it is safe to re-run).');

            return self::FAILURE;
        }

        MediaLibraryState::markImportCompleted();
        $counts = $tracker->syncAll();
        $this->info("Usage synced for {$counts['campaigns']} campaigns and {$counts['templates']} templates.");

        return self::SUCCESS;
    }

    /**
     * @param  string[]  $files
     * @param  \Closure():MediaFolder  $folder  resolved lazily, so a folder with nothing importable is never created
     */
    private function importFiles(string $label, array $files, \Closure $folder, string $source, ?int $uploadedBy, MediaLibraryService $library): void
    {
        $resolved = null;
        foreach ($files as $path) {
            if ($this->isRegistered($path)) {
                $this->tally($label, 'existing');

                continue;
            }
            if (! $this->eligible($path)) {
                $this->skip($label, $path);

                continue;
            }
            if ($this->dryRun) {
                $this->tally($label, 'imported');

                continue;
            }
            try {
                $resolved ??= $folder();
                $media = $library->registerExisting($path, $resolved, $source, $uploadedBy, $this->mtime($path));
            } catch (Throwable $e) {
                $this->recordFailure($label, $path, $e->getMessage());

                continue;
            }
            // eligible() mirrors registerExisting's rules, so null here is unexpected
            $media ? $this->tally($label, 'imported') : $this->recordFailure($label, $path, 'not registered');
        }
    }

    /** Same rules as registerExisting, without writing: a raster image whose extension matches its content. */
    private function eligible(string $path): bool
    {
        if (MediaPath::normalize($path) !== $path) {
            return false;
        }
        $info = @getimagesize(Storage::disk('public')->path($path));
        if (! $info) {
            return false;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $allowed = MediaLibraryService::ALLOWED[(string) ($info['mime'] ?? '')] ?? null;

        return $allowed !== null && in_array($ext, $allowed, true);
    }

    private function isRegistered(string $path): bool
    {
        try {
            return Media::query()->wherePaths([$path])->exists();
        } catch (Throwable $e) {
            if ($this->dryRun) {
                return false; // tables not migrated yet: nothing is registered
            }
            throw $e;
        }
    }

    /** @return array{0:string, 1:?int} folder label for the report, uploader id */
    private function campaignInfo(int $id): array
    {
        $label = "Campaign $id";
        $uploadedBy = null;
        try {
            $campaign = Campaign::query()->whereKey($id)->first(['id', 'name', 'created_by']);
            if ($campaign) {
                $name = MediaLibraryService::sanitizeName(trim((string) $campaign->name), 80);
                $label = $name !== '' ? $name : $label;
                if ($campaign->created_by && User::query()->whereKey($campaign->created_by)->exists()) {
                    $uploadedBy = (int) $campaign->created_by;
                }
            }
        } catch (Throwable) {
            // keep defaults
        }
        if (! $this->dryRun) {
            try {
                $existing = MediaFolder::query()->where('source_ref', "campaign:$id")->value('name');
                $label = $existing ?: $label;
            } catch (Throwable) {
            }
        }

        return [$label." (campaign-$id)", $uploadedBy];
    }

    private function mtime(string $path): ?CarbonInterface
    {
        try {
            return Carbon::createFromTimestamp(Storage::disk('public')->lastModified($path));
        } catch (Throwable) {
            return null;
        }
    }

    private function tally(string $label, string $key, int $n = 1): void
    {
        $this->rows[$label] ??= ['imported' => 0, 'existing' => 0, 'skipped' => 0, 'failed' => 0];
        $this->rows[$label][$key] += $n;
    }

    private function skip(string $label, string $path, ?string $why = null): void
    {
        $this->tally($label, 'skipped');
        $this->skipped[] = $path.($why ? " ($why)" : '');
    }

    private function recordFailure(string $label, string $path, string $why): void
    {
        $this->tally($label, 'failed');
        $this->failed[] = "$path ($why)";
    }

    private function tablesReady(): bool
    {
        try {
            return Schema::hasTable('newsletter_media') && Schema::hasTable('newsletter_media_settings');
        } catch (Throwable) {
            return false;
        }
    }
}
