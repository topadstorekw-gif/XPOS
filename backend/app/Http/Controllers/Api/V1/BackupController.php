<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Backup;
use App\Services\BackupService;
use App\Services\License\LicenseGuard;
use Illuminate\Http\Request;

/** Backup & restore — owner only. */
class BackupController extends Controller
{
    public function __construct(protected BackupService $service) {}

    public function index(Request $request)
    {
        $this->owner($request);

        return $this->ok(Backup::query()->with('user:id,name')->latest('id')->paginate($this->perPage($request)));
    }

    public function store(Request $request)
    {
        $this->owner($request);
        $backup = $this->service->create($request->user(), 'manual');
        if ($backup->status !== 'success') {
            throw new BusinessException(__('فشل إنشاء النسخة: ').$backup->message, 'backup_failed', 500);
        }

        return $this->created($backup->load('user:id,name'), __('تم إنشاء النسخة الاحتياطية'));
    }

    public function download(Request $request, Backup $backup)
    {
        $this->owner($request);

        return response()->download($this->service->path($backup), basename($this->service->path($backup)), ['Content-Type' => 'application/zip']);
    }

    /** POST /backups/restore  multipart: file (zip) or backup_id, confirm = "RESTORE" */
    public function restore(Request $request)
    {
        $this->owner($request);
        $data = $request->validate([
            'confirm' => 'required|in:RESTORE',
            'backup_id' => 'required_without:file|nullable|integer|exists:backups,id',
            'file' => 'required_without:backup_id|nullable|file|mimes:zip|max:512000',
        ]);
        $path = isset($data['backup_id']) ? $this->service->path(Backup::findOrFail($data['backup_id'])) : $request->file('file')->getRealPath();

        return $this->ok($this->service->restore($path, $request->user()), __('تم استرجاع النسخة — نسخة أمان أُخذت قبل الاسترجاع'));
    }

    protected function owner(Request $request): void
    {
        app(LicenseGuard::class)->require('settings');
        if ($request->user()->role?->slug !== \App\Models\Role::OWNER) {
            throw new BusinessException(__('النسخ الاحتياطي والاسترجاع للمالك فقط'), 'forbidden', 403);
        }
    }
}
