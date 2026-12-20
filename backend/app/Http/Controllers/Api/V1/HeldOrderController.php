<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\HeldOrder;
use App\Models\Product;
use App\Models\SaleInvoice;
use App\Services\HeldOrderService;
use Illuminate\Http\Request;

/** Parked POS orders shared across the devices of a branch. */
class HeldOrderController extends Controller
{
    public function __construct(protected HeldOrderService $service) {}

    /** GET /held-orders?branch_id=&cash_session_id= — open holds of the branch (newest first) */
    public function index(Request $request)
    {
        $branchId = $this->branchId($request);
        $orders = HeldOrder::query()
            ->with('customer:id,name,phone,balance,credit_limit', 'user:id,name')
            ->where('branch_id', $branchId)->where('status', HeldOrder::HELD)
            ->when($request->filled('cash_session_id'), fn ($q) => $q->where('cash_session_id', $request->cash_session_id))
            ->orderByDesc('held_at')->limit(100)->get();

        return $this->ok($this->present($orders, $branchId));
    }

    /**
     * POST /held-orders
     * { uuid, customer_id?, order_type?, delivery_address?, discount?, note?, held_at?,
     *   items: [ { product_id, quantity?, imeis?: [] } ] }
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'uuid' => 'required|uuid',
            'branch_id' => 'nullable|exists:branches,id',
            'customer_id' => 'nullable|exists:customers,id',
            'order_type' => 'nullable|in:'.implode(',', SaleInvoice::ORDER_TYPES),
            'delivery_address' => 'nullable|string|max:255',
            'discount' => 'nullable|numeric|min:0',
            'note' => 'nullable|string|max:255',
            'held_at' => 'nullable|date',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'nullable|numeric|gt:0',
            'items.*.imeis' => 'nullable|array',
            'items.*.imeis.*' => 'string|max:64',
        ]);
        $branchId = $this->branchId($request);
        $order = $this->service->hold($data, $request->user(), $branchId);
        $order->load('customer:id,name,phone,balance,credit_limit', 'user:id,name');

        return $this->created($this->present(collect([$order]), $branchId)[0], __('تم تعليق الطلب'));
    }

    /** POST /held-orders/{heldOrder}/resume — returns the order with current prices / stock */
    public function resume(Request $request, HeldOrder $heldOrder)
    {
        $this->authorizeBranch($request, $heldOrder->branch_id);
        $order = $this->service->resume($heldOrder, $request->user());
        $order->load('customer:id,name,phone,balance,credit_limit', 'user:id,name');

        return $this->ok($this->present(collect([$order]), $order->branch_id)[0], __('تم استرجاع الطلب'));
    }

    /** POST /held-orders/{heldOrder}/cancel — no deletion, status only */
    public function cancel(Request $request, HeldOrder $heldOrder)
    {
        $this->authorizeBranch($request, $heldOrder->branch_id);

        return $this->ok($this->service->cancel($heldOrder, $request->user())->only(['id', 'uuid', 'status']), __('تم إلغاء الطلب المعلق'));
    }

    /** Adds the product card data (branch price + stock) the POS needs to rebuild the cart. */
    protected function present($orders, int $branchId): array
    {
        $ids = $orders->flatMap(fn ($o) => array_column($o->items, 'product_id'))->unique();
        $products = Product::query()->whereIn('id', $ids)
            ->with(['stocks' => fn ($q) => $q->where('branch_id', $branchId)])->get()->keyBy('id');

        // Suspended-cart check: which held IMEIs are still sellable in this branch
        $codes = $orders->flatMap(fn ($o) => collect($o->items)->flatMap(fn ($i) => $i['imeis'] ?? []))->unique()->values();
        $sellable = $codes->isEmpty() ? [] : \App\Models\ProductImei::query()->where(fn ($q) => $q->whereIn('imei', $codes->all())->orWhereIn('imei2', $codes->all()))
            ->where('branch_id', $branchId)->where('status', \App\Models\ProductImei::IN_STOCK)->get(['imei', 'imei2'])
            ->flatMap(fn ($r) => [$r->imei, $r->imei2])->filter()->map(fn ($c) => (string) $c)->values()->all();

        return $orders->map(function (HeldOrder $o) use ($products, $sellable) {
            $data = $o->only(['id', 'uuid', 'branch_id', 'cash_session_id', 'order_type', 'delivery_address', 'discount', 'total', 'note', 'status', 'held_at']);
            $data['user'] = $o->user?->only(['id', 'name']);
            $data['customer'] = $o->customer;
            $data['items'] = collect($o->items)->map(function ($i) use ($products, $sellable) {
                $p = $products[$i['product_id']] ?? null;
                $stock = $p?->stocks->first();

                $i['unavailable_imeis'] = array_values(array_filter($i['imeis'] ?? [], fn ($c) => ! in_array((string) $c, $sellable, true)));

                return $i + ['product' => $p ? [
                    'id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'barcode' => $p->barcode,
                    'price' => (float) ($stock->sale_price ?? $p->sale_price), 'quantity' => (float) ($stock->quantity ?? 0),
                    'tracks_imei' => (bool) $p->tracks_imei, 'is_active' => (bool) $p->is_active, 'image_url' => $p->image_url, 'category' => null,
                ] : null];
            })->values()->all();

            return $data;
        })->values()->all();
    }
}
