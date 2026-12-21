<?php

namespace App\Services;

use App\Services\License\LicenseGuard;
use App\Models\BranchStock;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\ProductImei;
use App\Models\RepairScrap;
use App\Models\RepairTicket;
use App\Models\SaleInvoice;
use App\Models\StockMovement;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * All reports accept: from (Y-m-d), to (Y-m-d), branch_id (null = whole company).
 */
class ReportService
{
    public function __construct(protected LicenseGuard $guard) {}

    protected function range(?string $from, ?string $to): array
    {
        return [
            $from ? Carbon::parse($from)->startOfDay() : now()->startOfMonth(),
            $to ? Carbon::parse($to)->endOfDay() : now()->endOfDay(),
        ];
    }

    /** Invoices of one cashier (the user who issued them). */
    protected function soldBy(?int $userId)
    {
        return SaleInvoice::query()->select('id')->where('user_id', $userId);
    }

    /** Expenses recorded by the cashier, or taken from one of their shifts (cash drawer). */
    protected function expensesQuery(Carbon $start, Carbon $end, ?int $branchId, ?int $userId)
    {
        return \App\Models\Expense::query()
            ->whereBetween('expense_date', [$start->toDateString(), $end->toDateString()])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($userId, fn ($q) => $q->where(fn ($w) => $w->where('user_id', $userId)
                ->orWhereIn('cash_session_id', \App\Models\CashSession::query()->select('id')->where('user_id', $userId))));
    }

