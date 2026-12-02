<?php

namespace Tests\Unit;

use App\Models\Newsletter\Media;
use App\Models\Newsletter\MediaFolder;
use App\Services\Newsletter\MediaException;
use App\Services\Newsletter\MediaLibraryService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\ImageManager;
use Tests\Concerns\BuildsNewsletterMediaSchema;
use Tests\TestCase;

class MediaLibraryServiceTest extends TestCase
{
    use BuildsNewsletterMediaSchema;

    private MediaLibraryService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->createNewsletterBaseTables();
        $this->createMediaTables();
        $this->svc = new MediaLibraryService;
    }

    private function disk()
    {
        return Storage::disk('public');
    }

    private function upload(UploadedFile $file, ?string $name = null): Media
    {
        return $this->svc->storeUpload($file, null, $name, null);
    }

    private function pixel(string $path, int $x, int $y): array
    {
        $im = imagecreatefromstring($this->disk()->get($path));
        $c = imagecolorat($im, $x, $y);

        return [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF, ($c >> 24) & 0x7F];
    }

    /** JPEG with an Exif APP1 segment carrying the given orientation. */
    private function jpegWithExif(int $w, int $h, int $orientation): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 200, 10, 10));
        $jpeg = $this->gdBytes($im, 'jpg');

        $tiff = "MM\x00\x2A\x00\x00\x00\x08"
            ."\x00\x01"
            ."\x01\x12\x00\x03\x00\x00\x00\x01".pack('n', $orientation)."\x00\x00"
            ."\x00\x00\x00\x00";
        $payload = "Exif\x00\x00".$tiff;
        $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

        return substr($jpeg, 0, 2).$app1.substr($jpeg, 2);
    }

    public function test_store_upload_writes_under_library_month_and_never_overwrites(): void
    {
        $a = $this->upload($this->makeImage(40, 30, 'png', [0, 0, 255, 0], 'Team Photo.png'));
        $b = $this->upload($this->makeImage(20, 10, 'png', [0, 0, 255, 0], 'Team Photo.png'));

        $dir = 'images/newsletters/library/'.now()->format('Y-m');
        $this->assertSame("$dir/team-photo.png", $a->path);
        $this->assertSame("$dir/team-photo-2.png", $b->path);
        $this->assertSame('Team Photo', $a->name);
        $this->assertSame([40, 30, 'image/png', 'upload'], [$a->width, $a->height, $a->mime, $a->source]);
        $this->assertSame($this->disk()->size($a->path), $a->size);
        $this->assertTrue(MediaFolder::query()->find($a->folder_id)->is_default);
        $this->disk()->assertExists([$a->path, $b->path]);
    }

    public function test_jpeg_is_reencoded_without_exif_and_oriented(): void
    {
        $bytes = $this->jpegWithExif(40, 20, 6);
        $this->assertStringContainsString('Exif', $bytes);

        $m = $this->upload(UploadedFile::fake()->createWithContent('rot.jpg', $bytes));

        $stored = $this->disk()->get($m->path);
        $this->assertStringNotContainsString("Exif\x00\x00", $stored);
        $this->assertSame([20, 40], [$m->width, $m->height]);
        $this->assertSame('image/jpeg', $m->mime);
    }

    public function test_over_40_megapixels_is_rejected(): void
    {
        // PNG signature + IHDR for 8000x6000 (48 MP); getimagesize only reads the header.
        $ihdr = pack('NN', 8000, 6000)."\x08\x02\x00\x00\x00";
        $png = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr))
            .pack('N', 0).'IEND'.pack('N', crc32('IEND'));

        try {
            $this->upload(UploadedFile::fake()->createWithContent('huge.png', $png));
            $this->fail('expected MediaException');
        } catch (MediaException $e) {
            $this->assertSame(422, $e->status);
            $this->assertStringContainsString('40 megapixels', $e->getMessage());
        }
        $this->assertSame([], $this->disk()->allFiles());
    }

    public function test_derive_fill_and_original_sizes(): void
    {
        $m = $this->upload($this->makeImage(1200, 800, 'jpg'));
        $r = $this->svc->derive($m, ['mode' => 'fill', 'display_width' => 600, 'height' => 200, 'focus' => 'bottom'], null);
        $this->assertTrue($r['derived']);
        $this->assertSame([1200, 400], [$r['media']->width, $r['media']->height]);
        $this->assertSame($m->id, $r['media']->parent_id);
        $this->assertNull($r['media']->folder_id);
        $this->assertStringStartsWith('images/newsletters/library/derived/'.$m->id.'/', $r['media']->path);
        $this->assertSame([1200, 400], array_slice(getimagesize($this->disk()->path($r['media']->path)), 0, 2));

        $big = $this->upload($this->makeImage(3000, 500, 'jpg'));
        $r2 = $this->svc->derive($big, ['mode' => 'original', 'display_width' => 600], null);
        $this->assertTrue($r2['derived']);
        $this->assertSame([1200, 200], [$r2['media']->width, $r2['media']->height]);
    }

    public function test_identity_returns_parent_and_same_settings_reuse_one_child(): void
    {
        $m = $this->upload($this->makeImage(1000, 500, 'jpg'));
        $before = $this->disk()->allFiles();

        $r = $this->svc->derive($m, ['mode' => 'original', 'display_width' => 600, 'darken' => 0], null);
        $this->assertFalse($r['derived']);
        $this->assertSame($m->id, $r['media']->id);
        $this->assertSame($before, $this->disk()->allFiles());

        $s = ['mode' => 'fill', 'display_width' => 300, 'height' => 100, 'focus' => 'center', 'darken' => 10];
        $a = $this->svc->derive($m, $s, null);
        $b = $this->svc->derive($m, $s, null);
        $this->assertSame($a['media']->id, $b['media']->id);
        $this->assertSame(1, Media::query()->where('parent_id', $m->id)->count());

        // A missing variant file is regenerated in place.
        $this->disk()->delete($a['media']->path);
        $c = $this->svc->derive($m, $s, null);
        $this->assertSame($a['media']->id, $c['media']->id);
        $this->disk()->assertExists($a['media']->path);
    }

    public function test_darken_on_white_jpeg(): void
    {
        $m = $this->upload($this->makeImage(400, 200, 'jpg', [255, 255, 255, 0]));
        $r = $this->svc->derive($m, ['mode' => 'original', 'display_width' => 200, 'darken' => 50], null);

        $this->assertSame('image/jpeg', $r['media']->mime);
        [$red, $green, $blue] = $this->pixel($r['media']->path, 200, 100);
        foreach ([$red, $green, $blue] as $v) {
            $this->assertEqualsWithDelta(127, $v, 10);
        }
    }

    public function test_darken_on_png_keeps_transparency(): void
    {
        $im = imagecreatetruecolor(100, 50);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefilledrectangle($im, 0, 0, 49, 49, imagecolorallocatealpha($im, 255, 255, 255, 127));
        imagefilledrectangle($im, 50, 0, 99, 49, imagecolorallocatealpha($im, 255, 255, 255, 0));
        $m = $this->upload(UploadedFile::fake()->createWithContent('half.png', $this->gdBytes($im, 'png')));

        $r = $this->svc->derive($m, ['mode' => 'original', 'display_width' => 100, 'darken' => 50], null);

        $this->assertSame('image/png', $r['media']->mime);
        $this->assertSame(127, $this->pixel($r['media']->path, 10, 25)[3], 'transparent half stays transparent');
        $opaque = $this->pixel($r['media']->path, 80, 25);
        $this->assertSame(0, $opaque[3]);
        $this->assertEqualsWithDelta(127, $opaque[0], 10);
    }

    public function test_crop_rect_is_honored(): void
    {
        $m = $this->upload($this->makeImage(1200, 800, 'jpg'));
        $r = $this->svc->derive($m, ['mode' => 'original', 'display_width' => 600, 'crop' => ['x' => 100, 'y' => 100, 'width' => 400, 'height' => 200]], null);

        $this->assertTrue($r['derived']);
        $this->assertSame([400, 200], [$r['media']->width, $r['media']->height]);
        $this->assertSame(['x' => 100, 'y' => 100, 'width' => 400, 'height' => 200], $r['media']->variant_settings['crop']);

        // A crop covering the whole image is the same as no crop.
        $same = $this->svc->derive($m, ['mode' => 'original', 'display_width' => 600, 'crop' => ['x' => 0, 'y' => 0, 'width' => 5000, 'height' => 5000]], null);
        $this->assertFalse($same['derived']);
    }

    public function test_animated_gif(): void
    {
        $frame = function (array $rgb) {
            $im = imagecreatetruecolor(400, 100);
            imagefilledrectangle($im, 0, 0, 399, 99, imagecolorallocate($im, ...$rgb));

            return $this->gdBytes($im, 'gif');
        };
        $manager = new ImageManager(new GdDriver);
        $gif = (string) $manager->animate(function ($a) use ($frame) {
            $a->add($frame([255, 0, 0]), .2);
            $a->add($frame([0, 0, 255]), .2);
        })->toGif();
        $m = $this->upload(UploadedFile::fake()->createWithContent('anim.gif', $gif));
        $this->assertSame('image/gif', $m->mime);

        $r = $this->svc->derive($m, ['mode' => 'original', 'display_width' => 100], null);
        $this->assertFalse($r['derived']);
        $this->assertSame($m->id, $r['media']->id);

        try {
            $this->svc->derive($m, ['mode' => 'original', 'display_width' => 100, 'darken' => 20], null);
            $this->fail('expected MediaException');
        } catch (MediaException $e) {
            $this->assertSame(422, $e->status);
            $this->assertStringContainsString('Animated GIFs', $e->getMessage());
        }
    }

    public function test_missing_parent_file(): void
    {
        $m = $this->upload($this->makeImage(800, 400, 'jpg'));
        $this->disk()->delete($m->path);

        try {
            $this->svc->derive($m, ['mode' => 'fill', 'display_width' => 300, 'height' => 100], null);
            $this->fail('expected MediaException');
        } catch (MediaException $e) {
            $this->assertSame(422, $e->status);
            $this->assertStringContainsString('missing', $e->getMessage());
        }
    }

    public function test_derive_reads_from_disk_not_from_the_url(): void
    {
        config(['app.url' => 'http://unreachable.invalid']);
        $m = $this->upload($this->makeImage(800, 400, 'jpg'));
        $r = $this->svc->derive($m, ['mode' => 'fill', 'display_width' => 300, 'height' => 100], null);

        $this->assertTrue($r['derived']);
        $this->assertSame([600, 200], [$r['media']->width, $r['media']->height]);
    }

    public function test_delete_removes_child_files_and_rows(): void
    {
        $m = $this->upload($this->makeImage(800, 400, 'jpg'));
        $child = $this->svc->derive($m, ['mode' => 'fill', 'display_width' => 300, 'height' => 100], null)['media'];

        $this->svc->delete($m);

        $this->assertSame(0, Media::query()->count());
        $this->disk()->assertMissing([$m->path, $child->path]);
    }

    public function test_register_existing_rejects_non_matching_content_and_is_idempotent(): void
    {
        $folder = $this->svc->logosFolder();
        $png = $this->gdBytes(imagecreatetruecolor(10, 10), 'png');
        $jpg = $this->gdBytes(imagecreatetruecolor(10, 10), 'jpg');
        $this->disk()->put('images/newsletters/logos/a.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $this->disk()->put('images/newsletters/logos/b.html', $png);
        $this->disk()->put('images/newsletters/logos/c.png', $jpg);
        $this->disk()->put('images/newsletters/logos/d.png', $png);

        $this->assertNull($this->svc->registerExisting('images/newsletters/logos/a.svg', $folder, 'logo'));
        $this->assertNull($this->svc->registerExisting('images/newsletters/logos/b.html', $folder, 'logo'));
        $this->assertNull($this->svc->registerExisting('images/newsletters/logos/c.png', $folder, 'logo'));
        $this->assertNull($this->svc->registerExisting('images/newsletters/logos/missing.png', $folder, 'logo'));
        $this->assertNull($this->svc->registerExisting('images/newsletters/logos/../logos/d.png', $folder, 'logo'));

        $when = now()->subYear()->startOfSecond();
        $d = $this->svc->registerExisting('images/newsletters/logos/d.png', $folder, 'logo', null, $when);
        $this->assertNotNull($d);
        $this->assertSame(['d', 'logo', 'image/png', 10, 10, $folder->id], [$d->name, $d->source, $d->mime, $d->width, $d->height, $d->folder_id]);
        $this->assertTrue($d->created_at->equalTo($when));

        $again = $this->svc->registerExisting('images/newsletters/logos/d.png', $this->svc->rootFolder(), 'import');
        $this->assertSame($d->id, $again->id);
        $this->assertSame(1, Media::query()->count());
    }

    public function test_system_folders_are_keyed_by_ref(): void
    {
        $this->createNewsletterBaseTables();
        \DB::table('newsletter_campaigns')->insert(['id' => 5, 'name' => '  Spring  ']);
        $f = $this->svc->folderForCampaign(5);
        $this->assertSame('Spring', $f->name);
        $f->name = 'Renamed';
        $f->save();
        $this->assertSame($f->id, $this->svc->folderForCampaign(5)->id);

        $this->assertSame('Campaign 9', $this->svc->folderForCampaign(9)->name);

        $taken = new MediaFolder(['name' => 'Autumn']);
        $taken->save();
        \DB::table('newsletter_campaigns')->insert(['id' => 6, 'name' => 'autumn']);
        $this->assertSame('autumn (#6)', $this->svc->folderForCampaign(6)->name);

        $this->assertSame('Logos', $this->svc->logosFolder()->name);
        $this->assertSame('Earlier uploads', $this->svc->rootFolder()->name);
    }

    public function test_sanitize_name(): void
    {
        $this->assertSame('x onerror=alert(1)', MediaLibraryService::sanitizeName('x" onerror="alert(1)', 160));
        $this->assertSame('a b', MediaLibraryService::sanitizeName("  a\t\n b <`>  ", 160));
        $this->assertSame('abc', MediaLibraryService::sanitizeName('abcdef', 3));
    }
}
