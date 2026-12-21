<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product of a stocktake. IMEI products are counted device by device (scanned_devices; counted_qty is only 0 = "none found"), the others by quantity. */
class StocktakeItem extends Model
{
    protected $attributes = ['tracks_imei' => false, 'expected_qty' => 0, 'scanned_devices' => 0, 'moved' => false, 'unit_cost' => 0];

    protected $fillable = [
        'stocktake_id', 'product_id', 'tracks_imei', 'expected_qty', 'counted_qty', 'system_qty', 'scanned_devices',
        'baseline_movement_id', 'moved', 'unit_cost', 'counted_by', 'counted_at',
    ];

    protected $casts = [
        'tracks_imei' => 'boolean', 'expected_qty' => 'float', 'counted_qty' => 'float', 'system_qty' => 'float', 'scanned_devices' => 'integer',
        'baseline_movement_id' => 'integer', 'moved' => 'boolean', 'unit_cost' => 'float', 'counted_at' => 'datetime',
    ];

    public function stocktake(): BelongsTo { return $this->belongsTo(Stocktake::class); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class)->withTrashed(); }
    public function countedBy(): BelongsTo { return $this->belongsTo(User::class, 'counted_by')->withTrashed(); }
}
