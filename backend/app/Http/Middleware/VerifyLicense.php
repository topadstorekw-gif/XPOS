<?php

namespace App\Http\Middleware;

use App\Services\License\LicenseService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Blocks the whole API when the license is missing, expired or suspended (HTTP 402). */
class VerifyLicense
{
    public function __construct(protected LicenseService $license) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->license->enforced()) {
            $state = $this->license->state();
            if (! $state['valid']) {
                return response()->json([
                    'success' => false,
                    'error_code' => $state['code'],
                    'message' => $state['message'],
                    'license' => $state['payload'],
                ], 402);
            }
        }

        return $next($request);
    }
}
