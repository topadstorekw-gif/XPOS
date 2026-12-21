<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PurchaseReturn;
use App\Models\SaleInvoice;
use App\Models\SaleReturn;
use App\Services\License\LicenseGuard;
use App\Services\ReturnService;
use Illuminate\Http\Request;

class ReturnController extends Controller
{
    public function __construct(protected ReturnService $service) {}

    /** GET /returns/lookup?q= — invoice number, customer name / phone, or IMEI → returnable invoices */
    public function lookup(Request $request)
    {
        app(LicenseGuard::class)->require('sales');
        $q = trim((string) $request->input('q', ''));
        $branchId = $this->branchId($request, true);
        if (mb_strlen($q) < 2) {
            return $this->ok([]);
        }

        $invoices = SaleInvoice::query()
            ->where('status', SaleInvoice::COMPLETED)
            ->when($branchId, fn ($w) => $w->where('branch_id', $branchId))
            ->where(fn ($w) => $w->where('number', 'like', "%{$q}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%"))
                ->orWhereHas('items.imei', fn ($i) => $i->where('imei', $q)->orWhere('imei2', $q)->orWhere('serial', $q))
                ->orWhereIn('id', \App\Models\ImeiHistory::query()->where('event', 'sold')
                    ->whereHas('imei', fn ($i) => $i->where('imei', $q)->orWhere('imei2', $q))
                    ->where('reference_type', (new SaleInvoice)->getMorphClass())->select('reference_id')))
            ->with('customer:id,name,phone', 'branch:id,code,name')
            ->latest('id')->limit(20)->get(['id', 'number', 'branch_id', 'customer_id', 'total', 'returned_total', 'due_amount', 'created_at']);

        return $this->ok($invoices);
    }

    /** GET /returns/invoice/{sale} — lines with the quantity still returnable */
    public function invoice(Request $request, SaleInvoice $sale)
    {
        app(LicenseGuard::class)->require('sales');
        $this->authorizeBranch($request, $sale->branch_id);
        $sale->load('items.product:id,name,name_en,barcode', 'items.imei:id,imei,status', 'customer:id,name,phone,balance', 'branch:id,code,name', 'user:id,name');
        $sale->items->each(fn ($i) => $i->setAttribute('returnable', round((float) $i->quantity - (float) $i->returned_quantity, 3)));
        $sale->items->each->makeHidden($request->user()->hasPermission('products.view_cost') ? [] : ['unit_cost']);

        return $this->ok([
            'invoice' => $sale,
            'returns' => SaleReturn::query()->where('sale_invoice_id', $sale->id)->with('items.product:id,name,name_en', 'items.imei:id,imei', 'user:id,name')->latest('id')->get(),
        ]);
    }

    /** GET /returns/sales?from=&to=&search= */
    public function sales(Request $request)
    {
        app(LicenseGuard::class)->require('sales');
        $branchId = $this->branchId($request, true);
        $s = trim((string) $request->input('search', ''));

        $query = SaleReturn::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->to))
            ->when($s !== '', fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', "%{$s}%")
                ->orWhereHas('invoice', fn ($i) => $i->where('number', 'like', "%{$s}%"))
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"))
                ->orWhereHas('items.imei', fn ($i) => $i->where('imei', $s))));

        $totals = (clone $query)->selectRaw('COUNT(*) c, COALESCE(SUM(total),0) t, COALESCE(SUM(refund_amount),0) r')->first();
        $page = $query->with('invoice:id,number', 'customer:id,name,phone', 'user:id,name', 'branch:id,code,name', 'items.product:id,name,name_en', 'items.imei:id,imei,status')
            ->latest('id')->paginate($this->perPage($request));

        return response()->json([
            'success' => true, 'message' => null, 'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
                'count' => (int) $totals->c, 'sum' => round((float) $totals->t, 3), 'refunded' => round((float) $totals->r, 3)],
        ]);
    }

    /** POST /returns/sales */
    public function storeSale(Request $request)
    {
        app(LicenseGuard::class)->require('sales');
        $data = $request->validate([
            'sale_invoice_id' => 'required|integer|exists:sale_invoices,id',
            'refund_method' => 'required|in:'.implode(',', config('xpos.refund_methods')),
            'reason' => 'required|string|max:255',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.sale_item_id' => 'required|integer',
            'items.*.quantity' => 'nullable|numeric|min:0.001',
            'items.*.condition' => 'required|in:resellable,inspection,defective',
        ]);

        return $this->created($this->service->saleReturn($data, $request->user()), __('تم تسجيل المرتجع'));
    }

    /** GET /returns/purchases?supplier_id= */
    public function purchases(Request $request)
    {
        app(LicenseGuard::class)->require('purchases');
        $branchId = $this->branchId($request, true);

        return $this->ok(PurchaseReturn::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->supplier_id))
            ->with('supplier:id,name', 'invoice:id,number', 'user:id,name', 'branch:id,code,name', 'items.product:id,name,name_en', 'items.imei:id,imei')
            ->latest('id')->paginate($this->perPage($request)));
    }

    /** POST /returns/purchases */
    public function storePurchase(Request $request)
    {
        app(LicenseGuard::class)->require('purchases');
        $data = $request->validate([
            'supplier_id' => 'required|integer|exists:suppliers,id',
            'purchase_invoice_id' => 'nullable|integer|exists:purchase_invoices,id',
            'reason' => 'required|string|max:255',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'nullable|numeric|min:0.001',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
            'items.*.imeis' => 'nullable|array',
            'items.*.imeis.*' => 'string|max:40',
        ]);
        $data['branch_id'] = $this->branchId($request);

        return $this->created($this->service->purchaseReturn($data, $request->user()), __('تم إرجاع البضاعة للمورد'));
    }

    /** GET /warranty?q= — by customer phone or IMEI1 / IMEI2 / serial (full or last 4+) */
    public function warrantySearch(Request $request)
    {
        $q = (string) $request->validate(['q' => 'required|string|max:64'])['q'];

        return $this->ok($this->service->warrantySearch($q, $this->branchId($request, true)));
    }

    /** GET /warranty/{imei} */
    public function warranty(string $imei)
    {
        app(LicenseGuard::class)->require('imei');

        return $this->ok($this->service->warranty($imei));
    }
}
