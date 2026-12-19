<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\License\LicenseService;
use Illuminate\Http\Request;

class LicenseController extends Controller
{
    /** GET /license/status — public, so apps can show "subscription expired" screens */
    public function status(LicenseService $license)
    {
        $state = $license->state();

        if ($state['valid']) {
            return response()->json(['success' => true, 'data' => $state]);
        }

        return response()->json([
            'success' => false, 'error_code' => \App\Services\License\LicenseException::CODE,
            'reason' => $state['code'], 'message' => $state['message'], 'data' => $state,
        ], \App\Services\License\LicenseException::STATUS);
    }

    /** POST /license/refresh — owner only: force a new check against the central server */
    public function refresh(Request $request, LicenseService $license)
    {
        abort_unless($request->user()?->isOwner(), 403);
        app(\App\Services\License\LicenseGuard::class)->require('settings');

        return $this->ok($license->state(true));
    }
}
