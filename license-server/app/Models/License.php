<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class License extends Model
{
    use SoftDeletes;

    public const PLANS = ['monthly', 'yearly', 'lifetime'];
    public const STATUSES = ['active', 'suspended', 'expired'];

    protected $attributes = ['status' => 'active', 'max_branches' => 1, 'max_instances' => 1];

    protected $fillable = [
        'key', 'customer_name', 'customer_email', 'customer_phone', 'domain', 'plan', 'status', 'starts_at', 'expires_at',
        'max_branches', 'max_users', 'max_instances', 'features', 'price', 'notes', 'last_check_at',
    ];

    protected $casts = [
        'starts_at' => 'datetime', 'expires_at' => 'datetime', 'last_check_at' => 'datetime',
        'features' => 'array', 'price' => 'float',
    ];

    public static function generateKey(): string
    {
        do {
            $key = 'XPOS-'.implode('-', str_split(strtoupper(Str::random(20)), 5));
        } while (static::withTrashed()->where('key', $key)->exists());

        return $key;
    }

    public function activations(): HasMany
    {
        return $this->hasMany(LicenseActivation::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(LicenseEvent::class)->latest('id');
    }

    /** Status taking expiry into account. */
    public function effectiveStatus(): string
    {
        if ($this->status === 'active' && $this->expires_at && $this->expires_at->isPast()) {
            return 'expired';
        }

        return $this->status;
    }
}
