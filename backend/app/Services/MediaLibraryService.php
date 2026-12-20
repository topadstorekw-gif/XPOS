<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\MediaFile;
use App\Models\MediaFolder;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Media library behind the folder picker of every image / attachment field.
 *
 * Scope: a branch library (branch_id) or the shared library (branch_id null) of all branches.
 * Reading the shared library needs media.view; writing it needs media.shared. A branch library is
 * only reachable by users of that branch. Fields that take a library file get their own copy
 * (attach), so renaming / deleting in the library never breaks a product, a purchase or a device.
 */
class MediaLibraryService
{
    public const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    public const MAX_KB = 10240;

    /** Windows-forbidden characters, so names stay valid everywhere (exports, zips). */
    protected const BAD_NAME = '/[\\\\\/:*?"<>|\x00-\x1F]/u';

    public function __construct(protected ActivityLogger $log) {}

    // ------------------------------------------------------------------ browse

    public function browse(?int $branchId, ?MediaFolder $folder, ?string $search, string $type = 'all'): array
    {
        $scope = fn ($q) => $branchId === null ? $q->whereNull('branch_id') : $q->where('branch_id', $branchId);
        $search = trim((string) $search);

        $folders = MediaFolder::query()->tap($scope)
            ->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.$search.'%'),
                fn ($q) => $folder ? $q->where('parent_id', $folder->id) : $q->whereNull('parent_id'))
            ->withCount(['files', 'children'])->orderBy('name')->limit(300)->get();

        $files = MediaFile::query()->tap($scope)
            ->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.$search.'%'),
                fn ($q) => $folder ? $q->where('folder_id', $folder->id) : $q->whereNull('folder_id'))
            ->when($type === 'image', fn ($q) => $q->where('mime', 'like', 'image/%'))
            ->when($type === 'pdf', fn ($q) => $q->where('mime', 'application/pdf'))
            ->latest('id')->limit(500)->get();

        // up to 3 thumbnails per folder (newest images inside it)
        $thumbs = $folders->isEmpty() ? collect() : MediaFile::query()->whereIn('folder_id', $folders->pluck('id'))
            ->where('mime', 'like', 'image/%')->latest('id')->get()->groupBy('folder_id')->map(fn ($g) => $g->take(3)->pluck('url')->values());

        return [
            'scope' => $branchId === null ? 'shared' : 'branch',
            'folder' => $folder?->only(['id', 'name', 'parent_id']),
            'breadcrumb' => $this->breadcrumb($folder),
            'folders' => $folders->map(fn (MediaFolder $f) => [
                'id' => $f->id, 'name' => $f->name, 'parent_id' => $f->parent_id,
                'count' => $f->files_count + $f->children_count, 'files' => $f->files_count, 'folders' => $f->children_count,
                'thumbs' => $thumbs[$f->id] ?? [], 'path' => $search !== '' ? $this->pathOf($f) : null,
            ])->values(),
            'files' => $files->map(fn (MediaFile $m) => $this->present($m))->values(),
        ];
    }

    public function present(MediaFile $m): array
    {
        return ['id' => $m->id, 'name' => $m->name, 'url' => $m->url, 'kind' => $m->kind, 'mime' => $m->mime, 'size' => $m->size,
            'folder_id' => $m->folder_id, 'created_at' => $m->created_at?->toIso8601String()];
    }

    public function breadcrumb(?MediaFolder $folder): array
    {
        $out = [];
        for ($f = $folder, $guard = 0; $f && $guard < 32; $f = $f->parent, $guard++) {
            array_unshift($out, ['id' => $f->id, 'name' => $f->name]);
        }

        return $out;
    }

    protected function pathOf(MediaFolder $f): string
    {
        return implode(' / ', array_column($this->breadcrumb($f->parent), 'name'));
    }

    // ------------------------------------------------------------------ folders

    public function createFolder(string $name, ?MediaFolder $parent, ?int $branchId, User $user): MediaFolder
    {
        $name = $this->cleanName($name);
        if ($parent && $parent->branch_id !== $branchId) {
            throw new BusinessException(__('المجلد الأب في مكتبة أخرى'), 'media_scope_mismatch', 422);
        }

        return DB::transaction(function () use ($name, $parent, $branchId, $user) {
            $this->assertUniqueFolder($name, $parent?->id, $branchId);
            $folder = MediaFolder::create(['branch_id' => $branchId, 'parent_id' => $parent?->id, 'name' => $name, 'created_by' => $user->id]);
            $this->log->log('media.folder_created', $folder, ['name' => $name, 'shared' => $branchId === null]);

            return $folder;
        });
    }

    public function renameFolder(MediaFolder $folder, string $name): MediaFolder
    {
        $name = $this->cleanName($name);
        if ($name === $folder->name) {
            return $folder;
        }
        $this->assertUniqueFolder($name, $folder->parent_id, $folder->branch_id, $folder->id);
        $old = $folder->name;
        $folder->update(['name' => $name]);
        $this->log->log('media.folder_renamed', $folder, ['from' => $old, 'to' => $name]);

        return $folder;
    }

    public function deleteFolder(MediaFolder $folder): void
    {
        if ($folder->files()->exists() || $folder->children()->exists()) {
            throw new BusinessException(__('المجلد غير فارغ. انقل أو احذف ما بداخله أولاً'), 'folder_not_empty', 409);
        }
        $this->log->log('media.folder_deleted', $folder, ['name' => $folder->name]);
        $folder->delete();
    }

    // ------------------------------------------------------------------ files

    public function upload(UploadedFile $file, ?MediaFolder $folder, ?int $branchId, User $user): MediaFile
    {
        if ($folder && $folder->branch_id !== $branchId) {
            throw new BusinessException(__('المجلد في مكتبة أخرى'), 'media_scope_mismatch', 422);
        }
        $mime = (string) $file->getMimeType();
        if (! in_array($mime, self::MIMES, true)) {
            throw new BusinessException(__('نوع الملف غير مسموح (JPG / PNG / WEBP / PDF فقط)'), 'media_type', 422);
        }
        $disk = $mime === 'application/pdf' ? 'local' : 'public';
        $dir = 'media/'.($branchId ?? 'shared').'/'.now()->format('Y-m');
        $path = $file->store($dir, $disk);
        $name = $this->fileName(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME) ?: 'file').'.'.$this->ext($mime);

        try {
            $m = MediaFile::create(['branch_id' => $branchId, 'folder_id' => $folder?->id, 'name' => $name, 'disk' => $disk, 'path' => $path,
                'mime' => $mime, 'size' => (int) $file->getSize(), 'created_by' => $user->id]);
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($path);
            throw $e;
        }
        $this->log->log('media.uploaded', $m, ['name' => $name, 'folder_id' => $folder?->id, 'shared' => $branchId === null]);

        return $m;
    }

    public function renameFile(MediaFile $file, string $name): MediaFile
    {
        $base = $this->fileName(preg_replace('/\.(jpe?g|png|webp|pdf)$/i', '', trim($name)));
        $new = $base.'.'.$this->ext($file->mime);
        $old = $file->name;
        $file->update(['name' => $new]);
        $this->log->log('media.renamed', $file, ['from' => $old, 'to' => $new]);

        return $file;
    }

    public function deleteFile(MediaFile $file): void
    {
        $this->log->log('media.deleted', $file, ['name' => $file->name]);
        Storage::disk($file->disk)->delete($file->path);
        $file->delete();
    }

    /** A library file this user may put into a field (shared, or a branch the user can open). */
    public function usable(int $id, User $user): MediaFile
    {
        $file = MediaFile::query()->find($id);
        if (! $file || ! $user->hasPermission('media.view') || ($file->branch_id !== null && ! $user->canAccessBranch($file->branch_id))) {
            throw new BusinessException(__('الملف غير موجود في المكتبة'), 'media_missing', 404);
        }

        return $file;
    }

    /**
     * A field takes a library file: its own copy under $dir on $disk (so the library can change freely).
     *
     * @return array{path: string, name: string, mime: string}
     */
    public function attach(MediaFile $file, string $dir, string $disk, array $allowed = self::MIMES): array
    {
        if (! in_array($file->mime, $allowed, true)) {
            throw new BusinessException(__('هذا الحقل لا يقبل هذا النوع من الملفات'), 'media_type', 422);
        }
        if (! Storage::disk($file->disk)->exists($file->path)) {
            throw new BusinessException(__('الملف غير موجود في المكتبة'), 'media_missing', 404);
        }
        $path = trim($dir, '/').'/'.Str::random(40).'.'.$this->ext($file->mime);
        Storage::disk($disk)->writeStream($path, Storage::disk($file->disk)->readStream($file->path));

        return ['path' => $path, 'name' => $file->name, 'mime' => $file->mime];
    }

    // ------------------------------------------------------------------ helpers

    public function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || $name === '.' || $name === '..' || mb_strlen($name) > 60 || preg_match(self::BAD_NAME, $name)) {
            throw new BusinessException(__('اسم غير صالح: من 1 إلى 60 حرفاً وبدون الرموز \\ / : * ? " < > |'), 'invalid_name', 422);
        }

        return $name;
    }

    protected function fileName(string $name): string
    {
        $name = trim(preg_replace(['/\s+/u', self::BAD_NAME], [' ', ''], $name));

        return mb_substr($name !== '' ? $name : 'file', 0, 100);
    }

    protected function assertUniqueFolder(string $name, ?int $parentId, ?int $branchId, ?int $except = null): void
    {
        $exists = MediaFolder::query()
            ->when($branchId === null, fn ($q) => $q->whereNull('branch_id'), fn ($q) => $q->where('branch_id', $branchId))
            ->when($parentId === null, fn ($q) => $q->whereNull('parent_id'), fn ($q) => $q->where('parent_id', $parentId))
            ->when($except, fn ($q) => $q->where('id', '!=', $except))
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->lockForUpdate()->exists();
        if ($exists) {
            throw new BusinessException(__('يوجد مجلد بنفس الاسم «:name» هنا', ['name' => $name]), 'duplicate_name', 422);
        }
    }

    protected function ext(string $mime): string
    {
        return ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'][$mime] ?? 'bin';
    }
}
