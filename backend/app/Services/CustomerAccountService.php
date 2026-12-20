<?php

namespace App\Services;

use App\Services\License\LicenseGuard;
use App\Exceptions\BusinessException;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\CustomerReceipt;
use App\Models\Payment;
use App\Models\ReceiptAllocation;
use App\Models\SaleInvoice;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Receivables: customer balance, statement of account, receipt vouchers. */
class CustomerAccountService
{
    public function __construct(
        protected LicenseGuard $guard,
        protected NumberGenerator $numbers,
        protected CashSessionService $cash,
    ) {}

    /** Increase what the customer owes (e.g. deferred part of a sale). */
    public function debit(Customer $customer, float $amount, string $type, ?Model $reference, ?User $user, ?int $branchId = null, ?string $notes = null): CustomerLedgerEntry
    {
        $this->guard->require('customers');
        return $this->entry($customer, $amount, 0, $type, $reference, $user, $branchId, $notes);
    }

    /** Decrease what the customer owes. */
    public function credit(Customer $customer, float $amount, string $type, ?Model $reference, ?User $user, ?int $branchId = null, ?string $notes = null): CustomerLedgerEntry
    {
        $this->guard->require('customers');
        return $this->entry($customer, 0, $amount, $type, $reference, $user, $branchId, $notes);
    }

    protected function entry(Customer $customer, float $debit, float $credit, string $type, ?Model $reference, ?User $user, ?int $branchId, ?string $notes): CustomerLedgerEntry
    {
        $locked = Customer::query()->lockForUpdate()->findOrFail($customer->id);
        $locked->balance = Money::round((float) $locked->balance + $debit - $credit);
        $locked->save();
        $customer->setRawAttributes($locked->getAttributes(), true);

        return CustomerLedgerEntry::create([
            'customer_id' => $locked->id, 'branch_id' => $branchId, 'type' => $type,
            'debit' => $debit, 'credit' => $credit, 'balance_after' => $locked->balance,
            'reference_type' => $reference?->getMorphClass(), 'reference_id' => $reference?->getKey(),
            'user_id' => $user?->id, 'notes' => $notes,
        ]);
    }

    public function assertCreditAllowed(Customer $customer, float $newDebt): void
    {
        $this->guard->require('customers');
        if ($customer->credit_limit !== null && (float) $customer->balance + $newDebt > (float) $customer->credit_limit + 0.0005) {
            throw new BusinessException(
                __('تجاوز الحد الائتماني للعميل (:credit_limit)', ['credit_limit' => $customer->credit_limit]),
                'credit_limit_exceeded', 422,
                ['balance' => (float) $customer->balance, 'credit_limit' => (float) $customer->credit_limit]
            );
        }
    }

    /**
     * Receipt voucher: customer pays (part of) their debt.
     * The amount is allocated to open invoices, oldest first — or to one invoice only ($invoiceId: "pay this invoice's due").
     */
    public function receive(Customer $customer, float $amount, string $method, int $branchId, User $user, ?string $reference = null, ?string $notes = null, ?int $invoiceId = null): CustomerReceipt
    {
        $this->guard->require('customers');
        $amount = Money::round($amount);

        return DB::transaction(function () use ($customer, $amount, $method, $branchId, $user, $reference, $notes, $invoiceId) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);

            if ($amount <= 0) {
                throw new BusinessException(__('المبلغ يجب أن يكون أكبر من صفر'), 'invalid_amount');
            }
            if ($amount > (float) $customer->balance + 0.0005) {
                throw new BusinessException(__('المبلغ أكبر من المستحق على العميل (:balance)', ['balance' => $customer->balance]), 'amount_exceeds_balance');
            }

            $session = $this->cash->sessionFor($user, $branchId, $method === Payment::CASH);

            $receipt = CustomerReceipt::create([
                'number' => $this->numbers->next('RCV', \App\Models\Branch::find($branchId)),
                'customer_id' => $customer->id, 'branch_id' => $branchId, 'user_id' => $user->id,
                'cash_session_id' => $session?->id, 'amount' => $amount, 'method' => $method,
                'reference' => $reference, 'notes' => $notes,
            ]);

            Payment::create([
                'branch_id' => $branchId, 'user_id' => $user->id, 'cash_session_id' => $session?->id,
                'customer_receipt_id' => $receipt->id, 'customer_id' => $customer->id,
                'method' => $method, 'amount' => $amount, 'reference' => $reference,
            ]);

            // FIFO allocation over open invoices
            $remaining = $amount;
            $open = SaleInvoice::query()
                ->where('customer_id', $customer->id)->where('status', SaleInvoice::COMPLETED)
                ->where('due_amount', '>', 0)->when($invoiceId, fn ($q) => $q->whereKey($invoiceId))
                ->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();

            if ($invoiceId && $amount > (float) ($open->first()?->due_amount ?? 0) + 0.0005) {
                throw new BusinessException(__('المبلغ أكبر من المتبقي على الفاتورة (:amount)', ['amount' => Money::round((float) ($open->first()?->due_amount ?? 0))]), 'amount_exceeds_due');
            }

            foreach ($open as $invoice) {
                if ($remaining <= 0.0005) {
                    break;
                }
                $applied = Money::round(min($remaining, (float) $invoice->due_amount));
                ReceiptAllocation::create(['customer_receipt_id' => $receipt->id, 'sale_invoice_id' => $invoice->id, 'amount' => $applied]);

                $invoice->paid_amount = Money::round((float) $invoice->paid_amount + $applied);
                $invoice->due_amount = Money::round((float) $invoice->due_amount - $applied);
                $invoice->payment_status = Money::isZero((float) $invoice->due_amount) ? SaleInvoice::PAID : SaleInvoice::PARTIAL;
                $invoice->save();
                $remaining = Money::round($remaining - $applied);
            }

            $this->credit($customer, $amount, 'receipt', $receipt, $user, $branchId, $notes);

            return $receipt->load('allocations.invoice:id,number,total,due_amount');
        });
    }

    /** Statement of account with opening balance for a date range. */
    public function statement(Customer $customer, ?string $from = null, ?string $to = null): array
    {
        $this->guard->require('customers');
        $q = CustomerLedgerEntry::query()->where('customer_id', $customer->id);

        $opening = 0.0;
        if ($from) {
            $before = (clone $q)->where('created_at', '<', $from)->orderByDesc('id')->first();
            $opening = (float) ($before?->balance_after ?? 0);
            $q->where('created_at', '>=', $from);
        }
        if ($to) {
            $q->where('created_at', '<=', $to.' 23:59:59');
        }

        $entries = $q->orderBy('id')->with('reference')->get();

        return [
            'customer' => $customer->only(['id', 'name', 'phone', 'balance', 'credit_limit']),
            'opening_balance' => Money::round($opening),
            'total_debit' => Money::round($entries->sum('debit')),
            'total_credit' => Money::round($entries->sum('credit')),
            'closing_balance' => Money::round((float) ($entries->last()?->balance_after ?? $opening)),
            'entries' => $entries,
        ];
    }
}
