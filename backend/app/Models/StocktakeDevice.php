<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One device of a stocktake: expected in the branch and / or scanned by the clerk. */
class StocktakeDevice extends Model
{
    public const EXPECTED = 'expected';     // in the snapshot, not scanned (yet)
    public const FOUND = 'found';           // scanned, belongs to the branch stock
    public const UNEXPECTED = 'unexpected'; // scanned, but the system does not have it in the branch

    // result, fixed when the stocktake is closed
    public const MISSING = 'missing';
    public const RESERVED = 'reserved';

    protected $attributes = ['state' => self::EXPECTED, 'in_snapshot' => false, 'cost' => 0];

    protected $fillable = [
        'stocktake_id', 'stocktake_item_id', 'product_id', 'product_imei_id', 'code', 'in_snapshot', 'state',
        'reason', 'reason_status', 'reason_branch_id', 'result', 'cost', 'scanned_by', 'scanned_at',
    ];

    protected $casts = ['in_snapshot' => 'boolean', 'cost' => 'float', 'scanned_at' => 'datetime'];

    /** Why an unexpected device is not in the branch stock (the approver fixes it by a purchase, a return or a transfer). */
    public function reasonLabel(): ?string
    {
        return match ($this->reason) {
            'unknown' => __('غير مسجل في النظام'),
            'sold' => __('مباع'),
            'other_branch' => __('مسجل في فرع آخر: :branch', ['branch' => $this->reasonBranch?->name ?? '—']),
            'status' => __(ProductImei::STATUSES[$this->reason_status] ?? (string) $this->reason_status),
            default => null,
        };
    }

    public function stocktake(): BelongsTo { return $this->belongsTo(Stocktake::class); }
    public function item(): BelongsTo { return $this->belongsTo(StocktakeItem::class, 'stocktake_item_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class)->withTrashed(); }
    public function imei(): BelongsTo { return $this->belongsTo(ProductImei::class, 'product_imei_id'); }
    public function reasonBranch(): BelongsTo { return $this->belongsTo(Branch::class, 'reason_branch_id')->withTrashed(); }
    public function scannedBy(): BelongsTo { return $this->belongsTo(User::class, 'scanned_by')->withTrashed(); }
}
