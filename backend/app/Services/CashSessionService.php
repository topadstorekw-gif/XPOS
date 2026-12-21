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
            throw new BusinessException(__('يجب فتح الصندوق قبل تسجيل عمليات نقدية'), 'cash_session_required');
        }

        return $session;
    }

    public function open(User $user, int $branchId, float $openingCash, ?string $notes = null): CashSession
    {
        $this->guard->require('cash');
        if ($this->current($user, $branchId)) {
            throw new BusinessException(__('يوجد صندوق مفتوح بالفعل لهذا المستخدم'), 'cash_session_already_open');
        }
        if (! \App\Models\Branch::query()->whereKey($branchId)->where('is_active', true)->exists()) {
            throw new BusinessException(__('الفرع موقوف — لا يمكن فتح وردية جديدة'), 'branch_inactive');
        }

        return CashSession::create([
            'branch_id' => $branchId, 'user_id' => $user->id, 'opened_at' => now(),
            'opening_cash' => Money::round($openingCash), 'status' => CashSession::OPEN, 'notes' => $notes,
        ]);
    }

    /**
     * Shift summary: what came in / went out by source and method, and the cash expected in the drawer.
     * Cash sales are net of change; refunds, expenses and supplier payments are stored as negative amounts.
     */
    public function summary(CashSession $session): array
    {
        $this->guard->require('cash');
        $rows = Payment::query()->where('cash_session_id', $session->id)
            ->selectRaw("method,
                CASE
                    WHEN sale_return_id IS NOT NULL THEN 'returns'
                    WHEN expense_id IS NOT NULL THEN 'expenses'
                    WHEN supplier_payment_id IS NOT NULL THEN 'suppliers'
                    WHEN customer_receipt_id IS NOT NULL THEN 'receipts'
                    WHEN used_purchase_id IS NOT NULL THEN 'used'
                    WHEN repair_ticket_id IS NOT NULL AND amount < 0 THEN 'repair_refunds'
                    WHEN repair_ticket_id IS NOT NULL AND sale_invoice_id IS NULL THEN 'repairs'
                    WHEN sale_invoice_id IS NOT NULL AND amount < 0 THEN 'voids'
                    WHEN sale_invoice_id IS NOT NULL THEN 'sales'
                    ELSE 'other' END AS source,
                SUM(amount) AS total, COUNT(*) AS count")
            ->groupBy('method', 'source')->get();

        $byMethod = $rows->groupBy('method')->map(fn ($g) => ['total' => Money::round($g->sum('total')), 'count' => (int) $g->sum('count')]);
        $bySource = [];
        foreach ($rows as $r) {
            $bySource[$r->source][$r->method] = Money::round((float) $r->total);
        }
        $pick = fn (string $src, ?string $method = null) => Money::round($method
            ? (float) ($bySource[$src][$method] ?? 0)
            : array_sum($bySource[$src] ?? []));

        $invoices = \App\Models\SaleInvoice::query()->where('cash_session_id', $session->id)->where('status', \App\Models\SaleInvoice::COMPLETED);
        $cashIn = (float) ($byMethod['cash']['total'] ?? 0);
        // every non-cash method with a movement in this shift (signed as stored: money out is negative), never part of the drawer
        $electronic = array_map(fn ($m) => [
            'method' => $m, 'label' => Payment::label($m),
            'sales' => $pick('sales', $m), 'receipts' => $pick('receipts', $m),
            'returns' => $pick('returns', $m), 'voids' => $pick('voids', $m),
            'repair_deposits' => $pick('repairs', $m), 'repair_refunds' => $pick('repair_refunds', $m),
            'expenses' => $pick('expenses', $m), 'suppliers' => $pick('suppliers', $m), 'used' => $pick('used', $m),
            'total' => $byMethod[$m]['total'],
        ], Payment::ordered($byMethod->keys()->reject(fn ($m) => $m === Payment::CASH)));

        return [
            'session' => $session->loadMissing('user:id,name', 'branch:id,code,name', 'reviewer:id,name'),
            'by_method' => $byMethod,
            'breakdown' => [
                'sales_cash' => $pick('sales', 'cash'),
                'sales_knet' => $pick('sales', 'knet'),
                'sales_credit' => Money::round((float) (clone $invoices)->sum('due_amount')),
                'invoices' => (clone $invoices)->count(),
                'sales_total' => Money::round((float) (clone $invoices)->sum('total')),
                'receipts_cash' => $pick('receipts', 'cash'),
                'receipts_knet' => $pick('receipts', 'knet'),
                'returns_cash' => $pick('returns', 'cash'),
                'returns_knet' => $pick('returns', 'knet'),
                'returns_total' => Money::round((float) \App\Models\SaleReturn::query()->where('cash_session_id', $session->id)->sum('total')),
                'voids' => $pick('voids'),
                'expenses' => $pick('expenses'),
                'supplier_payments' => $pick('suppliers'),
                'used_purchases' => $pick('used'),
                // قسم الصيانة: deposits on open tickets (they become sales once the ticket is delivered) and refunded deposits
                'repair_deposits' => $pick('repairs', 'cash'),
                'repair_deposits_knet' => $pick('repairs', 'knet'),
                'repair_refunds' => $pick('repair_refunds', 'cash'),
                'repair_refunds_knet' => $pick('repair_refunds', 'knet'),
                'methods' => $electronic,
                'drawer_opens' => \App\Models\DrawerOpen::query()->where('cash_session_id', $session->id)->count(),
            ],
            'expected_cash' => Money::round((float) $session->opening_cash + $cashIn),
        ];
    }

    /** Manager sign-off of a closed shift (notes, e.g. explanation of a shortage). */
    public function review(CashSession $session, User $reviewer, ?string $notes): CashSession
    {
        $this->guard->require('cash');
        if ($session->status !== CashSession::CLOSED) {
            throw new BusinessException(__('لا يمكن مراجعة وردية مفتوحة'), 'cash_session_open', 409);
        }
        if ($session->reviewed_at) {
            throw new BusinessException(__('تمت مراجعة هذه الوردية مسبقاً'), 'already_reviewed', 409);
        }
        $session->update(['reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'review_notes' => $notes]);
        app(ActivityLogger::class)->change('cash.reviewed', $session, null, ['difference' => $session->difference], ['notes' => $notes]);

        return $session->load('reviewer:id,name');
    }

    public function close(CashSession $session, float $countedCash, ?string $notes = null): CashSession
    {
        $this->guard->require('cash');
        if ($session->status !== CashSession::OPEN) {
            throw new BusinessException(__('الصندوق مغلق بالفعل'), 'cash_session_closed');
        }

        return DB::transaction(function () use ($session, $countedCash, $notes) {
            $expected = $this->summary($session)['expected_cash'];
            $session = CashSession::query()->lockForUpdate()->findOrFail($session->id);
            if ($session->status !== CashSession::OPEN) {
                throw new BusinessException(__('الصندوق مغلق بالفعل'), 'cash_session_closed', 409);
            }
            $session->update([
                'closed_at' => now(),
                'expected_cash' => $expected,
                'counted_cash' => Money::round($countedCash),
                'difference' => Money::round($countedCash - $expected),
                'status' => CashSession::CLOSED,
                'notes' => $notes ?? $session->notes,
            ]);

            app(ActivityLogger::class)->change('cash.closed', $session, ['status' => CashSession::OPEN],
                ['status' => CashSession::CLOSED, 'expected' => $expected, 'counted' => (float) $session->counted_cash, 'difference' => (float) $session->difference]);

            return $session;
        });
    }
}
