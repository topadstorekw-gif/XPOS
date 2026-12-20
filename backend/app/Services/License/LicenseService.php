<?php

namespace App\Services\License;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Client side of the licensing system.
 *
 * Flow:
 *  1. Every `check_interval` minutes the central server is asked to validate the key.
 *  2. The server answers with a payload signed by its Ed25519 private key:
 *       { license_key, domain, status, plan, expires_at, max_branches, issued_at, valid_until }
 *     "valid_until" is chosen by the server (issued_at + grace period).
 *  3. The signed answer is stored encrypted in storage (cache). While the server is
 *     unreachable, the cached answer keeps the system running until "valid_until".
 *  4. Suspended / expired licenses block the system immediately on the next check.
 *
 * Forging the cache is useless: the signature is verified with the public key
 * hard-coded in LicenseKeys (ionCube-encoded in customer builds).
 */
class LicenseService
{
    protected ?array $resolved = null;

    /** @var array|false|null decrypted cache memo (false = known missing) */
    protected array|false|null $cacheMemo = null;

    public function enforced(): bool
    {
        return LicenseKeys::ENCODED_BUILD || (bool) config('xpos.license.enforce');
    }

    public function state(bool $forceRemote = false): array
    {
        if ($this->resolved !== null && ! $forceRemote) {
            return $this->resolved;
        }

        if (! $this->enforced()) {
            return $this->resolved = ['valid' => true, 'code' => 'not_enforced', 'message' => 'License enforcement disabled (development)', 'payload' => null];
        }

        if (! $this->key()) {
            return $this->resolved = $this->fail('license_missing', __('لم يتم إدخال مفتاح الترخيص'));
        }

        $cache = $this->readCache();
        $payload = $cache ? $this->verifySigned($cache['payload'] ?? '', $cache['signature'] ?? '') : null;

        $intervalSec = max(1, (int) config('xpos.license.check_interval')) * 60;
        // A blocked license is re-checked every minute so a reactivation is picked up fast
        if ($payload && ($payload['status'] ?? null) !== 'active') {
            $intervalSec = 60;
        }

        $due = ! $payload || $forceRemote || (time() - (int) ($cache['checked_at'] ?? 0)) >= $intervalSec;

        if ($due) {
            $remote = $this->fetchRemote();
            if ($remote) {
                $payload = $remote;
            } elseif ($payload) {
                Log::warning('License server unreachable, using cached license until '.($payload['valid_until'] ?? '?'));
            }
        }

        return $this->resolved = $this->evaluate($payload);
    }

    /** Contacts the central server; returns a verified payload or null when unreachable. */
    /**
     * The verified server answer currently in use: ['raw' => json string, 'data' => array].
     * Always re-verified against the Ed25519 public key; null when absent or forged.
     */
    public function signedPayload(): ?array
    {
        $cache = $this->readCache();
        if (! $cache) {
            return null;
        }
        $raw = base64_decode((string) ($cache['payload'] ?? ''), true);
        $data = $this->verifySigned((string) ($cache['payload'] ?? ''), (string) ($cache['signature'] ?? ''));

        return $raw !== false && $data ? ['raw' => $raw, 'data' => $data] : null;
    }

    public function fetchRemote(): ?array
    {
        $url = rtrim(LicenseKeys::SERVER_URL ?: (string) config('xpos.license.server_url'), '/').'/api/v1/licenses/verify';

        try {
            $res = Http::timeout(8)->acceptJson()->post($url, [
                'license_key' => $this->key(),
                'domain' => $this->domain(),
                'instance_id' => $this->instanceId(),
                'app_version' => config('app.version', '1.0.0'),
                'branches_count' => \App\Models\Branch::query()->count(),
                'php_version' => PHP_VERSION,
            ]);
        } catch (\Throwable $e) {
            Log::warning('License check failed: '.$e->getMessage());

            return null;
        }

        $body = $res->json();
        if (! is_array($body) || empty($body['payload']) || empty($body['signature'])) {
            return null; // server error / maintenance → fall back to cache
        }

        $payload = $this->verifySigned($body['payload'], $body['signature']);
        if (! $payload) {
            Log::error('License server answer has an invalid signature');

            return null;
        }

        $this->writeCache(['payload' => $body['payload'], 'signature' => $body['signature'], 'checked_at' => time()]);

        return $payload;
    }

