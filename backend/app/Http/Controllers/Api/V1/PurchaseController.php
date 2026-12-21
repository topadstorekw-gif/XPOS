<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PurchaseInvoice;
use App\Services\License\LicenseGuard;
use App\Services\PurchaseService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Request;

class PurchaseController extends Controller
{
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('purchases');
        $branchId = $this->branchId($request, true);

        return $this->ok(PurchaseInvoice::query()->with('supplier:id,name', 'branch:id,code,name', 'user:id,name')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->supplier_id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('invoice_date', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('invoice_date', '<=', $request->to))
            ->when($request->filled('payment_status'), fn ($q) => match ($request->payment_status) {
                'paid' => $q->where('due_amount', '<=', 0.0005),
                'partial' => $q->where('due_amount', '>', 0.0005)->where('paid_amount', '>', 0),
                'credit' => $q->where('due_amount', '>', 0.0005)->where('paid_amount', '<=', 0),
                default => $q,
            })
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', "%{$request->search}%")->orWhere('supplier_reference', $request->search)
                ->orWhereHas('imeis', fn ($i) => $i->where('imei', strtoupper(trim($request->search)))->orWhere('imei2', strtoupper(trim($request->search))))))
            ->orderByDesc('id')->paginate($this->perPage($request)));
    }

    public function show(Request $request, PurchaseInvoice $purchase)
    {
        app(LicenseGuard::class)->require('purchases');
        $this->authorizeBranch($request, $purchase->branch_id);

        return $this->ok($purchase->load('supplier', 'branch:id,code,name', 'user:id,name', 'items.product:id,name,name_en,barcode,tracks_imei', 'items.imeis:id,purchase_item_id,imei,imei2,serial,status,branch_id'));
    }

    /** GET /purchases/{id}/attachment — the uploaded supplier invoice (image / PDF), authenticated. */
    public function attachment(Request $request, PurchaseInvoice $purchase)
    {
        app(LicenseGuard::class)->require('purchases');
        $this->authorizeBranch($request, $purchase->branch_id);
        abort_unless($purchase->attachment_path && Storage::disk('local')->exists($purchase->attachment_path), 404);

        return Storage::disk('local')->response($purchase->attachment_path, $purchase->attachment_name, [], $request->boolean('download') ? 'attachment' : 'inline');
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
        app(LicenseGuard::class)->require('purchases');
        // multipart: items may arrive as a JSON string next to the file
        if (is_string($request->input('items'))) {
            $request->merge(['items' => json_decode($request->input('items'), true) ?: []]);
        }
        $data = $request->validate([
            'supplier_id' => 'required|exists:suppliers,id',
            'branch_id' => 'required|exists:branches,id',
            'invoice_date' => 'nullable|date',
            'supplier_reference' => 'nullable|string|max:64',
            'discount' => 'nullable|numeric|min:0',
            'paid_amount' => 'nullable|numeric|min:0',
            'payment_method' => 'nullable|in:'.implode(',', config('xpos.payout_methods')),
            'due_date' => 'nullable|date',
            'attachment' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:8192',
            'attachment_media_id' => 'nullable|integer', // the supplier invoice from the media library
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_cost' => 'required|numeric|min:0',
            'items.*.imeis' => 'nullable|array',
            'items.*.imeis.*' => 'string|max:64',
            'items.*.imeis2' => 'nullable|array',
            'items.*.imeis2.*' => 'nullable|string|max:64',
        ]);
        $this->authorizeBranch($request, (int) $data['branch_id']);
        if (! $request->file('attachment') && $request->filled('attachment_media_id')) {
            $media = app(\App\Services\MediaLibraryService::class);
            $copy = $media->attach($media->usable((int) $request->input('attachment_media_id'), $request->user()), 'purchase-invoices', 'local');
            $data['attachment_path'] = $copy['path'];
            $data['attachment_name'] = $copy['name'];
        }
        unset($data['attachment_media_id']);
        if ($file = $request->file('attachment')) {
            $data['attachment_path'] = $file->store('purchase-invoices', 'local');
            $data['attachment_name'] = $file->getClientOriginalName();
        }
        unset($data['attachment']);

        return $this->created($service->create($data, $request->user()), __('تم حفظ واعتماد فاتورة المشتريات'));
    }

    /** POST /purchases/{purchase}/cancel — SENSITIVE */
    public function cancel(Request $request, PurchaseInvoice $purchase, PurchaseService $service)
    {
        app(LicenseGuard::class)->require('purchases');
        $this->authorizeBranch($request, $purchase->branch_id);
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return $this->ok($service->cancel($purchase, $request->user(), $data['reason']), __('تم إلغاء الفاتورة'));
    }
}
