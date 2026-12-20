<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\BranchStock;
use App\Models\HeldOrder;
use App\Models\Product;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Parked POS orders (Hold), shared by every device of the branch.
 * Nothing is ever deleted: resume / cancel only move the status. No stock is reserved by a hold.
 */
class HeldOrderService
{
    public function __construct(
        protected \App\Services\License\LicenseGuard $guard,
        protected CashSessionService $cash,
    ) {}

    /** Idempotent on uuid: re-sending an offline hold returns the stored one. */
    public function hold(array $data, User $user, int $branchId): HeldOrder
    {
        $this->guard->require('sales');

        return DB::transaction(function () use ($data, $user, $branchId) {
            if ($existing = HeldOrder::query()->where('uuid', $data['uuid'])->first()) {
                if ((int) $existing->branch_id !== $branchId) {
                    throw new BusinessException(__('المعرّف مستخدم لطلب آخر'), 'hold_conflict', 409);
                }

                return $existing;
            }

            $items = collect($data['items'])->map(fn ($i) => [
                'product_id' => (int) $i['product_id'],
                'quantity' => (float) ($i['quantity'] ?? count($i['imeis'] ?? []) ?: 1),
                'imeis' => array_values($i['imeis'] ?? []),
            ])->all();

            $prices = BranchStock::query()->where('branch_id', $branchId)->whereIn('product_id', array_column($items, 'product_id'))->pluck('sale_price', 'product_id');
            $list = Product::query()->whereIn('id', array_column($items, 'product_id'))->pluck('sale_price', 'id');
            $gross = array_sum(array_map(fn ($i) => $i['quantity'] * (float) ($prices[$i['product_id']] ?? $list[$i['product_id']] ?? 0), $items));
            $discount = Money::round($data['discount'] ?? 0);

            return HeldOrder::create([
                'uuid' => $data['uuid'],
                'branch_id' => $branchId,
                'user_id' => $user->id,
                'cash_session_id' => $this->cash->current($user, $branchId)?->id,
                'customer_id' => $data['customer_id'] ?? null,
                'order_type' => $data['order_type'] ?? 'in_store',
                'delivery_address' => $data['delivery_address'] ?? null,
                'discount' => $discount,
                'items' => $items,
                'total' => Money::round(max($gross - $discount, 0)),
                'note' => $data['note'] ?? null,
                // Device time (ISO, any offset) → app timezone; never in the future
                'held_at' => isset($data['held_at'])
                    ? \Illuminate\Support\Carbon::parse($data['held_at'])->setTimezone(config('app.timezone'))->min(now())
                    : now(),
            ]);
        });
    }

    /** Takes the order off the shelf (once): two devices cannot resume the same hold. */
    public function resume(HeldOrder $order, User $user): HeldOrder
    {
        $this->guard->require('sales');

        return $this->transition($order, $user, HeldOrder::RESUMED, 'resumed');
    }

    /** "Delete" = cancel: kept for audit, hidden from the list. */
    public function cancel(HeldOrder $order, User $user): HeldOrder
    {
        $this->guard->require('sales');

        return $this->transition($order, $user, HeldOrder::CANCELLED, 'cancelled');
    }

    protected function transition(HeldOrder $order, User $user, string $status, string $prefix): HeldOrder
    {
        return DB::transaction(function () use ($order, $user, $status, $prefix) {
            $order = HeldOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->status !== HeldOrder::HELD) {
                throw new BusinessException($order->status === HeldOrder::RESUMED
                    ? __('تم استرجاع هذا الطلب من جهاز آخر') : __('تم إلغاء هذا الطلب'), 'hold_unavailable', 409);
            }
            $order->update(['status' => $status, "{$prefix}_by" => $user->id, "{$prefix}_at" => now()]);

            return $order;
        });
    }
}
