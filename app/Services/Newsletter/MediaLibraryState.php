<?php

namespace App\Services\Newsletter;

use Illuminate\Support\Facades\DB;

/**
 * Markers for the image library rollout (newsletter_media_settings).
 *
 * importCompleted() throws when the table is missing; callers treat a throw
 * as "not ready" and skip any cleanup. It is not memoised, so a long-running
 * worker or test process always sees the current state.
 */
class MediaLibraryState
{
    public const IMPORT_COMPLETED = 'import_completed_at';

    public static function importCompleted(): bool
    {
        return DB::table('newsletter_media_settings')
            ->where('key', self::IMPORT_COMPLETED)
            ->whereNotNull('value')
            ->exists();
    }

    public static function markImportCompleted(): void
    {
        $now = now();
        DB::table('newsletter_media_settings')->upsert(
            [['key' => self::IMPORT_COMPLETED, 'value' => $now->toIso8601String(), 'created_at' => $now, 'updated_at' => $now]],
            ['key'],
            ['value', 'updated_at']
        );
    }
}
