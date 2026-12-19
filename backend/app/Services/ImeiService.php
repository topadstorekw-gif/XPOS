<?php

namespace App\Services;

use App\Services\License\LicenseGuard;
use App\Exceptions\BusinessException;
use App\Models\ImeiHistory;
use App\Models\ProductImei;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class ImeiService
{
    public function __construct(protected LicenseGuard $guard) {}

    /** Normalise and validate a list of IMEIs (no duplicates in list or DB). */
    public function assertNew(array $imeis): array
    {
        $this->guard->require('imei');
        $clean = array_values(array_map(fn ($i) => strtoupper(trim((string) $i)), $imeis));

        if (count($clean) !== count(array_unique($clean))) {
            throw new BusinessException('يوجد IMEI مكرر في نفس الطلب', 'duplicate_imei');
        }

        $existing = ProductImei::query()->whereIn('imei', $clean)->pluck('imei');
        if ($existing->isNotEmpty()) {
            throw new BusinessException('أرقام IMEI موجودة مسبقاً: '.$existing->implode(', '), 'imei_exists', 422, ['imeis' => $existing]);
        }

        return $clean;
    }

    /**
     * Lock and return sellable/transferable IMEIs for a product in a branch.
     *
     * @return Collection<int, ProductImei>
     */
    public function lockAvailable(int $productId, int $branchId, array $imeis): Collection
    {
        $this->guard->require('imei');
        $clean = array_map(fn ($i) => strtoupper(trim((string) $i)), $imeis);

        if (count($clean) !== count(array_unique($clean))) {
            throw new BusinessException('يوجد IMEI مكرر في نفس الطلب', 'duplicate_imei');
        }

        $rows = ProductImei::query()->whereIn('imei', $clean)->lockForUpdate()->get()->keyBy('imei');

        foreach ($clean as $imei) {
            $row = $rows->get($imei);
            if (! $row) {
                throw new BusinessException("IMEI غير موجود: {$imei}", 'imei_not_found');
            }
            if ($row->product_id !== $productId) {
                throw new BusinessException("IMEI {$imei} لا يتبع هذا المنتج", 'imei_product_mismatch');
            }
            if ($row->branch_id !== $branchId || $row->status !== ProductImei::IN_STOCK) {
                throw new BusinessException("IMEI {$imei} غير متوفر في هذا الفرع (الحالة: {$row->status})", 'imei_unavailable');
            }
        }

        return $rows->values();
    }

    public function log(ProductImei $imei, string $event, ?Model $reference, ?User $user, array $extra = []): ImeiHistory
    {
        $this->guard->require('imei');
        return ImeiHistory::create(array_merge([
            'product_imei_id' => $imei->id,
            'event' => $event,
            'branch_id' => $imei->branch_id,
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
            'customer_id' => $imei->customer_id,
            'user_id' => $user?->id,
        ], $extra));
    }

    /** Full traceability: purchase → transfers → sale → customer */
    public function trace(string $imei): array
    {
        $this->guard->require('imei');
        $row = ProductImei::query()
            ->where('imei', $imei)->orWhere('imei2', $imei)
            ->with([
                'product:id,name,barcode', 'branch:id,code,name', 'customer:id,name,phone',
                'purchaseInvoice:id,number,supplier_id,invoice_date', 'purchaseInvoice.supplier:id,name',
                'saleInvoice:id,number,created_at,total',
                'histories.branch:id,code,name', 'histories.fromBranch:id,code,name', 'histories.toBranch:id,code,name',
                'histories.customer:id,name,phone', 'histories.user:id,name', 'histories.reference',
            ])->first();

        if (! $row) {
            throw new BusinessException('IMEI غير موجود', 'imei_not_found', 404);
        }

        return [
            'imei' => $row,
            'summary' => [
                'purchased_in' => $row->purchaseInvoice?->only(['id', 'number', 'invoice_date']),
                'supplier' => $row->purchaseInvoice?->supplier?->only(['id', 'name']),
                'current_branch' => $row->branch?->only(['id', 'code', 'name']),
                'status' => $row->status,
                'sold_in' => $row->saleInvoice?->only(['id', 'number', 'created_at']),
                'customer' => $row->customer?->only(['id', 'name', 'phone']),
                'transfers' => $row->histories->whereIn('event', ['transfer_out', 'transfer_in', 'transfer_rejected'])->values()
                    ->map(fn ($h) => ['event' => $h->event, 'from' => $h->fromBranch?->name, 'to' => $h->toBranch?->name, 'at' => $h->created_at]),
            ],
            'history' => $row->histories,
        ];
    }
}
