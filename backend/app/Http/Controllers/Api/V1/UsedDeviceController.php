<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ProductImei;
use App\Models\SaleItem;
use App\Models\UsedPurchase;
use App\Services\License\LicenseGuard;
use App\Services\UsedDeviceService;
use Illuminate\Http\Request;

/** قسم المستعمل: used devices bought in the branch — list, buy, edit. */
class UsedDeviceController extends Controller
{
    public function __construct(protected UsedDeviceService $service) {}

    /** GET /used-devices?status=available|sold|returned&search=&branch_id= */
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('purchases');
        $request->validate(['status' => 'nullable|in:available,sold,returned']);
        $branchId = $this->branchId($request, true);
        $page = $this->filtered($request, $branchId)
            ->when($request->filled('status'), fn ($q) => $this->stateFilter($q, $request->status))
            ->with('product:id,name,name_en,image_path,sale_price,condition', 'imei', 'imei.customer:id,name,phone', 'user:id,name', 'branch:id,code,name')
            ->latest('id')->paginate($this->perPage($request));
        $seeCost = $request->user()->hasPermission('products.view_cost');
        $page->getCollection()->transform(fn ($u) => $this->present($u, $seeCost));

        return $this->ok($page);
    }

    /** GET /used-devices/counts — status chips + capital in stock (cost of available devices) */
    public function counts(Request $request)
    {
        app(LicenseGuard::class)->require('purchases');
        $branchId = $this->branchId($request, true);
        $count = fn (?string $s) => $s ? $this->stateFilter($this->filtered($request, $branchId), $s)->count() : $this->filtered($request, $branchId)->count();
        $seeCost = $request->user()->hasPermission('products.view_cost');

        return $this->ok([
            'all' => $count(null), 'available' => $count('available'), 'sold' => $count('sold'), 'returned' => $count('returned'),
            'capital' => $seeCost ? round((float) $this->stateFilter($this->filtered($request, $branchId), 'available')->sum('cost'), 3) : null,
        ]);
    }

    public function show(Request $request, UsedPurchase $usedDevice)
    {
        app(LicenseGuard::class)->require('purchases');
        $this->authorizeBranch($request, $usedDevice->branch_id);
        $usedDevice->load('product:id,name,name_en,image_path,sale_price,condition', 'imei', 'imei.customer:id,name,phone', 'user:id,name', 'branch:id,code,name', 'customer:id,name,phone');

        return $this->ok($this->present($usedDevice, $request->user()->hasPermission('products.view_cost')));
    }

    /** POST /used-devices (multipart, Idempotency-Key) — buy a used device; its cost leaves the drawer */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'cost' => 'required|numeric|gt:0',
            'sale_price' => 'required|numeric|min:0',
            'imei' => 'nullable|string|max:64', 'imei2' => 'nullable|string|max:64', 'serial' => 'nullable|string|max:64',
            'ram' => 'nullable|string|max:30',
            'source' => 'nullable|string|max:120',
            'seller_name' => 'required|string|max:255',
            'seller_phone' => 'nullable|string|max:30',
            'customer_id' => 'nullable|exists:customers,id',
            'inspection_notes' => 'nullable|string|max:500',
            'payment_method' => 'required|in:'.implode(',', config('xpos.payout_methods')),
            'photos' => 'nullable|array|max:6',
            'photos.*' => 'image|mimes:jpg,jpeg,png,webp|max:6144',
            'media_ids' => 'nullable|array|max:6', // pictures from the media library (folder picker)
            'media_ids.*' => 'integer',
        ], [], ['name' => __('اسم الجهاز'), 'cost' => __('سعر الشراء'), 'sale_price' => __('سعر البيع'), 'seller_name' => __('اسم العميل البائع'), 'photos.*' => __('الصورة')]);
        if (count($request->file('photos', [])) + count($data['media_ids'] ?? []) > 6) {
            throw new \App\Exceptions\BusinessException(__('الحد الأقصى 6 صور'), 'too_many_photos', 422);
        }
        $branchId = $this->branchId($request);
        $paths = [];
        $media = app(\App\Services\MediaLibraryService::class);
        foreach ($data['media_ids'] ?? [] as $id) {
            $paths[] = $media->attach($media->usable((int) $id, $request->user()), 'used', 'public', ['image/jpeg', 'image/png', 'image/webp'])['path'];
        }
        foreach ($request->file('photos', []) as $file) {
            $paths[] = $file->store('used', 'public');
        }
        unset($data['photos'], $data['media_ids']);
        try {
            $used = $this->service->purchase($data, $paths, $request->user(), $branchId);
        } catch (\Throwable $e) {
            foreach ($paths as $p) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($p);
            }
            throw $e;
        }

        return $this->created($this->present($used->load('product', 'imei', 'user:id,name', 'branch:id,code,name'), $request->user()->hasPermission('products.view_cost')), __('تم تسجيل شراء الجهاز المستعمل'));
    }

    /** PUT /used-devices/{id} — name, sale price, RAM, source, notes, seller */
    public function update(Request $request, UsedPurchase $usedDevice)
    {
        $this->authorizeBranch($request, $usedDevice->branch_id);
        $data = $request->validate([
            'name' => 'sometimes|string|max:255', 'sale_price' => 'sometimes|numeric|min:0', 'ram' => 'sometimes|nullable|string|max:30',
            'source' => 'sometimes|nullable|string|max:120', 'inspection_notes' => 'sometimes|nullable|string|max:500',
            'seller_name' => 'sometimes|string|max:255', 'seller_phone' => 'sometimes|nullable|string|max:30',
        ]);
        $used = $this->service->update($usedDevice, $data, $request->user());

        return $this->ok($this->present($used->load('product', 'imei', 'user:id,name', 'branch:id,code,name'), $request->user()->hasPermission('products.view_cost')), __('تم الحفظ'));
    }

    protected function filtered(Request $request, ?int $branchId)
    {
        $search = trim((string) $request->input('search', ''));
        $code = strtoupper(preg_replace('/\s+/', '', $search));

        return UsedPurchase::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereHas('product', fn ($p) => $p->where('name', 'like', "%{$search}%")->orWhere('name_en', 'like', "%{$search}%"))
                ->orWhereHas('imei', fn ($i) => $i->where('imei', 'like', "%{$code}%")->orWhere('imei2', 'like', "%{$code}%")->orWhere('serial', 'like', "%{$code}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")))
                ->orWhere('seller_name', 'like', "%{$search}%")->orWhere('seller_phone', 'like', "%{$search}%")
                ->orWhere('number', 'like', "%{$search}%")));
    }

    protected function stateFilter($q, string $state)
    {
        $statuses = match ($state) {
            'available' => [ProductImei::IN_STOCK, ProductImei::RESERVED_TRANSFER, ProductImei::RESERVED_APP],
            'sold' => [ProductImei::SOLD],
            default => [ProductImei::RETURNED_INSPECT, ProductImei::DEFECTIVE, ProductImei::RETURNED_SUPPLIER, ProductImei::LOST],
        };

        return $q->whereHas('imei', fn ($i) => $i->whereIn('status', $statuses));
    }

    protected function present(UsedPurchase $u, bool $seeCost): array
    {
        $imei = $u->imei;
        $item = $imei?->sale_item_id ? SaleItem::with('invoice:id,number,created_at,customer_id,user_id', 'invoice.customer:id,name,phone', 'invoice.user:id,name')->find($imei->sale_item_id) : null;
        $soldPrice = $item ? round((float) $item->line_total / max((float) $item->quantity, 1), 3) : null;
        $w = $item?->warranty();

        return [
            'id' => $u->id, 'number' => $u->number, 'created_at' => $u->created_at,
            'state' => UsedDeviceService::state($imei?->status),
            'name' => $u->product?->name, 'product_id' => $u->product_id, 'image_url' => $u->photo_urls[0] ?? null, 'photos' => $u->photo_urls,
            'imei' => $imei?->only(['id', 'imei', 'imei2', 'serial', 'status']),
            'ram' => $u->ram, 'source' => $u->source, 'inspection_notes' => $u->inspection_notes,
            'seller' => ['name' => $u->seller_name, 'phone' => $u->seller_phone, 'customer_id' => $u->customer_id],
            'cost' => $seeCost ? $u->cost : null,
            'sale_price' => (float) ($u->product?->sale_price ?? $u->sale_price),
            'payment_method' => $u->payment_method,
            'user' => $u->user?->name, 'branch' => $u->branch?->name,
            'sale' => $item ? [
                'invoice' => ['id' => $item->invoice->id, 'number' => $item->invoice->number], 'date' => $item->invoice->created_at,
                'price' => $soldPrice, 'customer' => $item->invoice->customer?->only(['id', 'name', 'phone']), 'cashier' => $item->invoice->user?->name,
                'warranty' => $w ? ['period' => $w['period'], 'unit' => $w['unit'], 'until' => \Illuminate\Support\Carbon::parse($w['until'])->toDateString()] : null,
                'profit' => $seeCost ? round($soldPrice - (float) $item->unit_cost, 3) : null,
            ] : null,
        ];
    }
}
