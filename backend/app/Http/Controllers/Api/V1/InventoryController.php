<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BranchStock;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Services\InventoryService;
use Illuminate\Http\Request;

class InventoryController extends Controller
{
    /** GET /inventory?branch_id=&low_stock=1&search= */
    public function index(Request $request)
    {
        $branchId = $this->branchId($request, true);
        $canSeeCost = $request->user()->hasPermission('products.view_cost');

        $page = BranchStock::query()
            ->with('product:id,name,name_en,barcode,sku,tracks_imei,alert_quantity,sale_price', 'branch:id,code,name')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('search'), fn ($q) => $q->whereHas('product', fn ($p) => $p->where('name', 'like', "%{$request->search}%")->orWhere('name_en', 'like', "%{$request->search}%")->orWhere('barcode', $request->search)))
            ->when($request->boolean('low_stock'), fn ($q) => $q->whereHas('product', fn ($p) => $p->where('alert_quantity', '>', 0)->whereColumn('branch_stocks.quantity', '<=', 'products.alert_quantity')))
            ->orderByDesc('quantity')->paginate($this->perPage($request));

        if (! $canSeeCost) {
            $page->getCollection()->each->makeHidden('avg_cost');
        }

        return $this->ok($page);
    }

    /** POST /inventory/adjust — SENSITIVE (owner / company manager / branch manager only) */
    public function adjust(Request $request, InventoryService $inventory)
    {
        $data = $request->validate([
            'branch_id' => 'required|exists:branches,id',
            'product_id' => 'required|exists:products,id',
            'new_quantity' => 'required|numeric|min:0',
            'reason' => 'required|string|max:255',
        ]);
        $this->authorizeBranch($request, (int) $data['branch_id']);

        $product = Product::findOrFail($data['product_id']);
        if ($product->tracks_imei) {
            throw new \App\Exceptions\BusinessException(__('منتجات IMEI تُعدل عبر تغيير حالة IMEI وليس الكمية مباشرة'), 'imei_adjust_forbidden');
        }

        return $this->created($inventory->adjust((int) $data['branch_id'], $product, (float) $data['new_quantity'], $data['reason'], $request->user()), __('تم تعديل الكمية'));
    }

    public function adjustments(Request $request)
    {
        $branchId = $this->branchId($request, true);

        return $this->ok(StockAdjustment::query()->with('product:id,name,name_en', 'user:id,name')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderByDesc('id')->paginate($this->perPage($request)));
    }

    /** GET /inventory/movements?product_id=&type= */
    public function movements(Request $request)
    {
        $branchId = $this->branchId($request, true);

        return $this->ok(StockMovement::query()->with('product:id,name,name_en', 'branch:id,code,name', 'user:id,name')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('product_id'), fn ($q) => $q->where('product_id', $request->product_id))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->type))
            ->orderByDesc('id')->paginate($this->perPage($request)));
    }
}