    /** Sales, COGS, gross profit — per branch and total. $userId: one cashier only. */
    public function profit(?string $from, ?string $to, ?int $branchId, ?int $userId = null): array
    {
        $this->guard->require('reports');
        [$start, $end] = $this->range($from, $to);

        $rows = SaleInvoice::query()
            ->where('status', SaleInvoice::COMPLETED)
            ->whereBetween('created_at', [$start, $end])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->selectRaw('branch_id, COUNT(*) as invoices, SUM(subtotal) as gross_sales, SUM(discount) as discounts, SUM(total) as net_sales, SUM(cost_total) as cogs, SUM(due_amount) as receivables')
            ->groupBy('branch_id')->with('branch:id,code,name')->get()->keyBy('branch_id');

        // Returns in the period: value leaves sales; only restocked (resellable) units give their cost back
        $returns = \App\Models\SaleReturn::query()
            ->whereBetween('sale_returns.created_at', [$start, $end])
            ->when($branchId, fn ($q) => $q->where('sale_returns.branch_id', $branchId))
            ->when($userId, fn ($q) => $q->whereIn('sale_returns.sale_invoice_id', $this->soldBy($userId)))
            ->join('sale_return_items', 'sale_return_items.sale_return_id', '=', 'sale_returns.id')
            ->selectRaw("sale_returns.branch_id,
                SUM(sale_return_items.line_total) as returned,
                SUM(CASE WHEN sale_return_items.condition = 'resellable' THEN sale_return_items.unit_cost * sale_return_items.quantity ELSE 0 END) as restocked_cost")
            ->groupBy('sale_returns.branch_id')->get()->keyBy('branch_id');
        foreach ($returns->keys()->diff($rows->keys()) as $missing) {
            $rows[$missing] = new SaleInvoice(['branch_id' => $missing]);
            $rows[$missing]->setRelation('branch', \App\Models\Branch::find($missing));
        }

        $rows = $rows->map(function ($r, $bid) use ($returns) {
            $ret = (float) ($returns[$bid]->returned ?? 0);
            $back = (float) ($returns[$bid]->restocked_cost ?? 0);
            $net = (float) $r->net_sales - $ret;
            $cogs = (float) $r->cogs - $back;

            return [
                'branch' => $r->branch?->only(['id', 'code', 'name']),
                'invoices' => (int) $r->invoices,
                'gross_sales' => Money::round($r->gross_sales),
                'discounts' => Money::round($r->discounts),
                'returns' => Money::round($ret),
                'net_sales' => Money::round($net),
                'cogs' => Money::round($cogs),
                'gross_profit' => Money::round($net - $cogs),
                'margin_percent' => $net > 0 ? round((($net - $cogs) / $net) * 100, 2) : 0,
                'outstanding_receivables' => Money::round($r->receivables),
            ];
        });

        $totals = [
            'invoices' => $rows->sum('invoices'),
            'gross_sales' => Money::round($rows->sum('gross_sales')),
            'discounts' => Money::round($rows->sum('discounts')),
            'returns' => Money::round($rows->sum('returns')),
            'net_sales' => Money::round($rows->sum('net_sales')),
            'cogs' => Money::round($rows->sum('cogs')),
            'gross_profit' => Money::round($rows->sum('gross_profit')),
        ];
        $totals['margin_percent'] = $totals['net_sales'] > 0 ? round($totals['gross_profit'] / $totals['net_sales'] * 100, 2) : 0;
        // Net profit = gross profit (sales after returns − cost of goods sold) − expenses
        $totals['expenses'] = Money::round((float) $this->expensesQuery($start, $end, $branchId, $userId)->sum('amount'));
        $totals['net_profit'] = Money::round($totals['gross_profit'] - $totals['expenses']);

        return [
            'from' => $start->toDateString(), 'to' => $end->toDateString(),
            'cashier' => $userId ? \App\Models\User::query()->find($userId, ['id', 'name']) : null,
            'branches' => $rows->values(), 'totals' => $totals,
        ];
    }

    /**
     * Products sold in the period (by one cashier or all): quantity, sales and profit per product.
     * Invoice discounts are spread over the lines; returns of those invoices are taken off
     * (their cost comes back only for resellable units) — the same rules as profit().
     */
    public function productSales(?string $from, ?string $to, ?int $branchId, ?int $userId = null): array
    {
        $this->guard->require('reports');
        [$start, $end] = $this->range($from, $to);

        $sold = DB::table('sale_items')
            ->join('sale_invoices', 'sale_invoices.id', '=', 'sale_items.sale_invoice_id')
            ->where('sale_invoices.status', SaleInvoice::COMPLETED)
            ->whereBetween('sale_invoices.created_at', [$start, $end])
            ->when($branchId, fn ($q) => $q->where('sale_invoices.branch_id', $branchId))
            ->when($userId, fn ($q) => $q->where('sale_invoices.user_id', $userId))
            ->groupBy('sale_items.product_id')
            ->selectRaw('sale_items.product_id, SUM(sale_items.quantity) as qty,
                SUM(CASE WHEN sale_invoices.subtotal > 0 THEN sale_items.line_total * 1.0 * sale_invoices.total / sale_invoices.subtotal ELSE sale_items.line_total END) as sales,
                SUM(sale_items.unit_cost * sale_items.quantity) as cost')
            ->get()->keyBy('product_id');

        $returned = DB::table('sale_return_items')
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->whereBetween('sale_returns.created_at', [$start, $end])
            ->when($branchId, fn ($q) => $q->where('sale_returns.branch_id', $branchId))
            ->when($userId, fn ($q) => $q->whereIn('sale_returns.sale_invoice_id', $this->soldBy($userId)))
            ->groupBy('sale_return_items.product_id')
            ->selectRaw("sale_return_items.product_id, SUM(sale_return_items.quantity) as qty, SUM(sale_return_items.line_total) as sales,
                SUM(CASE WHEN sale_return_items.condition = 'resellable' THEN sale_return_items.unit_cost * sale_return_items.quantity ELSE 0 END) as cost")
            ->get()->keyBy('product_id');

        $ids = $sold->keys()->merge($returned->keys())->unique();
        $products = \App\Models\Product::withTrashed()->whereIn('id', $ids)->get(['id', 'name', 'barcode', 'condition'])->keyBy('id');

        $rows = $ids->map(function ($id) use ($sold, $returned, $products) {
            $s = $sold->get($id);
            $r = $returned->get($id);
            $sales = (float) ($s->sales ?? 0) - (float) ($r->sales ?? 0);
            $cost = (float) ($s->cost ?? 0) - (float) ($r->cost ?? 0);

            return [
                'product' => $products->get($id)?->only(['id', 'name', 'barcode', 'condition']) ?? ['id' => $id, 'name' => '#'.$id, 'barcode' => null, 'condition' => 'new'],
                'quantity' => round((float) ($s->qty ?? 0) - (float) ($r->qty ?? 0), 3),
                'returned_quantity' => round((float) ($r->qty ?? 0), 3),
                'sales' => Money::round($sales),
                'cost' => Money::round($cost),
                'profit' => Money::round($sales - $cost),
            ];
        })->sortByDesc('sales')->values();

        return [
            'from' => $start->toDateString(), 'to' => $end->toDateString(),
            'products' => $rows,
            'totals' => [
                'quantity' => round($rows->sum('quantity'), 3),
                'sales' => Money::round($rows->sum('sales')),
                'cost' => Money::round($rows->sum('cost')),
                'profit' => Money::round($rows->sum('profit')),
            ],
            // قسم المستعمل: the same totals for used devices only
            'used' => (function () use ($rows) {
                $u = $rows->filter(fn ($r) => ($r['product']['condition'] ?? 'new') === 'used');

                return ['count' => $u->count(), 'quantity' => round($u->sum('quantity'), 3), 'sales' => Money::round($u->sum('sales')),
                    'cost' => Money::round($u->sum('cost')), 'profit' => Money::round($u->sum('profit'))];
            })(),
        ];
    }

    /**
     * Cashier filter options for a branch (null = whole company): everyone who issued invoices there,
     * plus the branch's active users who can sell.
     */
    public function cashiers(?int $branchId): array
    {
        $this->guard->require('reports');
        $sold = SaleInvoice::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->distinct()->pluck('user_id');

        $sellers = \App\Models\User::query()->with('role')->where('is_active', true)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get()
            ->filter(fn ($u) => $u->hasPermission('sales.create'))->pluck('id');

        return \App\Models\User::query()->with('role:id,name', 'branch:id,name')->whereIn('id', $sold->merge($sellers)->unique())
            ->orderBy('name')->get()
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role?->name, 'branch' => $u->branch?->name, 'is_active' => (bool) $u->is_active])
            ->values()->all();
    }

    /** Inventory valuation at cost and at expected selling price. */
    public function capital(?int $branchId): array
    {
        $this->guard->require('reports');
        // IMEI items are valued by their own cost, the rest by branch average cost
        $rows = BranchStock::query()
            ->join('products', 'products.id', '=', 'branch_stocks.product_id')
            ->whereNull('products.deleted_at')
            ->where('branch_stocks.quantity', '>', 0)
            ->when($branchId, fn ($q) => $q->where('branch_stocks.branch_id', $branchId))
            ->groupBy('branch_stocks.branch_id')
            ->selectRaw('branch_stocks.branch_id,
                COUNT(DISTINCT branch_stocks.product_id) as products,
                SUM(branch_stocks.quantity) as units,
                SUM(CASE WHEN products.tracks_imei = 0 THEN branch_stocks.quantity * branch_stocks.avg_cost ELSE 0 END) as cost_value_regular,
                SUM(branch_stocks.quantity * COALESCE(branch_stocks.sale_price, products.sale_price)) as retail_value')
            ->get()->keyBy('branch_id');

        $imeiCost = ProductImei::query()->where('status', ProductImei::IN_STOCK)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->groupBy('branch_id')->selectRaw('branch_id, SUM(cost) as cost, COUNT(*) as devices')->get()->keyBy('branch_id');

        $usedCost = ProductImei::query()->where('product_imeis.status', ProductImei::IN_STOCK)
            ->join('products', 'products.id', '=', 'product_imeis.product_id')->where('products.condition', 'used')
            ->when($branchId, fn ($q) => $q->where('product_imeis.branch_id', $branchId))
            ->groupBy('product_imeis.branch_id')->selectRaw('product_imeis.branch_id, SUM(product_imeis.cost) as cost, COUNT(*) as devices')->get()->keyBy('branch_id');

        $branches = \App\Models\Branch::query()->when($branchId, fn ($q) => $q->whereKey($branchId))->get(['id', 'code', 'name']);

        $result = $branches->map(function ($b) use ($rows, $imeiCost, $usedCost) {
            $r = $rows->get($b->id);
            $cost = (float) ($r->cost_value_regular ?? 0) + (float) ($imeiCost->get($b->id)->cost ?? 0);
            $retail = (float) ($r->retail_value ?? 0);

            return [
                'branch' => $b->only(['id', 'code', 'name']),
                'products' => (int) ($r->products ?? 0),
                'units' => Money::round($r->units ?? 0),
                'imei_devices_in_stock' => (int) ($imeiCost->get($b->id)->devices ?? 0),
                'used_devices_in_stock' => (int) ($usedCost->get($b->id)->devices ?? 0),
                'used_value_at_cost' => Money::round($usedCost->get($b->id)->cost ?? 0),
                'value_at_cost' => Money::round($cost),
                'value_at_retail' => Money::round($retail),
                'expected_profit' => Money::round($retail - $cost),
            ];
        });

        $inTransit = ProductImei::query()->where('status', ProductImei::RESERVED_TRANSFER)->sum('cost');

        return [
            'branches' => $result->values(),
            'totals' => [
                'value_at_cost' => Money::round($result->sum('value_at_cost')),
                'value_at_retail' => Money::round($result->sum('value_at_retail')),
                'expected_profit' => Money::round($result->sum('expected_profit')),
                'imei_in_transit_cost' => Money::round($inTransit),
                'used_value_at_cost' => Money::round($result->sum('used_value_at_cost')),
                'used_devices_in_stock' => (int) $result->sum('used_devices_in_stock'),
            ],
            'receivables' => Money::round(Customer::query()->where('balance', '>', 0)->sum('balance')),
        ];
    }

    /**
     * Capital detail: every product in stock with quantity, unit cost and total
     * (IMEI devices at their own cost, other items at the branch average cost),
     * plus the same capital grouped by category and by brand.
     */
    public function capitalBreakdown(?int $branchId, ?string $search = null): array
    {
        $this->guard->require('reports');
        $stock = DB::table('branch_stocks')
            ->join('products', 'products.id', '=', 'branch_stocks.product_id')
            ->whereNull('products.deleted_at')->where('branch_stocks.quantity', '>', 0)
            ->when($branchId, fn ($q) => $q->where('branch_stocks.branch_id', $branchId))
            ->when($search, fn ($q) => $q->where(fn ($w) => $w->where('products.name', 'like', "%{$search}%")->orWhere('products.name_en', 'like', "%{$search}%")->orWhere('products.barcode', $search)))
            ->groupBy('products.id', 'products.name', 'products.name_en', 'products.barcode', 'products.tracks_imei', 'products.category_id', 'products.brand_id')
            ->selectRaw('products.id, products.name, products.name_en, products.barcode, products.tracks_imei, products.category_id, products.brand_id,
                SUM(branch_stocks.quantity) as quantity, SUM(branch_stocks.quantity * branch_stocks.avg_cost) as avg_value')
            ->get();

        $imei = ProductImei::query()->where('status', ProductImei::IN_STOCK)->whereIn('product_id', $stock->pluck('id'))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('product_id, SUM(cost) as cost')->groupBy('product_id')->pluck('cost', 'product_id');

        $categories = DB::table('categories')->get(['id', 'name', 'name_en'])->mapWithKeys(fn ($c) => [$c->id => \App\Support\Locale::pick($c->name, $c->name_en)]);
        $brands = DB::table('brands')->pluck('name', 'id');

        $products = $stock->map(function ($r) use ($imei, $categories, $brands) {
            $value = $r->tracks_imei ? (float) ($imei[$r->id] ?? 0) : (float) $r->avg_value;
            $qty = (float) $r->quantity;

            return [
                'id' => $r->id, 'name' => \App\Support\Locale::pick($r->name, $r->name_en), 'barcode' => $r->barcode, 'tracks_imei' => (bool) $r->tracks_imei,
                'category_id' => $r->category_id, 'category' => $categories[$r->category_id] ?? null,
                'brand_id' => $r->brand_id, 'brand' => $brands[$r->brand_id] ?? null,
                'quantity' => $qty, 'unit_cost' => $qty > 0 ? Money::round($value / $qty) : 0.0, 'total' => Money::round($value),
            ];
        })->sortByDesc('total')->values();

        $group = fn (string $key, string $label) => $products->groupBy(fn ($p) => $p[$key] ?? 0)->map(fn ($g) => [
            'id' => $g->first()[$key], 'name' => $g->first()[$label] ?? __('بدون'),
            'products' => $g->count(), 'quantity' => (float) $g->sum('quantity'), 'total' => Money::round($g->sum('total')),
        ])->sortByDesc('total')->values();

        return [
            'total' => Money::round($products->sum('total')),
            'quantity' => (float) $products->sum('quantity'),
            'products' => $products,
            'by_category' => $group('category_id', 'category'),
            'by_brand' => $group('brand_id', 'brand'),
        ];
    }

    /**
     * قسم الصيانة: delivered tickets (revenue = labor + parts − discount; cost = consumed parts + scrap; net profit) per technician,
     * direct spare-part sales at the POS, the damaged log and the open tickets.
     * $userId = the cashier who delivered / sold, $technicianId = the ticket's technician.
     */
    public function repairs(?string $from, ?string $to, ?int $branchId, ?int $userId = null, ?int $technicianId = null): array
    {
        $this->guard->require('reports');
        [$start, $end] = $this->range($from, $to);

        $tickets = RepairTicket::query()->where('status', RepairTicket::DELIVERED)
            ->whereBetween('delivered_at', [$start, $end])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($userId, fn ($q) => $q->where('delivered_by', $userId))
            ->when($technicianId, fn ($q) => $q->where('technician_id', $technicianId))
            ->with('invoice:id,total,subtotal,service_total,discount,cost_total,status', 'technician:id,name')->get()
            ->filter(fn ($t) => $t->invoice && $t->invoice->status === SaleInvoice::COMPLETED);

        $row = fn ($g) => [
            'tickets' => $g->count(),
            'revenue' => Money::round($g->sum(fn ($t) => $t->invoice->total)),
            'labor' => Money::round($g->sum(fn ($t) => $t->invoice->service_total)),
            'parts_sales' => Money::round($g->sum(fn ($t) => $t->invoice->subtotal - $t->invoice->service_total)),
            'discounts' => Money::round($g->sum(fn ($t) => $t->invoice->discount)),
            'cost' => Money::round($g->sum(fn ($t) => $t->invoice->cost_total)),
            'profit' => Money::round($g->sum(fn ($t) => $t->invoice->total - $t->invoice->cost_total)),
        ];
        $summary = $row($tickets);
        $summary['avg_ticket'] = $summary['tickets'] ? Money::round($summary['revenue'] / $summary['tickets']) : 0;
        $byTech = $tickets->groupBy(fn ($t) => (int) $t->technician_id)
            ->map(fn ($g, $id) => ['technician_id' => $id ?: null, 'name' => $g->first()->technician?->name] + $row($g))
            ->sortByDesc('profit')->values();

        // direct spare-part sales (POS / app invoices, not repair invoices)
        $parts = DB::table('sale_items')
            ->join('sale_invoices', 'sale_invoices.id', '=', 'sale_items.sale_invoice_id')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->where('products.is_spare_part', true)->where('sale_invoices.status', SaleInvoice::COMPLETED)->where('sale_invoices.source', '!=', 'repair')
            ->whereNull('sale_invoices.deleted_at')->whereBetween('sale_invoices.created_at', [$start, $end])
            ->when($branchId, fn ($q) => $q->where('sale_invoices.branch_id', $branchId))
            ->when($userId, fn ($q) => $q->where('sale_invoices.user_id', $userId))
            ->groupBy('sale_items.product_id', 'products.name', 'products.name_en')
            ->selectRaw('sale_items.product_id, products.name, products.name_en, SUM(sale_items.quantity) as qty, COUNT(DISTINCT sale_invoices.id) as invoices,
                SUM(CASE WHEN sale_invoices.subtotal > 0 THEN sale_items.line_total * 1.0 * sale_invoices.total / sale_invoices.subtotal ELSE sale_items.line_total END) as sales,
                SUM(sale_items.unit_cost * sale_items.quantity) as cost')
            ->get();
        $partsSummary = [
            'quantity' => round((float) $parts->sum('qty'), 3), 'sales' => Money::round($parts->sum('sales')),
            'cost' => Money::round($parts->sum('cost')), 'profit' => Money::round($parts->sum('sales') - $parts->sum('cost')),
        ];
        $topParts = $parts->sortByDesc('sales')->take(10)->map(fn ($p) => [
            'product_id' => $p->product_id, 'name' => \App\Support\Locale::pick($p->name, $p->name_en), 'quantity' => round((float) $p->qty, 3),
            'sales' => Money::round($p->sales), 'profit' => Money::round($p->sales - $p->cost),
        ])->values();

        $scraps = RepairScrap::query()->where('status', RepairScrap::APPROVED)->whereBetween('decided_at', [$start, $end])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($technicianId, fn ($q) => $q->where('technician_id', $technicianId))
            ->with('technician:id,name')->get();
        $scrapCost = fn ($g) => Money::round($g->sum(fn ($s) => $s->quantity * $s->unit_cost));

        $open = RepairTicket::query()->whereIn('status', RepairTicket::OPEN)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($technicianId, fn ($q) => $q->where('technician_id', $technicianId))
            ->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status');

        return [
            'from' => $start->toDateString(), 'to' => $end->toDateString(),
            'tickets' => $summary,
            'by_technician' => $byTech,
            'parts_sales' => $partsSummary,
            'top_parts' => $topParts,
            'scraps' => [
                'count' => $scraps->count(), 'quantity' => round((float) $scraps->sum('quantity'), 3), 'cost' => $scrapCost($scraps),
                'by_technician' => $scraps->groupBy(fn ($s) => (int) $s->technician_id)
                    ->map(fn ($g) => ['name' => $g->first()->technician?->name, 'count' => $g->count(), 'cost' => $scrapCost($g)])->values(),
            ],
            'open' => collect(RepairTicket::OPEN)->mapWithKeys(fn ($s) => [$s => (int) ($open[$s] ?? 0)]),
            'cancelled' => RepairTicket::query()->where('status', RepairTicket::CANCELLED)->whereBetween('cancelled_at', [$start, $end])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->when($technicianId, fn ($q) => $q->where('technician_id', $technicianId))->count(),
        ];
    }

    /** Totals by payment method (customer methods), deferred, and collections. */
    public function paymentMethods(?string $from, ?string $to, ?int $branchId, ?int $userId = null): array
    {
        $this->guard->require('reports');
        [$start, $end] = $this->range($from, $to);

        $base = Payment::query()->whereBetween('created_at', [$start, $end])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($userId, fn ($q) => $q->where('user_id', $userId));

        $atCounter = (clone $base)->whereNotNull('sale_invoice_id')
            ->selectRaw('method, SUM(amount) as total')->groupBy('method')->pluck('total', 'method');
        $collections = (clone $base)->whereNotNull('customer_receipt_id')
            ->selectRaw('method, SUM(amount) as total')->groupBy('method')->pluck('total', 'method');
        // repair deposits still held on open tickets (once delivered they are payments of the repair invoice)
        $deposits = (clone $base)->whereNotNull('repair_ticket_id')->whereNull('sale_invoice_id')
            ->selectRaw('method, SUM(amount) as total')->groupBy('method')->pluck('total', 'method');

        $deferred = SaleInvoice::query()->where('status', SaleInvoice::COMPLETED)
            ->whereBetween('created_at', [$start, $end])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->selectRaw('SUM(total - paid_amount + (SELECT COALESCE(SUM(amount),0) FROM receipt_allocations WHERE receipt_allocations.sale_invoice_id = sale_invoices.id)) as deferred, SUM(due_amount) as still_due')
            ->first();

        $methods = config('xpos.payment_methods');
        $fmt = fn ($c) => collect($methods)->mapWithKeys(fn ($m) => [$m => Money::round($c[$m] ?? 0)]);
        // every customer method, even without a movement; a method found in the data but no longer accepted follows them
        $stored = $atCounter->keys()->merge($collections->keys())->merge($deposits->keys());
        $rows = collect(Payment::ordered($stored->merge($methods)))->map(function ($m) use ($atCounter, $collections, $deposits) {
            $row = ['sales' => Money::round($atCounter[$m] ?? 0), 'collections' => Money::round($collections[$m] ?? 0), 'repair_deposits' => Money::round($deposits[$m] ?? 0)];

            return ['method' => $m, 'label' => Payment::label($m)] + $row + ['total' => Money::round(array_sum($row))];
        });

        return [
            'from' => $start->toDateString(), 'to' => $end->toDateString(),
            'sales_payments' => $fmt($atCounter),
            'collections' => $fmt($collections),
            'repair_deposits' => $fmt($deposits),
            'methods' => $rows,
            'total_cash' => Money::round(($atCounter['cash'] ?? 0) + ($collections['cash'] ?? 0) + ($deposits['cash'] ?? 0)),
            'total_knet' => Money::round(($atCounter['knet'] ?? 0) + ($collections['knet'] ?? 0) + ($deposits['knet'] ?? 0)),
            'deferred_sales' => Money::round($deferred->deferred ?? 0),
            'deferred_still_due' => Money::round($deferred->still_due ?? 0),
            'total_collected' => Money::round($rows->sum('total')),
        ];
    }

    public function stockMovements(?string $from, ?string $to, ?int $branchId, ?int $productId, ?string $type, int $perPage = 50)
    {
        $this->guard->require('reports');
        [$start, $end] = $this->range($from, $to);

        return StockMovement::query()
            ->with('product:id,name,name_en,barcode', 'branch:id,code,name', 'user:id,name')
            ->whereBetween('created_at', [$start, $end])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($productId, fn ($q) => $q->where('product_id', $productId))
            ->when($type, fn ($q) => $q->where('type', $type))
            ->orderByDesc('id')->paginate($perPage);
    }

    public function imeiReport(?int $branchId, ?string $status, ?int $productId): array
    {
        $this->guard->require('reports');
        $base = ProductImei::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($productId, fn ($q) => $q->where('product_id', $productId));

        return [
            'by_status' => (clone $base)->selectRaw('status, COUNT(*) as count, SUM(cost) as cost')->groupBy('status')->get(),
            'items' => (clone $base)->when($status, fn ($q) => $q->where('status', $status))
                ->with('product:id,name,name_en', 'branch:id,code,name', 'customer:id,name,phone', 'saleInvoice:id,number')
                ->orderByDesc('id')->paginate(50),
        ];
    }

    /** Quick dashboard for the manager app. */
    public function dashboard(?int $branchId): array
    {
        $this->guard->require('reports');
        $today = $this->profit(now()->toDateString(), now()->toDateString(), $branchId)['totals'];
        $month = $this->profit(now()->startOfMonth()->toDateString(), now()->toDateString(), $branchId)['totals'];

        $lowStock = BranchStock::query()
            ->join('products', 'products.id', '=', 'branch_stocks.product_id')
            ->whereColumn('branch_stocks.quantity', '<=', 'products.alert_quantity')
            ->where('products.alert_quantity', '>', 0)
            ->when($branchId, fn ($q) => $q->where('branch_stocks.branch_id', $branchId))
            ->count();

        return [
            'today' => $today,
            'month' => $month,
            'low_stock_items' => $lowStock,
            'pending_transfers_in' => DB::table('stock_transfers')->where('status', 'pending')
                ->when($branchId, fn ($q) => $q->where('to_branch_id', $branchId))->count(),
            'customers_with_debt' => Customer::query()->where('balance', '>', 0)->count(),
            'total_receivables' => Money::round(Customer::query()->where('balance', '>', 0)->sum('balance')),
        ];
    }
}
