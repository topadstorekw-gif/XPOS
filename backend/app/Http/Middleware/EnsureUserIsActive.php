<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && (! $user->is_active || ($user->branch && ! $user->branch->is_active && ! $user->hasAllBranches()))) {
            $user->currentAccessToken()?->delete();

            return response()->json(['success' => false, 'error_code' => 'account_disabled', 'message' => __('الحساب أو الفرع موقوف')], 403);
        }

        return $next($request);
    }
}
