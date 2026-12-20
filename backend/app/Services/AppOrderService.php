<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\AppOrder;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\User;
use App\Services\License\LicenseGuard;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Orders coming from the store app.
 *   pending  : quantities (reserved_quantity) and IMEIs (status "reserved") are held for the order
 *   accepted : reservation released and turned into a real sale invoice (source = app)
 *   rejected : reservation released, nothing sold
 * Idempotent on uuid: the app may resend the same order safely.
 */
class AppOrderService
{
    public function __construct(
        protected LicenseGuard $guard,
        protected SaleService $sales,
        protected ImeiService $imeis,
        protected InventoryService $inventory,
        protected NumberGenerator $numbers,
        protected ActivityLogger $logger,
    ) {}

    /** $data = [uuid, branch_id, customer_id?, customer_name?, customer_phone?, order_type, delivery_address?, notes?, items: [{product_id, quantity?, imeis?}]] */
    public function create(array $data, User $user): AppOrder
    {
        $this->guard->require('sales');

        return DB::transaction(function () use ($data, $user) {
            if ($existing = AppOrder::query()->where('uuid', $data['uuid'])->first()) {
                if ((int) $existing->branch_id !== (int) $data['branch_id']) {
                    throw new BusinessException(__('المعرّف مستخدم لطلب آخر'), 'idempotency_conflict', 409);
                }

                return $existing;
            }

            $branch = Branch::query()->where('is_active', true)->find($data['branch_id'])
                ?? throw new BusinessException(__('الفرع موقوف أو غير موجود'), 'branch_inactive', 409);
            $order = AppOrder::create([
                'number' => $this->numbers->next('APP', $branch), 'uuid' => $data['uuid'], 'branch_id' => $branch->id,
                'customer_id' => $data['customer_id'] ?? null, 'customer_name' => $data['customer_name'] ?? null,
                'customer_phone' => $data['customer_phone'] ?? null, 'order_type' => $data['order_type'] ?? 'delivery',
                'delivery_address' => $data['delivery_address'] ?? null, 'notes' => $data['notes'] ?? null, 'items' => [],
            ]);

            $items = [];
            $total = 0.0;
            foreach ($data['items'] as $idx => $row) {
                $product = Product::find($row['product_id']) ?? throw new BusinessException(__('منتج غير موجود'), 'product_not_found', 404, ['item' => $idx]);
                if (! $product->is_active) {
                    throw new BusinessException(__('المنتج :name غير مفعل', ['name' => $product->name]), 'product_inactive', 409, ['item' => $idx]);
                }
                $price = (float) (BranchStock::query()->where('branch_id', $branch->id)->where('product_id', $product->id)->value('sale_price') ?? $product->sale_price);

                if ($product->tracks_imei) {
                    $rows = $this->imeis->lockAvailable($product->id, $branch->id, $row['imeis'] ?? []);
                    if ($rows->isEmpty()) {
                        throw new BusinessException(__('حدد IMEI للمنتج :name', ['name' => $product->name]), 'imei_required', 422, ['item' => $idx]);
                    }
                    foreach ($rows as $imei) {
                        $imei->update(['status' => ProductImei::RESERVED_APP, 'app_order_id' => $order->id]);
                        $this->imeis->log($imei, 'reserved_app', $order, $user);
                    }
                    $qty = $rows->count();
                    $codes = $rows->pluck('imei')->all();
                } else {
                    $qty = (float) ($row['quantity'] ?? 1);
                    if ($qty <= 0) {
                        throw new BusinessException(__('الكمية يجب أن تكون أكبر من صفر'), 'invalid_quantity', 422, ['item' => $idx]);
                    }
                    $stock = $this->inventory->lockStock($branch->id, $product->id);
                    $available = (float) $stock->quantity - (float) $stock->reserved_quantity;
                    if ($available + 0.0005 < $qty) {
                        throw new BusinessException(__('الكمية غير كافية للمنتج :name (المتاح :available)', ['name' => $product->name, 'available' => $available]), 'insufficient_stock', 409, ['item' => $idx]);
                    }
                    $stock->reserved_quantity = Money::round((float) $stock->reserved_quantity + $qty);
                    $stock->save();
                    $codes = [];
                }
                $items[] = ['product_id' => $product->id, 'name' => $product->name, 'quantity' => $qty, 'unit_price' => Money::round($price), 'imeis' => $codes];
                $total += $qty * $price;
            }

            $order->update(['items' => $items, 'total' => Money::round($total)]);
            $this->logger->log('app_order.created', $order, ['total' => $order->total]);

            return $order;
        });
    }

