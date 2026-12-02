<?php

namespace App\Models\Newsletter;

use App\Models\User;
use App\Services\Newsletter\MediaUsageTracker;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;

class Template extends Model
{
    use HasFactory;

    protected $table = 'newsletter_templates';

    protected $fillable = [
        'name',
        'description',
        'content',
        'html_content',
        'from_name',
        'from_email',
        'thumbnail',
        'is_default',
        'created_by',
    ];

    protected $casts = [
        'content' => 'array',
        'is_default' => 'boolean',
    ];

    /**
     * Image library usage. Never lets a save or delete fail.
     */
    protected static function booted(): void
    {
        static::saved(function (Template $template) {
            if (! $template->wasRecentlyCreated && ! $template->wasChanged(['content', 'html_content', 'name'])) {
                return;
            }
            try {
                app(MediaUsageTracker::class)->syncTemplate($template);
            } catch (\Throwable $e) {
                Log::warning('[MediaUsage] template sync after save failed', ['template_id' => $template->id, 'error' => $e->getMessage()]);
            }
        });

        static::deleted(function (Template $template) {
            try {
                app(MediaUsageTracker::class)->forget('template', (int) $template->id);
            } catch (\Throwable $e) {
                Log::warning('[MediaUsage] forget after template delete failed', ['template_id' => $template->id, 'error' => $e->getMessage()]);
            }
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }

    public function scopeDefault($query)
    {
        return $query->where('is_default', true);
    }

    public function scopeCustom($query)
    {
        return $query->where('is_default', false);
    }

    public function makeDefault(): void
    {
        // Remove default status from all other templates (excluding this one)
        static::where('is_default', true)
            ->where('id', '!=', $this->id)
            ->update(['is_default' => false]);

        // Set this template as default
        $this->update(['is_default' => true]);
    }
}
