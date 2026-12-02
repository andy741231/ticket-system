<?php

namespace App\Http\Controllers;

use App\Models\Newsletter\Campaign;
use App\Models\Newsletter\Media;
use App\Models\Newsletter\MediaFolder;
use App\Services\Newsletter\MediaLibraryService;
use App\Services\Newsletter\MediaLibraryState;
use App\Services\Newsletter\MediaPath;
use App\Services\Newsletter\MediaUsageTracker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ImageUploadController extends Controller
{
    public function store(Request $request)
    {
        $request->validate([
            // Images only: the file lands on the public disk, so anything else
            // (HTML, SVG, scripts) could be served from this site. 15MB max.
            'file' => 'required|file|mimes:jpg,jpeg,png,gif,webp|mimetypes:image/jpeg,image/png,image/gif,image/webp|max:15360',
            'name' => 'required|string|max:255',
            'folder' => 'nullable|string|max:255',
            'campaign_id' => 'nullable|integer|exists:newsletter_campaigns,id',
            'temp_key' => 'nullable|string|max:255',
        ]);

        $file = $request->file('file');
        $name = $request->input('name');
        $slug = Str::slug($name);
        // Extension from the file's contents, not the name the browser sent
        $extension = match ($file->getMimeType()) {
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $slug = $slug !== '' ? $slug : 'image';

        // Determine and sanitize target folder
        $baseFolder = $request->input('folder', 'images/people');
        $campaignId = $request->input('campaign_id');
        $tempKey = $request->input('temp_key');

        // If campaign_id is provided and folder is newsletters, create campaign-specific folder
        if ($campaignId && str_contains($baseFolder, 'newsletters')) {
            $folder = "images/newsletters/campaign-{$campaignId}";
        } elseif ($tempKey && str_contains($baseFolder, 'newsletters')) {
            // If we're in creation flow, use a temporary folder
            $folder = 'images/newsletters/tmp/'.trim(preg_replace('/[^A-Za-z0-9_-]/', '-', $tempKey), '-');
        } else {
            $folder = $baseFolder;
        }

        // Only allow safe characters and limited separators. Collapse repeated
        // slashes before any check: the storage layer collapses them on write,
        // so "images/newsletters//library" would otherwise slip past the guards.
        $folder = preg_replace('/[^A-Za-z0-9_\/-]/', '', (string) $folder);
        $folder = trim(preg_replace('#/+#', '/', $folder), '/') ?: 'images/people';
        // Prevent path traversal and enforce base path
        if (str_contains($folder, '..')) {
            $folder = 'images/people';
        }
        if (! str_starts_with($folder, 'images/')) {
            $folder = 'images/'.ltrim($folder, '/');
        }
        // The library tree is managed by the image library API only. Compare
        // case-insensitively: Windows and macOS file systems ignore case.
        $lower = strtolower($folder);
        if ($lower === 'images/newsletters/library' || str_starts_with($lower, 'images/newsletters/library/')) {
            return response()->json(['message' => 'Upload library images through the image library.'], 422);
        }
        // Newsletter folders must be clean paths, so registration and every
        // later path lookup see exactly the path the file is stored under.
        if (str_starts_with($lower, MediaPath::PREFIX) && MediaPath::normalize($folder.'/x') !== $folder.'/x') {
            return response()->json(['message' => 'Invalid folder.'], 422);
        }

        // Ensure target directory exists on the public disk
        if (! Storage::disk('public')->exists($folder)) {
            Storage::disk('public')->makeDirectory($folder, 0755, true);
        }

        // Never overwrite: an existing file of the same name may be used by
        // another block or campaign
        $fileName = $slug.'.'.$extension;
        for ($n = 2; Storage::disk('public')->exists($folder.'/'.$fileName); $n++) {
            $fileName = "{$slug}-{$n}.{$extension}";
        }

        $path = $file->storeAs($folder, $fileName, 'public');

        $mediaId = $this->registerInLibrary($path);

        $publicUrl = Storage::url($path);           // e.g., /storage/images/...
        $absoluteUrl = url($publicUrl);             // e.g., https://example.com/storage/images/...

        return response()->json(['url' => $absoluteUrl, 'path' => $path, 'media_id' => $mediaId]);
    }

    /**
     * Newsletter uploads outside tmp/ are registered in the image library in
     * place, so automatic cleanups never delete them. Never fails the upload.
     */
    private function registerInLibrary(string $path): ?int
    {
        if (! str_starts_with($path, MediaPath::PREFIX) || str_starts_with($path, MediaPath::PREFIX.'tmp/')) {
            return null;
        }
        try {
            $library = app(MediaLibraryService::class);
            if (preg_match('#^images/newsletters/campaign-(\d+)/#', $path, $m)) {
                [$folder, $source] = [$library->folderForCampaign((int) $m[1]), 'upload'];
            } elseif (str_starts_with($path, MediaPath::PREFIX.'logos/')) {
                [$folder, $source] = [$library->logosFolder(), 'logo'];
            } else {
                [$folder, $source] = [MediaFolder::defaultFolder(), 'upload'];
            }

            return $library->registerExisting($path, $folder, $source, auth()->id())?->id;
        } catch (\Throwable $e) {
            Log::warning('Could not register uploaded newsletter image', ['path' => $path, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function destroy(Request $request)
    {
        $request->validate([
            'url' => 'required|string',
            'campaign_id' => 'nullable|integer|exists:newsletter_campaigns,id',
            'temp_key' => 'nullable|string|max:255',
        ]);

        $url = $request->input('url');
        $campaignId = $request->input('campaign_id');
        $tempKey = $request->input('temp_key');

        // Normalized disk path, host-agnostic. Null for anything outside
        // images/newsletters/ and for "..", "//", backslashes and NUL bytes.
        $path = MediaPath::fromUrl((string) $url);
        if (! $path) {
            return response()->json(['error' => 'Invalid URL format'], 400);
        }

        // Security: Only allow deletion from campaign-specific or temp folders
        $allowedPrefixes = ['images/newsletters/campaign-', 'images/newsletters/tmp/'];
        $isAllowed = false;

        foreach ($allowedPrefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                $isAllowed = true;
                break;
            }
        }

        // Additional check: if campaign_id is provided, ensure path is in that campaign's folder
        if ($campaignId && ! str_starts_with($path, "images/newsletters/campaign-{$campaignId}/")) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        // Additional check: if temp_key is provided, ensure path is in that temp folder
        if ($tempKey) {
            $sanitizedKey = trim(preg_replace('/[^A-Za-z0-9_-]/', '-', $tempKey), '-');
            if (! str_starts_with($path, "images/newsletters/tmp/{$sanitizedKey}/")) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }
        }

        if (! $isAllowed) {
            return response()->json(['error' => 'Deletion not allowed for this path'], 403);
        }

        // Library images, images other newsletters use and files of a campaign
        // that was ever sent are never deleted here. Fail closed when the checks
        // can't run.
        try {
            if (Media::query()->wherePaths([$path])->exists()) {
                return response()->json(['message' => 'This image is in the image library.'], 409);
            }
            if (preg_match('#^images/newsletters/campaign-(\d+)/#', $path, $m)) {
                // Some campaign files stay unregistered (wrong extension, failed
                // registration, or every file before the import), so rely on
                // the import marker and the owning campaign's send history.
                if (! MediaLibraryState::importCompleted()) {
                    return response()->json(['message' => 'The image library import hasn\'t run yet, so campaign images can\'t be deleted.'], 409);
                }
                $owner = Campaign::query()->find((int) $m[1]);
                if (! $owner) {
                    return response()->json(['message' => 'This image belongs to a campaign that no longer exists.'], 409);
                }
                if (app(MediaUsageTracker::class)->campaignEverSent($owner)) {
                    return response()->json(['message' => 'This image is in a campaign that was sent. It can\'t be deleted.'], 409);
                }
            }
            $others = array_filter(
                app(MediaUsageTracker::class)->findReferences([$path]),
                fn (array $ref) => ! ($campaignId && $ref['type'] === 'campaign' && (int) $ref['id'] === (int) $campaignId)
            );
            if ($others !== []) {
                return response()->json(['message' => 'This image is used in another newsletter.'], 409);
            }
        } catch (\Throwable $e) {
            Log::warning('Image delete check failed', ['path' => $path, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Could not verify where this image is used. Nothing was deleted.'], 503);
        }

        // Delete the file if it exists
        if (Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);

            return response()->json(['success' => true, 'message' => 'File deleted']);
        }

        return response()->json(['success' => false, 'message' => 'File not found'], 404);
    }
}
