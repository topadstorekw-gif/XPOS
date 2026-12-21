<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\ProductImei;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Services\License\LicenseGuard;
use App\Services\SupplierAccountService;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupplierController extends Controller
{
    public const LEDGER_TYPES = [
        'opening' => 'رصيد افتتاحي', 'purchase' => 'فاتورة مشتريات', 'purchase_payment' => 'مدفوع مع الفاتورة',
        'purchase_cancel' => 'إلغاء فاتورة (مرتجع)', 'payment' => 'سند صرف', 'refund' => 'سند قبض من المورد',
    ];

    /** search (name / phone / IMEI), status=active|inactive, balance=payable|receivable|balanced */
    protected function query(Request $request): Builder
    {
        $s = trim((string) $request->input('search'));

        return Supplier::query()
            ->when($s !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%")->orWhere('phone_alt', 'like', "%{$s}%")
                ->orWhereHas('purchaseInvoices.imeis', fn ($i) => $i->where('imei', strtoupper($s)))))
            ->when($request->input('status') === 'active', fn ($q) => $q->where('is_active', true))
            ->when($request->input('status') === 'inactive', fn ($q) => $q->where('is_active', false))
            ->when($request->input('balance') === 'payable', fn ($q) => $q->where('balance', '>', 0.0005))
            ->when($request->input('balance') === 'receivable', fn ($q) => $q->where('balance', '<', -0.0005))
            ->when($request->input('balance') === 'balanced', fn ($q) => $q->whereBetween('balance', [-0.0005, 0.0005]));
    }

    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('purchases');
        $page = $this->query($request)->with('branch:id,name')
            ->withSum(['purchaseInvoices as total_purchases' => fn ($q) => $q->where('status', PurchaseInvoice::POSTED)], 'total')
            ->withCount('purchaseInvoices')
            ->orderBy('name')->paginate($this->perPage($request));
        $page->getCollection()->transform(fn (Supplier $s) => $this->present($s));

        // IMEI search → which supplier sold us this device
        $s = strtoupper(trim((string) $request->input('search')));
        $match = $s !== '' ? ProductImei::query()->where('imei', $s)->whereNotNull('purchase_invoice_id')
            ->with('product:id,name,name_en', 'purchaseInvoice:id,number,supplier_id,invoice_date')->first() : null;

        $res = $this->ok($page)->getData(true);
        $res['imei_match'] = $match ? [
            'imei' => $match->imei, 'product' => $match->product?->name, 'status' => $match->status,
            'invoice' => $match->purchaseInvoice?->only(['id', 'number', 'invoice_date']),
            'supplier_id' => $match->purchaseInvoice?->supplier_id,
        ] : null;

        return response()->json($res);
    }

    public function summary(Request $request)
    {
        app(LicenseGuard::class)->require('purchases');
        $all = Supplier::query();

        return $this->ok([
            'total' => (clone $all)->count(),
            'active' => (clone $all)->where('is_active', true)->count(),
            'inactive' => (clone $all)->where('is_active', false)->count(),
            'payable_count' => (clone $all)->where('balance', '>', 0.0005)->count(),
            'receivable_count' => (clone $all)->where('balance', '<', -0.0005)->count(),
            'balanced_count' => (clone $all)->whereBetween('balance', [-0.0005, 0.0005])->count(),
            'total_payable' => Money::round((float) (clone $all)->where('balance', '>', 0)->sum('balance')),
            'total_receivable' => Money::round(abs((float) (clone $all)->where('balance', '<', 0)->sum('balance'))),
        ]);
    }

    public function show(Supplier $supplier)
    {
        app(LicenseGuard::class)->require('purchases');
        $posted = $supplier->purchaseInvoices()->where('status', PurchaseInvoice::POSTED);
        $paid = SupplierLedgerEntry::query()->where('supplier_id', $supplier->id)->whereIn('type', ['purchase_payment', 'payment'])->sum('debit');
        $refunds = SupplierLedgerEntry::query()->where('supplier_id', $supplier->id)->where('type', 'refund')->sum('credit');

        $data = $this->present($supplier->load('branch:id,name'));
        $data['stats'] = [
            'invoices' => (clone $posted)->count(),
            'total_purchases' => Money::round((float) (clone $posted)->sum('total')),
            'total_paid' => Money::round((float) $paid),
            'total_refunds' => Money::round((float) $refunds),
            'returns' => Money::round((float) $supplier->purchaseInvoices()->where('status', PurchaseInvoice::CANCELLED)->sum('total')),
            'devices' => ProductImei::query()->whereIn('purchase_invoice_id', $supplier->purchaseInvoices()->select('id'))->count(),
            'last_purchase' => (clone $posted)->max('invoice_date'),
        ];

        return $this->ok($data);
    }

    public function store(Request $request, SupplierAccountService $accounts)
    {
        app(LicenseGuard::class)->require('purchases');
        $data = $this->validated($request);
        $opening = Money::round((float) ($data['opening_balance'] ?? 0));

        $supplier = DB::transaction(function () use ($data, $opening, $accounts, $request) {
            $supplier = Supplier::create(['opening_balance' => $opening] + collect($data)->except('opening_balance')->all());
            $accounts->opening($supplier, $opening, $request->user());

            return $supplier->fresh('branch:id,name');
        });

        return $this->created($this->present($supplier), __('تم إضافة المورد'));
    }

    public function update(Request $request, Supplier $supplier)
    {
        app(LicenseGuard::class)->require('purchases');
        $supplier->update(collect($this->validated($request, true))->except('opening_balance')->all());

        return $this->ok($this->present($supplier->fresh('branch:id,name')), __('تم التحديث'));
    }

    /** PATCH /suppliers/{id}/status {is_active} */
    public function status(Request $request, Supplier $supplier)
    {
        app(LicenseGuard::class)->require('purchases');
        $data = $request->validate(['is_active' => 'required|boolean']);
        $supplier->update($data);

        return $this->ok($this->present($supplier), $supplier->is_active ? __('تم تفعيل المورد') : __('تم إيقاف المورد'));
    }

    /** DELETE — permission suppliers.delete; blocked while the supplier has any invoice or financial movement. */
    public function destroy(Supplier $supplier)
    {
        app(LicenseGuard::class)->require('purchases');
        if ($supplier->purchaseInvoices()->withTrashed()->exists()) {
            throw new BusinessException(__('لا يمكن حذف مورد له فواتير مشتريات — يمكنك إيقافه بدلاً من الحذف'), 'supplier_has_invoices');
        }
        if ($supplier->payments()->exists() || $supplier->ledger()->exists() || ! Money::isZero((float) $supplier->balance)) {
            throw new BusinessException(__('لا يمكن حذف مورد له حركات مالية — يمكنك إيقافه بدلاً من الحذف'), 'supplier_has_movements');
        }
        $supplier->delete();

        return $this->ok(null, __('تم حذف المورد'));
    }

    public function statement(Request $request, Supplier $supplier, SupplierAccountService $accounts)
    {
        app(LicenseGuard::class)->require('purchases');
        $data = $accounts->statement($supplier, $request->input('from'), $request->input('to'));
        $data['entries'] = $data['entries']->map(fn ($e) => $e + ['label' => self::LEDGER_TYPES[$e['type']] ?? $e['type']]);

        return $this->ok($data);
    }

    public function invoices(Request $request, Supplier $supplier)
    {
        app(LicenseGuard::class)->require('purchases');

        return $this->ok($supplier->purchaseInvoices()->with('branch:id,name', 'user:id,name')->withCount('items')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->orderByDesc('invoice_date')->orderByDesc('id')->paginate($this->perPage($request)));
    }

    /** Products bought from this supplier (posted invoices). */
    public function products(Request $request, Supplier $supplier)
    {
        app(LicenseGuard::class)->require('purchases');
        $s = trim((string) $request->input('search'));
        $rows = DB::table('purchase_items')
            ->join('purchase_invoices', 'purchase_invoices.id', '=', 'purchase_items.purchase_invoice_id')
            ->join('products', 'products.id', '=', 'purchase_items.product_id')
            ->where('purchase_invoices.supplier_id', $supplier->id)->where('purchase_invoices.status', PurchaseInvoice::POSTED)
            ->whereNull('purchase_invoices.deleted_at')
            ->when($s !== '', fn ($q) => $q->where(fn ($w) => $w->where('products.name', 'like', "%{$s}%")->orWhere('products.name_en', 'like', "%{$s}%")->orWhere('products.barcode', $s)))
            ->groupBy('products.id', 'products.name', 'products.name_en', 'products.barcode', 'products.tracks_imei')
            ->selectRaw('products.id, products.name, products.name_en, products.barcode, products.tracks_imei, SUM(purchase_items.quantity) as quantity, SUM(purchase_items.line_total) as total, MAX(purchase_invoices.invoice_date) as last_date, COUNT(DISTINCT purchase_invoices.id) as invoices')
            ->orderByDesc('last_date')->get()
            ->map(fn ($r) => ['id' => $r->id, 'name' => \App\Support\Locale::pick($r->name, $r->name_en), 'barcode' => $r->barcode, 'tracks_imei' => (bool) $r->tracks_imei,
                'quantity' => (float) $r->quantity, 'total' => Money::round((float) $r->total), 'last_date' => $r->last_date, 'invoices' => (int) $r->invoices]);

        return $this->ok($rows);
    }

    /** Devices (IMEI) bought from this supplier, searchable by IMEI. */
    public function devices(Request $request, Supplier $supplier)
    {
        app(LicenseGuard::class)->require('purchases');
        $s = strtoupper(trim((string) $request->input('search')));

        return $this->ok(ProductImei::query()
            ->whereIn('purchase_invoice_id', PurchaseInvoice::withTrashed()->where('supplier_id', $supplier->id)->select('id'))
            ->when($s !== '', fn ($q) => $q->where('imei', 'like', "%{$s}%"))
            ->with('product:id,name,name_en', 'branch:id,name', 'purchaseInvoice:id,number,invoice_date')
            ->orderByDesc('id')->paginate($this->perPage($request)));
    }

    /** POST /suppliers/{id}/payments {direction: pay|receive, amount, method, branch_id?, reference?, notes?} */
    public function payment(Request $request, Supplier $supplier, SupplierAccountService $accounts)
    {
        app(LicenseGuard::class)->require('purchases');
        $data = $request->validate([
            'direction' => 'required|in:pay,receive',
            'amount' => 'required|numeric|gt:0',
            'method' => 'required|in:'.implode(',', config('xpos.payout_methods')),
            'reference' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:255',
        ]);
        $branchId = $this->branchId($request, true) ?? $supplier->branch_id ?? $request->user()->branch_id ?? \App\Models\Branch::query()->value('id');

        $voucher = $accounts->voucher($supplier, $data['direction'], (float) $data['amount'], $data['method'], (int) $branchId,
            $request->user(), $data['reference'] ?? null, $data['notes'] ?? null);

        return $this->created(['voucher' => $voucher, 'supplier' => $this->present($supplier->fresh())],
            $data['direction'] === SupplierPayment::PAY ? __('تم تسجيل سند الصرف') : __('تم تسجيل سند القبض'));
    }

    protected function present(Supplier $s): array
    {
        $b = (float) $s->balance;

        return $s->toArray() + [
            'payable' => $b > 0 ? Money::round($b) : 0.0,
            'receivable' => $b < 0 ? Money::round(-$b) : 0.0,
            'total_purchases' => Money::round((float) ($s->total_purchases ?? 0)),
        ];
    }

    protected function validated(Request $request, bool $update = false): array
    {
        return $request->validate([
            'name' => ($update ? 'sometimes' : 'required').'|string|max:255',
            'phone' => 'nullable|string|max:30',
            'phone_alt' => 'nullable|string|max:30',
            'email' => 'nullable|email',
            'address' => 'nullable|string|max:255',
            'branch_id' => 'nullable|exists:branches,id',
            'notes' => 'nullable|string',
            'opening_balance' => 'nullable|numeric',
        ]);
    }
}
