<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only audit trail of license operations. */
class LicenseAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['license_id', 'action', 'user_id', 'before', 'after', 'ip', 'notes'];

    protected $casts = ['before' => 'array', 'after' => 'array'];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function license(): BelongsTo { return $this->belongsTo(License::class); }

    public function delete(): ?bool { return false; } // immutable
}
