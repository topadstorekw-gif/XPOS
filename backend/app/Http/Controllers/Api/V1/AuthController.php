<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * POST /api/v1/auth/login
     * Returns the token, the user, the branch and the full permissions object
     * so the cashier / manager apps can show or hide buttons.
     */
    public function login(Request $request)
    {
        app(\App\Services\License\LicenseGuard::class)->require('auth');

        $data = $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
            'device_name' => 'nullable|string|max:100',
            'app' => 'nullable|in:cashier,manager',
        ]);

        $login = trim($data['username']);
        $user = User::query()
            ->where('username', $login)->orWhere('email', $login)->orWhere('phone', $login)
            ->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['username' => [__('بيانات الدخول غير صحيحة')]]);
        }
        if (! $user->is_active) {
            throw ValidationException::withMessages(['username' => [__('الحساب موقوف')]]);
        }

        return $this->ok(self::issueToken($user, ($data['app'] ?? 'app').':'.($data['device_name'] ?? 'device')), __('تم تسجيل الدخول'));
    }

    /** GET /api/v1/auth/me */
    public function me(Request $request)
    {
        app(\App\Services\License\LicenseGuard::class)->require('auth');

        return $this->ok(self::profile($request->user()));
    }

    /** POST /api/v1/auth/logout */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        return $this->ok(null, __('تم تسجيل الخروج'));
    }

    /** PUT /api/v1/auth/password */
    public function changePassword(Request $request)
    {
        $data = $request->validate(['current_password' => 'required|current_password', 'password' => 'required|min:8|confirmed']);
        $request->user()->update(['password' => $data['password']]);

        return $this->ok(null, __('تم تغيير كلمة المرور'));
    }

    /** Token + profile, shared by login and first-time setup. */
    public static function issueToken(User $user, string $tokenName): array
    {
        $user->forceFill(['last_login_at' => now()])->save();
        $token = $user->createToken($tokenName)->plainTextToken;

        return array_merge(['token' => $token, 'token_type' => 'Bearer'], self::profile($user));
    }

    public static function profile(User $user): array
    {
        $user->load('role:id,slug,name,level,all_branches', 'branch:id,code,name');
        $map = $user->permissionMap();

        return [
            'user' => $user->only(['id', 'name', 'username', 'email', 'phone', 'is_active', 'last_login_at']),
            'role' => $user->role,
            'branch' => $user->branch,
            'all_branches' => $user->hasAllBranches(),
            // Flat map for quick checks: permissions["sales.void"] === true
            'permissions' => $map,
            // Grouped for building menus: modules.sales.void === true
            'modules' => collect($map)->reduce(function ($carry, $allowed, $key) {
                [$group, $action] = explode('.', $key, 2);
                $carry[$group][$action] = $allowed;

                return $carry;
            }, []),
        ];
    }
}
