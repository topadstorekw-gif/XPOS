<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PurchaseInvoice;
use App\Services\PurchaseService;
use Illuminate\Http\Request;

class PurchaseController extends Controller
{
    public function index(Request $request)
    {
        $branchId = $this->branchId($request, true);

        return $this->ok(PurchaseInvoice::query()->with('supplier:id,name', 'branch:id,code,name', 'user:id,name')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->supplier_id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('invoice_date', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('invoice_date', '<=', $request->to))
            ->when($request->filled('search'), fn ($q) => $q->where('number', 'like', "%{$request->search}%")->orWhere('supplier_reference', $request->search))
            ->orderByDesc('id')->paginate($this->perPage($request)));
    }

    public function show(Request $request, PurchaseInvoice $purchase)
    {
        $this->authorizeBranch($request, $purchase->branch_id);

        return $this->ok($purchase->load('supplier', 'branch:id,code,name', 'user:id,name', 'items.product:id,name,barcode,tracks_imei', 'items.imeis:id,purchase_item_id,imei,status,branch_id'));
    }

    /**
     * POST /purchases
     * {
     *   "supplier_id": 1, "branch_id": 1, "invoice_date": "2026-12-19", "supplier_reference": "INV-554",
     *   "discount": 0, "paid_amount": 500,
     *   "items": [
     *     { "product_id": 10, "quantity": 2, "unit_cost": 250, "imeis": ["356...01", "356...02"] },
     *     { "product_id": 11, "quantity": 30, "unit_cost": 1.5 }
     *   ]
     * }
     */
    public function store(Request $request, PurchaseService $service)
    {
        $data = $request->validate([
            'supplier_id' => 'required|exists:suppliers,id',
            'branch_id' => 'required|exists:branches,id',
            'invoice_date' => 'nullable|date',
            'supplier_reference' => 'nullable|string|max:64',
            'discount' => 'nullable|numeric|min:0',
            'paid_amount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_cost' => 'required|numeric|min:0',
            'items.*.imeis' => 'nullable|array',
            'items.*.imeis.*' => 'string|max:64',
        ]);
        $this->authorizeBranch($request, (int) $data['branch_id']);

        return $this->created($service->create($data, $request->user()), 'تم حفظ فاتورة المشتريات');
    }

    /** POST /purchases/{purchase}/cancel — SENSITIVE */
    public function cancel(Request $request, PurchaseInvoice $purchase, PurchaseService $service)
    {
        $this->authorizeBranch($request, $purchase->branch_id);
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return $this->ok($service->cancel($purchase, $request->user(), $data['reason']), 'تم إلغاء الفاتورة');
    }
}
