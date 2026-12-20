<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ReportService;
use Illuminate\Http\Request;

/** All reports: ?from=Y-m-d&to=Y-m-d&branch_id= (omit branch_id = whole company, for all-branch roles) */
class ReportController extends Controller
{
    public function __construct(protected ReportService $reports) {}

    protected function filters(Request $request): array
    {
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from', 'branch_id' => 'nullable|exists:branches,id']);

        return [$request->from, $request->to, $this->branchId($request, true)];
    }

    /** ?user_id= : one cashier (the user who issued the invoices / recorded the expenses) */
    protected function cashierId(Request $request): ?int
    {
        $request->validate(['user_id' => 'nullable|integer|exists:users,id']);

        return $request->integer('user_id') ?: null;
    }

    public function dashboard(Request $request)
    {
        return $this->ok($this->reports->dashboard($this->branchId($request, true)));
    }

    public function profit(Request $request)
    {
        return $this->ok($this->reports->profit(...[...$this->filters($request), $this->cashierId($request)]));
    }

    /** GET /reports/profit/products?from=&to=&branch_id=&user_id= — products sold: quantity, sales, profit */
    public function productSales(Request $request)
    {
        return $this->ok($this->reports->productSales(...[...$this->filters($request), $this->cashierId($request)]));
    }

    /** GET /reports/cashiers?branch_id= — cashier filter options of the (accessible) branch */
    public function cashiers(Request $request)
    {
        return $this->ok($this->reports->cashiers($this->branchId($request, true)));
    }

    public function capital(Request $request)
    {
        return $this->ok($this->reports->capital($this->branchId($request, true)));
    }

    /** GET /reports/capital/breakdown?branch_id=&search= */
    public function capitalBreakdown(Request $request)
    {
        return $this->ok($this->reports->capitalBreakdown($this->branchId($request, true), $request->input('search')));
    }

    public function paymentMethods(Request $request)
    {
        return $this->ok($this->reports->paymentMethods(...[...$this->filters($request), $this->cashierId($request)]));
    }

    public function stockMovements(Request $request)
    {
        [$from, $to, $branch] = $this->filters($request);

        return $this->ok($this->reports->stockMovements($from, $to, $branch, $request->integer('product_id') ?: null, $request->type, $this->perPage($request)));
    }

    /** GET /reports/repairs?from=&to=&branch_id=&user_id=&technician_id= — repair tickets & spare-part sales */
    public function repairs(Request $request)
    {
        $request->validate(['technician_id' => 'nullable|integer|exists:users,id']);

        return $this->ok($this->reports->repairs(...[...$this->filters($request), $this->cashierId($request), $request->integer('technician_id') ?: null]));
    }

    public function imeis(Request $request)
    {
        return $this->ok($this->reports->imeiReport($this->branchId($request, true), $request->status, $request->integer('product_id') ?: null));
    }
}
