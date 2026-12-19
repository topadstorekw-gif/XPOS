<?php

namespace App\Services;

use App\Models\License;
use App\Models\LicenseActivation;
use App\Models\LicenseEvent;
use Illuminate\Support\Str;

class LicenseVerifier
{
    public function __construct(protected LicenseSigner $signer) {}

    /**
     * Always answers with a signed payload (also for denials), so the client
     * caches the denial and blocks immediately.
     */
    public function verify(array $input, ?string $ip): array
    {
        $license = License::query()->where('key', $input['license_key'])->first();
        $now = now();

        if (! $license) {
            LicenseEvent::record(null, 'verify_unknown_key', ['key' => $input['license_key'], 'domain' => $input['domain']]);

            return $this->answer($input['license_key'], ['status' => 'invalid', 'domain' => '']);
        }

        // Auto-expire
        $status = $license->effectiveStatus();
        if ($status === 'expired' && $license->status !== 'expired') {
            $license->update(['status' => 'expired']);
            LicenseEvent::record($license, 'expired');
        }

        // Domain must match
        if (! $this->domainMatches($license->domain, $input['domain'])) {
            LicenseEvent::record($license, 'verify_domain_mismatch', ['domain' => $input['domain']]);
            $status = 'invalid_domain';
        }

        // Installation (instance) limit
        $activation = $license->activations()->where('instance_id', $input['instance_id'])->first();
        if (! $activation && $status === 'active' && $license->activations()->where('is_blocked', false)->count() >= $license->max_instances) {
            LicenseEvent::record($license, 'verify_instance_limit', ['instance_id' => $input['instance_id'], 'domain' => $input['domain']]);
            $status = 'instance_limit';
        }

        if ($activation?->is_blocked) {
            $status = 'suspended';
        }

        if ($status === 'active' || $activation) {
            LicenseActivation::query()->updateOrCreate(
                ['license_id' => $license->id, 'instance_id' => $input['instance_id']],
                [
                    'domain' => $input['domain'], 'ip_address' => $ip,
                    'app_version' => $input['app_version'] ?? null, 'php_version' => $input['php_version'] ?? null,
                    'branches_count' => (int) ($input['branches_count'] ?? 0),
                    'first_seen_at' => $activation?->first_seen_at ?? $now, 'last_seen_at' => $now,
                ]
            );
        }

        $license->forceFill(['last_check_at' => $now])->saveQuietly();

        // valid_until: how long the client may run without reaching us again
        $validUntil = $now->copy()->addMinutes((int) config('license.grace_minutes'));
        if ($license->expires_at && $license->expires_at->lt($validUntil)) {
            $validUntil = $license->expires_at->copy();
        }

        return $this->answer($license->key, [
            'status' => $status,
            'domain' => $license->domain,
            'plan' => $license->plan,
            'customer_name' => $license->customer_name,
            'expires_at' => $license->expires_at?->toIso8601String(),
            'max_branches' => $license->max_branches,
            'max_users' => $license->max_users,
            'features' => $license->features ?? [],
            'valid_until' => $validUntil->toIso8601String(),
            'instance_id' => $input['instance_id'],
        ]);
    }

    protected function answer(string $key, array $data): array
    {
        return $this->signer->sign(array_merge([
            'license_key' => $key,
            'issued_at' => now()->toIso8601String(),
            'nonce' => Str::random(16),
        ], $data));
    }

    protected function domainMatches(string $licensed, string $requested): bool
    {
        $licensed = strtolower(trim($licensed));
        $requested = strtolower(trim($requested));

        return $licensed === '*' || $requested === $licensed || Str::endsWith($requested, '.'.$licensed);
    }
}
