<?php

namespace App\Services\License;

use App\Exceptions\BusinessException;
use App\Models\License;
use App\Models\LicenseAuditLog;
use App\Models\User;

/**
 * Central license registry (vendor side).
 * Kill-switch = status "suspended": customer installations lock on their next check (HTTP 423)
 * and come back as soon as the license is restored. No customer data is ever touched.
 */
class LicenseAdminService
{
    public const FIELDS = ['customer_name', 'contact', 'plan', 'max_branches', 'max_users', 'starts_at', 'expires_at', 'domain', 'notes'];

    public function __construct(protected LicenseGuard $guard) {}

    public function create(array $data, User $user, ?string $ip): License
    {
        $this->guard->require('settings');

        $license = License::create(array_intersect_key($data, array_flip(self::FIELDS)) + ['key' => $this->uniqueKey(), 'status' => 'active']);
        $this->audit($license, 'created', $user, null, $license->only(self::FIELDS), $ip);

        return $license;
    }

    public function update(License $license, array $data, User $user, ?string $ip, string $action = 'updated'): License
    {
        $this->guard->require('settings');
        $before = $license->only(self::FIELDS);
        $license->update(array_intersect_key($data, array_flip(self::FIELDS)));
        $this->audit($license, $action, $user, $before, $license->only(self::FIELDS), $ip);

        return $license;
    }

    /** Kill-switch: stop (suspend) or restore. */
    public function setStatus(License $license, bool $active, User $user, ?string $ip, ?string $reason = null): License
    {
        $this->guard->require('settings');
        $to = $active ? 'active' : 'suspended';
        if ($license->status === $to) {
            throw new BusinessException($active ? __('الترخيص فعال بالفعل') : __('الترخيص موقوف بالفعل'), 'no_change');
        }
        $before = ['status' => $license->status, 'suspend_reason' => $license->suspend_reason];
        $license->update(['status' => $to, 'suspend_reason' => $active ? null : $reason]);
        $this->audit($license, $active ? 'restored' : 'suspended', $user, $before, ['status' => $to, 'suspend_reason' => $license->suspend_reason], $ip, $reason);

        return $license;
    }

    public function renew(License $license, ?string $expiresAt, User $user, ?string $ip): License
    {
        $this->guard->require('settings');

        return $this->update($license, ['expires_at' => $expiresAt], $user, $ip, 'renewed');
    }

    /** New key: the old key stops working on the next check of the installation. */
    public function regenerate(License $license, User $user, ?string $ip): License
    {
        $this->guard->require('settings');
        $old = $license->key;
        $license->update(['key' => $this->uniqueKey()]);
        $this->audit($license, 'key_regenerated', $user, ['key' => $this->mask($old)], ['key' => $this->mask($license->key)], $ip);

        return $license;
    }

    public function audit(?License $license, string $action, ?User $user, ?array $before, ?array $after, ?string $ip, ?string $notes = null): void
    {
        LicenseAuditLog::create(['license_id' => $license?->id, 'action' => $action, 'user_id' => $user?->id, 'before' => $before, 'after' => $after, 'ip' => $ip, 'notes' => $notes]);
        app(\App\Services\ActivityLogger::class)->change('license.'.$action, $license, $before, $after, ['notes' => $notes]);
    }

    protected function uniqueKey(): string
    {
        do {
            $key = License::generateKey();
        } while (License::query()->where('key', $key)->exists());

        return $key;
    }

    protected function mask(string $key): string
    {
        return substr($key, 0, 10).'…'.substr($key, -4);
    }
}
