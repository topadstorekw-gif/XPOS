<?php

namespace App\Services;

use App\Models\CashSession;
use App\Models\Payment;
use App\Models\RepairTicket;
use App\Models\SaleInvoice;
use App\Models\SaleReturn;
use App\Models\Stocktake;
use App\Models\User;
use App\Services\License\LicenseGuard;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * The home screen in one answer: today's sales (only with reports.sales), the user's shift, and what needs attention.
 * Every block follows the user's permissions and branches; nothing here is stored.
 */
class HomeService
{
    public function __construct(protected LicenseGuard $guard, protected NotificationService $notifications) {}

    /** @param int|null $branchId null = whole company (the controller only allows it for all-branch users) */
    public function summary(User $user, ?int $branchId): array
    {
        $this->guard->require('reports');

        return [
            'date' => now()->toDateString(),
            'today' => $user->hasPermission('reports.sales') ? $this->today($branchId) : null,
            'shift' => $user->hasPermission('cash.open_close') ? $this->shift($user) : null,
            'attention' => $this->attention($user, $branchId),
        ];
    }

    /** Net sales now against yesterday at the same time, sales by hour, and how the customers paid. */
    protected function today(?int $branchId): array
    {
        $now = now();
        $day = $now->copy()->startOfDay();
        $yesterday = $day->copy()->subDay();

        $sold = $this->hours($day, $now, $branchId);
        $before = $this->hours($yesterday, $day->copy()->subSecond(), $branchId);
        $yesterdaySoFar = $this->net($yesterday, $now->copy()->subDay(), $branchId);
        $net = $this->net($day, $now, $branchId);

        $methods = Payment::query()->whereNotNull('sale_invoice_id')->whereBetween('created_at', [$day, $now])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('method, SUM(amount) as total')->groupBy('method')->pluck('total', 'method');

        // the hours to draw: the busy ones of both days, at least 10:00 → 21:00
        $busy = array_keys(array_filter($sold) + array_filter($before));
        $from = min([10, $now->hour, ...$busy]);
        $to = max([21, $now->hour, ...$busy]);

        return [
            'net_sales' => $net['net'],
            'returns' => $net['returns'],
            'invoices' => $net['invoices'],
            'yesterday_same_time' => $yesterdaySoFar['net'],
            'hour' => $now->hour,
            'hours' => array_map(fn (int $h) => ['hour' => $h, 'today' => Money::round($sold[$h] ?? 0), 'yesterday' => Money::round($before[$h] ?? 0)], range($from, $to)),
            'methods' => collect(Payment::ordered($methods->keys()))
                ->map(fn ($m) => ['method' => $m, 'label' => Payment::label($m), 'total' => Money::round($methods[$m])])
                ->filter(fn ($r) => $r['total'] > 0)->values(),
        ];
    }

    /** @return array{net: float, returns: float, invoices: int} */
    protected function net(Carbon $from, Carbon $to, ?int $branchId): array
    {
        $sales = SaleInvoice::query()->where('status', SaleInvoice::COMPLETED)->whereBetween('created_at', [$from, $to])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('COUNT(*) as invoices, COALESCE(SUM(total), 0) as total')->toBase()->first();
        $returns = (float) SaleReturn::query()->whereBetween('created_at', [$from, $to])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->sum('total');

        return ['net' => Money::round((float) $sales->total - $returns), 'returns' => Money::round($returns), 'invoices' => (int) $sales->invoices];
    }

    /** Invoice totals by hour of the day (grouped here, so it is the same on MySQL, MariaDB and SQLite). */
    protected function hours(Carbon $from, Carbon $to, ?int $branchId): array
    {
        $hours = [];
        $rows = SaleInvoice::query()->where('status', SaleInvoice::COMPLETED)->whereBetween('created_at', [$from, $to])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->toBase()->get(['total', 'created_at']);
        foreach ($rows as $r) {
            $h = (int) substr((string) $r->created_at, 11, 2);
            $hours[$h] = ($hours[$h] ?? 0) + (float) $r->total;
        }

        return $hours;
    }

