<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SaleInvoice;
use App\Exceptions\BusinessException;
use App\Services\InvoiceDocumentService;
use App\Services\License\LicenseGuard;
use App\Services\SaleService;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Http\Request;

class SaleController extends Controller
{
    /** GET /sales?branch_id=&customer_id=&user_id=&status=&payment_status=&from=&to=&search= */
    public function index(Request $request)
    {
        $branchId = $this->branchId($request, true);
        $user = $request->user();

        return $this->ok(SaleInvoice::query()
            ->with('customer:id,name,phone', 'user:id,name', 'branch:id,code,name')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            // Cashiers only see their own invoices
            ->when($user->isCashier(), fn ($q) => $q->where('user_id', $user->id))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->customer_id))
            ->when($request->filled('user_id') && ! $user->isCashier(), fn ($q) => $q->where('user_id', $request->user_id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('payment_status'), fn ($q) => $q->where('payment_status', $request->payment_status))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->to))
            ->when($request->filled('search'), fn ($q) => $q->where('number', 'like', "%{$request->search}%"))
            ->orderByDesc('id')->paginate($this->perPage($request)));
    }

    public function show(Request $request, SaleInvoice $sale)
    {
        $this->authorizeBranch($request, $sale->branch_id);
        $sale->load('customer:id,name,phone,balance', 'user:id,name', 'branch:id,code,name,phone,address',
            'items.product:id,name,barcode', 'items.imei:id,imei,imei2', 'payments', 'voidedBy:id,name');

        $data = $sale->toArray();
        $data['public_url'] = $sale->publicUrl();
        if (! $request->user()->hasPermission('products.view_cost')) {
            unset($data['cost_total']);
            $data['items'] = collect($data['items'])->map(fn ($i) => collect($i)->except('unit_cost'))->all();
        }

        return $this->ok($data);
    }

    /**
     * POST /sales  (POS checkout)
     * {
     *   "branch_id": 1, "customer_id": 5, "discount": 0, "send_whatsapp": true,
     *   "order_type": "in_store|pickup|delivery", "delivery_address": "required for delivery",
     *   "items": [
     *     { "product_id": 10, "imeis": ["356789012345678"], "unit_price": 320 },
     *     { "product_id": 11, "quantity": 2, "discount": 0.5 }
     *   ],
     *   "payments": [ { "method": "cash", "amount": 100 }, { "method": "knet", "amount": 150, "reference": "AUTH123" } ]
     * }
     * Remainder (total - payments) => deferred on the customer account.
     */
    public function store(Request $request, SaleService $service)
    {
        $data = $this->validatePayload($request);
        $data['branch_id'] = $this->branchId($request);

        return $this->created($service->checkout($data, $request->user()), 'تم إصدار الفاتورة');
    }

    /** PUT /sales/{sale} — SENSITIVE: edit after issue (same payload as checkout + edit_reason) */
    public function update(Request $request, SaleInvoice $sale, SaleService $service)
    {
        $this->authorizeBranch($request, $sale->branch_id);
        $data = $this->validatePayload($request, true);

        return $this->ok($service->update($sale, $data, $request->user()), 'تم تعديل الفاتورة');
    }

    /** DELETE /sales/{sale} — SENSITIVE: void the invoice (kept for audit, effects reversed) */
    public function destroy(Request $request, SaleInvoice $sale, SaleService $service)
    {
        $this->authorizeBranch($request, $sale->branch_id);
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return $this->ok($service->void($sale, $request->user(), $data['reason']), 'تم إلغاء الفاتورة');
    }

    /** POST /sales/{sale}/whatsapp { phone?, format?: 80mm|a4 } */
    public function sendWhatsapp(Request $request, SaleInvoice $sale, WhatsAppService $whatsapp)
    {
        $this->authorizeBranch($request, $sale->branch_id);
        $data = $request->validate([
            'phone' => 'nullable|string|max:30',
            'format' => 'nullable|in:'.implode(',', InvoiceDocumentService::FORMATS),
        ]);

        return $this->ok($whatsapp->queueInvoice($sale, $data['phone'] ?? null, $data['format'] ?? null), 'تمت إضافة الرسالة لقائمة الإرسال');
    }

    /** GET /sales/{sale}/print?format=80mm|a4 — printable HTML (thermal receipt or A4) */
    public function print(Request $request, SaleInvoice $sale, InvoiceDocumentService $documents)
    {
        app(LicenseGuard::class)->require('sales');
        $this->authorizeBranch($request, $sale->branch_id);
        if ($request->user()->isCashier() && $sale->user_id !== $request->user()->id) {
            throw new BusinessException('لا يمكنك طباعة فاتورة كاشير آخر', 'forbidden', 403);
        }
        $format = $request->validate(['format' => 'required|in:'.implode(',', InvoiceDocumentService::FORMATS)])['format'];

        return response($documents->render($sale, $format), 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    protected function validatePayload(Request $request, bool $edit = false): array
    {
        return $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
            'customer_id' => 'nullable|exists:customers,id',
            'discount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:1000',
            'order_type' => 'nullable|in:'.implode(',', SaleInvoice::ORDER_TYPES),
            'delivery_address' => 'required_if:order_type,delivery|nullable|string|max:255',
            'send_whatsapp' => 'nullable|boolean',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'nullable|numeric|gt:0',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0',
            'items.*.imeis' => 'nullable|array',
            'items.*.imeis.*' => 'string|max:64',
            'payments' => 'present|array',
            'payments.*.method' => 'required|in:'.implode(',', config('xpos.payment_methods')),
            'payments.*.amount' => 'required|numeric|min:0',
            'payments.*.reference' => 'nullable|string|max:100',
            'edit_reason' => $edit ? 'required|string|max:255' : 'nullable',
        ]);
    }
}
