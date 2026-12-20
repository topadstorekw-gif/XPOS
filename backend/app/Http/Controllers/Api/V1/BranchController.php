<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\StockTransfer;
use App\Services\License\LicenseGuard;
use App\Services\License\LicenseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BranchController extends Controller
{
    /** GET /branches — with users count, stock units and pending transfers (in / out). */
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('settings');
        $user = $request->user();

        $branches = Branch::query()
            ->when(! $user->hasAllBranches(), fn ($q) => $q->whereIn('id', $user->branchIds()))
            ->withCount('users')
            ->withSum('stocks as stock_units', 'quantity')
            ->orderByDesc('is_main')->orderBy('id')->get();

        $pending = StockTransfer::query()->where('status', StockTransfer::PENDING)->get(['from_branch_id', 'to_branch_id']);
        $open = DB::table('cash_sessions')->where('status', 'open')->selectRaw('branch_id, COUNT(*) c')->groupBy('branch_id')->pluck('c', 'branch_id');

        return $this->ok($branches->map(fn (Branch $b) => $b->toArray() + [
            'stock_units' => (float) ($b->stock_units ?? 0),
            'pending_in' => $pending->where('to_branch_id', $b->id)->count(),
            'pending_out' => $pending->where('from_branch_id', $b->id)->count(),
            'open_shifts' => (int) ($open[$b->id] ?? 0),
        ])->values());
    }

    public function show(Request $request, Branch $branch)
    {
        app(LicenseGuard::class)->require('settings');
        $this->authorizeBranch($request, $branch->id);

        return $this->ok($branch->loadCount('users'));
    }

    public function store(Request $request, LicenseService $license)
    {
        app(LicenseGuard::class)->require('settings');
        $data = $request->validate([
            'code' => 'required|string|max:20|unique:branches,code',
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'address' => 'nullable|string|max:255',
            'is_active' => 'boolean',
        ]);

        $max = $license->maxBranches();
        if ($max !== null && Branch::query()->count() >= $max) {
            throw new BusinessException(__('الترخيص يسمح بـ :max فرع فقط', ['max' => $max]), 'license_branch_limit', 403);
        }
        $data['is_main'] = ! Branch::query()->where('is_main', true)->exists();

        return $this->created(Branch::create($data), __('تم إضافة الفرع'));
    }

    public function update(Request $request, Branch $branch)
    {
        app(LicenseGuard::class)->require('settings');
        $data = $request->validate([
            'code' => ['sometimes', 'string', 'max:20', Rule::unique('branches')->ignore($branch->id)],
            'name' => 'sometimes|string|max:255',
            'phone' => 'nullable|string|max:30',
            'address' => 'nullable|string|max:255',
        ]);
        $branch->update($data);

        return $this->ok($branch, __('تم التحديث'));
    }

    /**
     * PATCH /branches/{id}/status {is_active}
     * A stopped branch keeps all its data: it just cannot sell or open a new shift.
     */
    public function status(Request $request, Branch $branch)
    {
        app(LicenseGuard::class)->require('settings');
        $data = $request->validate(['is_active' => 'required|boolean']);
        if (! $data['is_active'] && $branch->is_main) {
            throw new BusinessException(__('لا يمكن إيقاف الفرع الرئيسي — عيّن فرعاً رئيسياً آخر أولاً'), 'main_branch');
        }
        $branch->update($data);

        return $this->ok($branch, $branch->is_active ? __('تم تشغيل الفرع') : __('تم إيقاف الفرع — لا بيع ولا فتح وردية حتى إعادة تشغيله'));
    }

    /** PATCH /branches/{id}/main — default / main branch */
    public function main(Request $request, Branch $branch)
    {
        app(LicenseGuard::class)->require('settings');
        if (! $branch->is_active) {
            throw new BusinessException(__('شغّل الفرع أولاً'), 'branch_inactive');
        }
        DB::transaction(function () use ($branch) {
            Branch::query()->where('is_main', true)->update(['is_main' => false]);
            $branch->update(['is_main' => true]);
        });

        return $this->ok($branch->fresh(), __('أصبح :name الفرع الرئيسي', ['name' => $branch->name]));
    }

    public function destroy(Branch $branch)
    {
        app(LicenseGuard::class)->require('settings');
        if ($branch->stocks()->where('quantity', '>', 0)->exists()) {
            throw new BusinessException(__('لا يمكن حذف فرع به مخزون، قم بنقله أولاً أو أوقف الفرع'), 'branch_has_stock');
        }
        $branch->delete();

        return $this->ok(null, __('تم حذف الفرع'));
    }
}
