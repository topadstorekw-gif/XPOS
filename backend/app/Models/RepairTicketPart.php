<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A spare part on a repair ticket: reserved (held from the POS) → consumed (stock out) | released (back to sellable stock). */
class RepairTicketPart extends Model
{
    public const RESERVED = 'reserved';
    public const CONSUMED = 'consumed';
    public const RELEASED = 'released';
    public const SCRAPPED = 'scrapped'; // the whole line went to the damaged log

    protected $fillable = [
        'repair_ticket_id', 'product_id', 'branch_id', 'quantity', 'unit_price', 'unit_cost', 'status', 'user_id', 'technician_id', 'consumed_at', 'released_at',
    ];

    protected $casts = ['quantity' => 'float', 'unit_price' => 'float', 'unit_cost' => 'float', 'consumed_at' => 'datetime', 'released_at' => 'datetime'];

    public function ticket(): BelongsTo { return $this->belongsTo(RepairTicket::class, 'repair_ticket_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class)->withTrashed(); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function technician(): BelongsTo { return $this->belongsTo(User::class, 'technician_id'); }
}
