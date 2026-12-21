<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerReceipt;
use App\Services\CustomerAccountService;
use App\Services\License\LicenseGuard;
use Illuminate\Http\Request;

class CustomerReceiptController extends Controller
{
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('customers');
        $branchId = $this->branchId($request, true);

        return $this->ok(CustomerReceipt::query()->with('customer:id,name,phone', 'user:id,name', 'branch:id,code,name')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->customer_id))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->to))
            ->orderByDesc('id')->paginate($this->perPage($request)));
    }

    public function show(CustomerReceipt $receipt)
    {
        app(LicenseGuard::class)->require('customers');
        return $this->ok($receipt->load('customer:id,name,phone,balance', 'user:id,name', 'branch:id,code,name', 'allocations.invoice:id,number,total,due_amount'));
    }

    /**
     * POST /customers/{customer}/receipts  (سند قبض)
     * { "amount": 50, "method": "cash|knet|transfer|wamd|link", "reference": "", "notes": "" }
     */
    public function store(Request $request, Customer $customer, CustomerAccountService $accounts)
    {
        app(LicenseGuard::class)->require('customers');
        $data = $request->validate([
            'amount' => 'required|numeric|gt:0',
            'method' => 'required|in:'.implode(',', config('xpos.payment_methods')),
            'reference' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:255',
            'branch_id' => 'nullable|exists:branches,id',
        ]);

        $receipt = $accounts->receive($customer, (float) $data['amount'], $data['method'], $this->branchId($request), $request->user(), $data['reference'] ?? null, $data['notes'] ?? null);

        return $this->created(['receipt' => $receipt, 'customer_balance' => (float) $customer->fresh()->balance], __('تم تسجيل سند القبض'));
    }
}
