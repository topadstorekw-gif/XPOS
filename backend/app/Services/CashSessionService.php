<?php

namespace App\Services;

use App\Services\License\LicenseGuard;
use App\Exceptions\BusinessException;
use App\Models\CashSession;
use App\Models\Payment;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Cash drawer (shift) per user per branch. */
class CashSessionService
{
    public function __construct(protected LicenseGuard $guard) {}

    public function current(User $user, int $branchId): ?CashSession
    {
        $this->guard->require('cash');
        return CashSession::query()
            ->where('user_id', $user->id)->where('branch_id', $branchId)
            ->where('status', CashSession::OPEN)->latest('id')->first();
    }

    /** Session to attach a payment to. Throws if one is required but none is open. */
    public function sessionFor(User $user, int $branchId, bool $required = true): ?CashSession
    {
        $this->guard->require('cash');
        $session = $this->current($user, $branchId);

        if (! $session && $required && config('xpos.require_cash_session')) {
            throw new BusinessException('يجب فتح الصندوق قبل تسجيل عمليات نقدية', 'cash_session_required');
        }

        return $session;
    }

    public function open(User $user, int $branchId, float $openingCash, ?string $notes = null): CashSession
    {
        $this->guard->require('cash');
        if ($this->current($user, $branchId)) {
            throw new BusinessException('يوجد صندوق مفتوح بالفعل لهذا المستخدم', 'cash_session_already_open');
        }
        if (! \App\Models\Branch::query()->whereKey($branchId)->where('is_active', true)->exists()) {
            throw new BusinessException('الفرع موقوف — لا يمكن فتح وردية جديدة', 'branch_inactive');
        }

        return CashSession::create([
            'branch_id' => $branchId, 'user_id' => $user->id, 'opened_at' => now(),
            'opening_cash' => Money::round($openingCash), 'status' => CashSession::OPEN, 'notes' => $notes,
        ]);
    }

    public function summary(CashSession $session): array
    {
        $this->guard->require('cash');
        $byMethod = Payment::query()->where('cash_session_id', $session->id)
            ->selectRaw('method, SUM(amount) as total, COUNT(*) as count')->groupBy('method')->get()
            ->mapWithKeys(fn ($r) => [$r->method => ['total' => Money::round($r->total), 'count' => (int) $r->count]]);

        $cashIn = (float) ($byMethod['cash']['total'] ?? 0);

        return [
            'session' => $session,
            'by_method' => $byMethod,
            'expected_cash' => Money::round((float) $session->opening_cash + $cashIn),
        ];
    }

    public function close(CashSession $session, float $countedCash, ?string $notes = null): CashSession
    {
        $this->guard->require('cash');
        if ($session->status !== CashSession::OPEN) {
            throw new BusinessException('الصندوق مغلق بالفعل', 'cash_session_closed');
        }

        return DB::transaction(function () use ($session, $countedCash, $notes) {
            $expected = $this->summary($session)['expected_cash'];
            $session->update([
                'closed_at' => now(),
                'expected_cash' => $expected,
                'counted_cash' => Money::round($countedCash),
                'difference' => Money::round($countedCash - $expected),
                'status' => CashSession::CLOSED,
                'notes' => $notes ?? $session->notes,
            ]);

            return $session;
        });
    }
}
