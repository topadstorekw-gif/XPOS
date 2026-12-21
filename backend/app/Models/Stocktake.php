<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** الجرد: a count of what is physically in one branch, approved by a manager before it corrects the stock. */
class Stocktake extends Model
{
    public const COUNTING = 'counting';   // جارٍ العدّ
    public const SUBMITTED = 'submitted'; // بانتظار الاعتماد
    public const APPROVED = 'approved';   // معتمد (المخزون صُحّح)
    public const CANCELLED = 'cancelled'; // ملغى

    public const STATUSES = [self::COUNTING, self::SUBMITTED, self::APPROVED, self::CANCELLED];
    public const SCOPES = ['all', 'category', 'used', 'parts'];

    protected $attributes = ['status' => self::COUNTING, 'scope' => 'all'];

    protected $fillable = [
        'number', 'branch_id', 'open_branch_id', 'user_id', 'status', 'scope', 'category_id', 'notes',
        'submitted_at', 'submitted_by', 'approved_at', 'approved_by', 'approval_notes', 'uncounted_as_zero', 'cancelled_at', 'cancelled_by', 'cancel_reason',
        'missing_qty', 'extra_qty', 'missing_cost', 'extra_cost', 'net_cost', 'uncounted', 'reserved_missing', 'moved',
    ];

    protected $casts = [
        'submitted_at' => 'datetime', 'approved_at' => 'datetime', 'cancelled_at' => 'datetime', 'uncounted_as_zero' => 'boolean',
        'missing_qty' => 'float', 'extra_qty' => 'float', 'missing_cost' => 'float', 'extra_cost' => 'float', 'net_cost' => 'float',
        'uncounted' => 'integer', 'reserved_missing' => 'integer', 'moved' => 'integer',
    ];

    /** Approved or cancelled: nothing changes any more, the totals are the stored ones. */
    public function isClosed(): bool
    {
        return in_array($this->status, [self::APPROVED, self::CANCELLED], true);
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::COUNTING => __('جارٍ العدّ'),
            self::SUBMITTED => __('بانتظار الاعتماد'),
            self::APPROVED => __('معتمد'),
            self::CANCELLED => __('ملغى'),
            default => $status,
        };
    }

    public function scopeLabel(): string
    {
        return match ($this->scope) {
            'category' => __('تصنيف: :name', ['name' => $this->category?->name ?? '—']),
            'used' => __('الأجهزة المستعملة'),
            'parts' => __('قطع الغيار'),
            default => __('كل المخزون'),
        };
    }

    public function branch(): BelongsTo { return $this->belongsTo(Branch::class)->withTrashed(); }
    public function category(): BelongsTo { return $this->belongsTo(Category::class)->withTrashed(); }
    public function user(): BelongsTo { return $this->belongsTo(User::class)->withTrashed(); }
    public function submittedBy(): BelongsTo { return $this->belongsTo(User::class, 'submitted_by')->withTrashed(); }
    public function approvedBy(): BelongsTo { return $this->belongsTo(User::class, 'approved_by')->withTrashed(); }
    public function items(): HasMany { return $this->hasMany(StocktakeItem::class); }
    public function devices(): HasMany { return $this->hasMany(StocktakeDevice::class); }
}