    /** Accept: release the reservation and issue the sale invoice in one transaction. */
    public function accept(AppOrder $order, array $payments, User $user): AppOrder
    {
        $this->guard->require('sales');

        return DB::transaction(function () use ($order, $payments, $user) {
            $order = $this->lockPending($order);
            $this->release($order, $user, 'accepted');

            $result = $this->sales->checkout([
                'branch_id' => $order->branch_id,
                'customer_id' => $order->customer_id,
                'order_type' => $order->order_type === 'pickup' ? 'pickup' : 'delivery',
                'delivery_address' => $order->delivery_address ?: ($order->order_type === 'delivery' ? '—' : null),
                'source' => 'app',
                'system_prices' => true,
                'notes' => trim(($order->notes ?? '').' '.$order->number),
                'send_whatsapp' => false,
                'items' => array_map(fn ($i) => [
                    'product_id' => $i['product_id'], 'quantity' => $i['quantity'], 'unit_price' => $i['unit_price'], 'imeis' => $i['imeis'] ?: null,
                ], $order->items),
                'payments' => $payments,
            ], $user);

            $order->update([
                'status' => AppOrder::ACCEPTED, 'sale_invoice_id' => $result['invoice']->id,
                'decided_by' => $user->id, 'decided_at' => now(),
            ]);
            $this->logger->change('app_order.accepted', $order, ['status' => AppOrder::PENDING], ['status' => AppOrder::ACCEPTED, 'invoice' => $result['invoice']->number]);

            return $order->load('invoice:id,number,total,paid_amount,due_amount');
        });
    }

    public function reject(AppOrder $order, string $reason, User $user): AppOrder
    {
        $this->guard->require('sales');

        return DB::transaction(function () use ($order, $reason, $user) {
            $order = $this->lockPending($order);
            $this->release($order, $user, 'rejected');
            $order->update(['status' => AppOrder::REJECTED, 'reject_reason' => $reason, 'decided_by' => $user->id, 'decided_at' => now()]);
            $this->logger->change('app_order.rejected', $order, ['status' => AppOrder::PENDING], ['status' => AppOrder::REJECTED], ['reason' => $reason]);

            return $order;
        });
    }

    protected function lockPending(AppOrder $order): AppOrder
    {
        $order = AppOrder::query()->lockForUpdate()->findOrFail($order->id);
        if ($order->status !== AppOrder::PENDING) {
            throw new BusinessException(__('تمت معالجة هذا الطلب مسبقاً'), 'order_processed', 409);
        }

        return $order;
    }

    /** Gives reserved quantities and IMEIs back to sellable stock. */
    protected function release(AppOrder $order, User $user, string $why): void
    {
        foreach ($order->items as $item) {
            if (! empty($item['imeis'])) {
                $rows = ProductImei::query()->where('app_order_id', $order->id)->whereIn('imei', $item['imeis'])->lockForUpdate()->get();
                foreach ($rows as $imei) {
                    if ($imei->status === ProductImei::RESERVED_APP) {
                        $imei->update(['status' => ProductImei::IN_STOCK, 'app_order_id' => null]);
                        $this->imeis->log($imei, 'reservation_'.$why, $order, $user);
                    }
                }
            } else {
                $stock = $this->inventory->lockStock($order->branch_id, (int) $item['product_id']);
                $stock->reserved_quantity = Money::round(max((float) $stock->reserved_quantity - (float) $item['quantity'], 0));
                $stock->save();
            }
        }
    }
}
