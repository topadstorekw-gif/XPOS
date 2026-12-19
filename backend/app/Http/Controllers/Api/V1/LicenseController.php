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

        return response()->json(['success' => $state['valid'], 'data' => $state], $state['valid'] ? 200 : 402);
    }

    /** POST /license/refresh — owner only: force a new check against the central server */
    public function refresh(Request $request, LicenseService $license)
    {
        abort_unless($request->user()?->isOwner(), 403);

        return $this->ok($license->state(true));
    }
}
