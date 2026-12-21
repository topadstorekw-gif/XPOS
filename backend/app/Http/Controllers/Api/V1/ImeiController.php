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
            ->with('product:id,name,name_en', 'branch:id,code,name', 'customer:id,name,phone')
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

    /** GET /imeis/statuses — the lifecycle: labels + allowed transitions (for apps). */
    public function statuses()
    {
        app(LicenseGuard::class)->require('imei');

        return $this->ok(collect(ProductImei::STATUSES)->map(fn ($label, $key) => [
            'key' => $key, 'label' => __($label), 'next' => ProductImei::TRANSITIONS[$key],
        ])->values());
    }

    /**
     * GET /imeis/labels?ids[]=|purchase_id=|imei=&size=50x30|a4 — printable carton labels
     * (product, IMEI1 + IMEI2 barcodes, serial). Read-only; branch-scoped.
     */
    public function labels(Request $request)
    {
        app(LicenseGuard::class)->require('imei');
        $data = $request->validate([
            'ids' => 'nullable|array|max:500', 'ids.*' => 'integer',
            'purchase_id' => 'nullable|integer',
            'imei' => 'nullable|string|max:64',
            'size' => 'nullable|in:50x30,a4',
            'copies' => 'nullable|integer|min:1|max:5',
        ]);
        if (empty($data['ids']) && empty($data['purchase_id']) && empty($data['imei'])) {
            throw new BusinessException(__('حدد الأجهزة المطلوب طباعة ملصقاتها'), 'validation_error', 422);
        }
        $branchId = $this->branchId($request, true);
        $code = ImeiService::clean($data['imei'] ?? null);

        $rows = ProductImei::query()->with('product:id,name,name_en,barcode,sku')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when(! empty($data['ids']), fn ($q) => $q->whereIn('id', $data['ids']))
            ->when(! empty($data['purchase_id']), fn ($q) => $q->where('purchase_invoice_id', $data['purchase_id']))
            ->when($code, fn ($q) => $q->where(fn ($w) => $w->where('imei', $code)->orWhere('imei2', $code)))
            ->orderBy('product_id')->orderBy('id')->limit(500)->get();
        if ($rows->isEmpty()) {
            throw new BusinessException(__('لا توجد أجهزة مطابقة في فرعك'), 'not_found', 404);
        }
        $copies = (int) ($data['copies'] ?? 1);
        $labels = $rows->flatMap(fn (ProductImei $r) => array_fill(0, $copies, [
            'name' => $r->product?->name,
            'sku' => $r->product?->sku ?: $r->product?->barcode,
            'imei' => $r->imei, 'imei2' => $r->imei2, 'serial' => $r->serial,
            'bar1' => \App\Support\Barcode::code128($r->imei, 300, 44),
            'bar2' => $r->imei2 ? \App\Support\Barcode::code128($r->imei2, 300, 44) : null,
        ]))->all();

        $html = view('imeis.labels', [
            'labels' => $labels,
            'size' => $data['size'] ?? '50x30',
            'company' => \App\Support\CompanySettings::get('company.name', config('app.name')),
        ])->render();

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** PATCH /imeis/{productImei}/status { status: in_stock|defective|returned_inspect, notes } — SENSITIVE (inventory.adjust) */
    public function updateStatus(Request $request, ProductImei $productImei, ImeiService $service, ActivityLogger $logger)
    {
        app(LicenseGuard::class)->require('imei');
        $data = $request->validate(['status' => 'required|in:in_stock,defective,returned_inspect', 'notes' => 'required|string|max:255']);
        $this->authorizeBranch($request, $productImei->branch_id);

        // Sold / reserved / returned to supplier devices change only through their own operation (sale, transfer, return…)
        if (in_array($productImei->status, [ProductImei::SOLD, ProductImei::RESERVED_TRANSFER, ProductImei::RESERVED_APP, ProductImei::RETURNED_SUPPLIER], true)) {
            throw new BusinessException(__('لا يمكن تغيير حالة جهاز مباع أو محجوز أو مرتجع للمورد يدوياً'), 'imei_state_conflict', 409,
                ['imei' => $productImei->imei, 'from' => $productImei->status, 'to' => $data['status']]);
        }

        $old = $productImei->status;
        \Illuminate\Support\Facades\DB::transaction(function () use ($productImei, $data, $service, $request, $old) {
            // re-read under a lock: a double tap must not move the stock twice
            if (ProductImei::query()->whereKey($productImei->id)->lockForUpdate()->value('status') !== $old) {
                throw new BusinessException(__('تغيّرت حالة الجهاز — حدّث الصفحة وحاول من جديد'), 'imei_state_conflict', 409, ['imei' => $productImei->imei]);
            }
            $inventory = app(\App\Services\InventoryService::class);
            $product = $productImei->product;
            // Leaving / re-entering sellable stock (a device lost in a stocktake and found again comes back this way)
            if ($old === ProductImei::IN_STOCK && $data['status'] !== ProductImei::IN_STOCK) {
                $inventory->decrease($productImei->branch_id, $product, 1, 'adjustment', $productImei, $request->user(), $data['notes'], false);
            } elseif ($old !== ProductImei::IN_STOCK && $data['status'] === ProductImei::IN_STOCK) {
                $inventory->increase($productImei->branch_id, $product, 1, (float) $productImei->cost, 'adjustment', $productImei, $request->user(), $data['notes']);
            }
            $productImei->update(['status' => $data['status']]);
            $service->log($productImei, 'adjusted', null, $request->user(), ['notes' => "{$old} → {$data['status']}: {$data['notes']}"]);
        });
        $logger->log('imei.status_changed', $productImei, ['from' => $old, 'to' => $data['status']]);

        return $this->ok($productImei->fresh(), __('تم تحديث الحالة'));
    }
}