    protected function evaluate(?array $p): array
    {
        if (! $p) {
            return $this->fail('license_unverified', __('تعذر التحقق من الترخيص، تأكد من اتصال السيرفر بالإنترنت'));
        }

        if (($p['license_key'] ?? null) !== $this->key()) {
            return $this->fail('license_mismatch', __('مفتاح الترخيص لا يطابق بيانات التحقق'), $p);
        }

        if (($p['status'] ?? null) !== 'active') {
            $msg = match ($p['status'] ?? null) {
                'suspended' => __('تم إيقاف الترخيص، يرجى التواصل مع الدعم'),
                'expired' => __('انتهى الاشتراك، يرجى التجديد'),
                'invalid' => __('مفتاح الترخيص غير صحيح'),
                'invalid_domain' => __('الترخيص غير صالح لهذا النطاق'),
                'instance_limit' => __('تم تجاوز عدد التثبيتات المسموح بها لهذا الترخيص'),
                default => __('الترخيص غير فعال'),
            };

            return $this->fail('license_'.($p['status'] ?? 'inactive'), $msg, $p);
        }

        if (! $this->domainMatches((string) ($p['domain'] ?? ''))) {
            return $this->fail('license_domain', __('الترخيص غير صالح لهذا النطاق'), $p);
        }

        if (! empty($p['expires_at']) && Carbon::parse($p['expires_at'])->isPast()) {
            return $this->fail('license_expired', __('انتهى الاشتراك، يرجى التجديد'), $p);
        }

        if (empty($p['valid_until']) || Carbon::parse($p['valid_until'])->isPast()) {
            return $this->fail('license_unverified', __('تعذر التحقق من الترخيص منذ فترة طويلة، تأكد من اتصال السيرفر بالإنترنت'), $p);
        }

        return ['valid' => true, 'code' => 'active', 'message' => __('الترخيص فعال'), 'payload' => $this->publicPayload($p)];
    }

    protected function fail(string $code, string $message, ?array $payload = null): array
    {
        return ['valid' => false, 'code' => $code, 'message' => $message, 'payload' => $payload ? $this->publicPayload($payload) : null];
    }

    protected function publicPayload(array $p): array
    {
        return array_intersect_key($p, array_flip(['status', 'plan', 'expires_at', 'max_branches', 'max_users', 'domain', 'customer_name', 'valid_until', 'issued_at', 'features']));
    }

    /** License key from .env, or the one entered during first-time setup. */
    public function key(): ?string
    {
        return config('xpos.license.key') ?: \App\Support\CompanySettings::get('license.key');
    }

    public function maxBranches(): ?int
    {
        $p = $this->state()['payload'] ?? null;

        return isset($p['max_branches']) ? (int) $p['max_branches'] : null;
    }

    // ------------------------------------------------------------------ crypto

    protected function verifySigned(string $payloadB64, string $signatureB64): ?array
    {
        $publicKey = base64_decode(LicenseKeys::PUBLIC_KEY !== '__XPOS_LICENSE_PUBLIC_KEY__' ? LicenseKeys::PUBLIC_KEY : (string) config('xpos.license.public_key'), true);
        $payload = base64_decode($payloadB64, true);
        $signature = base64_decode($signatureB64, true);

        if (! $publicKey || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || ! $payload || ! $signature || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }

        if (! sodium_crypto_sign_verify_detached($signature, $payload, $publicKey)) {
            return null;
        }

        $data = json_decode($payload, true);

        return is_array($data) ? $data : null;
    }

    // ------------------------------------------------------------------ cache

    protected function readCache(): ?array
    {
        if ($this->cacheMemo !== null) {
            return $this->cacheMemo ?: null;
        }

        $path = config('xpos.license.cache_path');
        try {
            $data = File::exists($path) ? json_decode(Crypt::decryptString(File::get($path)), true) : null;
        } catch (\Throwable) {
            $data = null;
        }
        $this->cacheMemo = is_array($data) ? $data : false;

        return $this->cacheMemo ?: null;
    }

    protected function writeCache(array $data): void
    {
        $path = config('xpos.license.cache_path');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, Crypt::encryptString(json_encode($data)));
        $this->cacheMemo = $data;
    }

    public function forgetCache(): void
    {
        File::delete(config('xpos.license.cache_path'));
        $this->resolved = null;
        $this->cacheMemo = null;
    }

    // ------------------------------------------------------------------ identity

    public function domain(): string
    {
        return strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
    }

    protected function domainMatches(string $licensed): bool
    {
        return $this->domainMatchesHost($licensed, $this->domain());
    }

    /** "example.com" covers "example.com" and "*.example.com"; "*" covers any host. */
    public function domainMatchesHost(string $licensed, string $host): bool
    {
        $licensed = strtolower(trim($licensed));
        $current = strtolower(trim($host));

        if ($licensed === '*') {
            return true;
        }

        // "example.com" also covers "pos.example.com"
        return $current === $licensed || Str::endsWith($current, '.'.$licensed);
    }

    public function instanceId(): string
    {
        $path = storage_path('app/private/.instance');
        if (! File::exists($path)) {
            File::ensureDirectoryExists(dirname($path));
            File::put($path, (string) Str::uuid());
        }

        return trim(File::get($path));
    }
}
