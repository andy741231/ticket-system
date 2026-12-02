<?php

namespace App\Models\Newsletter;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Media extends Model
{
    protected $table = 'newsletter_media';

    /** Only name and folder_id are mass-assignable; services set the rest explicitly. */
    protected $guarded = [
        'id', 'disk', 'path', 'path_hash', 'parent_id', 'variant_key', 'variant_settings',
        'source', 'uploaded_by', 'mime', 'size', 'width', 'height',
    ];

    protected $casts = [
        'variant_settings' => 'array',
        'width' => 'integer',
        'height' => 'integer',
        'size' => 'integer',
        'folder_id' => 'integer',
        'parent_id' => 'integer',
        'uploaded_by' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saving(function (Media $media) {
            $media->disk = 'public';
            $media->path_hash = sha1((string) $media->path);
        });
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(MediaFolder::class, 'folder_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'parent_id');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(Media::class, 'parent_id');
    }

    public function usages(): HasMany
    {
        return $this->hasMany(MediaUsage::class, 'media_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function scopeTopLevel(Builder $query): Builder
    {
        return $query->whereNull('parent_id');
    }

    public function scopeUnused(Builder $query): Builder
    {
        return $query->whereDoesntHave('usages');
    }

    public function scopeWherePaths(Builder $query, array $paths): Builder
    {
        $hashes = array_values(array_unique(array_map(fn ($p) => sha1((string) $p), $paths)));

        return $query->whereIn('path_hash', $hashes);
    }

    /** Every {media} route binds top-level rows only; derived children 404. */
    public function resolveRouteBinding($value, $field = null)
    {
        return static::query()->whereNull('parent_id')->whereKey((int) $value)->firstOrFail();
    }

    public function url(): string
    {
        return Storage::disk('public')->url($this->path);
    }

    public function isRecent(): bool
    {
        return $this->created_at !== null && $this->created_at->greaterThan(now()->subDay());
    }

    public function isLogo(): bool
    {
        return str_starts_with((string) $this->path, 'images/newsletters/logos/');
    }

    public function usageCount(): int
    {
        return array_key_exists('usages_count', $this->attributes)
            ? (int) $this->attributes['usages_count']
            : $this->usages()->count();
    }

    public function sentInEmail(): bool
    {
        return array_key_exists('sent_in_email', $this->attributes)
            ? (bool) $this->attributes['sent_in_email']
            : $this->usages()->where('sent', true)->exists();
    }

    public function uploadedBy(?User $user): bool
    {
        return $user !== null && $this->uploaded_by !== null && (int) $this->uploaded_by === (int) $user->getKey();
    }

    public function deleteBlockReason(?User $viewer = null): ?string
    {
        $count = $this->usageCount();
        if ($count > 0) {
            return $this->sentInEmail()
                ? 'Used in an email that was sent. It can\'t be deleted.'
                : 'Used in '.$count.' '.($count === 1 ? 'newsletter' : 'newsletters').'. Remove it from them first.';
        }
        return null;
    }

    public function toLibraryArray(?User $viewer = null): array
    {
        $count = $this->usageCount();
        $sent = $this->sentInEmail();
        $recent = $this->isRecent();
        $uploader = $this->uploaded_by ? $this->uploader : null;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'folder_id' => $this->folder_id,
            'url' => $this->url(),
            'path' => $this->path,
            'mime' => $this->mime,
            'size' => (int) $this->size,
            'width' => $this->width,
            'height' => $this->height,
            'source' => $this->source,
            'uploaded_by' => $uploader ? ['id' => $uploader->id, 'name' => $uploader->name] : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'usage_count' => $count,
            'in_use' => $count > 0,
            'sent_in_email' => $sent,
            'recent' => $recent,
            'is_logo' => $this->isLogo(),
            'can_delete' => $count === 0,
            'delete_block_reason' => $this->deleteBlockReason($viewer),
        ];
    }
}
