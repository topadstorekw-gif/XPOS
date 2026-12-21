<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Payment;
use App\Services\CashSessionService;
use App\Services\License\LicenseGuard;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Expenses (rent, salaries, ...). Cash expenses leave the open drawer of the user. */
class ExpenseController extends Controller
{
    /** GET /expenses?from=&to=&branch_id=&category= */
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('reports');
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date', 'user_id' => 'nullable|integer|exists:users,id']);
        $branchId = $this->branchId($request, true);
        $q = Expense::query()
            ->when($branchId, fn ($w) => $w->where('branch_id', $branchId))
            ->when($request->filled('from'), fn ($w) => $w->whereDate('expense_date', '>=', $request->from))
            ->when($request->filled('to'), fn ($w) => $w->whereDate('expense_date', '<=', $request->to))
            ->when($request->filled('category'), fn ($w) => $w->where('category', $request->category))
            // one cashier: recorded by them or taken from one of their shifts
            ->when($request->integer('user_id'), fn ($w, $uid) => $w->where(fn ($x) => $x->where('user_id', $uid)
                ->orWhereIn('cash_session_id', \App\Models\CashSession::query()->select('id')->where('user_id', $uid))));

        $byCategory = (clone $q)->selectRaw('category, SUM(amount) as total, COUNT(*) as count')->groupBy('category')->get()
            ->map(fn ($r) => ['category' => $r->category, 'label' => __(Expense::CATEGORIES[$r->category] ?? $r->category), 'total' => Money::round((float) $r->total), 'count' => (int) $r->count])
            ->sortByDesc('total')->values();

        $res = $this->ok($q->with('branch:id,name', 'user:id,name')->orderByDesc('expense_date')->orderByDesc('id')->paginate($this->perPage($request)))->getData(true);
        $res['summary'] = ['total' => Money::round((float) $byCategory->sum('total')), 'by_category' => $byCategory, 'categories' => array_map(fn ($l) => __($l), Expense::CATEGORIES)];

        return response()->json($res);
    }

    public function store(Request $request, CashSessionService $cash)
    {
        app(LicenseGuard::class)->require('reports');
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'category' => 'required|in:'.implode(',', array_keys(Expense::CATEGORIES)),
            'amount' => 'required|numeric|gt:0',
            'expense_date' => 'required|date',
            'method' => 'required|in:'.implode(',', config('xpos.payout_methods')),
            'notes' => 'nullable|string|max:255',
            'attachment' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:8192',
            'attachment_media_id' => 'nullable|integer', // receipt from the media library (folder picker)
        ]);
        $branchId = $this->branchId($request);
        $user = $request->user();
        unset($data['attachment'], $data['attachment_media_id']);
        if ($file = $request->file('attachment')) {
            $data['attachment_path'] = $file->store('expense-receipts', 'local');
            $data['attachment_name'] = $file->getClientOriginalName();
        } elseif ($request->filled('attachment_media_id')) {
            $media = app(\App\Services\MediaLibraryService::class);
            $copy = $media->attach($media->usable((int) $request->input('attachment_media_id'), $user), 'expense-receipts', 'local');
            $data['attachment_path'] = $copy['path'];
            $data['attachment_name'] = $copy['name'];
        }

        $expense = DB::transaction(function () use ($data, $branchId, $user, $cash) {
            $session = $data['method'] === Payment::CASH ? $cash->sessionFor($user, $branchId, false) : null;
            $expense = Expense::create($data + ['amount' => Money::round($data['amount']), 'branch_id' => $branchId, 'user_id' => $user->id, 'cash_session_id' => $session?->id]);
            Payment::create([
                'branch_id' => $branchId, 'user_id' => $user->id, 'cash_session_id' => $session?->id, 'expense_id' => $expense->id,
                'method' => $data['method'], 'amount' => -$expense->amount, 'reference' => 'EXP-'.$expense->id,
            ]);

            return $expense;
        });

        return $this->created($expense->load('branch:id,name', 'user:id,name'), __('تم تسجيل المصروف'));
    }

    /** DELETE /expenses/{id} — soft delete (kept for audit), its drawer movement is reversed. */
    public function destroy(Request $request, Expense $expense)
    {
        app(LicenseGuard::class)->require('reports');
        $this->authorizeBranch($request, $expense->branch_id);
        if ($expense->cash_session_id && DB::table('cash_sessions')->where('id', $expense->cash_session_id)->value('status') !== 'open') {
            throw new BusinessException(__('لا يمكن حذف مصروف من وردية مغلقة'), 'shift_closed');
        }
        DB::transaction(function () use ($expense) {
            Payment::query()->where('expense_id', $expense->id)->delete();
            $expense->delete();
        });
        app(\App\Services\ActivityLogger::class)->log('expense.deleted', $expense, $expense->only(['title', 'amount', 'expense_date']));

        return $this->ok(null, __('تم حذف المصروف'));
    }

    /** GET /expenses/{expense}/attachment — the receipt (image / PDF), login + branch */
    public function attachment(Request $request, Expense $expense)
    {
        app(LicenseGuard::class)->require('reports');
        $this->authorizeBranch($request, $expense->branch_id);
        abort_unless($expense->attachment_path && \Illuminate\Support\Facades\Storage::disk('local')->exists($expense->attachment_path), 404);

        return \Illuminate\Support\Facades\Storage::disk('local')->response($expense->attachment_path, $expense->attachment_name, [], 'inline');
    }
}
