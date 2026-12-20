<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Branch;
use App\Models\Payment;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Models\User;
use App\Services\License\LicenseGuard;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Payables: supplier balance, statement and payment / refund vouchers.
 * balance > 0 → we owe the supplier · balance < 0 → the supplier owes us (advance / refund due).
 * credit increases what we owe · debit decreases it.
 */
class SupplierAccountService
{
    public function __construct(
        protected LicenseGuard $guard,
        protected NumberGenerator $numbers,
        protected CashSessionService $cash,
    ) {}

    public function credit(Supplier $supplier, float $amount, string $type, ?Model $reference, ?User $user, ?int $branchId = null, ?string $notes = null): SupplierLedgerEntry
    {
        $this->guard->require('purchases');

        return $this->entry($supplier, 0, $amount, $type, $reference, $user, $branchId, $notes);
    }

    public function debit(Supplier $supplier, float $amount, string $type, ?Model $reference, ?User $user, ?int $branchId = null, ?string $notes = null): SupplierLedgerEntry
    {
        $this->guard->require('purchases');

        return $this->entry($supplier, $amount, 0, $type, $reference, $user, $branchId, $notes);
    }

    protected function entry(Supplier $supplier, float $debit, float $credit, string $type, ?Model $reference, ?User $user, ?int $branchId, ?string $notes): SupplierLedgerEntry
    {
        $locked = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);
        $locked->balance = Money::round((float) $locked->balance + $credit - $debit);
        $locked->save();
        $supplier->setRawAttributes($locked->getAttributes(), true);

        return SupplierLedgerEntry::create([
            'supplier_id' => $locked->id, 'branch_id' => $branchId, 'type' => $type,
            'debit' => Money::round($debit), 'credit' => Money::round($credit), 'balance_after' => $locked->balance,
            'reference_type' => $reference?->getMorphClass(), 'reference_id' => $reference?->getKey(),
            'user_id' => $user?->id, 'notes' => $notes,
        ]);
    }

    /** New supplier with an opening balance (> 0 we owe · < 0 they owe us). */
    public function opening(Supplier $supplier, float $amount, ?User $user): void
    {
        $this->guard->require('purchases');
        $amount = Money::round($amount);
        if (Money::isZero($amount)) {
            return;
        }
        $amount > 0
            ? $this->credit($supplier, $amount, 'opening', null, $user, $supplier->branch_id, __('رصيد افتتاحي'))
            : $this->debit($supplier, -$amount, 'opening', null, $user, $supplier->branch_id, __('رصيد افتتاحي'));
    }

    /**
     * pay: we pay the supplier (سند صرف) — allocated to open purchase invoices, oldest first.
     * receive: the supplier pays us back (سند قبض) — only while they owe us.
     */
    public function voucher(Supplier $supplier, string $direction, float $amount, string $method, int $branchId, User $user, ?string $reference = null, ?string $notes = null): SupplierPayment
    {
        $this->guard->require('purchases');
        $amount = Money::round($amount);

        return DB::transaction(function () use ($supplier, $direction, $amount, $method, $branchId, $user, $reference, $notes) {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);
            if ($amount <= 0) {
                throw new BusinessException(__('المبلغ يجب أن يكون أكبر من صفر'), 'invalid_amount');
            }
            if ($direction === SupplierPayment::RECEIVE && $amount > -(float) $supplier->balance + 0.0005) {
                throw new BusinessException(__('المبلغ أكبر من المستحق لنا على المورد (:amount)', ['amount' => Money::round(max(-(float) $supplier->balance, 0))]), 'amount_exceeds_balance');
            }

            // Cash goes through the open drawer when there is one (not required: payments may come from the safe)
            $session = $method === Payment::CASH ? $this->cash->sessionFor($user, $branchId, false) : null;
            $pay = $direction === SupplierPayment::PAY;

            $voucher = SupplierPayment::create([
                'number' => $this->numbers->next($pay ? 'SPY' : 'SRC', Branch::find($branchId)),
                'supplier_id' => $supplier->id, 'branch_id' => $branchId, 'user_id' => $user->id,
                'cash_session_id' => $session?->id, 'direction' => $direction, 'method' => $method,
                'amount' => $amount, 'reference' => $reference, 'notes' => $notes,
            ]);

            Payment::create([
                'branch_id' => $branchId, 'user_id' => $user->id, 'cash_session_id' => $session?->id,
                'supplier_payment_id' => $voucher->id, 'method' => $method,
                'amount' => $pay ? -$amount : $amount, 'reference' => $reference,
            ]);

            if ($pay) {
                $remaining = $amount;
                $open = PurchaseInvoice::query()->where('supplier_id', $supplier->id)->where('status', PurchaseInvoice::POSTED)
                    ->where('due_amount', '>', 0)->orderBy('invoice_date')->orderBy('id')->lockForUpdate()->get();
                foreach ($open as $invoice) {
                    if ($remaining <= 0.0005) {
                        break;
                    }
                    $applied = Money::round(min($remaining, (float) $invoice->due_amount));
                    SupplierPaymentAllocation::create(['supplier_payment_id' => $voucher->id, 'purchase_invoice_id' => $invoice->id, 'amount' => $applied]);
                    $invoice->paid_amount = Money::round((float) $invoice->paid_amount + $applied);
                    $invoice->due_amount = Money::round((float) $invoice->due_amount - $applied);
                    $invoice->save();
                    $remaining = Money::round($remaining - $applied);
                }
                $this->debit($supplier, $amount, 'payment', $voucher, $user, $branchId, $notes);
            } else {
                $this->credit($supplier, $amount, 'refund', $voucher, $user, $branchId, $notes);
            }

            return $voucher->load('allocations.invoice:id,number,total,due_amount');
        });
    }

    /** Statement with running balance. */
    public function statement(Supplier $supplier, ?string $from = null, ?string $to = null): array
    {
        $this->guard->require('purchases');
        $q = SupplierLedgerEntry::query()->where('supplier_id', $supplier->id);

        $opening = 0.0;
        if ($from) {
            $before = (clone $q)->where('created_at', '<', $from)->orderByDesc('id')->first();
            $opening = (float) ($before?->balance_after ?? 0);
            $q->where('created_at', '>=', $from);
        }
        if ($to) {
            $q->where('created_at', '<=', $to.' 23:59:59');
        }
        $entries = $q->orderBy('id')->with('reference')->get()->map(function (SupplierLedgerEntry $e) {
            $ref = $e->reference;
            $row = $e->only(['id', 'type', 'debit', 'credit', 'balance_after', 'notes', 'reference_type', 'reference_id']);
            $row['date'] = $e->created_at?->toDateTimeString();
            $row['reference_number'] = $ref?->number ?? null;
            $row['kind'] = $ref instanceof PurchaseInvoice ? 'purchase' : ($ref instanceof SupplierPayment ? 'voucher' : null);

            return $row;
        });

        return [
            'supplier' => $supplier->only(['id', 'name', 'phone', 'balance']),
            'opening_balance' => Money::round($opening),
            'total_debit' => Money::round($entries->sum('debit')),
            'total_credit' => Money::round($entries->sum('credit')),
            'closing_balance' => Money::round((float) ($entries->last()['balance_after'] ?? $opening)),
            'entries' => $entries->values(),
        ];
    }
}
