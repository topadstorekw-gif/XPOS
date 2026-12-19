<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $auth = $request->user();

        return $this->ok(User::query()->with('role:id,slug,name', 'branch:id,code,name')
            ->when(! $auth->hasAllBranches(), fn ($q) => $q->where('branch_id', $auth->branch_id))
            ->when($request->filled('role'), fn ($q) => $q->whereHas('role', fn ($r) => $r->where('slug', $request->role)))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$request->search}%")->orWhere('username', 'like', "%{$request->search}%")))
            ->orderBy('id')->paginate($this->perPage($request)));
    }

    public function show(Request $request, User $user)
    {
        $this->guardTarget($request->user(), $user);

        return $this->ok(array_merge($user->load('role', 'branch')->toArray(), [
            'permissions' => $user->permissionMap(),
            'overrides' => $user->permissionOverrides->mapWithKeys(fn ($p) => [$p->key => (bool) $p->pivot->allowed]),
        ]));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'username' => 'required|string|max:50|unique:users,username',
            'email' => 'nullable|email|unique:users,email',
            'phone' => 'nullable|string|max:30',
            'password' => 'required|string|min:8',
            'role_id' => 'required|exists:roles,id',
            'branch_id' => 'nullable|exists:branches,id',
            'is_active' => 'boolean',
        ]);

        $role = Role::findOrFail($data['role_id']);
        $this->guardRole($request->user(), $role, $data['branch_id'] ?? null);

        return $this->created(User::create($data)->load('role', 'branch'));
    }

    public function update(Request $request, User $user)
    {
        $this->guardTarget($request->user(), $user);

        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'username' => ['sometimes', 'string', 'max:50', Rule::unique('users')->ignore($user->id)],
            'email' => ['nullable', 'email', Rule::unique('users')->ignore($user->id)],
            'phone' => 'nullable|string|max:30',
            'password' => 'nullable|string|min:8',
            'role_id' => 'sometimes|exists:roles,id',
            'branch_id' => 'nullable|exists:branches,id',
            'is_active' => 'boolean',
        ]);

        if (isset($data['role_id']) || array_key_exists('branch_id', $data)) {
            $this->guardRole($request->user(), Role::findOrFail($data['role_id'] ?? $user->role_id), $data['branch_id'] ?? $user->branch_id);
        }
        if (empty($data['password'])) {
            unset($data['password']);
        }

        $user->update($data);
        if (isset($data['is_active']) && ! $data['is_active']) {
            $user->tokens()->delete();
        }

        return $this->ok($user->load('role', 'branch'), 'تم التحديث');
    }

    /**
     * PUT /users/{user}/permissions
     * { "overrides": { "sales.discount": false, "reports.sales": true } }   (null = back to role default)
     */
    public function updatePermissions(Request $request, User $user)
    {
        $this->guardTarget($request->user(), $user);
        $data = $request->validate(['overrides' => 'required|array', 'overrides.*' => 'nullable|boolean']);

        $perms = Permission::query()->whereIn('key', array_keys($data['overrides']))->get()->keyBy('key');
        $user->loadMissing('role');

        foreach ($data['overrides'] as $key => $allowed) {
            $perm = $perms[$key] ?? throw new BusinessException("صلاحية غير معروفة: {$key}", 'unknown_permission');

            if ($allowed && $perm->is_sensitive && $user->isCashier()) {
                throw new BusinessException("الصلاحية {$key} حساسة ولا يمكن منحها للكاشير", 'sensitive_permission');
            }

            if ($allowed === null) {
                $user->permissionOverrides()->detach($perm->id);
            } else {
                $user->permissionOverrides()->syncWithoutDetaching([$perm->id => ['allowed' => $allowed]]);
            }
        }

        $user->flushPermissionCache();

        return $this->ok(['permissions' => $user->permissionMap()], 'تم تحديث الصلاحيات');
    }

    public function destroy(Request $request, User $user)
    {
        $this->guardTarget($request->user(), $user);
        if ($user->id === $request->user()->id) {
            throw new BusinessException('لا يمكنك حذف حسابك', 'self_delete');
        }
        $user->tokens()->delete();
        $user->delete();

        return $this->ok(null, 'تم حذف المستخدم');
    }

    /** A manager can only manage users of a lower level (and in their branch). */
    protected function guardTarget(User $auth, User $target): void
    {
        $target->loadMissing('role');
        if ($auth->id === $target->id) {
            return;
        }
        if (! $auth->isOwner() && $target->role->level >= $auth->role->level) {
            throw new BusinessException('لا يمكنك إدارة مستخدم بنفس مستواك أو أعلى', 'forbidden', 403);
        }
        if (! $auth->hasAllBranches() && $target->branch_id !== $auth->branch_id) {
            throw new BusinessException('المستخدم ليس في فرعك', 'branch_forbidden', 403);
        }
    }

    protected function guardRole(User $auth, Role $role, ?int $branchId): void
    {
        if (! $auth->isOwner() && $role->level >= $auth->role->level) {
            throw new BusinessException('لا يمكنك منح دور بنفس مستواك أو أعلى', 'forbidden', 403);
        }
        if (! $role->all_branches && ! $branchId) {
            throw new BusinessException('هذا الدور يتطلب تحديد الفرع', 'branch_required');
        }
        if (! $auth->hasAllBranches() && (int) $branchId !== (int) $auth->branch_id) {
            throw new BusinessException('يمكنك إضافة مستخدمين لفرعك فقط', 'branch_forbidden', 403);
        }
    }
}
