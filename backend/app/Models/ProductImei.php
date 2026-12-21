<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductImei extends Model
{
    // Standard IMEI lifecycle (the only values stored in product_imeis.status)
    public const IN_STOCK = 'in_stock';                   // متوفر للبيع في فرعه
    public const RESERVED_TRANSFER = 'reserved_transfer'; // محجوز في أمر نقل لم يُستلم
    public const RESERVED_APP = 'reserved_app';           // محجوز لطلب تطبيق
    public const SOLD = 'sold';                           // مباع
    public const RETURNED_INSPECT = 'returned_inspect';   // مرتجع تحت الفحص
    public const DEFECTIVE = 'defective';                 // تالف
    public const RETURNED_SUPPLIER = 'returned_supplier'; // أُرجع للمورد (نهائي)
    public const LOST = 'lost';                           // مفقود في الجرد (خارج المخزون حتى يُعثر عليه)

    public const STATUSES = [
        self::IN_STOCK => 'متوفر', self::RESERVED_TRANSFER => 'محجوز للنقل', self::RESERVED_APP => 'محجوز لطلب تطبيق',
        self::SOLD => 'مباع', self::RETURNED_INSPECT => 'مرتجع تحت الفحص', self::DEFECTIVE => 'تالف',
        self::RETURNED_SUPPLIER => 'مرتجع للمورد', self::LOST => 'مفقود في الجرد',
    ];

    /** Allowed status changes. Anything else is rejected with 409 imei_state_conflict. */
    public const TRANSITIONS = [
        self::IN_STOCK => [self::RESERVED_TRANSFER, self::RESERVED_APP, self::SOLD, self::RETURNED_INSPECT, self::DEFECTIVE, self::RETURNED_SUPPLIER, self::LOST],
        self::RESERVED_TRANSFER => [self::IN_STOCK],
        self::RESERVED_APP => [self::IN_STOCK],
        self::SOLD => [self::IN_STOCK, self::RETURNED_INSPECT, self::DEFECTIVE],
        self::RETURNED_INSPECT => [self::IN_STOCK, self::DEFECTIVE, self::RETURNED_SUPPLIER],
        self::DEFECTIVE => [self::IN_STOCK, self::RETURNED_INSPECT, self::RETURNED_SUPPLIER],
        self::RETURNED_SUPPLIER => [],
        self::LOST => [self::IN_STOCK],
    ];

    public static function canMove(string $from, string $to): bool
    {
        return $from === $to || in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    protected static function booted(): void
    {
        // Central guard: every status change in any service goes through here.
        static::updating(function (self $imei) {
            if ($imei->isDirty('status')) {
                $from = (string) $imei->getOriginal('status');
                $to = (string) $imei->status;
                if (! isset(self::STATUSES[$to]) || ! self::canMove($from, $to)) {
                    throw new \App\Exceptions\BusinessException(
                        __('لا يمكن نقل IMEI :imei من الحالة «:from» إلى «:to»', ['imei' => $imei->imei, 'from' => __(self::STATUSES[$from] ?? $from), 'to' => __(self::STATUSES[$to] ?? $to)]),
                        'imei_state_conflict', 409, ['imei' => $imei->imei, 'from' => $from, 'to' => $to]
                    );
                }
            }
        });
    }

    protected $fillable = [
        'product_id', 'imei', 'imei2', 'serial', 'branch_id', 'status', 'cost',
        'purchase_invoice_id', 'purchase_item_id', 'sale_invoice_id', 'sale_item_id', 'customer_id', 'sold_at', 'app_order_id',
    ];

    protected $casts = ['cost' => 'float', 'sold_at' => 'datetime'];

    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function purchaseInvoice(): BelongsTo { return $this->belongsTo(PurchaseInvoice::class); }
    public function saleInvoice(): BelongsTo { return $this->belongsTo(SaleInvoice::class); }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function histories(): HasMany { return $this->hasMany(ImeiHistory::class)->orderBy('id'); }
}
