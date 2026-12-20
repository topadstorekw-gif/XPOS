<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\License\LicenseGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('settings');
        $auth = $request->user();

        $page = User::query()->with('role:id,slug,name,level', 'branch:id,code,name', 'branches:id,name')
            ->withCount('tokens as active_sessions')
            ->when(! $auth->hasAllBranches(), fn ($q) => $q->whereIn('branch_id', $auth->branchIds()))
            ->when($request->filled('branch_id'), fn ($q) => $q->where(fn ($w) => $w->where('branch_id', $request->branch_id)->orWhereHas('branches', fn ($b) => $b->where('branches.id', $request->branch_id))))
            ->when($request->input('status') === 'active', fn ($q) => $q->where('is_active', true))
            ->when($request->input('status') === 'inactive', fn ($q) => $q->where('is_active', false))
            ->when($request->filled('role'), fn ($q) => $q->whereHas('role', fn ($r) => $r->where('slug', $request->role)))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$request->search}%")->orWhere('username', 'like', "%{$request->search}%")))
            ->orderBy('id')->paginate($this->perPage($request));

        return $this->ok($page);
    }

    public function show(Request $request, User $user)
    {
        app(LicenseGuard::class)->require('settings');
        $this->guardTarget($request->user(), $user);

        return $this->ok(array_merge($user->load('role', 'branch', 'branches:id,name')->loadCount('tokens as active_sessions')->toArray(), [
            'permissions' => $user->permissionMap(),
            'overrides' => $user->permissionOverrides->mapWithKeys(fn ($p) => [$p->key => (bool) $p->pivot->allowed]),
        ]));
    }

    public function store(Request $request)
    {
        app(LicenseGuard::class)->require('settings');
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'username' => 'required|string|max:50|unique:users,username',
            'email' => 'nullable|email|unique:users,email',
            'phone' => 'nullable|string|max:30',
            'password' => 'required|string|min:8',
            'role_id' => 'required|exists:roles,id',
            'branch_id' => 'nullable|exists:branches,id',
            'branch_ids' => 'nullable|array',
            'branch_ids.*' => 'exists:branches,id',
            'is_active' => 'boolean',
        ]);

        $role = Role::findOrFail($data['role_id']);
        $this->guardRole($request->user(), $role, $data['branch_id'] ?? null);
        $this->guardBranches($request->user(), $data['branch_ids'] ?? []);
        $this->guardUserLimit();

        $user = DB::transaction(function () use ($data) {
            $user = User::create(collect($data)->except('branch_ids')->all());
            $user->branches()->sync(array_diff($data['branch_ids'] ?? [], [$user->branch_id]));

            return $user;
        });

        return $this->created($user->load('role', 'branch', 'branches:id,name'), __('تم إضافة المستخدم'));
    }

    public function update(Request $request, User $user)
    {
        app(LicenseGuard::class)->require('settings');
        $this->guardTarget($request->user(), $user);

        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'username' => ['sometimes', 'string', 'max:50', Rule::unique('users')->ignore($user->id)],
            'email' => ['nullable', 'email', Rule::unique('users')->ignore($user->id)],
            'phone' => 'nullable|string|max:30',
            'password' => 'nullable|string|min:8',
            'role_id' => 'sometimes|exists:roles,id',
            'branch_id' => 'nullable|exists:branches,id',
            'branch_ids' => 'nullable|array',
            'branch_ids.*' => 'exists:branches,id',
            'is_active' => 'boolean',
        ]);

        if ($user->id === $request->user()->id && (isset($data['role_id']) && (int) $data['role_id'] !== $user->role_id || (isset($data['is_active']) && ! $data['is_active']))) {
            throw new BusinessException(__('لا يمكنك تغيير دورك أو تعطيل حسابك'), 'self_change');
        }
        if (isset($data['role_id']) || array_key_exists('branch_id', $data)) {
            $this->guardRole($request->user(), Role::findOrFail($data['role_id'] ?? $user->role_id), $data['branch_id'] ?? $user->branch_id);
        }
        if (empty($data['password'])) {
            unset($data['password']);
        }

        if (array_key_exists('branch_ids', $data)) {
            $this->guardBranches($request->user(), $data['branch_ids'] ?? []);
            $user->branches()->sync(array_diff($data['branch_ids'] ?? [], [$data['branch_id'] ?? $user->branch_id]));
        }
        $changedPassword = ! empty($data['password']);
        $user->update(collect($data)->except('branch_ids')->all());
        if ((isset($data['is_active']) && ! $data['is_active']) || $changedPassword) {
            $user->tokens()->delete();
        }
        $user->flushPermissionCache();

        return $this->ok($user->load('role', 'branch', 'branches:id,name'), __('تم التحديث'));
    }

    /** PATCH /users/{id}/status {is_active} — disabling signs the user out everywhere. */
    public function status(Request $request, User $user)
    {
        app(LicenseGuard::class)->require('settings');
        $this->guardTarget($request->user(), $user);
        $data = $request->validate(['is_active' => 'required|boolean']);
        if ($user->id === $request->user()->id) {
            throw new BusinessException(__('لا يمكنك تعطيل حسابك'), 'self_change');
        }
        if ($data['is_active']) {
            $this->guardUserLimit($user->id);
        }
        $user->update($data);
        if (! $data['is_active']) {
            $user->tokens()->delete();
        }

        return $this->ok($user->only(['id', 'is_active']), $data['is_active'] ? __('تم تفعيل المستخدم') : __('تم تعطيل المستخدم وإنهاء جلساته'));
    }

    /** POST /users/{id}/reset-password {password} — also ends all sessions. */
    public function resetPassword(Request $request, User $user)
    {
        app(LicenseGuard::class)->require('settings');
        $this->guardTarget($request->user(), $user);
        $data = $request->validate(['password' => 'required|string|min:8']);
        $user->update(['password' => $data['password']]);
        $user->tokens()->delete();

        return $this->ok(null, __('تم تعيين كلمة المرور الجديدة وإنهاء الجلسات النشطة'));
    }

    /** POST /users/{id}/revoke-sessions — sign out of every device. */
    public function revokeSessions(Request $request, User $user)
    {
        app(LicenseGuard::class)->require('settings');
        $this->guardTarget($request->user(), $user);
        $count = $user->tokens()->count();
        $current = $request->user()->currentAccessToken();
        $user->tokens()->when($user->id === $request->user()->id && $current, fn ($q) => $q->whereKeyNot($current->id))->delete();

        return $this->ok(['revoked' => $count], __('تم إنهاء الجلسات النشطة'));
    }

    /**
     * PUT /users/{user}/permissions
     * { "overrides": { "sales.discount": false, "reports.sales": true } }   (null = back to role default)
     */
    public function updatePermissions(Request $request, User $user)
    {
        app(LicenseGuard::class)->require('settings');
        $this->guardTarget($request->user(), $user);
        $data = $request->validate(['overrides' => 'required|array', 'overrides.*' => 'nullable|boolean']);

        $perms = Permission::query()->whereIn('key', array_keys($data['overrides']))->get()->keyBy('key');
        $user->loadMissing('role');

        foreach ($data['overrides'] as $key => $allowed) {
            $perm = $perms[$key] ?? throw new BusinessException(__('صلاحية غير معروفة: :key', ['key' => $key]), 'unknown_permission');

            if ($allowed && $perm->is_sensitive && $user->isCashier()) {
                throw new BusinessException(__('الصلاحية :key حساسة ولا يمكن منحها للكاشير', ['key' => $key]), 'sensitive_permission');
            }

            if ($allowed === null) {
                $user->permissionOverrides()->detach($perm->id);
            } else {
                $user->permissionOverrides()->syncWithoutDetaching([$perm->id => ['allowed' => $allowed]]);
            }
        }

        $user->flushPermissionCache();

        return $this->ok(['permissions' => $user->permissionMap()], __('تم تحديث الصلاحيات'));
    }

    public function destroy(Request $request, User $user)
    {
        app(LicenseGuard::class)->require('settings');
        $this->guardTarget($request->user(), $user);
        if ($user->id === $request->user()->id) {
            throw new BusinessException(__('لا يمكنك حذف حسابك'), 'self_delete');
        }
        $user->tokens()->delete();
        $user->delete();

        return $this->ok(null, __('تم حذف المستخدم'));
    }

    /** A manager can only manage users of a lower level (and in their branch). */
    protected function guardTarget(User $auth, User $target): void
    {
        $target->loadMissing('role');
        if ($auth->id === $target->id) {
            return;
        }
        if (! $auth->isOwner() && $target->role->level >= $auth->role->level) {
            throw new BusinessException(__('لا يمكنك إدارة مستخدم بنفس مستواك أو أعلى'), 'forbidden', 403);
        }
        if (! $auth->hasAllBranches() && $target->branch_id !== $auth->branch_id) {
            throw new BusinessException(__('المستخدم ليس في فرعك'), 'branch_forbidden', 403);
        }
    }

    protected function guardBranches(User $auth, array $ids): void
    {
        foreach ($ids as $id) {
            if (! $auth->canAccessBranch((int) $id)) {
                throw new BusinessException(__('لا يمكنك ربط المستخدم بفرع خارج صلاحيتك'), 'branch_forbidden', 403);
            }
        }
    }

    /** License payload max_users (active users). */
    protected function guardUserLimit(?int $except = null): void
    {
        $max = app(\App\Services\License\LicenseService::class)->state()['payload']['max_users'] ?? null;
        if ($max !== null && User::query()->where('is_active', true)->when($except, fn ($q) => $q->whereKeyNot($except))->count() >= (int) $max) {
            throw new BusinessException(__('الترخيص يسمح بـ :max مستخدم نشط فقط', ['max' => $max]), 'license_user_limit', 403);
        }
    }

    protected function guardRole(User $auth, Role $role, ?int $branchId): void
    {
        if (! $auth->isOwner() && $role->level >= $auth->role->level) {
            throw new BusinessException(__('لا يمكنك منح دور بنفس مستواك أو أعلى'), 'forbidden', 403);
        }
        if (! $role->all_branches && ! $branchId) {
            throw new BusinessException(__('هذا الدور يتطلب تحديد الفرع'), 'branch_required');
        }
        if (! $auth->hasAllBranches() && (int) $branchId !== (int) $auth->branch_id) {
            throw new BusinessException(__('يمكنك إضافة مستخدمين لفرعك فقط'), 'branch_forbidden', 403);
        }
    }
}
