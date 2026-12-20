<?php

namespace App\Services;

use App\Models\AppOrder;
use App\Models\BranchStock;
use App\Models\CashSession;
use App\Models\PurchaseInvoice;
use App\Models\StockTransfer;
use App\Models\User;
use App\Services\License\LicenseGuard;

/**
 * Live notification feed computed from the data (nothing to store, nothing to get out of sync).
 * Each type shows only with its permission and only for the user's branches.
 */
class NotificationService
{
    public const DUE_SOON_DAYS = 3;
    public const ALERT_DAYS = 3;

    public function __construct(protected LicenseGuard $guard) {}

    public function feed(User $user, ?int $branchId): array
    {
        $this->guard->require('reports');
        $branches = $branchId ? [$branchId] : ($user->hasAllBranches() ? null : $user->branchIds());
        $scope = fn ($q, string $col = 'branch_id') => $branches ? $q->whereIn($col, $branches) : $q;
        $items = [];
        $counts = ['low_stock' => 0, 'supplier_due' => 0, 'transfers' => 0, 'app_orders' => 0, 'shifts' => 0, 'alerts' => 0];

        if ($user->hasPermission('inventory.view') || $user->hasPermission('products.view')) {
            $low = $scope(BranchStock::query(), 'branch_stocks.branch_id')
                ->join('products', 'products.id', '=', 'branch_stocks.product_id')
                ->where('products.is_active', true)->whereNull('products.deleted_at')
                ->where('products.alert_quantity', '>', 0)
                ->whereRaw('(branch_stocks.quantity - branch_stocks.reserved_quantity) <= products.alert_quantity')
                ->with('branch:id,name')
                ->orderBy('branch_stocks.quantity')
                ->get(['branch_stocks.*', 'products.name as product_name', 'products.name_en as product_name_en', 'products.alert_quantity']);
            $counts['low_stock'] = $low->count();
            foreach ($low->take(15) as $s) {
                $qty = (float) $s->quantity - (float) $s->reserved_quantity;
                $items[] = [
                    'key' => "low:{$s->branch_id}:{$s->product_id}:".(int) $qty, 'type' => 'low_stock',
                    'severity' => $qty <= 0 ? 'danger' : 'warning',
                    'title' => $qty <= 0 ? __('نفد: :product_name', ['product_name' => \App\Support\Locale::pick($s->product_name, $s->product_name_en)]) : __('مخزون منخفض: :product_name', ['product_name' => \App\Support\Locale::pick($s->product_name, $s->product_name_en)]),
                    'body' => __('المتوفر :qty — حد التنبيه :alert', ['qty' => $qty, 'alert' => (float) $s->alert_quantity]).' · '.$s->branch?->name,
                    'link' => '/products?search='.urlencode($s->product_name), 'at' => $s->updated_at,
                ];
            }
        }

        if ($user->hasPermission('purchases.view')) {
            $due = $scope(PurchaseInvoice::query())->where('status', PurchaseInvoice::POSTED)
                ->where('due_amount', '>', 0)->whereNotNull('due_date')
                ->whereDate('due_date', '<=', now()->addDays(self::DUE_SOON_DAYS)->toDateString())
                ->with('supplier:id,name')->orderBy('due_date')->get();
            $counts['supplier_due'] = $due->count();
            foreach ($due->take(15) as $inv) {
                $late = $inv->due_date->isPast() && ! $inv->due_date->isToday();
                $items[] = [
                    'key' => "due:{$inv->id}:".($late ? 'late' : 'soon'), 'type' => 'supplier_due', 'severity' => $late ? 'danger' : 'warning',
                    'title' => __($late ? 'فاتورة مورد متأخرة: :number' : 'فاتورة مورد مستحقة قريباً: :number', ['number' => $inv->number]),
                    'body' => ($inv->supplier?->name ?? '').' · '.__('المتبقي :amount', ['amount' => number_format((float) $inv->due_amount, 3)]).' · '.__('الاستحقاق :date', ['date' => $inv->due_date->toDateString()]),
                    'link' => "/suppliers/{$inv->supplier_id}", 'at' => $inv->due_date,
                ];
            }
        }

        if ($user->hasPermission('transfers.process') || $user->hasPermission('transfers.view')) {
            $transfers = $scope(StockTransfer::query(), 'to_branch_id')->where('status', StockTransfer::PENDING)
                ->with('fromBranch:id,name', 'toBranch:id,name')->latest('id')->get();
            $counts['transfers'] = $transfers->count();
            foreach ($transfers->take(15) as $t) {
                $items[] = [
                    'key' => "trf:{$t->id}", 'type' => 'transfers', 'severity' => 'info',
                    'title' => __('نقل بانتظار الاستلام: :number', ['number' => $t->number]),
                    'body' => ($t->fromBranch?->name ?? '').' ← '.($t->toBranch?->name ?? ''),
                    'link' => '/branches', 'at' => $t->created_at,
                ];
            }
        }

        if ($user->hasPermission('orders.manage')) {
            $orders = $scope(AppOrder::query())->where('status', AppOrder::PENDING)->latest('id')->get();
            $counts['app_orders'] = $orders->count();
            foreach ($orders->take(15) as $o) {
                $items[] = [
                    'key' => "app:{$o->id}", 'type' => 'app_orders', 'severity' => 'info',
                    'title' => __('طلب تطبيق جديد: :number', ['number' => $o->number]),
                    'body' => trim(($o->customer_name ?? '').' '.($o->customer_phone ?? '')).' · '.number_format((float) $o->total, 3),
                    'link' => '/app-orders', 'at' => $o->created_at,
                ];
            }
        }

        if ($user->hasPermission('cash.review')) {
            $shifts = $scope(CashSession::query())->where('status', CashSession::CLOSED)->whereNull('reviewed_at')
                ->where('difference', '!=', 0)->with('user:id,name')->latest('id')->get();
            $counts['shifts'] = $shifts->count();
            foreach ($shifts->take(10) as $s) {
                $items[] = [
                    'key' => "shift:{$s->id}", 'type' => 'shifts', 'severity' => (float) $s->difference < 0 ? 'danger' : 'warning',
                    'title' => __((float) $s->difference < 0 ? 'عجز في وردية :name' : 'زيادة في وردية :name', ['name' => $s->user?->name ?? '']),
                    'body' => __('الفرق :amount · بانتظار مراجعة المدير', ['amount' => number_format((float) $s->difference, 3)]),
                    'link' => '/shifts', 'at' => $s->closed_at,
                ];
            }
        }

        // Stored manager alerts (last days): cost changes → who sees costs; anti-fraud → audit / shift reviewers
        $types = array_merge(
            $user->hasPermission('products.view_cost') ? ['cost_change'] : [],
            $user->hasPermission('audit.view') || $user->hasPermission('cash.review') ? ['fraud_cart_removals', 'fraud_voids', 'manager_override', 'no_sale_drawer'] : [],
        );
        if ($types) {
            $alerts = $scope(\App\Models\Alert::query())->whereIn('type', $types)
                ->where('created_at', '>=', now()->subDays(self::ALERT_DAYS))->with('branch:id,name')->latest('id')->limit(30)->get();
            $counts['alerts'] = $alerts->count();
            foreach ($alerts as $a) {
                $items[] = [
                    'key' => "alert:{$a->id}", 'type' => $a->type, 'severity' => in_array($a->severity, ['danger', 'warning', 'info'], true) ? $a->severity : 'warning',
                    'title' => $a->title, 'body' => trim(($a->body ?? '').($a->branch ? ' · '.$a->branch->name : '')),
                    'link' => $a->link ?? '/audit', 'at' => $a->created_at,
                ];
            }
        }

        $rank = ['danger' => 0, 'warning' => 1, 'info' => 2];
        usort($items, fn ($a, $b) => [$rank[$a['severity']], -strtotime((string) $a['at'])] <=> [$rank[$b['severity']], -strtotime((string) $b['at'])]);

        return ['total' => array_sum($counts), 'counts' => $counts, 'items' => $items];
    }
}
