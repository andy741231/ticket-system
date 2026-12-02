<?php

namespace App\Models\Newsletter;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;

class MediaFolder extends Model
{
    protected $table = 'newsletter_media_folders';

    protected $fillable = ['name'];

    protected $casts = [
        'is_default' => 'boolean',
    ];

    public function media(): HasMany
    {
        return $this->hasMany(Media::class, 'folder_id')->whereNull('parent_id');
    }

    /**
     * The folder new uploads land in when no folder is given ("Uploads").
     */
    public static function defaultFolder(): self
    {
        $folder = static::query()->where('is_default', true)->orderBy('id')->first();
        if ($folder) {
            return $folder;
        }

        $folder = static::query()->whereRaw('lower(name) = ?', ['uploads'])->first();
        if ($folder) {
            $folder->is_default = true;
            $folder->save();

            return $folder;
        }

        $folder = new static;
        $folder->name = 'Uploads';
        $folder->is_default = true;
        $folder->save();

        return $folder;
    }

    /**
     * Find a system folder by its machine key, or create it with a unique display name.
     */
    public static function forRef(string $ref, string $wantedName, ?int $createdBy = null): self
    {
        $folder = static::query()->where('source_ref', $ref)->first();
        if ($folder) {
            return $folder;
        }

        for ($attempt = 0; ; $attempt++) {
            $folder = new static;
            $folder->name = static::uniqueName($wantedName);
            $folder->source_ref = $ref;
            $folder->created_by = $createdBy;
            try {
                $folder->save();

                return $folder;
            } catch (UniqueConstraintViolationException $e) {
                // Another process created this ref (or took the name) meanwhile.
                $existing = static::query()->where('source_ref', $ref)->first();
                if ($existing) {
                    return $existing;
                }
                if ($attempt >= 2) {
                    throw $e;
                }
            }
        }
    }

    /**
     * $wantedName if free, else "$wantedName (2)", "(3)", ... (case-insensitive, max 80 chars).
     */
    public static function uniqueName(string $wantedName): string
    {
        $base = mb_substr(trim($wantedName), 0, 80);
        if ($base === '') {
            $base = 'Folder';
        }
        $name = $base;
        for ($i = 2; static::nameTaken($name); $i++) {
            $suffix = " ($i)";
            $name = mb_substr($base, 0, 80 - mb_strlen($suffix)).$suffix;
        }

        return $name;
    }

    public static function nameTaken(string $name, ?int $exceptId = null): bool
    {
        return static::query()
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->exists();
    }

    public function toLibraryArray(?int $imageCount = null): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'is_default' => (bool) $this->is_default,
            'image_count' => (int) ($imageCount ?? $this->image_count ?? $this->media()->count()),
        ];
    }
}
