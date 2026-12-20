<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\CustomerReceipt;
use App\Models\ProductImei;
use App\Models\SaleInvoice;
use App\Models\SaleItem;
use App\Services\License\LicenseGuard;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Read-only customer views: list filters + KPIs, profile, products, devices (IMEI), returns.
 * Every entry point passes the License Guard; nothing here writes data.
 */
class CustomerProfileService
{
    public function __construct(protected LicenseGuard $guard) {}

    /** Filtered list query: search (name/phone/phone_alt/email/civil id) + tab. */
    public function query(Request $request, bool $withTab = true): Builder
    {
        $this->guard->require('customers');
        $search = trim((string) $request->input('search', ''));

        return Customer::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")
                ->orWhere('phone_alt', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhere('civil_id', $search)))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->branch_id))
            ->when($request->filled('min_balance'), fn ($q) => $q->where('balance', '>=', (float) $request->min_balance))
            ->when($withTab, fn ($q) => $this->tab($q, (string) $request->input('debt', '')));
    }

    protected function tab(Builder $q, string $tab): Builder
    {
        return match ($tab) {
            'with_debt' => $q->withDebt(),
            'settled' => $q->settled(),
            'overdue' => $q->whereIn('id', $this->overdueIds()),
            'with_imei' => $q->whereIn('id', $this->deviceOwnerIds()),
            default => $q,
        };
    }

    /** Customers with a completed invoice still due after `xpos.overdue_days`. */
    protected function overdueIds()
    {
        return SaleInvoice::query()->select('customer_id')->whereNotNull('customer_id')
            ->where('status', SaleInvoice::COMPLETED)->where('due_amount', '>', 0)
            ->where('created_at', '<', now()->subDays(config('xpos.overdue_days')));
    }

    /** Customers who bought at least one IMEI / serial device. */
    protected function deviceOwnerIds()
    {
        return SaleInvoice::query()->select('sale_invoices.customer_id')->whereNotNull('sale_invoices.customer_id')
            ->join('sale_items', 'sale_items.sale_invoice_id', '=', 'sale_invoices.id')
            ->whereNotNull('sale_items.product_imei_id');
    }

    /** List rows with last purchase date and invoice count. */
    public function list(Request $request): Builder
    {
        $this->guard->require('customers');

        return $this->query($request)
            ->with('branch:id,code,name')
            ->withMax(['saleInvoices as last_purchase_at' => fn ($q) => $q->where('status', SaleInvoice::COMPLETED)], 'created_at')
            ->withCount(['saleInvoices as invoices_count' => fn ($q) => $q->where('status', SaleInvoice::COMPLETED)])
            ->when($request->sort === 'balance_desc', fn ($q) => $q->orderByDesc('balance'),
                fn ($q) => $request->sort === 'recent' ? $q->orderByDesc('last_purchase_at') : $q->orderBy('name'));
    }

    /** KPI strip + tab counts (search applied, tab ignored). */
    public function summary(Request $request): array
    {
        $this->guard->require('customers');
        $base = fn () => $this->query($request, false);

        return [
            'total' => $base()->count(),
            'with_debt' => $base()->withDebt()->count(),
            'settled' => $base()->settled()->count(),
            'with_imei' => $base()->whereIn('id', $this->deviceOwnerIds())->count(),
            'overdue' => $base()->whereIn('id', $this->overdueIds())->count(),
            'total_due' => Money::round((float) $base()->withDebt()->sum('balance')),
            'overdue_days' => (int) config('xpos.overdue_days'),
        ];
    }

    /** Full profile card. */
    public function profile(Customer $customer): array
    {
        $this->guard->require('customers');
        $invoices = $customer->saleInvoices();

        return [
            'customer' => $customer->load('branch:id,code,name'),
            'stats' => [
                'invoices' => (clone $invoices)->where('status', SaleInvoice::COMPLETED)->count(),
                'total_purchases' => Money::round((float) (clone $invoices)->where('status', SaleInvoice::COMPLETED)->sum('total')),
                'total_paid' => Money::round((float) (clone $invoices)->where('status', SaleInvoice::COMPLETED)->sum('paid_amount')),
                'open_invoices' => (clone $invoices)->where('status', SaleInvoice::COMPLETED)->where('due_amount', '>', 0)->count(),
                'returns' => (clone $invoices)->where('status', SaleInvoice::VOIDED)->count(),
                'total_returns' => Money::round((float) (clone $invoices)->where('status', SaleInvoice::VOIDED)->sum('total')),
                'receipts_total' => Money::round((float) CustomerReceipt::query()->where('customer_id', $customer->id)->sum('amount')),
                'devices' => SaleItem::query()->whereNotNull('product_imei_id')
                    ->whereHas('invoice', fn ($q) => $q->where('customer_id', $customer->id)->where('status', SaleInvoice::COMPLETED))->count(),
                'last_purchase_at' => (clone $invoices)->where('status', SaleInvoice::COMPLETED)->max('created_at'),
                'overdue' => (clone $invoices)->where('status', SaleInvoice::COMPLETED)->where('due_amount', '>', 0)
                    ->where('created_at', '<', now()->subDays(config('xpos.overdue_days')))->exists(),
                'balance' => (float) $customer->balance,
            ],
        ];
    }

    /** Products bought (completed invoices), grouped. */
    public function products(Customer $customer): array
    {
        $this->guard->require('customers');

        return SaleItem::query()
            ->join('sale_invoices', 'sale_invoices.id', '=', 'sale_items.sale_invoice_id')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->where('sale_invoices.customer_id', $customer->id)
            ->where('sale_invoices.status', SaleInvoice::COMPLETED)
            ->groupBy('sale_items.product_id', 'products.name', 'products.name_en')
            ->orderByDesc(DB::raw('MAX(sale_invoices.created_at)'))
            ->get([
                'sale_items.product_id', 'products.name', 'products.name_en',
                DB::raw('SUM(sale_items.quantity) as quantity'),
                DB::raw('SUM(sale_items.line_total) as total'),
                DB::raw('COUNT(DISTINCT sale_invoices.id) as invoices'),
                DB::raw('MAX(sale_invoices.created_at) as last_bought_at'),
            ])
            ->map(fn ($r) => [
                'product_id' => (int) $r->product_id, 'name' => \App\Support\Locale::pick($r->name, $r->name_en),
                'quantity' => (float) $r->quantity, 'total' => Money::round((float) $r->total),
                'invoices' => (int) $r->invoices, 'last_bought_at' => $r->last_bought_at,
            ])->all();
    }

    /**
     * Devices with IMEI / serial sold to the customer (incl. returned ones).
     * status: sold (still with the customer) | returned (invoice voided).
     */
    public function devices(Customer $customer): array
    {
        $this->guard->require('customers');

        return SaleItem::query()->whereNotNull('product_imei_id')
            ->whereHas('invoice', fn ($q) => $q->where('customer_id', $customer->id))
            ->with('product:id,name,name_en,warranty_period,warranty_unit,warranty_type', 'imei:id,imei,imei2,serial,status,customer_id', 'invoice:id,number,status,created_at,voided_at,branch_id', 'invoice.branch:id,code,name')
            ->orderByDesc('id')->get()
            ->map(function (SaleItem $item) use ($customer) {
                $voided = $item->invoice->status === SaleInvoice::VOIDED;

                return [
                    'id' => $item->id,
                    'product' => $item->product?->name,
                    'imei' => $item->imei?->imei,
                    'imei2' => $item->imei?->imei2,
                    'serial' => $item->imei?->serial,
                    'invoice' => ['id' => $item->invoice->id, 'number' => $item->invoice->number, 'branch' => $item->invoice->branch?->name],
                    'unit_price' => (float) $item->unit_price,
                    'sold_at' => $item->invoice->created_at,
                    'returned_at' => $voided ? $item->invoice->voided_at : null,
                    'warranty_until' => $voided ? null : $item->product?->warrantyUntil($item->invoice->created_at)?->toDateString(),
                    'warranty_type' => $item->product?->warranty_type,
                    'status' => $voided ? 'returned'
                        : ($item->imei && $item->imei->status === ProductImei::SOLD && (int) $item->imei->customer_id === $customer->id ? 'sold' : (string) $item->imei?->status),
                ];
            })->all();
    }

    /**
     * Returns = voided invoices of the customer (full return: stock, IMEIs, money reversed).
     * refunded: money given back at the counter; debt_cleared: reduced from the customer balance.
     */
    public function returns(Customer $customer): array
    {
        $this->guard->require('customers');

        return $customer->saleInvoices()->where('status', SaleInvoice::VOIDED)
            ->with('branch:id,code,name', 'voidedBy:id,name', 'items.product:id,name,name_en', 'items.imei:id,imei,serial')
            ->orderByDesc('voided_at')->get()
            ->map(function (SaleInvoice $inv) use ($customer) {
                // the void credits the customer with (total - money refunded at the counter)
                $cleared = Money::round((float) CustomerLedgerEntry::query()->where('customer_id', $customer->id)
                    ->where('type', 'sale_void')->where('reference_type', $inv->getMorphClass())->where('reference_id', $inv->id)->sum('credit'));
                $refunded = Money::round(max((float) $inv->total - $cleared, 0));

                return [
                    'id' => $inv->id,
                    'number' => $inv->number,
                    'return_number' => 'RET-'.$inv->number,
                    'branch' => $inv->branch?->name,
                    'sold_at' => $inv->created_at,
                    'returned_at' => $inv->voided_at,
                    'reason' => $inv->void_reason,
                    'by' => $inv->voidedBy?->name,
                    'total' => (float) $inv->total,
                    'refunded' => $refunded,
                    'debt_cleared' => $cleared,
                    'items' => $inv->items->map(fn ($i) => [
                        'product' => $i->product?->name, 'quantity' => (float) $i->quantity,
                        'imei' => $i->imei?->imei ?? $i->imei?->serial, 'serial' => $i->imei?->serial, 'line_total' => (float) $i->line_total,
                    ]),
                ];
            })->all();
    }
}
