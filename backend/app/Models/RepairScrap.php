<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** سجل التالف: a part damaged during a repair (mishandling), linked to the technician and the ticket. */
class RepairScrap extends Model
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    protected $fillable = [
        'repair_ticket_id', 'repair_ticket_part_id', 'branch_id', 'product_id', 'quantity', 'unit_cost', 'status', 'reason',
        'technician_id', 'user_id', 'decided_by', 'decided_at', 'decision_notes',
    ];

    protected $casts = ['quantity' => 'float', 'unit_cost' => 'float', 'decided_at' => 'datetime'];

    public function ticket(): BelongsTo { return $this->belongsTo(RepairTicket::class, 'repair_ticket_id'); }
    public function part(): BelongsTo { return $this->belongsTo(RepairTicketPart::class, 'repair_ticket_part_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class)->withTrashed(); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function technician(): BelongsTo { return $this->belongsTo(User::class, 'technician_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function decider(): BelongsTo { return $this->belongsTo(User::class, 'decided_by'); }
}
