<?php

namespace App\Services\Newsletter;

use App\Models\Newsletter\Campaign;
use App\Models\Newsletter\Media;
use App\Models\Newsletter\MediaFolder;
use App\Models\Newsletter\MediaUsage;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Decoders\FilePathImageDecoder;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Throwable;

/**
 * Newsletter image library: uploads, registering existing files, derived
 * (edited) variants and deletion. Files live on the public disk; folders exist
 * only in the database.
 */
class MediaLibraryService
{
    public const ALLOWED = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/gif' => ['gif'],
        'image/webp' => ['webp'],
    ];

    public const MAX_PIXELS = 40_000_000;

    public const MAX_VARIANTS = 500;

    public const MAX_ALPHA_DARKEN_PIXELS = 6_000_000;

    public const FOCUS = ['top-left', 'top', 'top-right', 'left', 'center', 'right', 'bottom-left', 'bottom', 'bottom-right'];

    public const LIBRARY_DIR = 'images/newsletters/library';

    private ImageManager $manager;

    public function __construct()
    {
        $this->manager = new ImageManager(new GdDriver);
    }

    private function disk()
    {
        return Storage::disk('public');
    }

    public static function sanitizeName(string $s, int $max): string
    {
        $s = preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $s) ?? '';
        $s = str_replace(['<', '>', '"', "'", '`'], '', $s);
        $s = preg_replace('/\s+/u', ' ', $s) ?? '';
        $s = trim($s);

        return trim(mb_substr($s, 0, $max));
    }

    // ------------------------------------------------------------------
    // Uploads and registration
    // ------------------------------------------------------------------

    public function storeUpload(UploadedFile $file, ?MediaFolder $folder, ?string $name, ?User $user): Media
    {
        $mime = (string) $file->getMimeType();
        if (! isset(self::ALLOWED[$mime])) {
            throw new MediaException(422, 'Use a JPG, PNG, GIF or WebP image.');
        }
        $ext = self::ALLOWED[$mime][0];
        $tmp = $file->getRealPath();
        $info = $tmp ? @getimagesize($tmp) : false;
        if (! $info || ($info['mime'] ?? null) !== $mime) {
            throw new MediaException(422, 'That file is not a valid image.');
        }
        if ((int) $info[0] * (int) $info[1] > self::MAX_PIXELS) {
            throw new MediaException(422, 'Image is too large (max 40 megapixels).');
        }

        $display = self::sanitizeName($name ?: pathinfo((string) $file->getClientOriginalName(), PATHINFO_FILENAME), 160);
        if ($display === '') {
            $display = 'image';
        }
        $slug = Str::limit(Str::slug($display) ?: 'image', 120, '');
        $slug = rtrim($slug, '-') ?: 'image';

        $width = (int) $info[0];
        $height = (int) $info[1];
        if ($mime === 'image/jpeg') {
            // Always re-encode JPEGs: strips EXIF/GPS and applies the orientation.
            try {
                $img = $this->manager->read($tmp, FilePathImageDecoder::class)->orient();
                $bytes = (string) $img->toJpeg(90);
                $width = $img->width();
                $height = $img->height();
            } catch (Throwable $e) {
                Log::warning('[MediaLibrary] JPEG re-encode failed', ['error' => $e->getMessage()]);
                throw new MediaException(422, 'Could not process this image.', $e);
            }
        } else {
            $bytes = (string) file_get_contents($tmp);
        }

        $dir = self::LIBRARY_DIR.'/'.now()->format('Y-m');
        $path = $this->uniquePath($dir, $slug, $ext);
        if (! $this->disk()->put($path, $bytes)) {
            throw new MediaException(500, 'Could not save the image.');
        }

        try {
            $media = new Media;
            $media->name = $display;
            $media->folder_id = ($folder ?? MediaFolder::defaultFolder())->id;
            $media->path = $path;
            $media->mime = $mime;
            $media->size = strlen($bytes);
            $media->width = $width;
            $media->height = $height;
            $media->source = 'upload';
            $media->uploaded_by = $user?->getKey();
            $media->save();
        } catch (Throwable $e) {
            $this->disk()->delete($path);
            throw $e;
        }

        return $media;
    }

    private function uniquePath(string $dir, string $slug, string $ext): string
    {
        $path = "$dir/$slug.$ext";
        for ($i = 2; $this->disk()->exists($path) || Media::query()->wherePaths([$path])->exists(); $i++) {
            $path = "$dir/$slug-$i.$ext";
        }

        return $path;
    }

    /**
     * Register a file that already exists on the public disk, in place.
     * Returns null (caller reports "skipped") for anything that is not a
     * raster image whose extension matches its content.
     */
    public function registerExisting(string $path, MediaFolder $folder, string $source = 'import', ?int $uploadedBy = null, ?CarbonInterface $createdAt = null): ?Media
    {
        if (MediaPath::normalize($path) !== $path) {
            return null;
        }
        $existing = Media::query()->wherePaths([$path])->first();
        if ($existing) {
            return $existing;
        }
        if (! $this->disk()->exists($path)) {
            return null;
        }
        $abs = $this->disk()->path($path);
        $info = @getimagesize($abs);
        if (! $info) {
            return null;
        }
        $mime = (string) ($info['mime'] ?? '');
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (! isset(self::ALLOWED[$mime]) || ! in_array($ext, self::ALLOWED[$mime], true)) {
            return null;
        }

        [$width, $height] = [(int) $info[0], (int) $info[1]];
        if ($mime === 'image/jpeg' && $this->exifOrientation($abs) >= 5) {
            [$width, $height] = [$height, $width];
        }

        $name = self::sanitizeName(pathinfo($path, PATHINFO_FILENAME), 160) ?: 'image';
        $when = $createdAt ?? now();

        $media = new Media;
        $media->name = $name;
        $media->folder_id = $folder->id;
        $media->path = $path;
        $media->mime = $mime;
        $media->size = (int) $this->disk()->size($path);
        $media->width = $width;
        $media->height = $height;
        $media->source = $source;
        $media->uploaded_by = $uploadedBy;
        $media->created_at = $when;
        $media->updated_at = $when;
        try {
            $media->save();
        } catch (UniqueConstraintViolationException $e) {
            return Media::query()->wherePaths([$path])->first();
        }

        return $media;
    }

    private function exifOrientation(string $abs): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }
        try {
            $exif = @exif_read_data($abs);

            return (int) ($exif['Orientation'] ?? 1);
        } catch (Throwable) {
            return 1;
        }
    }

    // ------------------------------------------------------------------
    // System folders
    // ------------------------------------------------------------------

    public function folderForCampaign(int $campaignId): MediaFolder
    {
        $ref = "campaign:$campaignId";
        $existing = MediaFolder::query()->where('source_ref', $ref)->first();
        if ($existing) {
            return $existing;
        }

        $name = '';
        try {
            $name = trim((string) Campaign::query()->whereKey($campaignId)->value('name'));
        } catch (Throwable) {
            $name = '';
        }
        $name = self::sanitizeName($name, 80);
        if ($name === '') {
            $name = "Campaign $campaignId";
        }
        if (MediaFolder::nameTaken($name)) {
            $suffix = " (#$campaignId)";
            $name = trim(mb_substr($name, 0, 80 - mb_strlen($suffix))).$suffix;
        }

        return MediaFolder::forRef($ref, $name);
    }

    public function logosFolder(): MediaFolder
    {
        return MediaFolder::forRef('logos', 'Logos');
    }

    public function rootFolder(): MediaFolder
    {
        return MediaFolder::forRef('root', 'Earlier uploads');
    }

    // ------------------------------------------------------------------
    // Derived variants
    // ------------------------------------------------------------------

    /**
     * Bake an edited variant of a library image (size, focus, crop, darken).
     *
     * @return array{media: Media, derived: bool}
     */
    public function derive(Media $parent, array $s, ?User $user): array
    {
        if ($parent->parent_id !== null) {
            throw new MediaException(422, 'Edited versions can\'t be edited again. Use the original image.');
        }
        $abs = $this->disk()->path($parent->path);
        if (! $this->disk()->exists($parent->path) || ! is_file($abs)) {
            throw new MediaException(422, 'The original file is missing on this server.');
        }

        [$pw, $ph] = $this->orientedSize($parent, $abs);
        if ($pw * $ph > self::MAX_PIXELS) {
            throw new MediaException(422, 'This image is too large to edit (max 40 megapixels).');
        }

        $n = $this->normalizeSettings($s, $pw, $ph);
        $animated = $parent->mime === 'image/gif' && $this->gifIsAnimated($abs);

        $sizeOnly = $n['mode'] === 'original' && $n['darken'] === 0 && $n['crop'] === null;
        if ($sizeOnly && ($animated || $pw <= 2 * $n['display_width'])) {
            return ['media' => $parent, 'derived' => false];
        }
        if ($animated) {
            throw new MediaException(422, 'Animated GIFs can\'t be cropped, resized or darkened. Use Original proportions, no crop and no darkening.');
        }

        $key = sha1(json_encode($n));
        $child = Media::query()->where('parent_id', $parent->id)->where('variant_key', $key)->first();
        if ($child && $this->disk()->exists($child->path)) {
            return ['media' => $child, 'derived' => true];
        }
        if (! $child && $parent->variants()->count() >= self::MAX_VARIANTS) {
            throw new MediaException(422, 'This image has too many edited versions.');
        }

        try {
            [$bytes, $mime, $ext, $w, $h] = $this->render($parent, $abs, $n);

            $path = $child?->path ?? self::LIBRARY_DIR.'/derived/'.$parent->id.'/'.substr($key, 0, 16).'.'.$ext;
            if (! $this->disk()->put($path, $bytes)) {
                throw new \RuntimeException('Could not write '.$path);
            }

            if ($child) {
                $child->mime = $mime;
                $child->size = strlen($bytes);
                $child->width = $w;
                $child->height = $h;
                $child->save();

                return ['media' => $child, 'derived' => true];
            }

            $child = new Media;
            $child->folder_id = null;
            $child->parent_id = $parent->id;
            $child->name = mb_substr($parent->name.' (edited)', 0, 160);
            $child->path = $path;
            $child->source = 'derived';
            $child->variant_key = $key;
            $child->variant_settings = $n;
            $child->mime = $mime;
            $child->size = strlen($bytes);
            $child->width = $w;
            $child->height = $h;
            $child->uploaded_by = $user?->getKey();
            try {
                $child->save();
            } catch (UniqueConstraintViolationException $e) {
                $race = Media::query()->where('parent_id', $parent->id)->where('variant_key', $key)->first()
                    ?? Media::query()->wherePaths([$path])->first();
                if (! $race) {
                    throw $e;
                }

                return ['media' => $race, 'derived' => true];
            }

            return ['media' => $child, 'derived' => true];
        } catch (MediaException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('[MediaLibrary] derive failed', ['media_id' => $parent->id, 'error' => $e->getMessage()]);
            throw new MediaException(422, 'Could not process this image.', $e);
        }
    }

    /**
     * Normalized settings in a fixed key order (the variant key hashes this).
     */
    public function normalizeSettings(array $s, int $pw, int $ph): array
    {
        $mode = ($s['mode'] ?? 'original') === 'fill' ? 'fill' : 'original';
        $dw = max(10, min(1400, (int) ($s['display_width'] ?? 600)));
        $darken = max(0, min(80, (int) ($s['darken'] ?? 0)));
        $height = null;
        $focus = null;
        if ($mode === 'fill') {
            $height = max(40, min(1600, (int) ($s['height'] ?? 240)));
            $focus = in_array($s['focus'] ?? null, self::FOCUS, true) ? $s['focus'] : 'center';
        }

        $crop = null;
        if (is_array($s['crop'] ?? null) && $pw > 0 && $ph > 0) {
            $c = $s['crop'];
            $x = max(0, min($pw - 1, (int) ($c['x'] ?? 0)));
            $y = max(0, min($ph - 1, (int) ($c['y'] ?? 0)));
            $w = max(1, min($pw - $x, (int) ($c['width'] ?? 0)));
            $h = max(1, min($ph - $y, (int) ($c['height'] ?? 0)));
            if (! ($x === 0 && $y === 0 && $w === $pw && $h === $ph)) {
                $crop = ['x' => $x, 'y' => $y, 'width' => $w, 'height' => $h];
            }
        }

        return [
            'mode' => $mode,
            'display_width' => $dw,
            'height' => $height,
            'focus' => $focus,
            'darken' => $darken,
            'crop' => $crop,
        ];
    }

    /**
     * @return array{0:int,1:int} width/height after EXIF orientation
     */
    private function orientedSize(Media $media, string $abs): array
    {
        if ($media->width && $media->height) {
            return [(int) $media->width, (int) $media->height];
        }
        $info = @getimagesize($abs);
        if (! $info) {
            throw new MediaException(422, 'Could not process this image.');
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if (($info['mime'] ?? '') === 'image/jpeg' && $this->exifOrientation($abs) >= 5) {
            [$w, $h] = [$h, $w];
        }

        return [$w, $h];
    }

    private function gifIsAnimated(string $abs): bool
    {
        $fh = @fopen($abs, 'rb');
        if (! $fh) {
            return false;
        }
        $count = 0;
        $carry = '';
        while (! feof($fh) && $count < 2) {
            $chunk = $carry.fread($fh, 1024 * 100);
            $count += preg_match_all('#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $chunk);
            $carry = substr($chunk, -20);
        }
        fclose($fh);

        return $count > 1;
    }

    private function webpHasAlpha(string $abs): bool
    {
        $head = (string) @file_get_contents($abs, false, null, 0, 32);

        return strlen($head) > 20 && substr($head, 12, 4) === 'VP8X' && (ord($head[20]) & 0x10) !== 0;
    }

    /**
     * @return array{0:string,1:string,2:string,3:int,4:int} bytes, mime, ext, width, height
     */
    private function render(Media $parent, string $abs, array $n): array
    {
        $img = $this->manager->read($abs, FilePathImageDecoder::class)->orient();

        if ($n['crop']) {
            $c = $n['crop'];
            $img->crop($c['width'], $c['height'], $c['x'], $c['y']);
        }

        $outW = min(2 * $n['display_width'], $img->width());
        if ($n['mode'] === 'fill') {
            $outH = max(1, (int) round($outW * $n['height'] / $n['display_width']));
            $img->cover($outW, $outH, $n['focus']);
        } elseif ($img->width() > $outW) {
            $img->scaleDown(width: $outW);
        }

        $png = match ($parent->mime) {
            'image/png', 'image/gif' => true,
            'image/webp' => $this->webpHasAlpha($abs),
            default => false,
        };

        if ($n['darken'] > 0) {
            if ($png) {
                $this->darkenPreservingAlpha($img, $n['darken'] / 100);
            } else {
                $overlay = $this->manager->create($img->width(), $img->height())->fill('000000');
                $img->place($overlay, 'top-left', 0, 0, $n['darken']);
            }
        }

        $bytes = $png ? (string) $img->toPng() : (string) $img->toJpeg(85);

        return [$bytes, $png ? 'image/png' : 'image/jpeg', $png ? 'png' : 'jpg', $img->width(), $img->height()];
    }

    /**
     * Multiply rgb by (1 - $a) per pixel, keeping alpha. GD's IMG_EFFECT_MULTIPLY
     * makes transparent pixels opaque, so it is not used.
     */
    private function darkenPreservingAlpha(ImageInterface $img, float $a): void
    {
        $w = $img->width();
        $h = $img->height();
        if ($w * $h > self::MAX_ALPHA_DARKEN_PIXELS) {
            throw new MediaException(422, 'Darken isn\'t available for a transparent image this large.');
        }
        $k = 1 - $a;
        $gd = $img->core()->native();
        if (! imageistruecolor($gd)) {
            imagepalettetotruecolor($gd);
        }
        imagealphablending($gd, false);
        imagesavealpha($gd, true);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($gd, $x, $y);
                $alpha = ($c >> 24) & 0x7F;
                $r = (int) round((($c >> 16) & 0xFF) * $k);
                $g = (int) round((($c >> 8) & 0xFF) * $k);
                $b = (int) round(($c & 0xFF) * $k);
                imagesetpixel($gd, $x, $y, ($alpha << 24) | ($r << 16) | ($g << 8) | $b);
            }
        }
    }

    // ------------------------------------------------------------------
    // Delete
    // ------------------------------------------------------------------

    /**
     * Delete a library image, its derived variants and their files.
     * Rows go first (in a transaction); files only after commit.
     */
    public function delete(Media $media): void
    {
        $variants = Media::query()->where('parent_id', $media->id)->get(['id', 'path']);
        $paths = array_values(array_unique(array_merge([$media->path], $variants->pluck('path')->all())));
        $ids = array_merge([$media->id], $variants->pluck('id')->all());

        DB::transaction(function () use ($media, $ids) {
            MediaUsage::query()->whereIn('media_id', $ids)->delete();
            Media::query()->where('parent_id', $media->id)->delete();
            Media::query()->whereKey($media->id)->delete();
        });

        foreach ($paths as $path) {
            try {
                if ($this->disk()->exists($path)) {
                    $this->disk()->delete($path);
                }
            } catch (Throwable $e) {
                Log::warning('[MediaLibrary] could not delete file', ['path' => $path, 'error' => $e->getMessage()]);
            }
        }
        try {
            $dir = self::LIBRARY_DIR.'/derived/'.$media->id;
            if ($this->disk()->exists($dir) && $this->disk()->allFiles($dir) === []) {
                $this->disk()->deleteDirectory($dir);
            }
        } catch (Throwable) {
            // best effort
        }
    }
}
