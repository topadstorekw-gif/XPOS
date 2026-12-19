<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Services\License\LicenseService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BranchController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        return $this->ok(Branch::query()
            ->when(! $user->hasAllBranches(), fn ($q) => $q->whereKey($user->branch_id))
            ->orderBy('id')->get());
    }

    public function show(Request $request, Branch $branch)
    {
        $this->authorizeBranch($request, $branch->id);

        return $this->ok($branch->loadCount('users'));
    }

    public function store(Request $request, LicenseService $license)
    {
        $data = $request->validate([
            'code' => 'required|string|max:20|unique:branches,code',
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'address' => 'nullable|string|max:255',
            'is_active' => 'boolean',
        ]);

        $max = $license->maxBranches();
        if ($max !== null && Branch::query()->count() >= $max) {
            throw new BusinessException("الترخيص يسمح بـ {$max} فرع فقط", 'license_branch_limit', 402);
        }

        return $this->created(Branch::create($data));
    }

    public function update(Request $request, Branch $branch)
    {
        $data = $request->validate([
            'code' => ['sometimes', 'string', 'max:20', Rule::unique('branches')->ignore($branch->id)],
            'name' => 'sometimes|string|max:255',
            'phone' => 'nullable|string|max:30',
            'address' => 'nullable|string|max:255',
            'is_active' => 'boolean',
        ]);
        $branch->update($data);

        return $this->ok($branch, 'تم التحديث');
    }

    public function destroy(Branch $branch)
    {
        if ($branch->stocks()->where('quantity', '>', 0)->exists()) {
            throw new BusinessException('لا يمكن حذف فرع به مخزون، قم بنقله أولاً أو أوقف الفرع', 'branch_has_stock');
        }
        $branch->delete();

        return $this->ok(null, 'تم حذف الفرع');
    }
}
