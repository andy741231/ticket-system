<?php

namespace Tests\Feature;

use App\Models\Newsletter\Campaign;
use App\Models\Newsletter\Media;
use App\Models\User;
use App\Services\Newsletter\MediaLibraryService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsNewsletterMediaSchema;
use Tests\TestCase;

class ImageUploadSecurityTest extends TestCase
{
    use BuildsNewsletterMediaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \App\Http\Middleware\SetAppContext::class]);
    }

    // Upload rules only; login is covered by the tests above. Role and app
    // lookups in the web middleware need tables the in-memory test DB lacks.
    private function signedIn(): static
    {
        return $this->withoutMiddleware()->actingAs($this->user());
    }

    private function user(): User
    {
        $u = new User(['name' => 'T', 'email' => 't@example.test']);
        $u->id = 1;

        return $u;
    }

    public function test_upload_requires_login(): void
    {
        $this->postJson('/api/newsletter/image-upload', ['file' => UploadedFile::fake()->image('a.jpg'), 'name' => 'a'])
            ->assertStatus(401);
        Storage::disk('public')->assertDirectoryEmpty('/');
    }

    public function test_delete_requires_login(): void
    {
        Storage::disk('public')->put('images/newsletters/tmp/k/a.jpg', 'x');
        $this->deleteJson('/api/newsletter/image-delete', ['url' => 'http://x/storage/images/newsletters/tmp/k/a.jpg'])
            ->assertStatus(401);
        Storage::disk('public')->assertExists('images/newsletters/tmp/k/a.jpg');
    }

    public function test_non_images_are_rejected(): void
    {
        foreach ([['x.php', 'text/x-php', '<?php echo 1;'], ['x.html', 'text/html', '<script>alert(1)</script>'], ['x.svg', 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>']] as [$name, $mime, $body]) {
            $this->signedIn()
                ->postJson('/api/newsletter/image-upload', ['file' => UploadedFile::fake()->createWithContent($name, $body), 'name' => 'evil', 'folder' => 'images/newsletters', 'temp_key' => 'k'])
                ->assertStatus(422);
        }
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_extension_comes_from_contents_and_files_are_not_overwritten(): void
    {
        $up = fn () => $this->signedIn()
            ->postJson('/api/newsletter/image-upload', ['file' => UploadedFile::fake()->image('photo.php.png'), 'name' => 'photo', 'folder' => 'images/newsletters', 'temp_key' => 'k'])
            ->assertOk()->json('path');
        $first = $up();
        $second = $up();
        $this->assertSame('images/newsletters/tmp/k/photo.png', $first);
        $this->assertSame('images/newsletters/tmp/k/photo-2.png', $second);
    }

    public function test_delete_rejects_traversal_and_keeps_the_file(): void
    {
        Storage::disk('public')->put('images/newsletters/library/2026-12/x.jpg', 'x');

        $this->signedIn()
            ->deleteJson('/api/newsletter/image-delete', ['url' => 'http://x/storage/images/newsletters/campaign-1/../library/2026-12/x.jpg'])
            ->assertStatus(400);
        $this->signedIn()
            ->deleteJson('/api/newsletter/image-delete', ['url' => 'http://x/storage/images/newsletters/campaign-1/..%2Flibrary/2026-12/x.jpg'])
            ->assertStatus(400);
        Storage::disk('public')->assertExists('images/newsletters/library/2026-12/x.jpg');
    }

    public function test_delete_of_a_registered_campaign_file_is_refused(): void
    {
        $this->createNewsletterBaseTables();
        $this->createMediaTables();
        $path = 'images/newsletters/campaign-4/photo.jpg';
        Storage::disk('public')->put($path, $this->makeImage(10, 10)->getContent());
        $library = app(MediaLibraryService::class);
        $this->assertNotNull($library->registerExisting($path, $library->folderForCampaign(4)));

        $this->actingAsLibraryUser()
            ->deleteJson('/api/newsletter/image-delete', ['url' => 'https://hub.example.edu/storage/'.$path])
            ->assertStatus(409);
        Storage::disk('public')->assertExists($path);
    }

    public function test_delete_of_a_file_another_newsletter_uses_is_refused(): void
    {
        $this->createNewsletterBaseTables();
        $this->createMediaTables();
        $path = 'images/newsletters/tmp/k/photo.jpg';
        Storage::disk('public')->put($path, 'x');
        \Illuminate\Support\Facades\DB::table('newsletter_templates')->insert([
            'name' => 'T', 'html_content' => '<img src="/storage/'.$path.'">', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsLibraryUser()
            ->deleteJson('/api/newsletter/image-delete', ['url' => 'http://x/storage/'.$path, 'temp_key' => 'k'])
            ->assertStatus(409);
        Storage::disk('public')->assertExists($path);
    }

    public function test_delete_fails_closed_without_library_tables(): void
    {
        Storage::disk('public')->put('images/newsletters/tmp/k/a.jpg', 'x');

        $this->signedIn()
            ->deleteJson('/api/newsletter/image-delete', ['url' => 'http://x/storage/images/newsletters/tmp/k/a.jpg', 'temp_key' => 'k'])
            ->assertStatus(503);
        Storage::disk('public')->assertExists('images/newsletters/tmp/k/a.jpg');
    }

    public function test_unused_temp_file_is_still_deleted(): void
    {
        $this->createNewsletterBaseTables();
        $this->createMediaTables();
        Storage::disk('public')->put('images/newsletters/tmp/k/a.jpg', 'x');

        $this->actingAsLibraryUser()
            ->deleteJson('/api/newsletter/image-delete', ['url' => 'http://x/storage/images/newsletters/tmp/k/a.jpg', 'temp_key' => 'k'])
            ->assertOk();
        Storage::disk('public')->assertMissing('images/newsletters/tmp/k/a.jpg');
    }

    public function test_upload_into_the_library_folder_is_refused(): void
    {
        $this->signedIn()
            ->postJson('/api/newsletter/image-upload', ['file' => UploadedFile::fake()->image('a.png'), 'name' => 'a', 'folder' => 'images/newsletters/library'])
            ->assertStatus(422)->assertJsonPath('message', 'Upload library images through the image library.');
        $this->signedIn()
            ->postJson('/api/newsletter/image-upload', ['file' => UploadedFile::fake()->image('a.png'), 'name' => 'a', 'folder' => 'images/newsletters/library/derived/1'])
            ->assertStatus(422);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_upload_into_a_campaign_is_registered_in_its_folder(): void
    {
        $this->createNewsletterBaseTables();
        $this->createMediaTables();
        $campaign = Campaign::create(['name' => 'Fall issue', 'status' => 'draft']);

        $res = $this->actingAsLibraryUser()
            ->postJson('/api/newsletter/image-upload', ['file' => UploadedFile::fake()->image('a.png', 20, 10), 'name' => 'team', 'folder' => 'images/newsletters', 'campaign_id' => $campaign->id])
            ->assertOk();

        $path = "images/newsletters/campaign-{$campaign->id}/team.png";
        $this->assertSame($path, $res->json('path'));
        $media = Media::find($res->json('media_id'));
        $this->assertNotNull($media);
        $this->assertSame($path, $media->path);
        $this->assertSame("campaign:{$campaign->id}", $media->folder->source_ref);
        $this->assertSame('Fall issue', $media->folder->name);
    }

    public function test_temp_uploads_are_not_registered(): void
    {
        $this->createNewsletterBaseTables();
        $this->createMediaTables();

        $res = $this->actingAsLibraryUser()
            ->postJson('/api/newsletter/image-upload', ['file' => UploadedFile::fake()->image('a.png'), 'name' => 'a', 'folder' => 'images/newsletters', 'temp_key' => 'k'])
            ->assertOk();

        $this->assertNull($res->json('media_id'));
        $this->assertSame(0, Media::query()->count());
    }

    public function test_routes_require_newsletter_manage(): void
    {
        foreach (['image.upload', 'image.delete'] as $name) {
            $mw = \Illuminate\Support\Facades\Route::getRoutes()->getByName($name)->gatherMiddleware();
            $this->assertContains('perm:newsletter.manage', $mw, $name);
            $this->assertContains('auth', $mw, $name);
        }
        $this->assertStringStartsWith('api/newsletter/', \Illuminate\Support\Facades\Route::getRoutes()->getByName('image.upload')->uri());
    }

    public function test_double_slash_cannot_reach_the_library_tree(): void
    {
        foreach (['images/newsletters//library/2026-12', 'images/newsletters//library/derived/42', 'images/Newsletters/Library/x', 'images//newsletters/library'] as $folder) {
            $this->signedIn()
                ->postJson('/api/newsletter/image-upload', ['file' => UploadedFile::fake()->image('a.png'), 'name' => 'ab12cd34ef56ab78', 'folder' => $folder])
                ->assertStatus(422);
        }
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    private function sentCampaignFile(array $attrs): string
    {
        $this->createNewsletterBaseTables();
        $this->createMediaTables();
        \App\Services\Newsletter\MediaLibraryState::markImportCompleted();
        $campaign = Campaign::create(array_merge(['name' => 'Spring'], $attrs));
        // A PNG saved as .jpeg: registerExisting refuses it, so it stays unregistered.
        $path = "images/newsletters/campaign-{$campaign->id}/photo.jpeg";
        Storage::disk('public')->put($path, $this->makeImage(10, 10, 'png')->getContent());
        $campaign->update(['html_content' => '<img src="/storage/'.$path.'">']);

        return $path;
    }

    public function test_delete_of_an_unregistered_file_in_a_sent_campaign_is_refused(): void
    {
        $path = $this->sentCampaignFile(['status' => 'sent', 'sent_at' => now()]);
        $id = (int) preg_replace('#\D#', '', explode('/', $path)[2]);

        $this->actingAsLibraryUser()
            ->deleteJson('/api/newsletter/image-delete', ['url' => 'https://host/storage/'.$path, 'campaign_id' => $id])
            ->assertStatus(409)->assertJsonPath('message', 'This image is in a campaign that was sent. It can\'t be deleted.');
        Storage::disk('public')->assertExists($path);
    }

    public function test_delete_in_a_recurring_campaign_with_a_delivered_occurrence_is_refused(): void
    {
        $path = $this->sentCampaignFile(['status' => 'active', 'sent_count' => 40]);
        $id = (int) preg_replace('#\D#', '', explode('/', $path)[2]);

        $this->actingAsLibraryUser()
            ->deleteJson('/api/newsletter/image-delete', ['url' => 'https://host/storage/'.$path, 'campaign_id' => $id])
            ->assertStatus(409)->assertJsonPath('message', 'This image is in a campaign that was sent. It can\'t be deleted.');
        Storage::disk('public')->assertExists($path);
    }

    public function test_campaign_file_delete_waits_for_the_import(): void
    {
        $this->createNewsletterBaseTables();
        $this->createMediaTables();
        $campaign = Campaign::create(['name' => 'Draft', 'status' => 'draft']);
        $path = "images/newsletters/campaign-{$campaign->id}/a.txt";
        Storage::disk('public')->put($path, 'x');

        $this->actingAsLibraryUser()
            ->deleteJson('/api/newsletter/image-delete', ['url' => 'http://x/storage/'.$path, 'campaign_id' => $campaign->id])
            ->assertStatus(409);
        Storage::disk('public')->assertExists($path);

        \App\Services\Newsletter\MediaLibraryState::markImportCompleted();
        $this->actingAsLibraryUser()
            ->deleteJson('/api/newsletter/image-delete', ['url' => 'http://x/storage/'.$path, 'campaign_id' => $campaign->id])
            ->assertOk();
        Storage::disk('public')->assertMissing($path);
    }
}
