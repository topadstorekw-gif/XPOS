<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessException;
use App\Services\License\LicenseGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

abstract class Controller
{
    /** Uniform JSON envelope: { success, message, data, meta? } */
    protected function ok(mixed $data = null, ?string $message = null, int $status = 200): JsonResponse
    {
        // License guard on every API answer (public paths excepted)
        if (! LicenseGuard::isPublicPath(request())) {
            app(LicenseGuard::class)->require('api');
        }

        if ($data instanceof LengthAwarePaginator) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => $data->items(),
                'meta' => [
                    'current_page' => $data->currentPage(),
                    'per_page' => $data->perPage(),
                    'total' => $data->total(),
                    'last_page' => $data->lastPage(),
                ],
            ], $status);
        }

        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }

    protected function created(mixed $data = null, ?string $message = null): JsonResponse
    {
        return $this->ok($data, $message ?? __('تم الإنشاء بنجاح'), 201);
    }

    /**
     * Branch the request acts on.
     * - Owner / company manager: ?branch_id= (or body) — required unless $nullable (= whole company).
     * - Branch manager / cashier: always their own branch.
     */
    protected function branchId(Request $request, bool $nullable = false): ?int
    {
        $user = $request->user();
        $requested = $request->input('branch_id');

        if (! $user->hasAllBranches()) {
            if ($requested && (int) $requested !== (int) $user->branch_id) {
                if ($user->canAccessBranch((int) $requested)) {
                    return (int) $requested; // one of the user's extra branches
                }
                throw new BusinessException(__('لا تملك صلاحية الوصول لهذا الفرع'), 'branch_forbidden', 403);
            }

            return (int) $user->branch_id;
        }

        if (! $requested) {
            if ($nullable) {
                return null;
            }
            if ($user->branch_id) {
                return (int) $user->branch_id;
            }
            throw new BusinessException(__('يرجى تحديد الفرع branch_id'), 'branch_required');
        }

        return (int) $requested;
    }

    protected function authorizeBranch(Request $request, ?int $branchId): void
    {
        if (! $request->user()->canAccessBranch($branchId)) {
            throw new BusinessException(__('لا تملك صلاحية الوصول لهذا الفرع'), 'branch_forbidden', 403);
        }
    }

    protected function perPage(Request $request): int
    {
        return min(max((int) $request->integer('per_page', 25), 1), 200);
    }
}
