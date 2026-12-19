<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LicenseVerifier;
use Illuminate\Http\Request;

class VerifyController extends Controller
{
    /**
     * POST /api/v1/licenses/verify   (called by every XPOS installation)
     * { license_key, domain, instance_id, app_version?, branches_count?, php_version? }
     * → { payload: base64(json), signature: base64(ed25519) }
     */
    public function __invoke(Request $request, LicenseVerifier $verifier)
    {
        $data = $request->validate([
            'license_key' => 'required|string|max:64',
            'domain' => 'required|string|max:255',
            'instance_id' => 'required|string|max:64',
            'app_version' => 'nullable|string|max:20',
            'php_version' => 'nullable|string|max:20',
            'branches_count' => 'nullable|integer|min:0',
        ]);

        return response()->json($verifier->verify($data, $request->ip()));
    }
}
