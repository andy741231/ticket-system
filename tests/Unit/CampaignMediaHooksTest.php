<?php

namespace Tests\Unit;

use App\Models\Newsletter\Campaign;
use App\Models\Newsletter\Media;
use App\Models\Newsletter\MediaFolder;
use App\Models\Newsletter\MediaUsage;
use App\Models\Newsletter\ScheduledSend;
use App\Models\Newsletter\Template;
use App\Services\Newsletter\MediaLibraryState;
use App\Services\Newsletter\MediaUsageTracker;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsNewsletterMediaSchema;
use Tests\TestCase;

class CampaignMediaHooksTest extends TestCase
{
    use BuildsNewsletterMediaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->createNewsletterBaseTables();
        $this->createMediaTables();
    }

    private function media(string $path): Media
    {
        Storage::disk('public')->put($path, 'x');
        $m = new Media;
        $m->name = basename($path);
        $m->folder_id = MediaFolder::defaultFolder()->id;
        $m->path = $path;
        $m->mime = 'image/jpeg';
        $m->size = 1;
        $m->source = 'upload';
        $m->save();

        return $m;
    }

    private function url(string $path): string
    {
        return 'http://localhost:8000/storage/'.$path;
    }

    private function imageContent(string $path): array
    {
        return [['type' => 'image', 'data' => ['src' => $this->url($path)]]];
    }

    private function campaign(array $attrs = []): Campaign
    {
        return Campaign::create(array_merge(['name' => 'Spring', 'status' => 'draft'], $attrs));
    }

    private function rows(string $type, int $id)
    {
        return MediaUsage::query()->where('usable_type', $type)->where('usable_id', $id)->get();
    }

    public function test_create_and_update_sync_usage(): void
    {
        $a = $this->media('images/newsletters/library/2026-12/a.jpg');
        $b = $this->media('images/newsletters/library/2026-12/b.jpg');

        $c = $this->campaign(['content' => $this->imageContent($a->path)]);
        $this->assertSame([$a->id], $this->rows('campaign', $c->id)->pluck('media_id')->all());

        $c->update(['content' => $this->imageContent($b->path), 'name' => 'Renamed']);
        $rows = $this->rows('campaign', $c->id);
        $this->assertSame([$b->id], $rows->pluck('media_id')->all());
        $this->assertSame('Renamed', $rows[0]->usable_name);
        $this->assertFalse($rows[0]->sent);
    }

    public function test_status_change_to_sent_marks_rows_sent(): void
    {
        $a = $this->media('images/newsletters/library/2026-12/a.jpg');
        $c = $this->campaign(['html_content' => '<img src="'.$this->url($a->path).'">']);

        $c->update(['status' => 'sent', 'sent_at' => now()]);

        $rows = $this->rows('campaign', $c->id);
        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]->sent);
    }

    public function test_deleting_a_draft_forgets_rows_and_cleans_its_folder(): void
    {
        MediaLibraryState::markImportCompleted();
        $registered = $this->media('images/newsletters/campaign-1/registered.jpg');
        Storage::disk('public')->put('images/newsletters/campaign-1/old.jpg', 'x');

        $c = $this->campaign(['content' => $this->imageContent($registered->path)]);
        $this->assertSame(1, (int) $c->id);
        $this->assertCount(1, $this->rows('campaign', 1));

        $c->delete();

        $this->assertCount(0, $this->rows('campaign', 1));
        Storage::disk('public')->assertMissing('images/newsletters/campaign-1/old.jpg');
        Storage::disk('public')->assertExists('images/newsletters/campaign-1/registered.jpg');
        $this->assertTrue(Storage::disk('public')->exists('images/newsletters/campaign-1'));
    }

    public function test_deleting_removes_an_empty_folder(): void
    {
        MediaLibraryState::markImportCompleted();
        Storage::disk('public')->put('images/newsletters/campaign-1/old.jpg', 'x');
        $c = $this->campaign();

        $c->delete();

        $this->assertFalse(Storage::disk('public')->exists('images/newsletters/campaign-1'));
    }

    public function test_no_files_are_deleted_before_the_import_completes(): void
    {
        Storage::disk('public')->put('images/newsletters/campaign-1/old.jpg', 'x');
        $c = $this->campaign();

        $c->delete();

        Storage::disk('public')->assertExists('images/newsletters/campaign-1/old.jpg');
    }

    public function test_no_files_are_deleted_for_a_campaign_that_was_sent(): void
    {
        MediaLibraryState::markImportCompleted();
        Storage::disk('public')->put('images/newsletters/campaign-1/old.jpg', 'x');
        $c = $this->campaign(['sent_count' => 3]);

        $c->delete();

        Storage::disk('public')->assertExists('images/newsletters/campaign-1/old.jpg');
    }

    public function test_unregistered_file_referenced_by_another_campaign_is_kept(): void
    {
        MediaLibraryState::markImportCompleted();
        Storage::disk('public')->put('images/newsletters/campaign-1/shared.jpg', 'x');
        Storage::disk('public')->put('images/newsletters/campaign-1/old.jpg', 'x');
        $c = $this->campaign();
        $this->campaign(['name' => 'Other', 'content' => $this->imageContent('images/newsletters/campaign-1/shared.jpg')]);

        $c->delete();

        Storage::disk('public')->assertExists('images/newsletters/campaign-1/shared.jpg');
        Storage::disk('public')->assertMissing('images/newsletters/campaign-1/old.jpg');
    }

    public function test_deleting_a_sent_time_capsule_campaign_keeps_sent_usage(): void
    {
        $a = $this->media('images/newsletters/library/2026-12/a.jpg');
        $c = $this->campaign(['content' => $this->imageContent($a->path)]);
        // A recurring draft whose occurrence was delivered: only the scheduled send proves it.
        ScheduledSend::query()->insert(['campaign_id' => $c->id, 'status' => 'sent', 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        // Controller order for time-capsule deletes
        app(MediaUsageTracker::class)->retainIfSent($c);
        $c->scheduledSends()->delete();
        $c->delete();

        $rows = $this->rows('campaign', $c->id);
        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]->sent);
    }

    public function test_deleting_hook_retains_sent_usage_while_scheduled_sends_exist(): void
    {
        $a = $this->media('images/newsletters/library/2026-12/a.jpg');
        $c = $this->campaign(['content' => $this->imageContent($a->path)]);
        ScheduledSend::query()->insert(['campaign_id' => $c->id, 'status' => 'sent', 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $c->delete();

        $this->assertTrue($this->rows('campaign', $c->id)->first()?->sent);
    }

    public function test_template_save_syncs_and_delete_forgets(): void
    {
        $a = $this->media('images/newsletters/library/2026-12/a.jpg');
        $t = Template::create(['name' => 'T', 'content' => $this->imageContent($a->path)]);
        $this->assertSame([$a->id], $this->rows('template', $t->id)->pluck('media_id')->all());

        $t->delete();

        $this->assertCount(0, $this->rows('template', $t->id));
    }

    public function test_saves_do_not_fail_without_library_tables(): void
    {
        \Illuminate\Support\Facades\Schema::drop('newsletter_media_usages');

        $c = $this->campaign(['content' => $this->imageContent('images/newsletters/library/2026-12/a.jpg')]);
        $c->update(['status' => 'sent']);
        $c->delete();

        $this->assertNull(Campaign::find($c->id));
    }

    public function test_duplicate_shares_library_images_and_copies_and_registers_the_rest(): void
    {
        \Illuminate\Support\Facades\Schema::table('newsletter_campaigns', function ($t) {
            $t->text('last_error')->nullable();
            $t->integer('failed_count')->default(0);
        });
        $this->actingAs($this->makeUser(1));
        $lib = 'images/newsletters/campaign-1/lib.jpg';
        $loose = 'images/newsletters/campaign-1/loose photo.jpg';
        Storage::disk('public')->put($loose, $this->makeImage(10, 10)->getContent());
        $libMedia = $this->media($lib);

        $src = $this->campaign([
            'content' => [
                ['type' => 'image', 'data' => ['src' => 'http://127.0.0.1:8123/storage/'.$lib]],
                ['type' => 'image', 'data' => ['src' => 'https://prod.example.edu/hub/storage/images/newsletters/campaign-1/loose%20photo.jpg']],
            ],
            'html_content' => '<img src="/storage/'.$lib.'"><img src="http:\\/\\/x\\/storage\\/images\\/newsletters\\/campaign-1\\/loose photo.jpg">',
        ]);

        app(\App\Http\Controllers\Newsletter\CampaignController::class)->duplicate($src);

        $copy = Campaign::query()->where('id', '!=', $src->id)->firstOrFail();
        $json = json_encode($copy->content, JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('http://127.0.0.1:8123/storage/'.$lib, $json);
        $this->assertStringContainsString("https://prod.example.edu/hub/storage/images/newsletters/campaign-{$copy->id}/loose%20photo.jpg", $json);
        $this->assertStringContainsString('/storage/'.$lib, $copy->html_content);
        $this->assertStringContainsString("http://x/storage/images/newsletters/campaign-{$copy->id}/loose photo.jpg", $copy->html_content);

        Storage::disk('public')->assertMissing("images/newsletters/campaign-{$copy->id}/lib.jpg");
        Storage::disk('public')->assertExists("images/newsletters/campaign-{$copy->id}/loose photo.jpg");
        $copied = Media::query()->wherePaths(["images/newsletters/campaign-{$copy->id}/loose photo.jpg"])->first();
        $this->assertNotNull($copied);
        $this->assertSame("campaign:{$copy->id}", $copied->folder->source_ref);

        // The copy's usage covers the shared library image and its own copy.
        $this->assertEqualsCanonicalizing([$libMedia->id, $copied->id], $this->rows('campaign', $copy->id)->pluck('media_id')->all());
    }

    public function test_recurring_images_from_a_delivered_occurrence_survive_an_edit_and_delete(): void
    {
        $a = $this->media('images/newsletters/library/2026-12/a.jpg');
        $b = $this->media('images/newsletters/library/2026-12/b.jpg');
        $c = $this->campaign(['status' => 'active', 'send_type' => 'recurring', 'content' => $this->imageContent($a->path)]);
        $this->assertFalse($this->rows('campaign', $c->id)->first()->sent);

        // An occurrence is delivered: a sent scheduled send. Nothing saves the
        // campaign (the real job only increments sent_count).
        ScheduledSend::query()->insert(['campaign_id' => $c->id, 'status' => 'sent', 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        // The active recurring campaign is edited: A is replaced by B.
        $c->update(['content' => $this->imageContent($b->path)]);
        // Then deleted.
        $c->delete();

        $rows = $this->rows('campaign', $c->id)->keyBy('media_id');
        $this->assertTrue($rows[$a->id]->sent ?? false, 'the delivered image keeps a sent row');
        $this->assertTrue($rows[$b->id]->sent ?? false);
    }

    public function test_delivery_increment_marks_rows_sent(): void
    {
        $a = $this->media('images/newsletters/library/2026-12/a.jpg');
        $c = $this->campaign(['status' => 'active', 'send_type' => 'recurring', 'content' => $this->imageContent($a->path)]);

        // SendEmailToSubscriber: increment() fires 'updated' but not 'saved'
        Campaign::query()->findOrFail($c->id)->increment('sent_count');

        $this->assertTrue($this->rows('campaign', $c->id)->first()->sent);
    }

    public function test_store_moves_temp_uploads_registers_them_and_rewrites_urls(): void
    {
        $this->actingAs($this->makeUser(1));
        $tmp = 'images/newsletters/tmp/key-1/x.jpg';
        Storage::disk('public')->put($tmp, $this->makeImage(10, 10)->getContent());
        Storage::disk('public')->put('images/newsletters/tmp/key-1/notes.txt', 'not an image');

        $c = $this->campaign([
            // array cast: stored with escaped slashes
            'content' => [['type' => 'image', 'data' => ['src' => 'http://127.0.0.1:8123/storage/'.$tmp]]],
            'html_content' => '<img src="https://prod.example.edu/hub/storage/'.$tmp.'">',
        ]);

        $move = new \ReflectionMethod(\App\Http\Controllers\Newsletter\CampaignController::class, 'moveTempUploads');
        $move->invoke(app(\App\Http\Controllers\Newsletter\CampaignController::class), $c, 'key-1');

        $dest = "images/newsletters/campaign-{$c->id}/x.jpg";
        Storage::disk('public')->assertExists($dest);
        Storage::disk('public')->assertExists("images/newsletters/campaign-{$c->id}/notes.txt");
        Storage::disk('public')->assertMissing($tmp);

        $c->refresh();
        $json = json_encode($c->content, JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('http://127.0.0.1:8123/storage/'.$dest, $json);
        $this->assertStringNotContainsString('/tmp/', $json);
        $this->assertStringContainsString('https://prod.example.edu/hub/storage/'.$dest, $c->html_content);
        $this->assertStringNotContainsString('/tmp/', $c->html_content);

        $media = Media::query()->wherePaths([$dest])->first();
        $this->assertNotNull($media);
        $this->assertSame("campaign:{$c->id}", $media->folder->source_ref);
        $this->assertSame([$media->id], $this->rows('campaign', $c->id)->pluck('media_id')->all());
    }
}
