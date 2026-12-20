<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\BranchStock;
use App\Models\Product;
use App\Models\ProductImei;
use App\Services\License\LicenseGuard;
use App\Services\ProductService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    /**
     * GET /products?search=&category_id=&brand_id=&stock=in|low|out&status=active|inactive&tracks_imei=1&active_only=1&branch_id=
     * search: name, barcode, SKU or IMEI / serial. Each product includes the stock of the requested branch (or all branches).
     */
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('inventory');
        $request->validate(['stock' => 'nullable|in:in,low,out', 'status' => 'nullable|in:active,inactive']);
        $branchId = $this->branchId($request, true);
        $canSeeCost = $request->user()->hasPermission('products.view_cost');

        $page = $this->filtered($request, $branchId)
            ->with('category:id,name,name_en', 'brand:id,name')
            ->with(['stocks' => fn ($q) => $q->when($branchId, fn ($w) => $w->where('branch_id', $branchId))->select('id', 'branch_id', 'product_id', 'quantity', 'reserved_quantity', 'avg_cost', 'sale_price')])
            ->when($request->filled('stock'), fn ($q) => $this->stockFilter($q, $request->stock, $branchId))
            ->when($request->filled('status'), fn ($q) => $q->where('is_active', $request->status === 'active'))
            ->orderBy('name')->paginate($this->perPage($request));

        $page->getCollection()->transform(fn ($p) => $this->present($p, $canSeeCost, $branchId));

        return $this->ok($page);
    }

    /**
     * GET /products/summary — chip counts (status, stock) + totals of the shown results:
     * total_quantity and total_cost = Σ (available quantity × purchase price). total_cost needs products.view_cost.
     */
    public function summary(Request $request)
    {
        app(LicenseGuard::class)->require('inventory');
        $request->validate(['stock' => 'nullable|in:in,low,out', 'status' => 'nullable|in:active,inactive']);
        $branchId = $this->branchId($request, true);
        $base = fn () => $this->filtered($request, $branchId);
        $shown = $base()
            ->when($request->filled('stock'), fn ($q) => $this->stockFilter($q, $request->stock, $branchId))
            ->when($request->filled('status'), fn ($q) => $q->where('is_active', $request->status === 'active'));

        $qty = $this->qtySql($branchId);
        $totals = $shown->toBase()->selectRaw("COUNT(*) as n, COALESCE(SUM({$qty}), 0) as q, COALESCE(SUM({$qty} * products.cost_price), 0) as c")->first();

        return $this->ok([
            'all' => $base()->count(),
            'active' => $base()->where('is_active', true)->count(),
            'inactive' => $base()->where('is_active', false)->count(),
            'in' => $this->stockFilter($base(), 'in', $branchId)->count(),
            'low' => $this->stockFilter($base(), 'low', $branchId)->count(),
            'out' => $this->stockFilter($base(), 'out', $branchId)->count(),
            'shown' => (int) $totals->n,
            'total_quantity' => (float) $totals->q,
            'total_cost' => $request->user()->hasPermission('products.view_cost') ? round((float) $totals->c, 3) : null,
        ]);
    }

    protected function qtySql(?int $branchId): string
    {
        return '(SELECT COALESCE(SUM(bs.quantity), 0) FROM branch_stocks bs WHERE bs.product_id = products.id'.($branchId ? ' AND bs.branch_id = '.(int) $branchId : '').')';
    }

    protected function filtered(Request $request, ?int $branchId): Builder
    {
        $search = trim((string) $request->input('search', ''));

        return Product::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$search}%")->orWhere('name_en', 'like', "%{$search}%")->orWhere('compatible_models', 'like', "%{$search}%")
                ->orWhere('sku', $search)->orWhere('barcode', $search)
                ->orWhereHas('imeis', fn ($i) => $i->where('imei', $search)->orWhere('imei2', $search)->orWhere('serial', $search))))
            ->when($request->filled('barcode'), fn ($q) => $q->where('barcode', $request->barcode))
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->category_id))
            ->when($request->filled('brand_id'), fn ($q) => $q->where('brand_id', $request->brand_id))
            ->when($request->has('tracks_imei'), fn ($q) => $q->where('tracks_imei', $request->boolean('tracks_imei')))
            ->when($request->boolean('active_only', false), fn ($q) => $q->where('is_active', true))
            ->when($request->filled('condition'), fn ($q) => $q->where('condition', $request->condition === 'used' ? 'used' : 'new'))
            ->when($request->filled('spare_part'), fn ($q) => $q->where('is_spare_part', $request->boolean('spare_part')))
            ->when($request->filled('part_grade'), fn ($q) => $q->where('part_grade', $request->part_grade))
            // parts usable on a repair ticket (no IMEI devices)
            ->when($request->boolean('repair'), fn ($q) => $q->where('usable_in_repair', true)->where('tracks_imei', false))
            // POS: parts kept for the repair section only are not sold at the counter
            ->when($request->boolean('pos'), fn ($q) => $q->where(fn ($w) => $w->where('is_spare_part', false)->orWhere('sellable_in_pos', true)))
            // POS: a used device shows only while it is in stock in the branch (sold ones leave the grid);
            // without a branch (owner / company manager, whole company) a used device in stock in any branch
            ->when($request->boolean('pos'), fn ($q) => $q->where(fn ($w) => $w->where('condition', '!=', 'used')
                ->orWhereHas('stocks', fn ($s) => $this->inStock($s, $branchId))))
            ->when($request->boolean('in_stock'), fn ($q) => $q->whereHas('stocks', fn ($s) => $this->inStock($s, $branchId)));
    }

    /** branch_stocks rows with stock: in the branch, or in any branch when $branchId is null (whole company). */
    protected function inStock($stocks, ?int $branchId)
    {
        return $stocks->when($branchId, fn ($w) => $w->where('branch_id', $branchId))->where('quantity', '>', 0);
    }

    /** in: above alert level · low: 0 < qty <= alert · out: qty <= 0 (branch stock, or all branches). */
    protected function stockFilter(Builder $q, string $level, ?int $branchId): Builder
    {
        $qty = $this->qtySql($branchId);

        return match ($level) {
            'out' => $q->whereRaw("{$qty} <= 0"),
            'low' => $q->whereRaw("{$qty} > 0 AND {$qty} <= products.alert_quantity"),
            default => $q->whereRaw("{$qty} > 0 AND {$qty} > products.alert_quantity"),
        };
    }

    /** GET /products/lookup/{code} — fast POS scan: barcode, SKU or IMEI */
    public function lookup(Request $request, string $code)
    {
        app(LicenseGuard::class)->require('inventory');
        $branchId = $this->branchId($request);
        $canSeeCost = $request->user()->hasPermission('products.view_cost');

        $imei = ProductImei::query()->where('imei', $code)->orWhere('imei2', $code)->first();
        if ($imei) {
            if ($imei->branch_id !== $branchId || $imei->status !== ProductImei::IN_STOCK) {
                throw new BusinessException(__('IMEI غير متوفر في هذا الفرع (الحالة: :status)', ['status' => $imei->status]), 'imei_unavailable', 409);
            }
            $product = $imei->product()->with(['stocks' => fn ($q) => $q->where('branch_id', $branchId)])->first();

            return $this->ok(['type' => 'imei', 'imei' => $imei->only(['id', 'imei', 'imei2', 'serial']), 'product' => $this->present($product, $canSeeCost, $branchId)]);
        }

        $product = Product::query()->where('barcode', $code)->orWhere('sku', $code)
            ->with(['stocks' => fn ($q) => $q->where('branch_id', $branchId)])->first();

        if (! $product) {
            // the last digits of an IMEI1 / IMEI2 / serial — sellable devices in this branch only
            $tail = strtoupper(preg_replace('/\s+/', '', $code));
            $matches = strlen($tail) >= 4 ? ProductImei::query()->where('branch_id', $branchId)->where('status', ProductImei::IN_STOCK)
                ->where(fn ($w) => $w->where('imei', 'like', "%{$tail}")->orWhere('imei2', 'like', "%{$tail}")->orWhere('serial', 'like', "%{$tail}"))
                ->with('product:id,name,name_en')->limit(20)->get() : collect();
            if ($matches->count() === 1) {
                $imei = $matches->first();
                $product = $imei->product()->with(['stocks' => fn ($q) => $q->where('branch_id', $branchId)])->first();

                return $this->ok(['type' => 'imei', 'imei' => $imei->only(['id', 'imei', 'imei2', 'serial']), 'product' => $this->present($product, $canSeeCost, $branchId)]);
            }
            if ($matches->count() > 1) {
                return $this->ok(['type' => 'imei_matches', 'matches' => $matches->map(fn ($m) => [
                    'id' => $m->id, 'imei' => $m->imei, 'imei2' => $m->imei2, 'serial' => $m->serial, 'product' => $m->product?->only(['id', 'name']),
                ])->values()]);
            }
            throw new BusinessException(__('المنتج غير موجود'), 'product_not_found', 404);
        }

        return $this->ok(['type' => 'product', 'product' => $this->present($product, $canSeeCost, $branchId)]);
    }

    public function show(Request $request, Product $product)
    {
        app(LicenseGuard::class)->require('inventory');
        $canSeeCost = $request->user()->hasPermission('products.view_cost');
        $product->load('category:id,name,name_en', 'brand:id,name', 'stocks.branch:id,code,name');

        $data = $this->present($product, $canSeeCost, null);
        if ($product->tracks_imei) {
            $data['imei_summary'] = ProductImei::query()->where('product_id', $product->id)
                ->selectRaw('branch_id, status, COUNT(*) as count')->groupBy('branch_id', 'status')->get();
        }

        return $this->ok($data);
    }

    /**
     * POST /products (multipart) — product + opening stock.
     * quantity > 0 enters through a paid purchase invoice (optional supplier_id) so every IMEI keeps its origin.
     */
    public function store(Request $request, ProductService $products)
    {
        app(LicenseGuard::class)->require('inventory');
        $data = $this->validated($request);
        $result = $products->create($data, $request->user(), $this->branchId($request));

        return $this->created(['product' => $result['product']->load('category:id,name,name_en', 'brand:id,name'), 'purchase' => $result['purchase']?->only(['id', 'number'])], __('تمت إضافة المنتج'));
    }

    /** PUT|POST /products/{product} — POST for multipart image; add_quantity (+ imeis) adds stock. */
    public function update(Request $request, Product $product, ProductService $products)
    {
        app(LicenseGuard::class)->require('inventory');
        $data = $this->validated($request, $product);
        $result = $products->update($product, $data, $request->user(), $this->branchId($request));

        return $this->ok(['product' => $result['product']->load('category:id,name,name_en', 'brand:id,name'), 'purchase' => $result['purchase']?->only(['id', 'number'])], __('تم التحديث'));
    }

    /** PATCH /products/{product}/status { is_active } — Active: sellable · Inactive: blocked in POS and API, kept everywhere else. */
    public function status(Request $request, Product $product, ProductService $products)
    {
        app(LicenseGuard::class)->require('inventory');
        $data = $request->validate(['is_active' => 'required|boolean']);

        return $this->ok($products->setActive($product, (bool) $data['is_active'], $request->user())->only(['id', 'name', 'is_active']),
            $data['is_active'] ? __('المنتج شغال الآن') : __('تم إيقاف المنتج'));
    }

    /** PUT /products/{product}/branch-price { branch_id, sale_price|null } */
    public function branchPrice(Request $request, Product $product, \App\Services\InventoryService $inventory)
    {
        app(LicenseGuard::class)->require('inventory');
        $data = $request->validate(['branch_id' => 'required|exists:branches,id', 'sale_price' => 'nullable|numeric|min:0']);
        $this->authorizeBranch($request, (int) $data['branch_id']);

        $stock = \Illuminate\Support\Facades\DB::transaction(function () use ($inventory, $data, $product, $request) {
            $stock = $inventory->lockStock((int) $data['branch_id'], $product->id);
            $old = $stock->sale_price;
            $stock->update(['sale_price' => $data['sale_price']]);
            app(\App\Services\PriceHistoryService::class)->record($product, 'branch_price', $old !== null ? (float) $old : (float) $product->sale_price,
                $data['sale_price'] !== null ? (float) $data['sale_price'] : (float) $product->sale_price, $request->user(), null, (int) $data['branch_id'], __('سعر الفرع'));

            return $stock;
        });

        return $this->ok($stock, __('تم تحديث سعر الفرع'));
    }

    /** GET /products/{product}/price-history — cost & price changes (who, when, reference). Cost rows need products.view_cost. */
    public function priceHistory(Request $request, Product $product)
    {
        app(LicenseGuard::class)->require('inventory');
        $branchId = $this->branchId($request, true);
        $rows = \App\Models\ProductPriceHistory::query()->where('product_id', $product->id)
            ->when($branchId, fn ($q) => $q->where(fn ($w) => $w->whereNull('branch_id')->orWhere('branch_id', $branchId)))
            ->with('user:id,name', 'branch:id,code,name', 'reference')
            ->latest('id')->limit(200)->get()
            ->map(fn ($h) => [
                'id' => $h->id, 'field' => $h->field, 'label' => __(\App\Models\ProductPriceHistory::FIELDS[$h->field] ?? $h->field),
                'old_value' => $h->old_value, 'new_value' => $h->new_value,
                'user' => $h->user?->name, 'branch' => $h->branch?->name, 'notes' => $h->notes, 'created_at' => $h->created_at,
                'reference' => $h->reference ? ['type' => class_basename($h->reference_type), 'id' => $h->reference_id, 'number' => $h->reference->number ?? null] : null,
            ]);

        return $this->ok(['product' => $product->only(['id', 'name', 'cost_price', 'sale_price']), 'history' => $rows]);
    }

    public function destroy(Product $product)
    {
        app(LicenseGuard::class)->require('inventory');
        if (BranchStock::query()->where('product_id', $product->id)->where('quantity', '>', 0)->exists()) {
            throw new BusinessException(__('لا يمكن حذف منتج له مخزون'), 'product_has_stock');
        }
        $product->delete();

        return $this->ok(null, __('تم حذف المنتج'));
    }

    protected function validated(Request $request, ?Product $product = null): array
    {
        $req = $product ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => "{$req}|string|max:255",
            'name_en' => 'nullable|string|max:255',
            'category_id' => 'nullable|exists:categories,id',
            'brand_id' => 'nullable|exists:brands,id',
            'sku' => ['nullable', 'string', 'max:64', Rule::unique('products')->ignore($product?->id)],
            'barcode' => ['nullable', 'string', 'max:64', Rule::unique('products')->ignore($product?->id)],
            'unit' => 'nullable|string|max:20',
            'cost_price' => "{$req}|numeric|min:0",
            'sale_price' => "{$req}|numeric|min:0",
            'min_sale_price' => 'nullable|numeric|min:0',
            'tracks_imei' => 'boolean',
            // spare parts (قطع الغيار)
            'is_spare_part' => 'boolean',
            'compatible_models' => 'nullable|string|max:500',
            'part_grade' => 'nullable|in:'.implode(',', Product::PART_GRADES),
            'technician_price' => 'nullable|numeric|min:0',
            'sellable_in_pos' => 'boolean',
            'usable_in_repair' => 'boolean',
            'warranty_period' => 'nullable|integer|min:1|max:3650',
            'warranty_unit' => 'nullable|required_with:warranty_period|in:'.implode(',', Product::WARRANTY_UNITS),
            'warranty_type' => 'nullable|required_with:warranty_period|in:'.implode(',', Product::WARRANTY_TYPES),
            'alert_quantity' => 'nullable|numeric|min:0',
            'description' => 'nullable|string',
            'description_en' => 'nullable|string',
            'is_active' => 'boolean',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:4096',
            'media_file_id' => 'nullable|integer', // a picture from the media library (folder picker)
            'quantity' => $product ? 'prohibited' : 'required|numeric|min:0',
            'add_quantity' => $product ? 'nullable|numeric|min:0' : 'prohibited',
            'imeis' => 'nullable|array|max:1000',
            'imeis.*' => 'string|max:64',
            'supplier_id' => 'nullable|exists:suppliers,id',
        ], [], ['name' => __('اسم المنتج'), 'cost_price' => __('سعر الشراء'), 'sale_price' => __('سعر البيع'), 'quantity' => __('الكمية'), 'barcode' => __('الباركود'), 'image' => __('الصورة')]);

        if (array_key_exists('is_spare_part', $data) && ! $data['is_spare_part']) {
            $data['part_grade'] = $data['compatible_models'] = $data['technician_price'] = null;
            $data['sellable_in_pos'] = $data['usable_in_repair'] = true;
        }
        if (($data['is_spare_part'] ?? $product?->is_spare_part) && ($data['tracks_imei'] ?? $product?->tracks_imei)) {
            throw new BusinessException(__('قطع الغيار لا تُتتبع بـ IMEI'), 'spare_part_imei', 422);
        }
        if (array_key_exists('sellable_in_pos', $data) && array_key_exists('usable_in_repair', $data) && ! $data['sellable_in_pos'] && ! $data['usable_in_repair']) {
            throw new BusinessException(__('اختر مكان استخدام القطعة: البيع المباشر أو الصيانة'), 'spare_part_usage', 422);
        }
        if (array_key_exists('warranty_period', $data) && ! $data['warranty_period']) {
            $data['warranty_unit'] = $data['warranty_type'] = null; // no warranty
        }
        if ($request->hasFile('image')) {
            $data['image_path'] = $request->file('image')->store('products', 'public');
        } elseif (! empty($data['media_file_id'])) {
            $media = app(\App\Services\MediaLibraryService::class);
            $data['image_path'] = $media->attach($media->usable((int) $data['media_file_id'], $request->user()), 'products', 'public', ['image/jpeg', 'image/png', 'image/webp'])['path'];
        }
        unset($data['image'], $data['media_file_id']);

        return $data;
    }

    protected function present(Product $p, bool $canSeeCost, ?int $branchId): array
    {
        $data = $p->toArray();
        $stock = $branchId ? $p->stocks->firstWhere('branch_id', $branchId) : null;

        $data['quantity'] = $branchId ? (float) ($stock->quantity ?? 0) : (float) $p->stocks->sum('quantity');
        $data['price'] = (float) ($stock->sale_price ?? $p->sale_price); // effective price in branch
        // held for repair tickets / app orders: the POS can sell only the available part
        $data['reserved'] = $branchId ? (float) ($stock->reserved_quantity ?? 0) : (float) $p->stocks->sum('reserved_quantity');
        $data['available'] = round($data['quantity'] - $data['reserved'], 3);

        $data['cost_total'] = round($data['quantity'] * (float) $p->cost_price, 3); // quantity × purchase price

        if (! $canSeeCost) {
            unset($data['cost_price'], $data['cost_total']);
            $data['stocks'] = collect($data['stocks'] ?? [])->map(fn ($s) => collect($s)->except('avg_cost'))->all();
        }

        return $data;
    }
}
