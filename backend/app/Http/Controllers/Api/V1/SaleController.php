<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SaleInvoice;
use App\Exceptions\BusinessException;
use App\Services\CustomerAccountService;
use App\Services\InvoiceDocumentService;
use App\Services\License\LicenseGuard;
use App\Services\SaleService;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Http\Request;

class SaleController extends Controller
{
    /**
     * GET /sales?branch_id=&payment_status=paid|unpaid|partial&status=&user_id=&source=pos|app&from=&to=&search=&customer_id=
     * search: invoice number, customer name or customer phone.
     * payment_status filters completed invoices only (voided ones appear under "all").
     */
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('sales');

        return $this->ok($this->filtered($request)
            ->with('customer:id,name,phone', 'user:id,name', 'branch:id,code,name')
            ->when($request->filled('payment_status'), fn ($q) => $q->where('status', SaleInvoice::COMPLETED)->where('payment_status', $request->payment_status))
            ->orderByDesc('id')->paginate($this->perPage($request)));
    }

    /** GET /sales/counts — same filters (without payment_status): counts + totals for the status tabs */
    public function counts(Request $request)
    {
        app(LicenseGuard::class)->require('sales');
        $completed = fn () => $this->filtered($request)->where('status', SaleInvoice::COMPLETED);

        return $this->ok([
            'all' => $this->filtered($request)->count(),
            'paid' => $completed()->where('payment_status', SaleInvoice::PAID)->count(),
            'unpaid' => $completed()->where('payment_status', SaleInvoice::UNPAID)->count(),
            'partial' => $completed()->where('payment_status', SaleInvoice::PARTIAL)->count(),
            'voided' => $this->filtered($request)->where('status', SaleInvoice::VOIDED)->count(),
            'totals' => [
                'total' => (float) $completed()->sum('total'),
                'paid' => (float) $completed()->sum('paid_amount'),
                'due' => (float) $completed()->sum('due_amount'),
            ],
        ]);
    }

    /** GET /sales/sellers — cashiers / sellers that have invoices in the accessible branch (for the filter) */
    public function sellers(Request $request)
    {
        app(LicenseGuard::class)->require('sales');
        $branchId = $this->branchId($request, true);
        $user = $request->user();

        $ids = SaleInvoice::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($user->isCashier(), fn ($q) => $q->where('user_id', $user->id))
            ->distinct()->pluck('user_id');

        return $this->ok(\App\Models\User::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name']));
    }

    /** Shared filters. Cashiers only ever see their own invoices. */
    protected function filtered(Request $request)
    {
        $request->validate([
            'payment_status' => 'nullable|in:paid,unpaid,partial',
            'status' => 'nullable|in:completed,voided',
            'source' => 'nullable|in:'.implode(',', SaleInvoice::SOURCES),
            'from' => 'nullable|date', 'to' => 'nullable|date',
        ]);
        $branchId = $this->branchId($request, true);
        $user = $request->user();
        $search = trim((string) $request->input('search'));

        return SaleInvoice::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($user->isCashier(), fn ($q) => $q->where('user_id', $user->id))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->customer_id))
            ->when($request->filled('user_id') && ! $user->isCashier(), fn ($q) => $q->where('user_id', $request->user_id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->source))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->to))
            ->when($search !== '', function ($q) use ($search) {
                $code = strtoupper(preg_replace('/\s+/', '', $search));
                // a full barcode, or the end of an IMEI1 / IMEI2 / serial (at least 4 characters)
                $suffix = strlen($code) >= 4;
                $q->where(fn ($w) => $w
                    ->where('number', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
                    ->orWhereHas('items.product', fn ($p) => $p->where('barcode', $code)->orWhere('sku', $code))
                    ->when($suffix, fn ($w2) => $w2->orWhereHas('items.imei', fn ($i) => $i
                        ->where('imei', 'like', "%{$code}")->orWhere('imei2', 'like', "%{$code}")->orWhere('serial', 'like', "%{$code}"))));
            });
    }

    /** GET /sales/last — the signed-in user's latest invoice in the branch ("reopen last invoice" in the POS). */
    public function last(Request $request)
    {
        app(LicenseGuard::class)->require('sales');
        $branchId = $this->branchId($request);
        $sale = SaleInvoice::query()->where('branch_id', $branchId)->where('user_id', $request->user()->id)->latest('id')->first();
        if (! $sale) {
            throw new BusinessException(__('لا توجد فواتير سابقة لك في هذا الفرع'), 'not_found', 404);
        }

        return $this->ok($this->detail($request, $sale));
    }

    public function show(Request $request, SaleInvoice $sale)
    {
        app(LicenseGuard::class)->require('sales');
        $this->authorizeBranch($request, $sale->branch_id);
        if ($request->user()->isCashier() && $sale->user_id !== $request->user()->id) {
            throw new BusinessException(__('لا يمكنك عرض فاتورة كاشير آخر'), 'forbidden', 403);
        }
        return $this->ok($this->detail($request, $sale));
    }

    /** Invoice details as shown by GET /sales/{sale} (also returned after paying the due). */
    protected function detail(Request $request, SaleInvoice $sale): array
    {
        $sale->load('customer:id,name,phone,address,balance', 'user:id,name', 'branch:id,code,name,phone,address',
            'items.product:id,name,name_en,barcode,condition', 'items.imei:id,imei,imei2,serial', 'payments', 'voidedBy:id,name');

        $data = $sale->toArray();
        // the warranty end date as a plain date (as a UTC timestamp a local midnight reads as the day before)
        foreach ($sale->items as $k => $item) {
            $data['items'][$k]['warranty_until'] = $item->warranty_until?->toDateString();
        }
        $data['public_url'] = $sale->publicUrl();
        // international digits for wa.me links (same rule as the WhatsApp sender)
        $data['whatsapp_phone'] = $sale->customer?->phone ? app(WhatsAppService::class)->normalizePhone($sale->customer->phone) : null;
        // later payments of this invoice (receipt vouchers allocated to it)
        $data['collections'] = \App\Models\ReceiptAllocation::query()
            ->join('customer_receipts', 'customer_receipts.id', '=', 'receipt_allocations.customer_receipt_id')
            ->where('receipt_allocations.sale_invoice_id', $sale->id)->orderBy('receipt_allocations.id')
            ->get(['customer_receipts.number', 'customer_receipts.method', 'customer_receipts.reference', 'receipt_allocations.amount', 'customer_receipts.created_at'])
            ->map(fn ($r) => ['number' => $r->number, 'method' => $r->method, 'reference' => $r->reference, 'amount' => (float) $r->amount, 'created_at' => $r->created_at])->all();
        if (! $request->user()->hasPermission('products.view_cost')) {
            unset($data['cost_total']);
            $data['items'] = collect($data['items'])->map(fn ($i) => collect($i)->except('unit_cost'))->all();
        }

        return $data;
    }

    /**
     * POST /sales/{sale}/payments  { amount, method: cash|knet|transfer|wamd|link, reference? }  (Idempotency-Key)
     * Pays (part of) this invoice's due: a receipt voucher for the customer allocated to this invoice only.
     * Same branch isolation as viewing it; cashiers only for their own invoices.
     */
    public function pay(Request $request, SaleInvoice $sale, CustomerAccountService $accounts)
    {
        app(LicenseGuard::class)->require('sales');
        $this->authorizeBranch($request, $sale->branch_id);
        if ($request->user()->isCashier() && $sale->user_id !== $request->user()->id) {
            throw new BusinessException(__('لا يمكنك تحصيل فاتورة كاشير آخر'), 'forbidden', 403);
        }
        $data = $request->validate([
            'amount' => 'required|numeric|gt:0',
            'method' => 'required|in:'.implode(',', config('xpos.payment_methods')),
            'reference' => 'nullable|string|max:100',
        ]);
        if ($sale->status !== SaleInvoice::COMPLETED) {
            throw new BusinessException(__('الفاتورة ملغاة'), 'sale_voided');
        }
        if ((float) $sale->due_amount <= 0.0005 || ! $sale->customer) {
            throw new BusinessException(__('لا يوجد مبلغ مستحق على هذه الفاتورة'), 'nothing_due');
        }

        $receipt = $accounts->receive($sale->customer, (float) $data['amount'], $data['method'], $sale->branch_id, $request->user(),
            $data['reference'] ?? null, __('سداد الفاتورة ').$sale->number, $sale->id);

        return $this->created([
            'receipt' => $receipt->only(['id', 'number', 'amount', 'method', 'created_at']),
            'sale' => $this->detail($request, $sale->fresh()),
        ], __('تم تسجيل الدفعة'));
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

        return $this->created($service->checkout($data, $request->user()), __('تم إصدار الفاتورة'));
    }

    /**
     * PUT /sales/{sale} — SENSITIVE: edit after issue (same payload as checkout + edit_reason).
     * A line already on the invoice keeps its warranty (days, end date, terms) when items.*.warranty_days /
     * items.*.warranty_terms are left out; sent (even empty) they replace it.
     */
    public function update(Request $request, SaleInvoice $sale, SaleService $service)
    {
        $this->authorizeBranch($request, $sale->branch_id);
        $data = $this->validatePayload($request, true);

        return $this->ok($service->update($sale, $data, $request->user()), __('تم تعديل الفاتورة'));
    }

    /** DELETE /sales/{sale} — SENSITIVE: void the invoice (kept for audit, effects reversed) */
    public function destroy(Request $request, SaleInvoice $sale, SaleService $service)
    {
        $this->authorizeBranch($request, $sale->branch_id);
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return $this->ok($service->void($sale, $request->user(), $data['reason']), __('تم إلغاء الفاتورة'));
    }

    /** POST /sales/{sale}/whatsapp { phone?, format?: 80mm|a4 } */
    public function sendWhatsapp(Request $request, SaleInvoice $sale, WhatsAppService $whatsapp)
    {
        $this->authorizeBranch($request, $sale->branch_id);
        $data = $request->validate([
            'phone' => 'nullable|string|max:30',
            'format' => 'nullable|in:'.implode(',', InvoiceDocumentService::FORMATS),
        ]);

        return $this->ok($whatsapp->queueInvoice($sale, $data['phone'] ?? null, $data['format'] ?? null), __('تمت إضافة الرسالة لقائمة الإرسال'));
    }

    /** GET /sales/{sale}/print?format=80mm|a4 — printable HTML (thermal receipt or A4) */
    public function print(Request $request, SaleInvoice $sale, InvoiceDocumentService $documents)
    {
        app(LicenseGuard::class)->require('sales');
        $this->authorizeBranch($request, $sale->branch_id);
        if ($request->user()->isCashier() && $sale->user_id !== $request->user()->id) {
            throw new BusinessException(__('لا يمكنك طباعة فاتورة كاشير آخر'), 'forbidden', 403);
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
            'source' => 'nullable|in:'.implode(',', SaleInvoice::SOURCES),
            'delivery_address' => 'required_if:order_type,delivery|nullable|string|max:255',
            'send_whatsapp' => 'nullable|boolean',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'nullable|numeric|gt:0',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0',
            'items.*.imeis' => 'nullable|array',
            'items.*.imeis.*' => 'string|max:64',
            'items.*.warranty_days' => 'nullable|integer|min:0|max:3650',
            'items.*.warranty_terms' => 'nullable|string|max:500',
            'override_token' => 'nullable|string|max:100',
            'payments' => 'present|array',
            'payments.*.method' => 'required|in:'.implode(',', config('xpos.payment_methods')),
            'payments.*.amount' => 'required|numeric|min:0',
            'payments.*.reference' => 'nullable|string|max:100',
            'edit_reason' => $edit ? 'required|string|max:255' : 'nullable',
        ]);
    }
}
