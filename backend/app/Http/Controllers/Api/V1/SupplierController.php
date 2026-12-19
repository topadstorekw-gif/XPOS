<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Supplier;
use Illuminate\Http\Request;

class SupplierController extends Controller
{
    public function index(Request $request)
    {
        return $this->ok(Supplier::query()
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', "%{$request->search}%")->orWhere('phone', 'like', "%{$request->search}%"))
            ->orderBy('name')->paginate($this->perPage($request)));
    }

    public function show(Supplier $supplier)
    {
        return $this->ok($supplier->load(['purchaseInvoices' => fn ($q) => $q->latest()->limit(20)]));
    }

    public function store(Request $request)
    {
        return $this->created(Supplier::create($this->validated($request)));
    }

    public function update(Request $request, Supplier $supplier)
    {
        $supplier->update($this->validated($request, true));

        return $this->ok($supplier, 'تم التحديث');
    }

    public function destroy(Supplier $supplier)
    {
        if ($supplier->purchaseInvoices()->exists()) {
            throw new BusinessException('لا يمكن حذف مورد له فواتير', 'supplier_has_invoices');
        }
        $supplier->delete();

        return $this->ok(null, 'تم الحذف');
    }

    protected function validated(Request $request, bool $update = false): array
    {
        return $request->validate([
            'name' => ($update ? 'sometimes' : 'required').'|string|max:255',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email',
            'address' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
        ]);
    }
}
