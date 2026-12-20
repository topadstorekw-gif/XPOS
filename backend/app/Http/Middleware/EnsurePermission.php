<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Usage: ->middleware('permission:sales.void')           (single)
 *        ->middleware('permission:reports.sales|reports.profit') (any of)
 */
class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $permissions): Response
    {
        $user = $request->user();

        foreach (explode('|', $permissions) as $permission) {
            if ($user?->hasPermission($permission)) {
                return $next($request);
            }
        }

        return response()->json([
            'success' => false,
            'error_code' => 'forbidden',
            'message' => __('ليس لديك صلاحية لتنفيذ هذه العملية'),
            'required_permission' => $permissions,
        ], 403);
    }
}
