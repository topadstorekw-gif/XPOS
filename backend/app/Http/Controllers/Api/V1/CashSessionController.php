<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\CashSession;
use App\Services\CashSessionService;
use Illuminate\Http\Request;

class CashSessionController extends Controller
{
    public function __construct(protected CashSessionService $service) {}

    public function index(Request $request)
    {
        $branchId = $this->branchId($request, true);
        $user = $request->user();

        return $this->ok(CashSession::query()->with('user:id,name', 'branch:id,code,name')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when(! $user->hasPermission('cash.view_all'), fn ($q) => $q->where('user_id', $user->id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->orderByDesc('id')->paginate($this->perPage($request)));
    }

    /** GET /cash-sessions/current */
    public function current(Request $request)
    {
        $session = $this->service->current($request->user(), $this->branchId($request));

        return $this->ok($session ? $this->service->summary($session) : null);
    }

    public function open(Request $request)
    {
        $data = $request->validate(['opening_cash' => 'required|numeric|min:0', 'notes' => 'nullable|string']);

        return $this->created($this->service->open($request->user(), $this->branchId($request), (float) $data['opening_cash'], $data['notes'] ?? null), 'تم فتح الصندوق');
    }

    public function show(Request $request, CashSession $cashSession)
    {
        $this->guard($request, $cashSession);

        return $this->ok($this->service->summary($cashSession));
    }

    public function close(Request $request, CashSession $cashSession)
    {
        $this->guard($request, $cashSession);
        $data = $request->validate(['counted_cash' => 'required|numeric|min:0', 'notes' => 'nullable|string']);

        return $this->ok($this->service->close($cashSession, (float) $data['counted_cash'], $data['notes'] ?? null), 'تم إغلاق الصندوق');
    }

    protected function guard(Request $request, CashSession $session): void
    {
        $this->authorizeBranch($request, $session->branch_id);
        $user = $request->user();
        if ($session->user_id !== $user->id && ! $user->hasPermission('cash.view_all')) {
            throw new BusinessException('هذا الصندوق لمستخدم آخر', 'forbidden', 403);
        }
    }
}