    protected function shift(User $user): array
    {
        $open = CashSession::query()->where('user_id', $user->id)->where('status', CashSession::OPEN)->latest('id')->first();

        return ['open' => (bool) $open, 'opened_at' => $open?->opened_at];
    }

    /** One line per kind of work waiting: ready repairs, stocktakes to approve, then the notification feed grouped by type. */
    protected function attention(User $user, ?int $branchId): array
    {
        $branches = $branchId ? [$branchId] : null;
        $scope = fn ($q) => $branches ? $q->whereIn('branch_id', $branches) : $q;
        $rows = [];
        $add = function (string $icon, int $count, string $severity, string $title, ?string $body, string $link) use (&$rows) {
            if ($count > 0) {
                $rows[] = ['key' => $icon.':'.$link, 'icon' => $icon, 'count' => $count, 'severity' => $severity, 'title' => $title, 'body' => $body, 'link' => $link];
            }
        };

        if ($user->hasPermission('repairs.view')) {
            $ready = $scope(RepairTicket::query())->where('status', RepairTicket::READY)->oldest('updated_at')->get(['id', 'number', 'updated_at']);
            $add('repairs', $ready->count(), 'info', __('أجهزة صيانة جاهزة للتسليم: :count', ['count' => $ready->count()]),
                $ready->first() ? __('أقدمها :number جاهز :since', ['number' => $ready->first()->number, 'since' => $ready->first()->updated_at->diffForHumans()]) : null, '/repairs');
        }
        if ($user->hasPermission('stocktake.approve')) {
            $waiting = $scope(Stocktake::query())->where('status', Stocktake::SUBMITTED)->latest('id')->get(['id', 'number']);
            $add('stocktake', $waiting->count(), 'warning', __('جرد بانتظار اعتمادك: :count', ['count' => $waiting->count()]),
                $waiting->first()?->number, $waiting->count() === 1 ? '/stocktakes/'.$waiting->first()->id : '/stocktakes');
        }

        $feed = $this->notifications->feed($user, $branchId);
        $items = collect($feed['items']);
        $titles = [
            'low_stock' => ['products', __('منتجات تحتاج إعادة طلب: :count', ['count' => $feed['counts']['low_stock']]), '/products?stock=low'],
            'supplier_due' => ['suppliers', __('فواتير موردين مستحقة: :count', ['count' => $feed['counts']['supplier_due']]), '/suppliers'],
            'transfers' => ['branches', __('نقل مخزون بانتظار الاستلام: :count', ['count' => $feed['counts']['transfers']]), '/branches'],
            'app_orders' => ['orders', __('طلبات تطبيق جديدة: :count', ['count' => $feed['counts']['app_orders']]), '/app-orders'],
            'shifts' => ['shifts', __('ورديات فيها فرق بانتظار المراجعة: :count', ['count' => $feed['counts']['shifts']]), '/shifts'],
        ];
        foreach ($titles as $type => [$icon, $title, $link]) {
            $first = $items->firstWhere('type', $type);
            $add($icon, $feed['counts'][$type], $first['severity'] ?? 'warning', $title, $first['title'] ?? null, $feed['counts'][$type] === 1 ? ($first['link'] ?? $link) : $link);
        }
        $alerts = $items->filter(fn ($i) => str_starts_with($i['key'], 'alert:'));
        $add('audit', $feed['counts']['alerts'], $alerts->first()['severity'] ?? 'warning', __('تنبيهات رقابية: :count', ['count' => $feed['counts']['alerts']]),
            $alerts->first()['title'] ?? null, $alerts->first()['link'] ?? '/audit');

        $rank = ['danger' => 0, 'warning' => 1, 'info' => 2];
        usort($rows, fn ($a, $b) => $rank[$a['severity']] <=> $rank[$b['severity']]);

        return $rows;
    }
}
