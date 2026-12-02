<?php

namespace App\Services\Newsletter;

use App\Models\Newsletter\Campaign;
use App\Models\Newsletter\Media;
use App\Models\Newsletter\MediaUsage;
use App\Models\Newsletter\ScheduledSend;
use App\Models\Newsletter\Template;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tracks which library images campaigns and templates use, derived from their
 * content JSON and HTML. Usage from a campaign that was ever sent is kept
 * forever (sent = true), even after the campaign is deleted.
 */
class MediaUsageTracker
{
    /**
     * @return string[] disk paths
     */
    public function pathsIn(mixed $content, ?string $html): array
    {
        if (is_array($content)) {
            $content = json_encode($content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
        } elseif (! is_string($content)) {
            $content = '';
        }

        return MediaPath::extractAll($content."\n".(string) $html);
    }

    /**
     * Root (top-level) media ids for the given paths; derived children map to their parent.
     *
     * @return int[]
     */
    public function rootIdsFor(array $paths): array
    {
        if ($paths === []) {
            return [];
        }

        return Media::query()->wherePaths($paths)->get(['id', 'parent_id'])
            ->map(fn (Media $m) => (int) ($m->parent_id ?? $m->id))
            ->unique()->values()->all();
    }

    public function campaignEverSent(object $c): bool
    {
        if (in_array($c->status ?? null, ['sent', 'sending'], true)) {
            return true;
        }
        if (! empty($c->sent_at)) {
            return true;
        }
        if ((int) ($c->sent_count ?? 0) > 0) {
            return true;
        }
        if (empty($c->id)) {
            return false;
        }
        try {
            return ScheduledSend::query()
                ->where('campaign_id', $c->id)
                ->where(fn ($q) => $q->where('status', 'sent')->orWhereNotNull('sent_at'))
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }

    public function syncCampaign(Campaign $c): void
    {
        $paths = $this->pathsIn($c->content, $c->html_content);
        $this->sync('campaign', (int) $c->id, $c->name, $paths, $this->campaignEverSent($c));
    }

    public function syncTemplate(Template $t): void
    {
        $this->sync('template', (int) $t->id, $t->name, $this->pathsIn($t->content, $t->html_content), false);
    }

    public function sync(string $type, int $id, ?string $name, array $paths, bool $sent): void
    {
        $name = $name !== null ? mb_substr($name, 0, 255) : null;

        DB::transaction(function () use ($type, $id, $name, $paths, $sent) {
            $ids = $this->rootIdsFor($paths);
            $owner = fn () => MediaUsage::query()->where('usable_type', $type)->where('usable_id', $id);

            $now = now();
            if (! $sent) {
                $owner()->where('sent', false)
                    ->when($ids !== [], fn ($q) => $q->whereNotIn('media_id', $ids))
                    ->delete();
            } else {
                // Rows that exist before a sent-mode sync reflect content saved
                // earlier, which a delivery (a recurring occurrence, say) may
                // have used even though nothing marked them sent at the time.
                // Keep them all, not just the images in the current content.
                $owner()->where('sent', false)->update(['sent' => true, 'updated_at' => $now]);
            }

            if ($ids !== []) {
                MediaUsage::query()->insertOrIgnore(array_map(fn ($mid) => [
                    'media_id' => $mid,
                    'usable_type' => $type,
                    'usable_id' => $id,
                    'usable_name' => $name,
                    'sent' => $sent,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $ids));
            }

            $owner()->where(fn ($q) => $q->whereNull('usable_name')->orWhere('usable_name', '!=', $name ?? ''))
                ->update(['usable_name' => $name]);
        });
    }

    public function markSent(Campaign $c): void
    {
        $this->sync('campaign', (int) $c->id, $c->name, $this->pathsIn($c->content, $c->html_content), true);
    }

    public function forget(string $type, int $id): void
    {
        MediaUsage::query()->where('usable_type', $type)->where('usable_id', $id)->where('sent', false)->delete();
    }

    public function retainIfSent(Campaign $c): void
    {
        if ($this->campaignEverSent($c)) {
            $this->markSent($c);
        }
    }

    /**
     * Campaigns and templates whose stored content or HTML mentions any of the
     * paths (raw, JSON-escaped and URL-encoded forms). Exceptions propagate so
     * callers can fail closed.
     *
     * @return array<int, array{type:string,id:int,name:?string}>
     */
    public function findReferences(array $paths): array
    {
        $needles = [];
        foreach ($paths as $path) {
            $path = (string) $path;
            if ($path === '') {
                continue;
            }
            $encoded = MediaPath::encodeSegments($path);
            foreach ([$path, $encoded] as $form) {
                $needles[] = $form;
                $needles[] = str_replace('/', '\/', $form);
                $json = json_encode($form);
                if (is_string($json)) {
                    $needles[] = substr($json, 1, -1);
                }
            }
        }
        $needles = array_values(array_unique($needles));
        if ($needles === []) {
            return [];
        }
        $likes = array_map(fn ($n) => '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $n).'%', $needles);

        $out = [];
        foreach (['campaign' => 'newsletter_campaigns', 'template' => 'newsletter_templates'] as $type => $table) {
            $rows = DB::table($table)
                ->where(function ($q) use ($likes) {
                    foreach ($likes as $like) {
                        $q->orWhereRaw("content LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("html_content LIKE ? ESCAPE '!'", [$like]);
                    }
                })
                ->get(['id', 'name']);
            foreach ($rows as $row) {
                $out[$type.':'.$row->id] = ['type' => $type, 'id' => (int) $row->id, 'name' => $row->name];
            }
        }

        return array_values($out);
    }

    /**
     * @return array{campaigns:int, templates:int}
     */
    public function syncAll(): array
    {
        $campaigns = 0;
        $templates = 0;

        Campaign::query()
            ->select(['id', 'name', 'status', 'sent_at', 'sent_count', 'content', 'html_content'])
            ->chunkById(200, function ($chunk) use (&$campaigns) {
                foreach ($chunk as $c) {
                    try {
                        $this->syncCampaign($c);
                        $campaigns++;
                    } catch (Throwable $e) {
                        Log::warning('[MediaUsage] campaign sync failed', ['campaign_id' => $c->id, 'error' => $e->getMessage()]);
                    }
                }
            });

        Template::query()
            ->select(['id', 'name', 'content', 'html_content'])
            ->chunkById(200, function ($chunk) use (&$templates) {
                foreach ($chunk as $t) {
                    try {
                        $this->syncTemplate($t);
                        $templates++;
                    } catch (Throwable $e) {
                        Log::warning('[MediaUsage] template sync failed', ['template_id' => $t->id, 'error' => $e->getMessage()]);
                    }
                }
            });

        return ['campaigns' => $campaigns, 'templates' => $templates];
    }
}
