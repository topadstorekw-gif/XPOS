<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\License;
use Illuminate\Http\Request;

/**
 * POST /licenses/verify — public endpoint of the central license server (server mode only).
 * Answers with a payload signed by the Ed25519 private key; installations verify it with the public key.
 */
class LicenseServerController extends Controller
{
    public function verify(Request $request)
    {
        abort_unless(config('xpos.license.server_mode') && config('xpos.license.private_key'), 404);
        $data = $request->validate(['license_key' => 'required|string|max:64', 'domain' => 'nullable|string|max:255', 'app_version' => 'nullable|string|max:30']);

        $license = License::query()->where('key', $data['license_key'])->first();
        $host = strtolower((string) ($data['domain'] ?? ''));

        $status = match (true) {
            ! $license => 'invalid',
            $license->effective_status !== 'active' => $license->effective_status,
            $license->domain && ! app(\App\Services\License\LicenseService::class)->domainMatchesHost($license->domain, $host) => 'invalid_domain',
            default => 'active',
        };

        if ($license) {
            $license->forceFill(['last_check_at' => now(), 'last_domain' => $host ?: null, 'last_version' => $data['app_version'] ?? null])->saveQuietly();
        }

        $payload = json_encode([
            'license_key' => $data['license_key'],
            'status' => $status,
            'domain' => $license?->domain ?: '*',
            'plan' => $license?->plan,
            'customer_name' => $license?->customer_name,
            'expires_at' => $license?->expires_at?->endOfDay()->toIso8601String(),
            'max_branches' => $license?->max_branches,
            'max_users' => $license?->max_users,
            'issued_at' => now()->toIso8601String(),
            'valid_until' => now()->addHours(max(1, (int) config('xpos.license.answer_valid_hours')))->toIso8601String(),
        ], JSON_UNESCAPED_UNICODE);

        $secret = base64_decode((string) config('xpos.license.private_key'), true);

        return response()->json([
            'payload' => base64_encode($payload),
            'signature' => base64_encode(sodium_crypto_sign_detached($payload, $secret)),
        ]);
    }
}
