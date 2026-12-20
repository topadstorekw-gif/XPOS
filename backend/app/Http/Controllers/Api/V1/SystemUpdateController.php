<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Services\License\LicenseGuard;
use App\Services\System\UpdateService;
use Illuminate\Http\Request;

/** Settings → System update (owner only). */
class SystemUpdateController extends Controller
{
    public function __construct(protected UpdateService $service) {}

    /** GET /system/update */
    public function check(Request $request)
    {
        $this->owner($request);

        return $this->ok($this->service->check());
    }

    /** POST /system/update { confirm: "UPDATE" } */
    public function apply(Request $request)
    {
        $this->owner($request);
        $request->validate(['confirm' => 'required|in:UPDATE']);

        return $this->ok($this->service->apply($request->user()), __('تم تنزيل التحديث'));
    }

    /** POST /system/update/finish */
    public function finish(Request $request)
    {
        $this->owner($request);

        return $this->ok($this->service->finish(), __('تم تحديث النظام'))
            ->withHeaders(\App\Services\System\MediaVersionService::purgeHeaders() + \App\Services\System\MediaVersionService::noStoreHeaders());
    }

    protected function owner(Request $request): void
    {
        app(LicenseGuard::class)->require('settings');
        if ($request->user()->role?->slug !== Role::OWNER) {
            throw new BusinessException(__('تحديث النظام للمالك فقط'), 'forbidden', 403);
        }
    }
}
