<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LicenseEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['license_id', 'user_id', 'type', 'data', 'ip_address'];

    protected $casts = ['data' => 'array'];

    public static function record(?License $license, string $type, array $data = []): void
    {
        static::create([
            'license_id' => $license?->id, 'user_id' => auth()->id(), 'type' => $type,
            'data' => $data ?: null, 'ip_address' => request()?->ip(),
        ]);
    }
}
