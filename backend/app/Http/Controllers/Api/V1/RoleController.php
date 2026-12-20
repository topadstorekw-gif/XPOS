<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Services\License\LicenseGuard;
use Illuminate\Http\Request;

class RoleController extends Controller
{
    public function index()
    {
        app(LicenseGuard::class)->require('settings');
        return $this->ok(Role::query()->with('permissions:id,key')->orderByDesc('level')->get()
            ->map(fn ($r) => array_merge($r->only(['id', 'slug', 'name', 'level', 'all_branches']), ['permissions' => $r->permissions->pluck('key')])));
    }

    /** GET /permissions — full catalogue grouped for the permissions screen */
    public function permissions()
    {
        app(LicenseGuard::class)->require('settings');
        return $this->ok(Permission::query()->orderBy('group')->orderBy('id')->get(['key', 'group', 'name', 'is_sensitive'])->groupBy('group'));
    }

    /** PUT /roles/{role}/permissions { "permissions": ["sales.view", ...] } (owner only) */
    public function syncPermissions(Request $request, Role $role)
    {
        app(LicenseGuard::class)->require('settings');
        if (! $request->user()->isOwner()) {
            throw new BusinessException(__('تعديل صلاحيات الأدوار متاح للمالك فقط'), 'forbidden', 403);
        }
        if ($role->slug === Role::OWNER) {
            throw new BusinessException(__('دور المالك يملك كل الصلاحيات دائماً'), 'owner_role_locked');
        }

        $data = $request->validate(['permissions' => 'present|array', 'permissions.*' => 'string|exists:permissions,key']);
        $perms = Permission::query()->whereIn('key', $data['permissions'])->get();

        if ($perms->contains('key', 'licenses.manage')) {
            throw new BusinessException(__('لوحة التراخيص للمالك فقط'), 'owner_only');
        }
        if ($role->slug === Role::CASHIER && ($bad = $perms->firstWhere('is_sensitive', true))) {
            throw new BusinessException(__('الصلاحية :key حساسة ولا يمكن منحها للكاشير', ['key' => $bad->key]), 'sensitive_permission');
        }

        $role->permissions()->sync($perms->pluck('id'));

        return $this->ok(['role' => $role->slug, 'permissions' => $perms->pluck('key')], __('تم تحديث صلاحيات الدور'));
    }
}
