<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\MediaFile;
use App\Models\MediaFolder;
use App\Services\License\LicenseGuard;
use App\Services\MediaLibraryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Media library (folder picker): ?scope=branch (the user's branch, branch_id for multi-branch users)
 * or ?scope=shared (one library for every branch: read with media.view, write with media.shared).
 */
class MediaLibraryController extends Controller
{
    /** What an image-only field (product, used device, repair photos…) can take: the picker uploads with accept=image. */
    protected const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(protected MediaLibraryService $media) {}

    /** GET /media?scope=&folder_id=&search=&type=image|pdf|all */
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('inventory');
        $request->validate(['scope' => 'nullable|in:branch,shared', 'folder_id' => 'nullable|integer', 'search' => 'nullable|string|max:60', 'type' => 'nullable|in:all,image,pdf']);
        $branchId = $this->scopeBranch($request);
        $folder = $request->filled('folder_id') ? $this->folderIn($request, (int) $request->input('folder_id'), $branchId) : null;

        $data = $this->media->browse($branchId, $folder, $request->input('search'), $request->input('type', 'all'));
        $user = $request->user();
        $data['can'] = [
            'upload' => $user->hasPermission('media.upload') && ($branchId !== null || $user->hasPermission('media.shared')),
            'manage' => $user->hasPermission('media.manage') && ($branchId !== null || $user->hasPermission('media.shared')),
        ];

        return $this->ok($data);
    }

    /** POST /media/folders { name, parent_id?, scope? } */
    public function storeFolder(Request $request)
    {
        app(LicenseGuard::class)->require('inventory');
        $data = $request->validate(['name' => 'required|string|max:60', 'parent_id' => 'nullable|integer', 'scope' => 'nullable|in:branch,shared']);
        $branchId = $this->writableBranch($request);
        $parent = isset($data['parent_id']) ? $this->folderIn($request, (int) $data['parent_id'], $branchId) : null;

        return $this->created($this->media->createFolder($data['name'], $parent, $branchId, $request->user()), __('تم إنشاء المجلد'));
    }

    /** PATCH /media/folders/{folder} { name } */
    public function updateFolder(Request $request, MediaFolder $folder)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->assertWritable($request, $folder->branch_id);
        $data = $request->validate(['name' => 'required|string|max:60']);

        return $this->ok($this->media->renameFolder($folder, $data['name']), __('تمت إعادة التسمية'));
    }

    /** DELETE /media/folders/{folder} — empty folders only */
    public function destroyFolder(Request $request, MediaFolder $folder)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->assertWritable($request, $folder->branch_id);
        $this->media->deleteFolder($folder);

        return $this->ok(null, __('تم حذف المجلد'));
    }

    /**
     * POST /media/files (multipart: file, folder_id?, scope?, accept?) — Idempotency-Key.
     * accept=image (the picker opened from an image field): a PDF / other file is refused by its content,
     * so it is never stored where that field would hide it and could not take it.
     */
    public function storeFile(Request $request)
    {
        app(LicenseGuard::class)->require('inventory');
        $request->validate([
            'file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:'.MediaLibraryService::MAX_KB,
            'folder_id' => 'nullable|integer', 'scope' => 'nullable|in:branch,shared', 'accept' => 'nullable|in:image,any',
        ], ['file.mimes' => __('المسموح: JPG / PNG / WEBP / PDF'), 'file.max' => __('الحد الأقصى 10MB')]);
        $branchId = $this->writableBranch($request);
        $folder = $request->filled('folder_id') ? $this->folderIn($request, (int) $request->input('folder_id'), $branchId) : null;
        if ($request->input('accept') === 'image' && ! in_array((string) $request->file('file')->getMimeType(), self::IMAGE_MIMES, true)) {
            throw new BusinessException(__('هذا الحقل لا يقبل هذا النوع من الملفات'), 'media_type', 422); // same words as attach()
        }

        return $this->created($this->media->present($this->media->upload($request->file('file'), $folder, $branchId, $request->user())), __('تم رفع الملف'));
    }

    /** PATCH /media/files/{file} { name } */
    public function updateFile(Request $request, MediaFile $file)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->assertWritable($request, $file->branch_id);
        $data = $request->validate(['name' => 'required|string|max:100']);

        return $this->ok($this->media->present($this->media->renameFile($file, $data['name'])), __('تمت إعادة التسمية'));
    }

    /** DELETE /media/files/{file} — fields that used it keep their own copy */
    public function destroyFile(Request $request, MediaFile $file)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->assertWritable($request, $file->branch_id);
        $this->media->deleteFile($file);

        return $this->ok(null, __('تم حذف الملف'));
    }

    /** GET /media/files/{file}/raw — the file itself (PDFs are private: login + branch) */
    public function raw(Request $request, MediaFile $file)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->assertReadable($request, $file->branch_id);
        abort_unless(Storage::disk($file->disk)->exists($file->path), 404);

        return Storage::disk($file->disk)->response($file->path, $file->name, ['Cache-Control' => 'private, max-age=0, no-cache'], 'inline');
    }

    // ---------------------------------------------------------------------------------------------

    /** Library of this request: null = shared; otherwise the (authorized) branch. */
    protected function scopeBranch(Request $request): ?int
    {
        return $request->input('scope') === 'shared' ? null : $this->branchId($request);
    }

    protected function writableBranch(Request $request): ?int
    {
        $branchId = $this->scopeBranch($request);
        $this->assertWritable($request, $branchId);

        return $branchId;
    }

    protected function assertReadable(Request $request, ?int $branchId): void
    {
        if ($branchId !== null) {
            $this->authorizeBranch($request, $branchId);
        }
    }

    protected function assertWritable(Request $request, ?int $branchId): void
    {
        $this->assertReadable($request, $branchId);
        if ($branchId === null && ! $request->user()->hasPermission('media.shared')) {
            throw new BusinessException(__('إدارة المكتبة المشتركة تحتاج صلاحية media.shared'), 'forbidden', 403);
        }
    }

    protected function folderIn(Request $request, int $id, ?int $branchId): MediaFolder
    {
        $folder = MediaFolder::query()->find($id);
        if (! $folder || $folder->branch_id !== $branchId) {
            throw new BusinessException(__('المجلد غير موجود'), 'not_found', 404);
        }
        $this->assertReadable($request, $folder->branch_id);

        return $folder;
    }
}
