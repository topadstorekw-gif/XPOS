<?php

namespace App\Http\Middleware;

use App\Services\License\LicenseException;
use App\Services\License\LicenseGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * License gate. Registered GLOBALLY on the "api" group in bootstrap/app.php (ionCube-encoded),
 * and again per route group as "license" (idempotent). Establishes the signed LicenseContext that
 * every core module requires. Locked → HTTP 423 LICENSE_LOCKED. Never touches data.
 */
class VerifyLicense
{
    public function __construct(protected LicenseGuard $guard) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! LicenseGuard::isPublicPath($request)) {
            try {
                $this->guard->establish($request);
            } catch (LicenseException $e) {
                return response()->json($e->toArray(), LicenseException::STATUS);
            }
        }

        return $next($request);
    }
}
