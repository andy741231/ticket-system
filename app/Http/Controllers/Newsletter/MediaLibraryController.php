<?php

namespace App\Http\Controllers\Newsletter;

use App\Http\Controllers\Controller;
use App\Models\Newsletter\Campaign;
use App\Models\Newsletter\Media;
use App\Models\Newsletter\MediaFolder;
use App\Models\Newsletter\MediaUsage;
use App\Models\Newsletter\Template;
use App\Services\Newsletter\MediaException;
use App\Services\Newsletter\MediaLibraryService;
use App\Services\Newsletter\MediaPath;
use App\Services\Newsletter\MediaUsageTracker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class MediaLibraryController extends Controller
{
    public function __construct(
        private MediaLibraryService $library,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'folder_id' => 'nullable|integer',
            'q' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1',
        ]);
        $perPage = max(1, min(100, (int) ($request->input('per_page') ?: 60)));

        $query = $this->withLibraryCounts(Media::query()->topLevel())
            ->with('uploader')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($request->filled('folder_id')) {
            $query->where('folder_id', (int) $request->input('folder_id'));
        }
        $q = trim((string) $request->input('q', ''));
        if ($q !== '') {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
            $query->whereRaw("name LIKE ? ESCAPE '!'", [$like]);
        }
        if ($request->boolean('unused')) {
            $query->unused();
        }

        $viewer = $request->user();
        $page = $query->paginate($perPage)->withQueryString();
        $page->through(fn (Media $m) => $m->toLibraryArray($viewer));

        return response()->json($page);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:jpg,jpeg,png,gif,webp|mimetypes:image/jpeg,image/png,image/gif,image/webp|max:15360',
            'folder_id' => 'nullable|integer',
            'name' => 'nullable|string|max:160',
        ]);

        // A stale or unknown folder never blocks an upload: it lands in Uploads.
        $folder = $request->filled('folder_id') ? MediaFolder::query()->find((int) $request->input('folder_id')) : null;

        try {
            $media = $this->library->storeUpload($request->file('file'), $folder, $request->input('name'), $request->user());
        } catch (MediaException $e) {
            return $this->mediaError($e);
        }

        return response()->json(['media' => $this->fresh($media)->toLibraryArray($request->user())], 201);
    }

    public function show(Request $request, Media $media): JsonResponse
    {
        return response()->json([
            'media' => $this->fresh($media)->toLibraryArray($request->user()),
            'usages' => $this->usagesFor($media),
            'variants_count' => $media->variants()->count(),
        ]);
    }

    public function update(Request $request, Media $media): JsonResponse
    {
        $request->validate([
            'name' => 'nullable|string|max:160',
            'folder_id' => 'nullable|integer',
        ]);

        if ($request->has('name')) {
            $name = MediaLibraryService::sanitizeName((string) $request->input('name'), 160);
            if ($name === '') {
                $msg = 'Enter a name for the image.';

                return response()->json(['message' => $msg, 'errors' => ['name' => [$msg]]], 422);
            }
            $media->name = $name;
        }

        if ($request->has('folder_id')) {
            if ($request->input('folder_id') === null) {
                $media->folder_id = MediaFolder::defaultFolder()->id;
            } else {
                $folder = MediaFolder::query()->find((int) $request->input('folder_id'));
                if (! $folder) {
                    $msg = 'That folder no longer exists.';

                    return response()->json(['message' => $msg, 'errors' => ['folder_id' => [$msg]]], 422);
                }
                $media->folder_id = $folder->id;
            }
        }

        $media->save();

        return response()->json(['media' => $this->fresh($media)->toLibraryArray($request->user())]);
    }

    public function destroy(Request $request, Media $media, MediaUsageTracker $tracker): JsonResponse
    {
        $user = $request->user();

        try {
            $result = DB::transaction(function () use ($media, $tracker, $request, $user) {
                $locked = Media::query()->whereKey($media->id)->lockForUpdate()->first();
                if (! $locked) {
                    return response()->json(['message' => 'The requested resource was not found.'], 404);
                }

                if ($locked->usages()->exists()) {
                    return response()->json([
                        'message' => $locked->deleteBlockReason($user),
                        'usages' => $this->usagesFor($locked),
                    ], 409);
                }

                $paths = array_merge([$locked->path], $locked->variants()->pluck('path')->all());
                $refs = $tracker->findReferences($paths);
                if ($refs !== []) {
                    $n = count($refs);

                    return response()->json([
                        'message' => 'This image is used in '.$n.' '.($n === 1 ? 'newsletter' : 'newsletters').' and can\'t be deleted.',
                        'usages' => $refs,
                    ], 409);
                }

                return $locked;
            });
        } catch (Throwable $e) {
            Log::warning('[MediaLibrary] delete check failed', ['media_id' => $media->id, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Could not verify where this image is used. Nothing was deleted.'], 503);
        }

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $this->library->delete($result);

        return response()->json(['deleted' => true]);
    }

    public function resolve(Request $request): JsonResponse
    {
        $request->validate(['url' => 'required|string|max:2000']);

        $path = MediaPath::fromLocalUrl((string) $request->input('url'), $request->getHttpHost());
        if ($path === null) {
            return response()->json(['media' => null, 'settings' => null]);
        }

        $row = Media::query()->wherePaths([$path])->first();
        if (! $row) {
            return response()->json(['media' => null, 'settings' => null]);
        }

        $viewer = $request->user();
        if ($row->parent_id !== null) {
            $parent = Media::query()->whereKey($row->parent_id)->first();
            if (! $parent) {
                return response()->json(['media' => null, 'settings' => null]);
            }

            return response()->json([
                'media' => $this->fresh($parent)->toLibraryArray($viewer),
                'settings' => $row->variant_settings,
            ]);
        }

        return response()->json(['media' => $this->fresh($row)->toLibraryArray($viewer), 'settings' => null]);
    }

    public function derive(Request $request, Media $media): JsonResponse
    {
        $data = $request->validate([
            'mode' => 'required|in:original,fill',
            'display_width' => 'required|integer|min:10|max:1400',
            'height' => 'required_if:mode,fill|nullable|integer|min:40|max:1600',
            'focus' => 'nullable|in:'.implode(',', MediaLibraryService::FOCUS),
            'darken' => 'nullable|integer|min:0|max:80',
            'crop' => 'nullable|array',
            'crop.x' => 'required_with:crop|integer|min:0',
            'crop.y' => 'required_with:crop|integer|min:0',
            'crop.width' => 'required_with:crop|integer|min:10',
            'crop.height' => 'required_with:crop|integer|min:10',
        ]);

        try {
            $res = $this->library->derive($media, $data, $request->user());
        } catch (MediaException $e) {
            return $this->mediaError($e);
        }

        /** @var Media $out */
        $out = $res['media'];

        return response()->json([
            'id' => $out->id,
            'url' => $out->url(),
            'path' => $out->path,
            'width' => $out->width,
            'height' => $out->height,
            'derived' => $res['derived'],
            'parent_id' => $media->id,
            'display_width' => (int) $data['display_width'],
        ]);
    }

    // ------------------------------------------------------------------

    private function withLibraryCounts($query)
    {
        return $query->withCount('usages')
            ->withExists(['usages as sent_in_email' => fn ($q) => $q->where('sent', true)]);
    }

    private function fresh(Media $media): Media
    {
        return $this->withLibraryCounts(Media::query())->with('uploader')->whereKey($media->id)->first() ?? $media;
    }

    private function mediaError(MediaException $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage()], $e->status);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function usagesFor(Media $media): array
    {
        $rows = MediaUsage::query()->where('media_id', $media->id)->orderByDesc('sent')->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return [];
        }

        $campaignIds = $rows->where('usable_type', 'campaign')->pluck('usable_id')->unique()->all();
        $templateIds = $rows->where('usable_type', 'template')->pluck('usable_id')->unique()->all();
        $campaigns = $campaignIds ? Campaign::query()->whereIn('id', $campaignIds)->get()->keyBy('id') : collect();
        $templates = $templateIds ? Template::query()->whereIn('id', $templateIds)->get()->keyBy('id') : collect();

        return $rows->map(function (MediaUsage $u) use ($campaigns, $templates) {
            $isCampaign = $u->usable_type === 'campaign';
            $owner = $isCampaign ? $campaigns->get($u->usable_id) : $templates->get($u->usable_id);
            $deleted = $owner === null;
            $sent = (bool) $u->sent;

            $editUrl = null;
            if (! $deleted) {
                try {
                    $editUrl = route($isCampaign ? 'newsletter.campaigns.edit' : 'newsletter.templates.edit', $u->usable_id);
                } catch (Throwable) {
                    $editUrl = null;
                }
            }

            if ($sent) {
                $label = 'Used in an email that was sent'.($deleted ? ' (campaign deleted)' : '');
            } else {
                $label = $isCampaign ? 'Campaign' : 'Template';
            }

            return [
                'type' => $u->usable_type,
                'id' => (int) $u->usable_id,
                'name' => $owner?->name ?? $u->usable_name,
                'status' => $isCampaign ? $owner?->status : null,
                'time_capsule' => $isCampaign && $owner ? (bool) $owner->time_capsule : null,
                'sent' => $sent,
                'deleted' => $deleted,
                'edit_url' => $editUrl,
                'label' => $label,
            ];
        })->values()->all();
    }
}
