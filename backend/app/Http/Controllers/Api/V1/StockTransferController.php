<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\StockTransfer;
use App\Services\StockTransferService;
use Illuminate\Http\Request;

class StockTransferController extends Controller
{
    public function __construct(protected StockTransferService $service) {}

    /** GET /transfers?direction=incoming|outgoing&status=pending */
    public function index(Request $request)
    {
        $branchId = $this->branchId($request, true);

        return $this->ok(StockTransfer::query()->with('fromBranch:id,code,name', 'toBranch:id,code,name', 'creator:id,name', 'processor:id,name')
            ->withCount('items')
            ->when($branchId && $request->direction === 'incoming', fn ($q) => $q->where('to_branch_id', $branchId))
            ->when($branchId && $request->direction === 'outgoing', fn ($q) => $q->where('from_branch_id', $branchId))
            ->when($branchId && ! $request->filled('direction'), fn ($q) => $q->where(fn ($w) => $w->where('from_branch_id', $branchId)->orWhere('to_branch_id', $branchId)))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->orderByDesc('id')->paginate($this->perPage($request)));
    }

    public function show(Request $request, StockTransfer $transfer)
    {
        $this->guard($request, $transfer);

        return $this->ok($transfer->load('fromBranch:id,code,name', 'toBranch:id,code,name', 'creator:id,name', 'processor:id,name', 'items.product:id,name,name_en,barcode', 'items.imeis:id,imei,status'));
    }

    /**
     * POST /transfers
     * { "from_branch_id": 1, "to_branch_id": 2, "items": [ {"product_id": 3, "quantity": 5}, {"product_id": 10, "imeis": ["35..."]} ] }
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'from_branch_id' => 'required|exists:branches,id',
            'to_branch_id' => 'required|exists:branches,id|different:from_branch_id',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'nullable|numeric|gt:0',
            'items.*.imeis' => 'nullable|array',
            'items.*.imeis.*' => 'string|max:64',
        ]);
        $this->authorizeBranch($request, (int) $data['from_branch_id']);

        return $this->created($this->service->create($data, $request->user()), __('تم إرسال النقل'));
    }

    /** POST /transfers/{transfer}/receive — by the destination branch */
    public function receive(Request $request, StockTransfer $transfer)
    {
        $this->authorizeBranch($request, $transfer->to_branch_id);

        return $this->ok($this->service->receive($transfer, $request->user()), __('تم استلام النقل'));
    }

    /** POST /transfers/{transfer}/reject { reason } — by the destination branch */
    public function reject(Request $request, StockTransfer $transfer)
    {
        $this->authorizeBranch($request, $transfer->to_branch_id);
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return $this->ok($this->service->reject($transfer, $request->user(), $data['reason']), __('تم رفض النقل'));
    }

    protected function guard(Request $request, StockTransfer $t): void
    {
        $u = $request->user();
        if (! $u->canAccessBranch($t->from_branch_id) && ! $u->canAccessBranch($t->to_branch_id)) {
            throw new BusinessException(__('لا تملك صلاحية الوصول لهذا النقل'), 'branch_forbidden', 403);
        }
    }
}
