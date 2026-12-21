<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class Payment extends Model
{
    public const CASH = 'cash';
    public const KNET = 'knet';
    public const TRANSFER = 'transfer';
    public const WAMD = 'wamd'; // the Kuwaiti instant transfer
    public const LINK = 'link'; // paid through a payment link (recorded only, no gateway)

    protected $fillable = [
        'branch_id', 'user_id', 'cash_session_id', 'sale_invoice_id', 'customer_receipt_id', 'supplier_payment_id', 'expense_id', 'sale_return_id', 'used_purchase_id', 'repair_ticket_id',
        'customer_id', 'method', 'amount', 'reference',
    ];

    protected $casts = ['amount' => 'float'];

    /** method => label, in the request language. Which methods are accepted where: config/xpos.php. */
    public static function labels(): array
    {
        return [
            self::CASH => __('كاش'), self::KNET => __('كي نت'), self::TRANSFER => __('تحويل بنكي'),
            self::WAMD => __('ومض'), self::LINK => __('رابط دفع'),
        ];
    }

    public static function label(string $method): string
    {
        return self::labels()[$method] ?? $method;
    }

    /** Stored methods in display order: the customer methods as configured, then any other one found in the data. */
    public static function ordered(iterable $methods): array
    {
        $found = collect($methods)->unique();
        $known = collect(config('xpos.payment_methods'));

        return $known->intersect($found)->merge($found->diff($known))->values()->all();
    }

    /**
     * The payments held now. Money given back keeps the old rows and adds negative ones (an edited sale, the excess of a
     * repair deposit), so each negative amount is taken off the earlier payments of the same method, oldest first.
     * The web's twin: currentPayments() in frontend/src/lib/paymentMethods.ts. The given rows are not changed.
     */
    public static function current(iterable $rows): Collection
    {
        $live = collect();
        foreach (collect($rows)->sortBy('id') as $row) {
            if ($row->amount >= 0) {
                $live->push(clone $row);
                continue;
            }
            $left = -$row->amount;
            foreach ($live->where('method', $row->method) as $p) {
                $cut = min($p->amount, $left);
                $p->amount = Money::round($p->amount - $cut);
                $left = Money::round($left - $cut);
            }
        }

        return $live->filter(fn (self $p) => $p->amount > 0)->values();
    }

    /** The payments the customer's copy of an invoice shows. A voided one gave everything back: it still lists what was paid. */
    public static function onInvoice(SaleInvoice $invoice): Collection
    {
        return $invoice->status === SaleInvoice::VOIDED ? $invoice->payments->where('amount', '>', 0)->values() : self::current($invoice->payments);
    }

    /** Reference of a payment given back: the reason, cut to the 100 characters of the column (kept in full on the invoice / ticket). */
    public static function refundReference(string $reason): string
    {
        return mb_substr('REFUND: '.$reason, 0, 100);
    }

    public function saleInvoice(): BelongsTo { return $this->belongsTo(SaleInvoice::class); }
    public function receipt(): BelongsTo { return $this->belongsTo(CustomerReceipt::class, 'customer_receipt_id'); }
}
