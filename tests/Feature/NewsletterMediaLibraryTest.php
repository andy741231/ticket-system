<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Newsletter\Media;
use App\Models\Newsletter\MediaFolder;
use App\Models\Newsletter\MediaUsage;
use App\Services\Newsletter\MediaLibraryService;
use App\Services\Newsletter\MediaUsageTracker;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\BuildsNewsletterMediaSchema;
use Tests\TestCase;

class NewsletterMediaLibraryTest extends TestCase
{
    use BuildsNewsletterMediaSchema;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->createNewsletterBaseTables();
        $this->createMediaTables();
    }

    private function disk()
    {
        return Storage::disk('public');
    }

    private function uploadPng(array $extra = [], string $name = 'photo.png', int $w = 40, int $h = 30): array
    {
        return $this->actingAsLibraryUser()
            ->postJson('/api/newsletter/media', ['file' => $this->makeImage($w, $h, 'png', [10, 20, 30, 0], $name)] + $extra)
            ->assertStatus(201)
            ->json('media');
    }

    private function age(int $id, string $ago = '-3 days'): void
    {
        DB::table('newsletter_media')->where('id', $id)->update(['created_at' => now()->modify($ago)]);
    }

    private function childOf(int $parentId): Media
    {
        $parent = Media::query()->findOrFail($parentId);

        return app(MediaLibraryService::class)
            ->derive($parent, ['mode' => 'fill', 'display_width' => 20, 'height' => 40], null)['media'];
    }

    public function test_upload_returns_media_in_the_default_folder(): void
    {
        $m = $this->uploadPng();

        foreach (['id', 'name', 'folder_id', 'url', 'path', 'mime', 'size', 'width', 'height', 'source', 'uploaded_by', 'created_at',
            'usage_count', 'in_use', 'sent_in_email', 'recent', 'is_logo', 'can_delete', 'delete_block_reason'] as $key) {
            $this->assertArrayHasKey($key, $m);
        }
        $this->assertSame('photo', $m['name']);
        $this->assertSame([40, 30, 'image/png'], [$m['width'], $m['height'], $m['mime']]);
        $this->assertSame(['id' => 1, 'name' => 'Test User 1'], $m['uploaded_by']);
        $this->assertTrue($m['recent']);
        $this->assertTrue($m['can_delete']);
        $this->assertFalse($m['in_use']);
        $this->assertStringEndsWith('/storage/'.$m['path'], $m['url']);
        $this->disk()->assertExists($m['path']);
        $folder = MediaFolder::query()->find($m['folder_id']);
        $this->assertTrue($folder->is_default);
        $this->assertSame('Uploads', $folder->name);
    }

    public function test_non_images_are_rejected(): void
    {
        foreach ([
            ['x.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
            ['x.png', '<html><script>alert(1)</script></html>'],
            ['x.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'],
        ] as [$name, $body]) {
            $this->actingAsLibraryUser()
                ->postJson('/api/newsletter/media', ['file' => UploadedFile::fake()->createWithContent($name, $body)])
                ->assertStatus(422);
        }
        $this->assertSame([], $this->disk()->allFiles());
        $this->assertSame(0, Media::query()->count());
    }

    public function test_unknown_folder_falls_back_to_uploads(): void
    {
        $m = $this->uploadPng(['folder_id' => 9999]);
        $this->assertSame(MediaFolder::defaultFolder()->id, $m['folder_id']);

        $f = new MediaFolder(['name' => 'Team']);
        $f->save();
        $this->assertSame($f->id, $this->uploadPng(['folder_id' => $f->id])['folder_id']);
    }

    public function test_index_filters_and_hides_children(): void
    {
        $team = new MediaFolder(['name' => 'Team']);
        $team->save();
        $a = $this->uploadPng(['folder_id' => $team->id, 'name' => 'Alpha 50%'], 'a.png');
        $b = $this->uploadPng([], 'beta.png');
        $this->childOf($a['id']);
        MediaUsage::query()->create(['media_id' => $b['id'], 'usable_type' => 'campaign', 'usable_id' => 1]);

        $ids = fn ($res) => collect($res->json('data'))->pluck('id')->sort()->values()->all();

        $all = $this->actingAsLibraryUser()->getJson('/api/newsletter/media')->assertOk();
        $this->assertSame([$a['id'], $b['id']], $ids($all));
        $this->assertSame(2, $all->json('total'));

        $this->assertSame([$a['id']], $ids($this->actingAsLibraryUser()->getJson('/api/newsletter/media?folder_id='.$team->id)));
        $this->assertSame([$b['id']], $ids($this->actingAsLibraryUser()->getJson('/api/newsletter/media?q=bet')));
        $this->assertSame([$a['id']], $ids($this->actingAsLibraryUser()->getJson('/api/newsletter/media?q=50%25')));
        $this->assertSame([], $ids($this->actingAsLibraryUser()->getJson('/api/newsletter/media?q=_')));
        $this->assertSame([$a['id']], $ids($this->actingAsLibraryUser()->getJson('/api/newsletter/media?unused=true')));
        $this->assertSame([$a['id']], $ids($this->actingAsLibraryUser()->getJson('/api/newsletter/media?unused=1')));

        $inUse = collect($all->json('data'))->firstWhere('id', $b['id']);
        $this->assertSame(1, $inUse['usage_count']);
        $this->assertTrue($inUse['in_use']);
        $this->assertFalse($inUse['can_delete']);
        $this->assertSame('Used in 1 newsletter. Remove it from them first.', $inUse['delete_block_reason']);
    }

    public function test_patch_renames_and_moves_but_ignores_other_keys(): void
    {
        $m = $this->uploadPng();
        $f = new MediaFolder(['name' => 'Team']);
        $f->save();

        $res = $this->actingAsLibraryUser()->patchJson('/api/newsletter/media/'.$m['id'], [
            'name' => 'New <b>name</b>',
            'folder_id' => $f->id,
            'path' => 'x',
            'parent_id' => 1,
            'disk' => 'local',
            'source' => 'derived',
            'mime' => 'text/html',
        ])->assertOk()->json('media');

        $this->assertSame('New bname/b', $res['name']);
        $this->assertSame($f->id, $res['folder_id']);
        $this->assertSame($m['path'], $res['path']);
        $row = Media::query()->find($m['id']);
        $this->assertSame([null, 'public', 'upload', 'image/png', $m['path']], [$row->parent_id, $row->disk, $row->source, $row->mime, $row->path]);

        $this->actingAsLibraryUser()->patchJson('/api/newsletter/media/'.$m['id'], ['folder_id' => 12345])
            ->assertStatus(422)->assertJsonPath('errors.folder_id.0', 'That folder no longer exists.');
        $this->actingAsLibraryUser()->patchJson('/api/newsletter/media/'.$m['id'], ['name' => ' <> '])
            ->assertStatus(422);
        $this->actingAsLibraryUser()->patchJson('/api/newsletter/media/'.$m['id'], ['folder_id' => null])
            ->assertOk()->assertJsonPath('media.folder_id', MediaFolder::defaultFolder()->id);
    }

    public function test_folder_store_ignores_system_keys(): void
    {
        $res = $this->actingAsLibraryUser()->postJson('/api/newsletter/media/folders', ['name' => 'Logos', 'is_default' => true, 'source_ref' => 'logos'])
            ->assertStatus(201)->json('folder');

        $row = MediaFolder::query()->find($res['id']);
        $this->assertFalse($row->is_default);
        $this->assertNull($row->source_ref);
        $this->assertSame(['id' => $row->id, 'name' => 'Logos', 'is_default' => false, 'image_count' => 0], $res);
    }

    public function test_delete_blocked_while_in_use(): void
    {
        $m = $this->uploadPng();
        $this->age($m['id']);
        MediaUsage::query()->create(['media_id' => $m['id'], 'usable_type' => 'campaign', 'usable_id' => 42, 'usable_name' => 'Old']);

        $this->actingAsLibraryUser()->deleteJson('/api/newsletter/media/'.$m['id'])
            ->assertStatus(409)
            ->assertJsonPath('usages.0.deleted', true)
            ->assertJsonPath('usages.0.name', 'Old');
        $this->disk()->assertExists($m['path']);

        MediaUsage::query()->where('media_id', $m['id'])->update(['sent' => true]);
        $res = $this->actingAsLibraryUser()->deleteJson('/api/newsletter/media/'.$m['id'])->assertStatus(409);
        $this->assertStringContainsString('sent', $res->json('message'));
        $this->assertSame('Used in an email that was sent (campaign deleted)', $res->json('usages.0.label'));
        $this->disk()->assertExists($m['path']);
        $this->assertNotNull(Media::query()->find($m['id']));
    }

    public function test_show_lists_usages(): void
    {
        $m = $this->uploadPng();
        DB::table('newsletter_campaigns')->insert(['id' => 3, 'name' => 'Live', 'status' => 'sent', 'time_capsule' => true]);
        $u = MediaUsage::query()->create(['media_id' => $m['id'], 'usable_type' => 'campaign', 'usable_id' => 3, 'usable_name' => 'Old name']);
        $u->sent = true;
        $u->save();
        $this->childOf($m['id']);

        $res = $this->actingAsLibraryUser()->getJson('/api/newsletter/media/'.$m['id'])->assertOk();
        $res->assertJsonPath('variants_count', 1)
            ->assertJsonPath('media.sent_in_email', true)
            ->assertJsonPath('usages.0.name', 'Live')
            ->assertJsonPath('usages.0.status', 'sent')
            ->assertJsonPath('usages.0.time_capsule', true)
            ->assertJsonPath('usages.0.deleted', false)
            ->assertJsonPath('usages.0.label', 'Used in an email that was sent');
        $this->assertStringEndsWith('/newsletter/campaigns/3/edit', $res->json('usages.0.edit_url'));
    }

    public function test_delete_blocked_by_content_reference(): void
    {
        $m = $this->uploadPng();
        $this->age($m['id']);
        DB::table('newsletter_templates')->insert(['name' => 'T', 'content' => json_encode([['src' => 'https://elsewhere/storage/'.$m['path']]])]);

        $this->actingAsLibraryUser()->deleteJson('/api/newsletter/media/'.$m['id'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'This image is used in 1 newsletter and can\'t be deleted.')
            ->assertJsonPath('usages.0.type', 'template');
        $this->disk()->assertExists($m['path']);
    }

    public function test_any_library_user_can_delete_an_unused_image_including_a_new_one(): void
    {
        $m = $this->uploadPng(); // uploaded by user 1 just now

        $other = $this->actingAsLibraryUser(2)->getJson('/api/newsletter/media')->json('data.0');
        $this->assertTrue($other['can_delete']);
        $this->assertNull($other['delete_block_reason']);

        $this->actingAsLibraryUser(2)->deleteJson('/api/newsletter/media/'.$m['id'])->assertOk()->assertJson(['deleted' => true]);
        $this->disk()->assertMissing($m['path']);
    }

    public function test_unused_logo_is_deleted_without_extra_confirmation(): void
    {
        $this->disk()->put('images/newsletters/logos/uh.png', $this->gdBytes(imagecreatetruecolor(10, 10), 'png'));
        $svc = app(MediaLibraryService::class);
        $logo = $svc->registerExisting('images/newsletters/logos/uh.png', $svc->logosFolder(), 'logo', null, now()->subMonth());

        $this->actingAsLibraryUser()->deleteJson('/api/newsletter/media/'.$logo->id)->assertOk();
        $this->disk()->assertMissing($logo->path);
    }

    public function test_delete_fails_closed_when_references_cannot_be_checked(): void
    {
        $m = $this->uploadPng();
        $this->age($m['id']);
        $this->app->instance(MediaUsageTracker::class, new class extends MediaUsageTracker
        {
            public function findReferences(array $paths): array
            {
                throw new RuntimeException('db down');
            }
        });

        $this->actingAsLibraryUser()->deleteJson('/api/newsletter/media/'.$m['id'])
            ->assertStatus(503)
            ->assertJsonPath('message', 'Could not verify where this image is used. Nothing was deleted.');
        $this->disk()->assertExists($m['path']);
        $this->assertNotNull(Media::query()->find($m['id']));
    }

    public function test_delete_unused_image_removes_files_and_children(): void
    {
        $m = $this->uploadPng();
        $this->age($m['id']);
        $child = $this->childOf($m['id']);
        $this->disk()->assertExists($child->path);

        $this->actingAsLibraryUser(2)->deleteJson('/api/newsletter/media/'.$m['id'])->assertOk();

        $this->disk()->assertMissing([$m['path'], $child->path]);
        $this->assertSame(0, Media::query()->count());
    }

    public function test_folder_crud(): void
    {
        $team = $this->actingAsLibraryUser()->postJson('/api/newsletter/media/folders', ['name' => 'Team'])
            ->assertStatus(201)->json('folder');

        $this->actingAsLibraryUser()->postJson('/api/newsletter/media/folders', ['name' => 'tEAM'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'A folder with this name already exists.')
            ->assertJsonPath('errors.name.0', 'A folder with this name already exists.');
        $this->actingAsLibraryUser()->postJson('/api/newsletter/media/folders', ['name' => str_repeat('x', 81)])->assertStatus(422);
        $this->actingAsLibraryUser()->postJson('/api/newsletter/media/folders', [])->assertStatus(422);

        $this->actingAsLibraryUser()->putJson('/api/newsletter/media/folders/'.$team['id'], ['name' => 'Team'])
            ->assertOk()->assertJsonPath('folder.name', 'Team');
        $this->actingAsLibraryUser()->putJson('/api/newsletter/media/folders/'.$team['id'], ['name' => 'People'])
            ->assertOk()->assertJsonPath('folder.name', 'People');

        $default = MediaFolder::defaultFolder();
        $this->actingAsLibraryUser()->putJson('/api/newsletter/media/folders/'.$team['id'], ['name' => 'uploads'])->assertStatus(422);
        $this->actingAsLibraryUser()->deleteJson('/api/newsletter/media/folders/'.$default->id)
            ->assertStatus(422)->assertJsonPath('message', 'The Uploads folder can\'t be deleted.');

        $a = $this->uploadPng(['folder_id' => $team['id']], 'a.png');
        $b = $this->uploadPng(['folder_id' => $team['id']], 'b.png');

        $index = $this->actingAsLibraryUser()->getJson('/api/newsletter/media/folders')->assertOk();
        $this->assertSame('Uploads', $index->json('folders.0.name'));
        $this->assertSame(2, collect($index->json('folders'))->firstWhere('id', $team['id'])['image_count']);
        $this->assertSame(['all' => 2, 'unused' => 2], $index->json('totals'));

        $this->actingAsLibraryUser()->deleteJson('/api/newsletter/media/folders/'.$team['id'])
            ->assertOk()->assertJson(['moved' => 2]);
        $this->assertNull(MediaFolder::query()->find($team['id']));
        $this->assertSame([$default->id, $default->id], Media::query()->whereIn('id', [$a['id'], $b['id']])->pluck('folder_id')->all());
        $this->disk()->assertExists([$a['path'], $b['path']]);
    }

    public function test_derive_validation_and_happy_path(): void
    {
        $m = $this->uploadPng([], 'wide.png', 400, 200);
        $url = '/api/newsletter/media/'.$m['id'].'/derive';

        $this->actingAsLibraryUser()->postJson($url, ['mode' => 'original', 'display_width' => 100, 'darken' => 90])
            ->assertStatus(422)->assertJsonPath('details.darken.0', fn ($v) => is_string($v));
        $this->actingAsLibraryUser()->postJson($url, ['mode' => 'fill', 'display_width' => 100, 'height' => 100, 'focus' => 'middle'])
            ->assertStatus(422)->assertJsonPath('details.focus.0', fn ($v) => is_string($v));
        $this->actingAsLibraryUser()->postJson($url, ['mode' => 'fill', 'display_width' => 100])
            ->assertStatus(422)->assertJsonPath('details.height.0', fn ($v) => is_string($v));

        $res = $this->actingAsLibraryUser()->postJson($url, ['mode' => 'fill', 'display_width' => 100, 'height' => 50, 'focus' => 'top-left', 'darken' => 30])
            ->assertOk()->json();
        $this->assertTrue($res['derived']);
        $this->assertSame($m['id'], $res['parent_id']);
        $this->assertSame([200, 100, 100], [$res['width'], $res['height'], $res['display_width']]);
        $this->assertNotSame($m['id'], $res['id']);
        $this->assertStringEndsWith('/storage/'.$res['path'], $res['url']);

        $ids = collect($this->actingAsLibraryUser()->getJson('/api/newsletter/media')->json('data'))->pluck('id')->all();
        $this->assertSame([$m['id']], $ids);

        $same = $this->actingAsLibraryUser()->postJson($url, ['mode' => 'original', 'display_width' => 300])->assertOk()->json();
        $this->assertFalse($same['derived']);
        $this->assertSame($m['id'], $same['id']);
    }

    public function test_child_ids_are_not_routable(): void
    {
        $m = $this->uploadPng();
        $child = $this->childOf($m['id']);
        $base = '/api/newsletter/media/'.$child->id;

        $this->actingAsLibraryUser()->getJson($base)->assertStatus(404);
        $this->actingAsLibraryUser()->patchJson($base, ['name' => 'x'])->assertStatus(404);
        $this->actingAsLibraryUser()->deleteJson($base)->assertStatus(404);
        $this->actingAsLibraryUser()->postJson($base.'/derive', ['mode' => 'original', 'display_width' => 100])->assertStatus(404);
        $this->assertNotNull(Media::query()->find($child->id));
    }

    public function test_resolve_maps_local_urls_only(): void
    {
        $m = $this->uploadPng([], 'wide.png', 400, 200);
        $child = $this->childOf($m['id']);
        $local = Media::query()->find($child->id)->url();

        $this->actingAsLibraryUser()->postJson('/api/newsletter/media/resolve', ['url' => $local])
            ->assertOk()
            ->assertJsonPath('media.id', $m['id'])
            ->assertJsonPath('settings.mode', 'fill')
            ->assertJsonPath('settings.height', 40);

        $this->actingAsLibraryUser()->postJson('/api/newsletter/media/resolve', ['url' => '/storage/'.$m['path']])
            ->assertOk()->assertJsonPath('media.id', $m['id'])->assertJsonPath('settings', null);

        $this->actingAsLibraryUser()->postJson('/api/newsletter/media/resolve', ['url' => 'https://evil.example.com/storage/'.$child->path])
            ->assertOk()->assertExactJson(['media' => null, 'settings' => null]);
        $this->actingAsLibraryUser()->postJson('/api/newsletter/media/resolve', ['url' => 'https://cdn.example.com/x.jpg'])
            ->assertOk()->assertExactJson(['media' => null, 'settings' => null]);
    }

    public function test_unauthenticated_requests_get_401(): void
    {
        $this->createRbacTables();
        $this->withoutMiddleware([ValidateCsrfToken::class, HandleInertiaRequests::class])
            ->getJson('/api/newsletter/media')
            ->assertStatus(401);
    }

    public function test_every_library_route_requires_newsletter_manage(): void
    {
        $names = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with((string) $r->getName(), 'newsletter.media.') && str_starts_with($r->uri(), 'api/'));

        $this->assertCount(11, $names);
        foreach ($names as $route) {
            $mw = $route->gatherMiddleware();
            $this->assertContains('perm:newsletter.manage', $mw, $route->getName());
            $this->assertContains('auth', $mw, $route->getName());
        }
        $this->assertContains('throttle:30,1', Route::getRoutes()->getByName('newsletter.media.derive')->gatherMiddleware());
    }
}
