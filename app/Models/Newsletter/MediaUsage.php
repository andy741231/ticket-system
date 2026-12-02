<?php

namespace App\Models\Newsletter;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MediaUsage extends Model
{
    protected $table = 'newsletter_media_usages';

    protected $fillable = ['media_id', 'usable_type', 'usable_id', 'usable_name'];

    protected $casts = [
        'sent' => 'boolean',
        'usable_id' => 'integer',
        'media_id' => 'integer',
    ];

    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'media_id');
    }
}
