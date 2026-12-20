<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\CustomerAccountService;
use App\Services\CustomerProfileService;
use App\Services\License\LicenseGuard;
use App\Support\CompanySettings;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomerController extends Controller
{
    /**
     * GET /customers?search=&debt=with_debt|settled|overdue|with_imei&branch_id=&sort=name|balance_desc|recent
     * search: name, mobile, phone, email or civil id.
     */
    public function index(Request $request, CustomerProfileService $profiles)
    {
        app(LicenseGuard::class)->require('customers');
        $request->validate([
            'debt' => 'nullable|in:with_debt,settled,overdue,with_imei',
            'sort' => 'nullable|in:name,balance_desc,recent',
        ]);

        return $this->ok($profiles->list($request)->paginate($this->perPage($request)));
    }

    /** GET /customers/summary — KPI strip + tab counts (same search). */
    public function summary(Request $request, CustomerProfileService $profiles)
    {
        app(LicenseGuard::class)->require('customers');

        return $this->ok($profiles->summary($request));
    }

    /** GET /customers/{customer} — full profile card */
    public function show(Customer $customer, CustomerProfileService $profiles)
    {
        app(LicenseGuard::class)->require('customers');

        return $this->ok($profiles->profile($customer));
    }

    public function store(Request $request)
    {
        app(LicenseGuard::class)->require('customers');
        $data = $this->validated($request);
        $data['branch_id'] ??= $request->user()->branch_id;

        return $this->created(Customer::create($data)->load('branch:id,code,name'));
    }

    public function update(Request $request, Customer $customer)
    {
        app(LicenseGuard::class)->require('customers');
        $customer->update($this->validated($request, $customer));

        return $this->ok($customer->load('branch:id,code,name'), __('تم التحديث'));
    }

    public function destroy(Customer $customer)
    {
        app(LicenseGuard::class)->require('customers');
        if ((float) $customer->balance != 0.0) {
            throw new BusinessException(__('لا يمكن حذف عميل عليه رصيد'), 'customer_has_balance');
        }
        $customer->delete();

        return $this->ok(null, __('تم الحذف'));
    }

    /** GET /customers/{customer}/invoices?payment_status=&status= — purchases history */
    public function invoices(Request $request, Customer $customer)
    {
        app(LicenseGuard::class)->require('customers');
        $request->validate(['payment_status' => 'nullable|in:paid,partial,unpaid', 'status' => 'nullable|in:completed,voided']);

        return $this->ok($customer->saleInvoices()->with('branch:id,code,name', 'user:id,name', 'items.product:id,name,name_en', 'items.imei:id,imei')
            ->when($request->filled('payment_status'), fn ($q) => $q->where('status', 'completed')->where('payment_status', $request->payment_status))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->latest()->paginate($this->perPage($request)));
    }

    /** GET /customers/{customer}/products — products bought, grouped */
    public function products(Customer $customer, CustomerProfileService $profiles)
    {
        app(LicenseGuard::class)->require('customers');

        return $this->ok($profiles->products($customer));
    }

    /** GET /customers/{customer}/imeis — devices (IMEI / serial) bought, incl. returned */
    public function imeis(Customer $customer, CustomerProfileService $profiles)
    {
        app(LicenseGuard::class)->require('customers');

        return $this->ok($profiles->devices($customer));
    }

    /** GET /customers/{customer}/returns — voided invoices (returns) with refunded / cleared amounts */
    public function returns(Customer $customer, CustomerProfileService $profiles)
    {
        app(LicenseGuard::class)->require('customers');

        return $this->ok($profiles->returns($customer));
    }

    /** GET /customers/{customer}/statement?from=&to= — statement of account */
    public function statement(Request $request, Customer $customer, CustomerAccountService $accounts)
    {
        app(LicenseGuard::class)->require('customers');
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);

        return $this->ok($accounts->statement($customer, $request->from, $request->to));
    }

    /** GET /customers/{customer}/statement/print?from=&to= — A4 HTML (print / save as PDF) */
    public function statementPrint(Request $request, Customer $customer, CustomerAccountService $accounts)
    {
        app(LicenseGuard::class)->require('customers');
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);
        $customer->loadMissing('branch:id,code,name,phone,address');
        $currency = config('xpos.currency');
        $decimals = (int) (config('xpos.currencies')[$currency] ?? 3);

        $html = view('customers.statement', [
            'statement' => $accounts->statement($customer, $request->from, $request->to),
            'customer' => $customer,
            'from' => $request->from,
            'to' => $request->to,
            'company' => [
                'name' => CompanySettings::get('company.name', config('app.name')),
                'phone' => CompanySettings::get('company.phone') ?: $customer->branch?->phone,
                'address' => CompanySettings::get('company.address') ?: $customer->branch?->address,
            ],
            'currency' => $currency,
            'money' => fn ($n) => number_format((float) $n, $decimals),
            'types' => self::LEDGER_TYPES,
            'by' => $request->user()->name,
        ])->render();

        app(LicenseGuard::class)->require('api');

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    public const LEDGER_TYPES = [
        'sale' => 'فاتورة بيع',
        'sale_payment' => 'دفعة مع الفاتورة',
        'receipt' => 'سند قبض',
        'sale_void' => 'مرتجع / إلغاء فاتورة',
        'sale_edit' => 'تعديل فاتورة',
    ];

    protected function validated(Request $request, ?Customer $customer = null): array
    {
        return $request->validate([
            'name' => ($customer ? 'sometimes' : 'required').'|string|max:255',
            'phone' => ['nullable', 'string', 'max:30', Rule::unique('customers')->ignore($customer?->id)],
            'phone_alt' => 'nullable|string|max:30',
            'email' => 'nullable|email',
            'civil_id' => 'nullable|string|max:30',
            'address' => 'nullable|string|max:255',
            'credit_limit' => 'nullable|numeric|min:0',
            'branch_id' => 'nullable|exists:branches,id',
            'notes' => 'nullable|string|max:2000',
        ]);
    }
}
