<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\ProductImei;
use App\Services\CustomerAccountService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomerController extends Controller
{
    /**
     * GET /customers?search=&debt=with_debt|settled&min_balance=&branch_id=&sort=balance_desc
     */
    public function index(Request $request)
    {
        return $this->ok(Customer::query()
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$request->search}%")->orWhere('phone', 'like', "%{$request->search}%")->orWhere('civil_id', $request->search)))
            ->when($request->debt === 'with_debt', fn ($q) => $q->withDebt())
            ->when($request->debt === 'settled', fn ($q) => $q->settled())
            ->when($request->filled('min_balance'), fn ($q) => $q->where('balance', '>=', $request->min_balance))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->branch_id))
            ->when($request->sort === 'balance_desc', fn ($q) => $q->orderByDesc('balance'), fn ($q) => $q->orderBy('name'))
            ->paginate($this->perPage($request)));
    }

    /** GET /customers/{customer} — full profile */
    public function show(Customer $customer)
    {
        return $this->ok([
            'customer' => $customer,
            'stats' => [
                'invoices' => $customer->saleInvoices()->where('status', 'completed')->count(),
                'total_purchases' => (float) $customer->saleInvoices()->where('status', 'completed')->sum('total'),
                'open_invoices' => $customer->saleInvoices()->where('status', 'completed')->where('due_amount', '>', 0)->count(),
                'balance' => (float) $customer->balance,
            ],
            'recent_invoices' => $customer->saleInvoices()->latest()->limit(10)->get(['id', 'number', 'total', 'paid_amount', 'due_amount', 'payment_status', 'status', 'created_at']),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['branch_id'] ??= $request->user()->branch_id;

        return $this->created(Customer::create($data));
    }

    public function update(Request $request, Customer $customer)
    {
        $customer->update($this->validated($request, $customer));

        return $this->ok($customer, 'تم التحديث');
    }

    public function destroy(Customer $customer)
    {
        if ((float) $customer->balance != 0.0) {
            throw new BusinessException('لا يمكن حذف عميل عليه رصيد', 'customer_has_balance');
        }
        $customer->delete();

        return $this->ok(null, 'تم الحذف');
    }

    /** GET /customers/{customer}/invoices?payment_status= */
    public function invoices(Request $request, Customer $customer)
    {
        return $this->ok($customer->saleInvoices()->with('branch:id,code,name', 'items.product:id,name', 'items.imei:id,imei')
            ->when($request->filled('payment_status'), fn ($q) => $q->where('payment_status', $request->payment_status))
            ->latest()->paginate($this->perPage($request)));
    }

    /** GET /customers/{customer}/imeis — devices bought by the customer */
    public function imeis(Customer $customer)
    {
        return $this->ok(ProductImei::query()->where('customer_id', $customer->id)
            ->with('product:id,name', 'saleInvoice:id,number,created_at')->orderByDesc('sold_at')->get());
    }

    /** GET /customers/{customer}/statement?from=&to= — statement of account */
    public function statement(Request $request, Customer $customer, CustomerAccountService $accounts)
    {
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);

        return $this->ok($accounts->statement($customer, $request->from, $request->to));
    }

    protected function validated(Request $request, ?Customer $customer = null): array
    {
        return $request->validate([
            'name' => ($customer ? 'sometimes' : 'required').'|string|max:255',
            'phone' => ['nullable', 'string', 'max:30', Rule::unique('customers')->ignore($customer?->id)],
            'email' => 'nullable|email',
            'civil_id' => 'nullable|string|max:30',
            'address' => 'nullable|string|max:255',
            'credit_limit' => 'nullable|numeric|min:0',
            'branch_id' => 'nullable|exists:branches,id',
            'notes' => 'nullable|string',
        ]);
    }
}
