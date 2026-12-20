<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\License;
use App\Models\LicenseAuditLog;
use App\Services\License\LicenseAdminService;
use App\Services\License\LicenseGuard;
use App\Services\License\LicenseService;
use Illuminate\Http\Request;

/** License Admin — owner only (permission licenses.manage + owner role). */
class LicenseAdminController extends Controller
{
    protected function owner(Request $request): void
    {
        app(LicenseGuard::class)->require('settings');
        if (! $request->user()->isOwner()) {
            throw new BusinessException(__('لوحة التراخيص متاحة لمالك النظام فقط'), 'owner_only', 403);
        }
    }

    /** GET /license-admin/overview — this installation's license + server mode + counters */
    public function overview(Request $request, LicenseService $license)
    {
        $this->owner($request);
        $all = License::query()->get();

        return $this->ok([
            'installation' => $license->state() + ['key_masked' => $this->mask($license->key())],
            'server_mode' => (bool) config('xpos.license.server_mode') && (bool) config('xpos.license.private_key'),
            'counts' => [
                'total' => $all->count(),
                'active' => $all->where('effective_status', 'active')->count(),
                'expired' => $all->where('effective_status', 'expired')->count(),
                'suspended' => $all->where('effective_status', 'suspended')->count(),
            ],
        ]);
    }

    /** GET /license-admin/licenses?search=&status=active|expired|suspended */
    public function index(Request $request)
    {
        $this->owner($request);
        $s = trim((string) $request->input('search'));
        $today = now()->toDateString();

        return $this->ok(License::query()
            ->when($s !== '', fn ($q) => $q->where(fn ($w) => $w->where('customer_name', 'like', "%{$s}%")->orWhere('key', 'like', "%{$s}%")->orWhere('domain', 'like', "%{$s}%")))
            ->when($request->input('status') === 'suspended', fn ($q) => $q->where('status', 'suspended'))
            ->when($request->input('status') === 'expired', fn ($q) => $q->where('status', 'active')->whereDate('expires_at', '<', $today))
            ->when($request->input('status') === 'active', fn ($q) => $q->where('status', 'active')->where(fn ($w) => $w->whereNull('expires_at')->orWhereDate('expires_at', '>=', $today)))
            ->orderByDesc('id')->paginate($this->perPage($request)));
    }

    public function store(Request $request, LicenseAdminService $admin)
    {
        $this->owner($request);

        return $this->created($admin->create($this->validated($request), $request->user(), $request->ip()), __('تم إنشاء الترخيص'));
    }

    public function update(Request $request, License $license, LicenseAdminService $admin)
    {
        $this->owner($request);

        return $this->ok($admin->update($license, $this->validated($request, true), $request->user(), $request->ip()), __('تم تحديث الترخيص'));
    }

    /** PATCH /license-admin/licenses/{id}/status {active, reason?} — Kill-Switch (stop / restore, no data touched) */
    public function status(Request $request, License $license, LicenseAdminService $admin)
    {
        $this->owner($request);
        $data = $request->validate(['active' => 'required|boolean', 'reason' => 'required_if:active,false|nullable|string|max:255']);
        $l = $admin->setStatus($license, $data['active'], $request->user(), $request->ip(), $data['reason'] ?? null);

        return $this->ok($l, $data['active'] ? __('تمت استعادة تشغيل الترخيص') : __('تم إيقاف الترخيص فوراً — تتوقف أنظمة العميل عند الفحص التالي دون المساس بالبيانات'));
    }

    /** POST /license-admin/licenses/{id}/renew {expires_at} */
    public function renew(Request $request, License $license, LicenseAdminService $admin)
    {
        $this->owner($request);
        $data = $request->validate(['expires_at' => 'nullable|date|after:today']);

        return $this->ok($admin->renew($license, $data['expires_at'] ?? null, $request->user(), $request->ip()), __('تم تجديد الترخيص'));
    }

    /** POST /license-admin/licenses/{id}/regenerate */
    public function regenerate(Request $request, License $license, LicenseAdminService $admin)
    {
        $this->owner($request);

        return $this->ok($admin->regenerate($license, $request->user(), $request->ip()), __('تم توليد مفتاح جديد — المفتاح القديم لم يعد صالحاً'));
    }

    /** GET /license-admin/audit?license_id= */
    public function audit(Request $request)
    {
        $this->owner($request);

        return $this->ok(LicenseAuditLog::query()->with('user:id,name', 'license:id,customer_name')
            ->when($request->filled('license_id'), fn ($q) => $q->where('license_id', $request->license_id))
            ->orderByDesc('id')->paginate($this->perPage($request)));
    }

    protected function validated(Request $request, bool $update = false): array
    {
        $req = $update ? 'sometimes' : 'required';

        return $request->validate([
            'customer_name' => "{$req}|string|max:255",
            'contact' => 'nullable|string|max:255',
            'plan' => "{$req}|in:subscription,lifetime",
            'max_branches' => 'nullable|integer|min:1',
            'max_users' => 'nullable|integer|min:1',
            'starts_at' => "{$req}|date",
            'expires_at' => 'nullable|date|after_or_equal:starts_at|required_if:plan,subscription',
            'domain' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:255',
        ]);
    }

    protected function mask(?string $key): ?string
    {
        return $key ? substr($key, 0, 10).'…'.substr($key, -4) : null;
    }
}
