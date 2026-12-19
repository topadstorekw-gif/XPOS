<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\ProductImei;
use App\Services\ActivityLogger;
use App\Services\ImeiService;
use App\Services\License\LicenseGuard;
use Illuminate\Http\Request;

class ImeiController extends Controller
{
    /** GET /imeis?product_id=&status=in_stock&branch_id=&search= — e.g. list sellable devices in POS */
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('imei');
        $branchId = $this->branchId($request, true);

        return $this->ok(ProductImei::query()
            ->with('product:id,name', 'branch:id,code,name', 'customer:id,name,phone')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('product_id'), fn ($q) => $q->where('product_id', $request->product_id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('imei', 'like', "%{$request->search}%")->orWhere('imei2', 'like', "%{$request->search}%")->orWhere('serial', $request->search)))
            ->orderByDesc('id')->paginate($this->perPage($request)));
    }

    /** GET /imeis/{imei}/history — full traceability */
    public function history(string $imei, ImeiService $service)
    {
        app(LicenseGuard::class)->require('imei');
        $trace = $service->trace($imei);
        if (! request()->user()->hasPermission('products.view_cost')) {
            $trace['imei']->makeHidden('cost');
        }

        return $this->ok($trace);
    }

    /** PATCH /imeis/{productImei}/status { status: defective|in_stock, notes } — SENSITIVE (inventory.adjust) */
    public function updateStatus(Request $request, ProductImei $productImei, ImeiService $service, ActivityLogger $logger)
    {
        app(LicenseGuard::class)->require('imei');
        $data = $request->validate(['status' => 'required|in:in_stock,defective,returned', 'notes' => 'required|string|max:255']);
        $this->authorizeBranch($request, $productImei->branch_id);

        if (in_array($productImei->status, [ProductImei::SOLD, ProductImei::IN_TRANSIT], true)) {
            throw new BusinessException('لا يمكن تغيير حالة جهاز مباع أو قيد النقل', 'imei_locked');
        }

        $old = $productImei->status;
        \Illuminate\Support\Facades\DB::transaction(function () use ($productImei, $data, $service, $request, $old) {
            $inventory = app(\App\Services\InventoryService::class);
            $product = $productImei->product;
            // Leaving / re-entering sellable stock
            if ($old === ProductImei::IN_STOCK && $data['status'] !== ProductImei::IN_STOCK) {
                $inventory->decrease($productImei->branch_id, $product, 1, 'adjustment', $productImei, $request->user(), $data['notes'], false);
            } elseif ($old !== ProductImei::IN_STOCK && $data['status'] === ProductImei::IN_STOCK) {
                $inventory->increase($productImei->branch_id, $product, 1, (float) $productImei->cost, 'adjustment', $productImei, $request->user(), $data['notes']);
            }
            $productImei->update(['status' => $data['status']]);
            $service->log($productImei, 'adjusted', null, $request->user(), ['notes' => "{$old} → {$data['status']}: {$data['notes']}"]);
        });
        $logger->log('imei.status_changed', $productImei, ['from' => $old, 'to' => $data['status']]);

        return $this->ok($productImei->fresh(), 'تم تحديث الحالة');
    }
}
