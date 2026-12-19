<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LicenseActivation extends Model
{
    protected $fillable = ['license_id', 'instance_id', 'domain', 'ip_address', 'app_version', 'php_version', 'branches_count', 'is_blocked', 'first_seen_at', 'last_seen_at'];

    protected $casts = ['is_blocked' => 'boolean', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];

    public function license(): BelongsTo
    {
        return $this->belongsTo(License::class);
    }
}
