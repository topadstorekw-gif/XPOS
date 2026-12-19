<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\BranchStock;
use App\Models\Product;
use App\Models\ProductImei;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    /**
     * GET /products?search=&barcode=&category_id=&branch_id=&in_stock=1&tracks_imei=1
     * Each product includes the stock of the requested branch (or the user's branch).
     */
    public function index(Request $request)
    {
        $branchId = $this->branchId($request, true);
        $canSeeCost = $request->user()->hasPermission('products.view_cost');

        $page = Product::query()
            ->with('category:id,name')
            ->with(['stocks' => fn ($q) => $q->when($branchId, fn ($w) => $w->where('branch_id', $branchId))->select('id', 'branch_id', 'product_id', 'quantity', 'avg_cost', 'sale_price')])
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$request->search}%")
                ->orWhere('sku', $request->search)->orWhere('barcode', $request->search)))
            ->when($request->filled('barcode'), fn ($q) => $q->where('barcode', $request->barcode))
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->category_id))
            ->when($request->has('tracks_imei'), fn ($q) => $q->where('tracks_imei', $request->boolean('tracks_imei')))
            ->when($request->boolean('active_only', false), fn ($q) => $q->where('is_active', true))
            ->when($request->boolean('in_stock') && $branchId, fn ($q) => $q->whereHas('stocks', fn ($s) => $s->where('branch_id', $branchId)->where('quantity', '>', 0)))
            ->orderBy('name')->paginate($this->perPage($request));

        $page->getCollection()->transform(fn ($p) => $this->present($p, $canSeeCost, $branchId));

        return $this->ok($page);
    }

    /** GET /products/lookup/{code} — fast POS scan: barcode, SKU or IMEI */
    public function lookup(Request $request, string $code)
    {
        $branchId = $this->branchId($request);
        $canSeeCost = $request->user()->hasPermission('products.view_cost');

        $imei = ProductImei::query()->where('imei', $code)->orWhere('imei2', $code)->first();
        if ($imei) {
            if ($imei->branch_id !== $branchId || $imei->status !== ProductImei::IN_STOCK) {
                throw new BusinessException("IMEI غير متوفر في هذا الفرع (الحالة: {$imei->status})", 'imei_unavailable');
            }
            $product = $imei->product()->with(['stocks' => fn ($q) => $q->where('branch_id', $branchId)])->first();

            return $this->ok(['type' => 'imei', 'imei' => $imei->only(['id', 'imei', 'imei2', 'serial']), 'product' => $this->present($product, $canSeeCost, $branchId)]);
        }

        $product = Product::query()->where('barcode', $code)->orWhere('sku', $code)
            ->with(['stocks' => fn ($q) => $q->where('branch_id', $branchId)])->first();

        if (! $product) {
            throw new BusinessException('المنتج غير موجود', 'product_not_found', 404);
        }

        return $this->ok(['type' => 'product', 'product' => $this->present($product, $canSeeCost, $branchId)]);
    }

    public function show(Request $request, Product $product)
    {
        $canSeeCost = $request->user()->hasPermission('products.view_cost');
        $product->load('category:id,name', 'stocks.branch:id,code,name');

        $data = $this->present($product, $canSeeCost, null);
        if ($product->tracks_imei) {
            $data['imei_summary'] = ProductImei::query()->where('product_id', $product->id)
                ->selectRaw('branch_id, status, COUNT(*) as count')->groupBy('branch_id', 'status')->get();
        }

        return $this->ok($data);
    }

    public function store(Request $request)
    {
        $product = Product::create($this->validated($request));

        return $this->created($product);
    }

    public function update(Request $request, Product $product)
    {
        $data = $this->validated($request, $product);
        if (isset($data['tracks_imei']) && $data['tracks_imei'] !== $product->tracks_imei
            && BranchStock::query()->where('product_id', $product->id)->where('quantity', '!=', 0)->exists()) {
            throw new BusinessException('لا يمكن تغيير تتبع IMEI لمنتج له مخزون', 'imei_flag_locked');
        }
        $product->update($data);

        return $this->ok($product, 'تم التحديث');
    }

    /** PUT /products/{product}/branch-price { branch_id, sale_price|null } */
    public function branchPrice(Request $request, Product $product, \App\Services\InventoryService $inventory)
    {
        $data = $request->validate(['branch_id' => 'required|exists:branches,id', 'sale_price' => 'nullable|numeric|min:0']);
        $this->authorizeBranch($request, (int) $data['branch_id']);

        $stock = \Illuminate\Support\Facades\DB::transaction(function () use ($inventory, $data, $product) {
            $stock = $inventory->lockStock((int) $data['branch_id'], $product->id);
            $stock->update(['sale_price' => $data['sale_price']]);

            return $stock;
        });

        return $this->ok($stock, 'تم تحديث سعر الفرع');
    }

    public function destroy(Product $product)
    {
        if (BranchStock::query()->where('product_id', $product->id)->where('quantity', '>', 0)->exists()) {
            throw new BusinessException('لا يمكن حذف منتج له مخزون', 'product_has_stock');
        }
        $product->delete();

        return $this->ok(null, 'تم حذف المنتج');
    }

    protected function validated(Request $request, ?Product $product = null): array
    {
        $req = $product ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => "{$req}|string|max:255",
            'category_id' => 'nullable|exists:categories,id',
            'sku' => ['nullable', 'string', 'max:64', Rule::unique('products')->ignore($product?->id)],
            'barcode' => ['nullable', 'string', 'max:64', Rule::unique('products')->ignore($product?->id)],
            'unit' => 'nullable|string|max:20',
            'cost_price' => 'nullable|numeric|min:0',
            'sale_price' => "{$req}|numeric|min:0",
            'min_sale_price' => 'nullable|numeric|min:0',
            'tracks_imei' => 'boolean',
            'alert_quantity' => 'nullable|numeric|min:0',
            'description' => 'nullable|string',
            'is_active' => 'boolean',
            'image' => 'nullable|image|max:4096',
        ]);

        if ($request->hasFile('image')) {
            $data['image_path'] = $request->file('image')->store('products', 'public');
        }
        unset($data['image']);

        return $data;
    }

    protected function present(Product $p, bool $canSeeCost, ?int $branchId): array
    {
        $data = $p->toArray();
        $stock = $branchId ? $p->stocks->firstWhere('branch_id', $branchId) : null;

        $data['quantity'] = $branchId ? (float) ($stock->quantity ?? 0) : (float) $p->stocks->sum('quantity');
        $data['price'] = (float) ($stock->sale_price ?? $p->sale_price); // effective price in branch

        if (! $canSeeCost) {
            unset($data['cost_price']);
            $data['stocks'] = collect($data['stocks'] ?? [])->map(fn ($s) => collect($s)->except('avg_cost'))->all();
        }

        return $data;
    }
}
