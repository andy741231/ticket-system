<?php

namespace App\Http\Controllers\Newsletter;

use App\Http\Controllers\Controller;
use App\Models\Newsletter\Media;
use App\Services\Newsletter\MediaLibraryService;
use App\Services\Newsletter\MediaUsageTracker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class LogoController extends Controller
{
    protected string $baseFolder = 'images/newsletters/logos';

    public function index(Request $request)
    {
        $folder = $this->baseFolder;
        if (! Storage::disk('public')->exists($folder)) {
            Storage::disk('public')->makeDirectory($folder);
        }

        $files = Storage::disk('public')->files($folder);
        $logos = [];
        foreach ($files as $path) {
            // Only images by extension
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (! in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'])) {
                continue;
            }
            $logos[] = [
                'filename' => basename($path),
                'path' => $path,
                'url' => url(Storage::url($path)),
                'size' => Storage::disk('public')->size($path),
                'modified_at' => Storage::disk('public')->lastModified($path),
            ];
        }

        // Sort by latest modified desc
        usort($logos, function ($a, $b) {
            return ($b['modified_at'] ?? 0) <=> ($a['modified_at'] ?? 0);
        });

        return response()->json(['logos' => $logos]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'logo' => 'required|file|image|mimes:jpeg,jpg,png,gif,webp,svg|mimetypes:image/jpeg,image/png,image/gif,image/webp|max:2048',
        ]);

        $file = $request->file('logo');
        // Extension from the file's contents, never from the client's name
        $extension = match ($file->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => null,
        };
        if ($extension === null) {
            return response()->json(['message' => 'Use a JPG, PNG, GIF or WebP image.'], 422);
        }
        $originalName = $file->getClientOriginalName();
        $filename = pathinfo($originalName, PATHINFO_FILENAME);

        // Sanitize filename
        $filename = preg_replace('/[^A-Za-z0-9_.-]/', '-', $filename);
        $filename = ltrim($filename, '.');
        if ($filename === '') {
            $filename = 'logo';
        }

        // Ensure unique filename
        $counter = 1;
        $finalName = $filename.'.'.$extension;
        while (Storage::disk('public')->exists($this->baseFolder.'/'.$finalName)) {
            $finalName = $filename.'-'.$counter.'.'.$extension;
            $counter++;
        }

        $path = $file->storeAs($this->baseFolder, $finalName, 'public');

        // Register in the image library (Logos folder). Never fails the upload.
        try {
            $library = app(MediaLibraryService::class);
            $library->registerExisting($path, $library->logosFolder(), 'logo', auth()->id());
        } catch (\Throwable $e) {
            Log::warning('Could not register uploaded logo in the image library', ['path' => $path, 'error' => $e->getMessage()]);
        }

        return response()->json([
            'message' => 'Logo uploaded successfully',
            'filename' => $finalName,
            'path' => $path,
            'url' => url(Storage::url($path)),
            'size' => Storage::disk('public')->size($path),
            'modified_at' => Storage::disk('public')->lastModified($path),
        ]);
    }

    public function destroy(Request $request, string $filename)
    {
        $filename = basename($filename); // prevent path traversal
        $path = $this->baseFolder.'/'.$filename;
        if (! Storage::disk('public')->exists($path)) {
            return response()->json(['message' => 'File not found'], 404);
        }

        // Logos registered in the image library go through the same checks as
        // a library delete. Fail closed when the checks can't run.
        try {
            $result = DB::transaction(function () use ($path, $request) {
                $media = Media::query()->wherePaths([$path])->whereNull('parent_id')->lockForUpdate()->first();
                if (! $media) {
                    // Unregistered (SVG, or a legacy file whose extension doesn't
                    // match its content): still refuse while newsletters use it.
                    return $this->referencedBlock([$path], 'deleted');
                }

                return $this->libraryDeleteBlock($media, $request) ?? $media;
            });
        } catch (\Throwable $e) {
            Log::warning('Logo delete check failed', ['path' => $path, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Could not verify where this logo is used. Nothing was deleted.'], 503);
        }

        if ($result instanceof JsonResponse) {
            return $result;
        }
        if ($result instanceof Media) {
            app(MediaLibraryService::class)->delete($result);

            return response()->json(['message' => 'Deleted']);
        }

        Storage::disk('public')->delete($path);

        return response()->json(['message' => 'Deleted']);
    }

    /** A 409 response when a registered logo can't be deleted, else null. Throws when the checks fail. */
    private function libraryDeleteBlock(Media $media, Request $request): ?JsonResponse
    {
        $user = $request->user();
        if ($media->usages()->exists()) {
            return response()->json(['message' => $media->deleteBlockReason($user)], 409);
        }
        $paths = array_merge([$media->path], $media->variants()->pluck('path')->all());

        return $this->referencedBlock($paths, 'deleted');
    }

    /** A 409 response when any newsletter references the paths, else null. Throws when the lookup fails. */
    private function referencedBlock(array $paths, string $verb): ?JsonResponse
    {
        $refs = app(MediaUsageTracker::class)->findReferences($paths);
        if ($refs === []) {
            return null;
        }
        $n = count($refs);

        return response()->json([
            'message' => 'This logo is used in '.$n.' '.($n === 1 ? 'newsletter' : 'newsletters').' and can\'t be '.$verb.'.',
            'usages' => $refs,
        ], 409);
    }

    public function rename(Request $request, string $filename)
    {
        $request->validate([
            'new_name' => 'required|string|max:255',
        ]);

        $oldFilename = basename($filename);
        $oldPath = $this->baseFolder.'/'.$oldFilename;
        if (! Storage::disk('public')->exists($oldPath)) {
            return response()->json(['message' => 'File not found'], 404);
        }

        // Renaming a library file would change its URL and break emails that use it
        // Renaming a file any newsletter uses would break it too. Fail closed.
        try {
            $registered = Media::query()->wherePaths([$oldPath])->exists();
            $inUse = $registered ? null : $this->referencedBlock([$oldPath], 'renamed');
        } catch (\Throwable $e) {
            Log::warning('Logo rename check failed', ['path' => $oldPath, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Could not check where this logo is used. Nothing was renamed.'], 503);
        }
        if ($registered) {
            return response()->json(['message' => 'This logo is in the image library. Rename it there; renaming the file would break emails that use it.'], 409);
        }
        if ($inUse) {
            return $inUse;
        }

        $newNameInput = trim($request->input('new_name'));
        // Sanitize new name
        $newNameInput = preg_replace('/[^A-Za-z0-9_.-]/', '-', $newNameInput);
        if ($newNameInput === '' || $newNameInput === '.' || $newNameInput === '..') {
            return response()->json(['message' => 'Invalid name'], 422);
        }

        // Preserve original extension if user did not provide one
        $origExt = pathinfo($oldFilename, PATHINFO_EXTENSION);
        $providedExt = pathinfo($newNameInput, PATHINFO_EXTENSION);
        if ($providedExt === '') {
            $newName = pathinfo($newNameInput, PATHINFO_FILENAME).($origExt ? ('.'.$origExt) : '');
        } else {
            $newName = $newNameInput;
        }

        $newName = ltrim($newName, '.');
        $newPath = $this->baseFolder.'/'.$newName;
        if ($newPath === $oldPath) {
            return response()->json(['message' => 'No changes'], 200);
        }
        if (Storage::disk('public')->exists($newPath)) {
            return response()->json(['message' => 'A file with that name already exists'], 409);
        }

        Storage::disk('public')->move($oldPath, $newPath);

        return response()->json([
            'message' => 'Renamed',
            'filename' => basename($newPath),
            'url' => url(Storage::url($newPath)),
        ]);
    }
}
