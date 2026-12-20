<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** قسم الصيانة: one device received for repair, from intake to delivery (or cancellation). */
class RepairTicket extends Model
{
    public const RECEIVED = 'received';             // استلام للفحص
    public const AWAITING = 'awaiting_approval';    // بانتظار موافقة العميل
    public const IN_REPAIR = 'in_repair';           // قيد الإصلاح
    public const READY = 'ready';                   // جاهز للتسليم
    public const DELIVERED = 'delivered';           // تم التسليم والتحصيل
    public const CANCELLED = 'cancelled';           // مرفوض / ملغى

    public const STATUSES = [self::RECEIVED, self::AWAITING, self::IN_REPAIR, self::READY, self::DELIVERED, self::CANCELLED];
    public const OPEN = [self::RECEIVED, self::AWAITING, self::IN_REPAIR, self::READY];

    /** Status changes allowed through the "status" action (delivery and cancellation have their own actions). */
    public const FLOW = [
        self::RECEIVED => [self::AWAITING, self::IN_REPAIR],
        self::AWAITING => [self::IN_REPAIR, self::RECEIVED],
        self::IN_REPAIR => [self::READY, self::AWAITING],
        self::READY => [self::IN_REPAIR],
    ];

    public const DEVICE_TYPES = ['phone', 'tablet', 'laptop', 'watch', 'other'];
    public const CHECKS = ['screen', 'touch', 'network', 'battery', 'fingerprint', 'camera', 'speaker', 'charging'];

    protected $fillable = [
        'number', 'branch_id', 'customer_id', 'customer_name', 'customer_phone', 'device_type', 'device_model', 'imei', 'imei2', 'serial',
        'passcode', 'issue', 'checklist', 'accessories', 'photos', 'diagnosis', 'technician_id', 'user_id', 'status', 'labor', 'discount', 'deposit',
        'promised_at', 'public_token', 'quote_sent_at', 'approved_at', 'approved_via', 'customer_decision', 'customer_decided_at', 'warranty_days', 'warranty_terms', 'warranty_start', 'warranty_end',
        'sale_invoice_id', 'delivered_at', 'delivered_by', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'notes',
    ];

    protected $casts = [
        'checklist' => 'array', 'photos' => 'array', 'labor' => 'float', 'discount' => 'float', 'deposit' => 'float',
        'promised_at' => 'date', 'quote_sent_at' => 'datetime', 'approved_at' => 'datetime', 'customer_decided_at' => 'datetime', 'warranty_start' => 'date', 'warranty_end' => 'date',
        'delivered_at' => 'datetime', 'cancelled_at' => 'datetime', 'warranty_days' => 'integer',
    ];

    protected $hidden = ['public_token', 'passcode'];

    protected $appends = ['photo_urls'];

    protected static function booted(): void
    {
        static::creating(function (RepairTicket $t) {
            $t->public_token ??= (string) Str::uuid();
        });
    }

    public function getPhotoUrlsAttribute(): array
    {
        return array_map(fn ($p) => Storage::disk('public')->url($p), $this->photos ?? []);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** Parts can be added / removed / repriced until the repair is finished. */
    public function partsEditable(): bool
    {
        return in_array($this->status, [self::RECEIVED, self::AWAITING, self::IN_REPAIR], true);
    }

    /** Customer quote / approval page (no login), in the request language by default. */
    public function publicUrl(?string $lang = null): string
    {
        $lang ??= app()->getLocale();
        $base = rtrim(config('xpos.repair_public_url'), '/');

        return $base.'/'.$this->public_token.($lang === 'en' ? '?lang=en' : '');
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::RECEIVED => __('استلام للفحص'),
            self::AWAITING => __('بانتظار موافقة العميل'),
            self::IN_REPAIR => __('قيد الإصلاح'),
            self::READY => __('جاهز للتسليم'),
            self::DELIVERED => __('تم التسليم والتحصيل'),
            self::CANCELLED => __('مرفوض / ملغى'),
            default => $status,
        };
    }

    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function technician(): BelongsTo { return $this->belongsTo(User::class, 'technician_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function deliveredBy(): BelongsTo { return $this->belongsTo(User::class, 'delivered_by'); }
    public function cancelledBy(): BelongsTo { return $this->belongsTo(User::class, 'cancelled_by'); }
    public function invoice(): BelongsTo { return $this->belongsTo(SaleInvoice::class, 'sale_invoice_id'); }
    public function parts(): HasMany { return $this->hasMany(RepairTicketPart::class); }
    public function scraps(): HasMany { return $this->hasMany(RepairScrap::class); }
    public function payments(): HasMany { return $this->hasMany(Payment::class); }
}
