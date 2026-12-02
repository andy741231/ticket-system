<?php

namespace Tests\Feature;

use App\Models\Newsletter\Media;
use App\Models\Newsletter\MediaUsage;
use App\Services\Newsletter\MediaLibraryService;
use App\Services\Newsletter\MediaUsageTracker;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsNewsletterMediaSchema;
use Tests\TestCase;

class LogoLibraryGuardTest extends TestCase
{
    use BuildsNewsletterMediaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->createNewsletterBaseTables();
        $this->createMediaTables();
    }

    private function registeredLogo(string $name = 'uh.png', bool $old = true): Media
    {
        $path = 'images/newsletters/logos/'.$name;
        Storage::disk('public')->put($path, $this->makeImage(20, 10, 'png')->getContent());
        $library = app(MediaLibraryService::class);
        $this->makeUser(2);

        return $library->registerExisting($path, $library->logosFolder(), 'logo', 2, $old ? now()->subDays(3) : null);
    }

    public function test_destroy_of_a_registered_unused_old_logo_removes_row_and_file(): void
    {
        $logo = $this->registeredLogo();

        $this->actingAsLibraryUser()->deleteJson('/api/newsletter/logos/uh.png')->assertOk();

        $this->assertNull(Media::find($logo->id));
        Storage::disk('public')->assertMissing('images/newsletters/logos/uh.png');
    }

    public function test_destroy_of_a_registered_logo_in_use_is_blocked(): void
    {
        $logo = $this->registeredLogo();
        $usage = new MediaUsage(['media_id' => $logo->id, 'usable_type' => 'campaign', 'usable_id' => 7, 'usable_name' => 'Spring']);
        $usage->save();

        $this->actingAsLibraryUser()->deleteJson('/api/newsletter/logos/uh.png')
            ->assertStatus(409)->assertJsonStructure(['message']);

        $this->assertNotNull(Media::find($logo->id));
        Storage::disk('public')->assertExists('images/newsletters/logos/uh.png');
    }

    public function test_destroy_of_a_logo_referenced_only_in_content_is_blocked(): void
    {
        $this->registeredLogo();
        \Illuminate\Support\Facades\DB::table('newsletter_templates')->insert([
            'name' => 'T', 'html_content' => '<img src="http://x/storage/images/newsletters/logos/uh.png">', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsLibraryUser()->deleteJson('/api/newsletter/logos/uh.png')->assertStatus(409);
        Storage::disk('public')->assertExists('images/newsletters/logos/uh.png');
    }

    public function test_destroy_of_a_new_unused_logo_by_another_user_is_allowed(): void
    {
        $this->registeredLogo('new.png', old: false); // uploaded by user 2 just now

        $this->actingAsLibraryUser(1)->deleteJson('/api/newsletter/logos/new.png')->assertOk();
        Storage::disk('public')->assertMissing('images/newsletters/logos/new.png');
    }

    public function test_destroy_fails_closed_when_checks_throw(): void
    {
        $this->registeredLogo();
        $this->mock(MediaUsageTracker::class, fn ($m) => $m->shouldReceive('findReferences')->andThrow(new \RuntimeException('db down')));

        $this->actingAsLibraryUser()->deleteJson('/api/newsletter/logos/uh.png')->assertStatus(503);
        Storage::disk('public')->assertExists('images/newsletters/logos/uh.png');
    }

    public function test_unregistered_svg_logo_is_deleted_as_before(): void
    {
        Storage::disk('public')->put('images/newsletters/logos/org.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

        $this->actingAsLibraryUser()->deleteJson('/api/newsletter/logos/org.svg')->assertOk();
        Storage::disk('public')->assertMissing('images/newsletters/logos/org.svg');
    }

    public function test_unregistered_logo_used_by_a_sent_newsletter_cannot_be_deleted_or_renamed(): void
    {
        // A PNG saved as .jpg by the old upload: the import skips it.
        $path = 'images/newsletters/logos/uh-logo.jpg';
        Storage::disk('public')->put($path, $this->makeImage(20, 10, 'png')->getContent());
        \Illuminate\Support\Facades\DB::table('newsletter_campaigns')->insert([
            'name' => 'Spring', 'status' => 'sent', 'content' => json_encode([['type' => 'header', 'data' => ['logo' => 'https://prod/storage/'.$path]]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsLibraryUser()->deleteJson('/api/newsletter/logos/uh-logo.jpg')
            ->assertStatus(409)->assertJsonPath('message', 'This logo is used in 1 newsletter and can\'t be deleted.');
        $this->actingAsLibraryUser()->putJson('/api/newsletter/logos/uh-logo.jpg/rename', ['new_name' => 'other'])
            ->assertStatus(409)->assertJsonPath('message', 'This logo is used in 1 newsletter and can\'t be renamed.');
        Storage::disk('public')->assertExists($path);
        Storage::disk('public')->assertMissing('images/newsletters/logos/other.jpg');
    }

    public function test_unregistered_logo_checks_fail_closed(): void
    {
        Storage::disk('public')->put('images/newsletters/logos/org.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $this->mock(MediaUsageTracker::class, fn ($m) => $m->shouldReceive('findReferences')->andThrow(new \RuntimeException('db down')));

        $this->actingAsLibraryUser()->deleteJson('/api/newsletter/logos/org.svg')->assertStatus(503);
        $this->actingAsLibraryUser()->putJson('/api/newsletter/logos/org.svg/rename', ['new_name' => 'x'])->assertStatus(503);
        Storage::disk('public')->assertExists('images/newsletters/logos/org.svg');
    }

    public function test_unused_unregistered_logo_can_still_be_renamed(): void
    {
        Storage::disk('public')->put('images/newsletters/logos/org.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

        $this->actingAsLibraryUser()->putJson('/api/newsletter/logos/org.svg/rename', ['new_name' => 'chart'])->assertOk();
        Storage::disk('public')->assertExists('images/newsletters/logos/chart.svg');
    }

    public function test_rename_of_a_registered_logo_is_blocked(): void
    {
        $this->registeredLogo();

        $this->actingAsLibraryUser()->putJson('/api/newsletter/logos/uh.png/rename', ['new_name' => 'other'])
            ->assertStatus(409)->assertJsonPath('message', 'This logo is in the image library. Rename it there; renaming the file would break emails that use it.');
        Storage::disk('public')->assertExists('images/newsletters/logos/uh.png');
    }

    public function test_store_uses_the_content_extension_and_registers_in_logos(): void
    {
        // A real (not fake) upload, so the MIME type comes from the bytes, not the name.
        $tmp = tempnam(sys_get_temp_dir(), 'logo');
        file_put_contents($tmp, $this->makeImage(20, 10, 'png')->getContent());
        $file = new UploadedFile($tmp, 'evil.html', null, null, true);

        $res = $this->actingAsLibraryUser()->postJson('/api/newsletter/logos', ['logo' => $file])
            ->assertOk();

        $this->assertSame('images/newsletters/logos/evil.png', $res->json('path'));
        Storage::disk('public')->assertExists('images/newsletters/logos/evil.png');
        $media = Media::query()->wherePaths(['images/newsletters/logos/evil.png'])->first();
        $this->assertNotNull($media);
        $this->assertSame('logos', $media->folder->source_ref);
        $this->assertSame('logo', $media->source);
        $this->assertSame(1, (int) $media->uploaded_by);
    }

    public function test_store_rejects_svg(): void
    {
        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>');

        $this->actingAsLibraryUser()->postJson('/api/newsletter/logos', ['logo' => $svg])->assertStatus(422);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
