<?php

namespace App\Http\Controllers\Newsletter;

use App\Http\Controllers\Controller;
use App\Models\Newsletter\Media;
use App\Models\Newsletter\MediaFolder;
use App\Services\Newsletter\MediaLibraryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MediaFolderController extends Controller
{
    public function index(): JsonResponse
    {
        MediaFolder::defaultFolder();

        $folders = MediaFolder::query()
            ->withCount(['media as image_count'])
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        return response()->json([
            'folders' => $folders->map(fn (MediaFolder $f) => $f->toLibraryArray((int) $f->image_count))->values(),
            'totals' => [
                'all' => Media::query()->topLevel()->count(),
                'unused' => Media::query()->topLevel()->unused()->count(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $name = $this->validName($request, null);
        if ($name instanceof JsonResponse) {
            return $name;
        }

        $folder = new MediaFolder;
        $folder->name = $name;
        $folder->created_by = $request->user()?->getKey();
        $folder->save();

        return response()->json(['folder' => $folder->toLibraryArray(0)], 201);
    }

    public function update(Request $request, MediaFolder $folder): JsonResponse
    {
        $name = $this->validName($request, $folder->id);
        if ($name instanceof JsonResponse) {
            return $name;
        }

        $folder->name = $name;
        $folder->save();

        return response()->json(['folder' => $folder->toLibraryArray()]);
    }

    public function destroy(MediaFolder $folder): JsonResponse
    {
        if ($folder->is_default) {
            return response()->json(['message' => 'The Uploads folder can\'t be deleted.'], 422);
        }

        $moved = DB::transaction(function () use ($folder) {
            $default = MediaFolder::defaultFolder();
            $moved = Media::query()->topLevel()->where('folder_id', $folder->id)
                ->update(['folder_id' => $default->id, 'updated_at' => now()]);
            $folder->delete();

            return $moved;
        });

        return response()->json(['moved' => $moved]);
    }

    private function validName(Request $request, ?int $exceptId): string|JsonResponse
    {
        $request->validate(['name' => 'required|string|max:255']);
        $name = MediaLibraryService::sanitizeName((string) $request->input('name'), 255);

        $error = null;
        if ($name === '') {
            $error = 'Enter a folder name.';
        } elseif (mb_strlen($name) > 80) {
            $error = 'Folder names can be up to 80 characters.';
        } elseif (MediaFolder::nameTaken($name, $exceptId)) {
            $error = 'A folder with this name already exists.';
        }

        if ($error !== null) {
            return response()->json(['message' => $error, 'errors' => ['name' => [$error]]], 422);
        }

        return $name;
    }
}
