<?php

namespace App\Services\License;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * System-wide License Guard.
 *
 * 1. VerifyLicense (global API middleware) calls establish(): the Ed25519-signed answer of the
 *    central server is verified and a request-bound LicenseContext signed with HMAC is attached.
 * 2. Every core module calls require('<module>') before doing anything:
 *    auth, sales, purchases, inventory, imei, transfers, customers, cash, reports, settings, api.
 *    require() re-checks: context present + HMAC valid + bound to this request, the server
 *    signature, expiry, grace window, licensed domain vs. the real request host, module enabled.
 *
 * So removing the middleware, a route, or a single call does not unlock anything: the remaining
 * modules have no valid context and lock themselves (HTTP 423 LICENSE_LOCKED).
 *
 * Kill-switch policy: this class only REFUSES to work. It never deletes, truncates or edits data.
 */
class LicenseGuard
{
    public const ATTRIBUTE = 'xpos.license_context';

    /** Paths that work without a license (status screens, first-time setup, public invoice link). */
    public const PUBLIC_PATHS = [
        'api/v1/license/status',
        'api/v1/setup/status',
        'api/v1/setup',
        'api/v1/public/invoices/*',
        'api/v1/whatsapp/webhook/status',
    ];

    /** Modules a license can disable through payload.features.disabled_modules */
    public const MODULES = ['auth', 'sales', 'purchases', 'inventory', 'imei', 'transfers', 'customers', 'cash', 'reports', 'settings', 'api', 'repairs'];

    public function __construct(protected LicenseService $license) {}

    public function enforced(): bool
    {
        return $this->license->enforced();
    }

    public static function isPublicPath(Request $request): bool
    {
        return $request->is(...self::PUBLIC_PATHS);
    }

    /** Called by the gate (middleware). Throws when the license does not allow running. */
    public function establish(Request $request): ?LicenseContext
    {
        if (! $this->enforced()) {
            return null;
        }

        if (($existing = $request->attributes->get(self::ATTRIBUTE)) instanceof LicenseContext && $this->verifyContext($existing, $request)) {
            return $existing;
        }

        $state = $this->license->state();
        if (! $state['valid']) {
            throw new LicenseException($state['message'], $state['code'], ['license' => $state['payload']]);
        }

        $p = $this->license->signedPayload() ?? throw new LicenseException(__('تعذر التحقق من الترخيص'), 'license_unverified');

        $ctx = $this->sign(
            requestId: $this->requestId($request),
            payloadHash: hash('sha256', $p['raw']),
            domain: (string) ($p['data']['domain'] ?? ''),
            expiresAt: $p['data']['expires_at'] ?? null,
            validUntil: $p['data']['valid_until'] ?? null,
            disabled: array_values((array) ($p['data']['features']['disabled_modules'] ?? [])),
        );
        $request->attributes->set(self::ATTRIBUTE, $ctx);

        return $ctx;
    }

    /** Called by every core module. */
    public function require(string $module): void
    {
        if (! $this->enforced()) {
            return;
        }

        $request = app()->bound('request') ? app('request') : null;
        $ctx = $request?->attributes->get(self::ATTRIBUTE);

        if (! $request || ! $ctx instanceof LicenseContext) {
            $this->lock('context_missing', "License context missing for module [{$module}]");
        }
        if (! $this->verifyContext($ctx, $request)) {
            $this->lock('context_invalid', "License context signature invalid for module [{$module}]");
        }

        // Live re-validation (memoised per request inside LicenseService)
        $state = $this->license->state();
        if (! $state['valid']) {
            throw new LicenseException($state['message'], $state['code'], ['license' => $state['payload']]);
        }
        $p = $this->license->signedPayload();
        if (! $p || ! hash_equals($ctx->payloadHash, hash('sha256', $p['raw']))) {
            $this->lock('context_stale', 'License answer changed during the request');
        }
        if ($ctx->expiresAt && Carbon::parse($ctx->expiresAt)->isPast()) {
            throw new LicenseException(__('انتهى الاشتراك، يرجى التجديد'), 'license_expired');
        }
        if (! $ctx->validUntil || Carbon::parse($ctx->validUntil)->isPast()) {
            throw new LicenseException(__('تعذر التحقق من الترخيص، تأكد من اتصال السيرفر بالإنترنت'), 'license_unverified');
        }
        if (! $this->license->domainMatchesHost($ctx->domain, $request->getHost())) {
            throw new LicenseException(__('الترخيص غير صالح لهذا النطاق'), 'license_domain');
        }
        if (in_array($module, $ctx->disabledModules, true)) {
            throw new LicenseException(__('هذه الوحدة غير مشمولة في ترخيصك'), 'module_not_licensed');
        }
    }

    // ------------------------------------------------------------------ internals

    protected function verifyContext(LicenseContext $ctx, Request $request): bool
    {
        return hash_equals($this->mac($ctx->signedFields()), $ctx->mac)
            && hash_equals($ctx->requestId, $this->requestId($request));
    }

    protected function sign(string $requestId, string $payloadHash, string $domain, ?string $expiresAt, ?string $validUntil, array $disabled): LicenseContext
    {
        $unsigned = new LicenseContext($requestId, time(), $payloadHash, $domain, $expiresAt, $validUntil, $disabled, '');

        return new LicenseContext($requestId, $unsigned->issuedAt, $payloadHash, $domain, $expiresAt, $validUntil, $disabled, $this->mac($unsigned->signedFields()));
    }

    protected function mac(string $data): string
    {
        return hash_hmac('sha256', $data, $this->secret());
    }

    /** Secret = build secret (baked + ionCube-encoded) + server public key + APP_KEY. */
    protected function secret(): string
    {
        return hash('sha256', LicenseKeys::BUILD_SECRET.'|'.LicenseKeys::PUBLIC_KEY.'|'.config('app.key'), true);
    }

    /** One random id per request object, so a context cannot be replayed on another request. */
    protected function requestId(Request $request): string
    {
        $id = $request->attributes->get('xpos.request_id');
        if (! $id) {
            $id = Str::random(32);
            $request->attributes->set('xpos.request_id', $id);
        }

        return $id;
    }

    protected function lock(string $reason, string $log): never
    {
        logger()->critical('[XPOS License Guard] '.$log);

        throw new LicenseException(__('تم إيقاف النظام: يرجى التحقق من الترخيص أو إعادة ربط الـ API الرسمي'), $reason);
    }
}
