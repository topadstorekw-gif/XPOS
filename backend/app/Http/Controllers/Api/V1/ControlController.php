<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ControlService;
use App\Services\License\LicenseGuard;
use Illuminate\Http\Request;

/** Anti-fraud endpoints used by the POS: manager override, no-sale drawer open, cart removal events. */
class ControlController extends Controller
{
    public function __construct(protected ControlService $service) {}

    /** POST /auth/manager-override { username, password, reason, details? } → one-time token (expires in minutes) */
    public function override(Request $request)
    {
        app(LicenseGuard::class)->require('sales');
        $data = $request->validate([
            'username' => 'required|string|max:100', 'password' => 'required|string|max:200',
            'reason' => 'required|string|min:3|max:255', 'details' => 'nullable|array',
        ]);

        return $this->ok($this->service->issueOverride($request->user(), $data['username'], $data['password'], trim($data['reason']),
            $this->branchId($request), 'sale_price', (array) ($data['details'] ?? [])), __('تمت موافقة المدير'));
    }

    /** POST /cash-sessions/drawer-open { reason } — "No Sale": the drawer opened without an invoice */
    public function drawerOpen(Request $request)
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:255']);
        $open = $this->service->drawerOpen($request->user(), $this->branchId($request), trim($data['reason']));

        return $this->created($open->load('user:id,name', 'branch:id,code,name'), __('تم تسجيل فتح الدرج'));
    }

    /** POST /pos/events { type: scanned_item_removed|cart_cleared, product?, product_id?, imei?, quantity? } */
    public function posEvent(Request $request)
    {
        $data = $request->validate([
            'type' => 'required|in:scanned_item_removed,cart_cleared',
            'product_id' => 'nullable|integer', 'product' => 'nullable|string|max:255',
            'imei' => 'nullable|string|max:64', 'quantity' => 'nullable|numeric', 'items' => 'nullable|integer|min:0|max:500',
        ]);
        $type = $data['type'];
        unset($data['type']);

        return $this->ok($this->service->cartEvent($request->user(), $this->branchId($request), $type, array_filter($data, fn ($v) => $v !== null)));
    }
}
