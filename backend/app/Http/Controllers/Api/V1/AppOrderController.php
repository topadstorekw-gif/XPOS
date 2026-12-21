<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AppOrder;
use App\Services\AppOrderService;
use App\Services\License\LicenseGuard;
use Illuminate\Http\Request;

class AppOrderController extends Controller
{
    public function __construct(protected AppOrderService $service) {}

    /** GET /app-orders?status=pending */
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('sales');
        $branchId = $this->branchId($request, true);
        $user = $request->user();

        $base = AppOrder::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when(! $branchId && ! $user->hasAllBranches(), fn ($q) => $q->whereIn('branch_id', $user->branchIds()));
        $counts = (clone $base)->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status');

        $page = (clone $base)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', "%{$request->search}%")
                ->orWhere('customer_name', 'like', "%{$request->search}%")->orWhere('customer_phone', 'like', "%{$request->search}%")))
            ->with('branch:id,code,name', 'customer:id,name,phone', 'invoice:id,number', 'decider:id,name')
            ->latest('id')->paginate($this->perPage($request));

        return response()->json(['success' => true, 'message' => null, 'data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
            'counts' => ['pending' => (int) ($counts['pending'] ?? 0), 'accepted' => (int) ($counts['accepted'] ?? 0), 'rejected' => (int) ($counts['rejected'] ?? 0)],
        ]]);
    }

    /** POST /app-orders — sent by the store app; idempotent on uuid */
    public function store(Request $request)
    {
        app(LicenseGuard::class)->require('sales');
        $data = $request->validate([
            'uuid' => 'required|uuid',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'nullable|string|max:120',
            'customer_phone' => 'nullable|string|max:30',
            'order_type' => 'required|in:pickup,delivery',
            'delivery_address' => 'required_if:order_type,delivery|nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer',
            'items.*.quantity' => 'nullable|numeric|min:0.001',
            'items.*.imeis' => 'nullable|array',
            'items.*.imeis.*' => 'string|max:40',
        ]);
        $data['branch_id'] = $this->branchId($request);

        return $this->created($this->service->create($data, $request->user()), __('تم استلام الطلب'));
    }

    public function accept(Request $request, AppOrder $appOrder)
    {
        app(LicenseGuard::class)->require('sales');
        $this->authorizeBranch($request, $appOrder->branch_id);
        $data = $request->validate([
            'payments' => 'nullable|array',
            'payments.*.method' => 'required|in:'.implode(',', config('xpos.payment_methods')),
            'payments.*.amount' => 'required|numeric|min:0',
            'payments.*.reference' => 'nullable|string|max:100',
        ]);

        return $this->ok($this->service->accept($appOrder, $data['payments'] ?? [], $request->user()), __('تم قبول الطلب وإصدار الفاتورة'));
    }

    public function reject(Request $request, AppOrder $appOrder)
    {
        app(LicenseGuard::class)->require('sales');
        $this->authorizeBranch($request, $appOrder->branch_id);
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return $this->ok($this->service->reject($appOrder, $data['reason'], $request->user()), __('تم رفض الطلب وفك الحجز'));
    }
}
