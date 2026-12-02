<?php

namespace Tests\Unit;

use App\Models\Newsletter\Campaign;
use App\Models\Newsletter\Media;
use App\Models\Newsletter\MediaFolder;
use App\Models\Newsletter\MediaUsage;
use App\Services\Newsletter\MediaLibraryState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsNewsletterMediaSchema;
use Tests\TestCase;

class ImportNewsletterMediaLibraryTest extends TestCase
{
    use BuildsNewsletterMediaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->createNewsletterBaseTables();
        $this->createMediaTables();

        $disk = Storage::disk('public');
        $disk->put('images/newsletters/logos/a.png', $this->bytes('png'));
        $disk->put('images/newsletters/logos/b.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $disk->put('images/newsletters/campaign-5/x.jpg', $this->bytes('jpg'));
        $disk->put('images/newsletters/campaign-5/evil.html', $this->bytes('png'));
        $disk->put('images/newsletters/campaign-9/y.jpg', $this->bytes('jpg'));
        $disk->put('images/newsletters/hdr.jpg', $this->bytes('jpg'));
        $disk->put('images/newsletters/tmp/k/junk.html', '<script>1</script>');

        // Insert directly so the model hooks do not run before the import.
        DB::table('newsletter_campaigns')->insert([
            'id' => 5,
            'name' => 'Spring',
            'status' => 'sent',
            'sent_at' => now(),
            'html_content' => '<img src="https://hub.example.edu/storage/images/newsletters/campaign-5/x.jpg">',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function bytes(string $type): string
    {
        $im = imagecreatetruecolor(20, 10);

        return $this->gdBytes($im, $type);
    }

    private function folderNames(): array
    {
        return MediaFolder::query()->orderBy('name')->pluck('name')->all();
    }

    public function test_import_registers_files_in_place_and_backfills_sent_usage(): void
    {
        $this->assertSame(0, Artisan::call('newsletter:media-import'));

        $this->assertSame(['Campaign 9', 'Earlier uploads', 'Logos', 'Spring'], $this->folderNames());
        $this->assertSame([
            'images/newsletters/campaign-5/x.jpg',
            'images/newsletters/campaign-9/y.jpg',
            'images/newsletters/hdr.jpg',
            'images/newsletters/logos/a.png',
        ], Media::query()->orderBy('path')->pluck('path')->all());

        $this->assertSame('logos', Media::query()->where('path', 'images/newsletters/logos/a.png')->first()->folder->source_ref);
        $this->assertSame('campaign:5', Media::query()->where('path', 'images/newsletters/campaign-5/x.jpg')->first()->folder->source_ref);
        $this->assertSame('root', Media::query()->where('path', 'images/newsletters/hdr.jpg')->first()->folder->source_ref);

        foreach (['logos/a.png', 'logos/b.svg', 'campaign-5/x.jpg', 'campaign-5/evil.html', 'campaign-9/y.jpg', 'hdr.jpg', 'tmp/k/junk.html'] as $f) {
            Storage::disk('public')->assertExists('images/newsletters/'.$f);
        }

        $output = Artisan::output();
        $this->assertStringContainsString('logos/b.svg', $output);
        $this->assertStringContainsString('campaign-5/evil.html', $output);
        $this->assertStringContainsString('tmp/', $output);

        $this->assertTrue(MediaLibraryState::importCompleted());

        $x = Media::query()->where('path', 'images/newsletters/campaign-5/x.jpg')->first();
        $usage = MediaUsage::query()->where('media_id', $x->id)->first();
        $this->assertNotNull($usage);
        $this->assertSame(['campaign', 5, true], [$usage->usable_type, (int) $usage->usable_id, $usage->sent]);
    }

    public function test_second_run_adds_nothing(): void
    {
        Artisan::call('newsletter:media-import');
        $count = Media::query()->count();
        $folders = MediaFolder::query()->count();

        Artisan::call('newsletter:media-import');

        $this->assertSame($count, Media::query()->count());
        $this->assertSame($folders, MediaFolder::query()->count());
    }

    public function test_renamed_campaign_folder_is_still_found_by_source_ref(): void
    {
        Artisan::call('newsletter:media-import');
        $folder = MediaFolder::query()->where('source_ref', 'campaign:5')->first();
        $folder->name = 'Spring 2026 newsletter';
        $folder->save();

        Storage::disk('public')->put('images/newsletters/campaign-5/new.jpg', $this->bytes('jpg'));
        Artisan::call('newsletter:media-import');

        $this->assertSame($folder->id, Media::query()->where('path', 'images/newsletters/campaign-5/new.jpg')->first()->folder_id);
        $this->assertSame(1, MediaFolder::query()->where('source_ref', 'campaign:5')->count());
        $this->assertFalse(MediaFolder::query()->where('name', 'Spring')->exists());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->assertSame(0, Artisan::call('newsletter:media-import', ['--dry-run' => true]));

        $this->assertSame(0, Media::query()->count());
        $this->assertSame(0, MediaFolder::query()->count());
        $this->assertSame(0, MediaUsage::query()->count());
        $this->assertFalse(MediaLibraryState::importCompleted());
        $this->assertStringContainsString('Dry run', Artisan::output());
    }

    public function test_skip_root_leaves_loose_files_unregistered(): void
    {
        Artisan::call('newsletter:media-import', ['--skip-root' => true]);

        $this->assertFalse(Media::query()->where('path', 'images/newsletters/hdr.jpg')->exists());
        $this->assertFalse(MediaFolder::query()->where('source_ref', 'root')->exists());
    }

    public function test_campaign_uploader_comes_from_created_by_when_the_user_exists(): void
    {
        $this->makeUser(3);
        DB::table('newsletter_campaigns')->where('id', 5)->update(['created_by' => 3]);
        DB::table('newsletter_campaigns')->insert(['id' => 9, 'name' => 'Nine', 'created_by' => 999, 'created_at' => now(), 'updated_at' => now()]);

        Artisan::call('newsletter:media-import');

        $this->assertSame(3, Media::query()->where('path', 'images/newsletters/campaign-5/x.jpg')->value('uploaded_by'));
        $this->assertNull(Media::query()->where('path', 'images/newsletters/campaign-9/y.jpg')->value('uploaded_by'));
        $this->assertInstanceOf(Campaign::class, Campaign::find(9));
    }

    public function test_resync_command_reports_counts(): void
    {
        $this->assertSame(0, Artisan::call('newsletter:media-resync'));
        $this->assertStringContainsString('1 campaigns', Artisan::output());
    }

    public function test_a_registration_error_fails_the_import_without_marking_it_complete(): void
    {
        $real = app(\App\Services\Newsletter\MediaLibraryService::class);
        $this->mock(\App\Services\Newsletter\MediaLibraryService::class, function ($m) use ($real) {
            $m->shouldReceive('registerExisting')->andReturnUsing(function (...$args) use ($real) {
                if ($args[0] === 'images/newsletters/campaign-9/y.jpg') {
                    throw new \RuntimeException('Lock wait timeout exceeded');
                }

                return $real->registerExisting(...$args);
            });
            foreach (['logosFolder', 'rootFolder', 'folderForCampaign'] as $method) {
                $m->shouldReceive($method)->andReturnUsing(fn (...$a) => $real->{$method}(...$a));
            }
        });

        $this->assertSame(1, Artisan::call('newsletter:media-import'));
        $this->assertStringContainsString('campaign-9/y.jpg (Lock wait timeout exceeded)', Artisan::output());
        $this->assertFalse(MediaLibraryState::importCompleted());
        $this->assertSame(3, Media::query()->count());

        // Re-running once the cause is gone completes the import.
        $this->app->forgetInstance(\App\Services\Newsletter\MediaLibraryService::class);
        $this->app->offsetUnset(\App\Services\Newsletter\MediaLibraryService::class);
        $this->assertSame(0, Artisan::call('newsletter:media-import'));
        $this->assertTrue(MediaLibraryState::importCompleted());
        $this->assertSame(4, Media::query()->count());
    }
}
