<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** Central license registry entry. Never deleted: suspended / restored only (kill-switch). */
class License extends Model
{
    public const SUBSCRIPTION = 'subscription';
    public const LIFETIME = 'lifetime';

    protected $fillable = ['key', 'customer_name', 'contact', 'plan', 'max_branches', 'max_users', 'starts_at', 'expires_at',
        'status', 'domain', 'suspend_reason', 'notes', 'last_check_at', 'last_domain', 'last_version'];

    protected $casts = ['starts_at' => 'date:Y-m-d', 'expires_at' => 'date:Y-m-d', 'last_check_at' => 'datetime', 'max_branches' => 'integer', 'max_users' => 'integer'];

    protected $appends = ['effective_status'];

    /** active | expired | suspended */
    public function getEffectiveStatusAttribute(): string
    {
        if ($this->status === 'suspended') {
            return 'suspended';
        }
        if ($this->expires_at && $this->expires_at->endOfDay()->isPast()) {
            return 'expired';
        }

        return 'active';
    }

    public static function generateKey(): string
    {
        return 'XPOS-'.implode('-', str_split(strtoupper(Str::random(20)), 5));
    }

    public function audits(): HasMany { return $this->hasMany(LicenseAuditLog::class)->latest('id'); }
}
