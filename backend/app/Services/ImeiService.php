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

    public static function clean(?string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', (string) $code));
    }

    /**
     * Normalise and validate new IMEIs: IMEI1 list + optional IMEI2 list (dual-SIM).
     * No number may repeat in the request (IMEI1 or IMEI2) or exist in the DB as IMEI1 or IMEI2.
     */
    public function assertNew(array $imeis, array $imeis2 = []): array
    {
        $this->guard->require('imei');
        $clean = array_values(array_map(fn ($i) => self::clean($i), $imeis));
        $second = array_values(array_filter(array_map(fn ($i) => self::clean($i), $imeis2)));
        $all = array_merge($clean, $second);

        if (in_array('', $clean, true)) {
            throw new BusinessException(__('رقم IMEI فارغ'), 'imei_required', 422);
        }
        if (count($all) !== count(array_unique($all))) {
            $dup = array_keys(array_filter(array_count_values($all), fn ($n) => $n > 1));
            throw new BusinessException(__('يوجد IMEI مكرر في نفس الطلب: ').implode(', ', $dup), 'duplicate_imei', 409, ['imeis' => $dup]);
        }

        $existing = $all ? ProductImei::query()->where(fn ($q) => $q->whereIn('imei', $all)->orWhereIn('imei2', $all))
            ->get(['imei', 'imei2'])->flatMap(fn ($r) => [$r->imei, $r->imei2])->filter(fn ($c) => in_array($c, $all, true))->values() : collect();
        if ($existing->isNotEmpty()) {
            throw new BusinessException(__('أرقام IMEI موجودة مسبقاً: ').$existing->implode(', '), 'imei_exists', 409, ['imeis' => $existing]);
        }

        return $clean;
    }

    /** Devices by IMEI1 or IMEI2: [scanned code => row]. */
    public function resolve(array $codes, bool $lock = false): Collection
    {
        $codes = array_values(array_unique(array_filter($codes)));
        if (! $codes) {
            return collect();
        }
        $q = ProductImei::query()->where(fn ($w) => $w->whereIn('imei', $codes)->orWhereIn('imei2', $codes));
        $rows = ($lock ? $q->lockForUpdate() : $q)->get();
        $map = collect();
        foreach ($rows as $row) {
            foreach ([$row->imei, $row->imei2] as $c) {
                if ($c !== null && in_array($c, $codes, true)) {
                    $map[$c] = $row;
                }
            }
        }

        return $map;
    }

    /**
     * Lock and return sellable/transferable IMEIs for a product in a branch.
     *
     * @return Collection<int, ProductImei>
     */
    public function lockAvailable(int $productId, int $branchId, array $imeis): Collection
    {
        $this->guard->require('imei');
        $clean = array_map(fn ($i) => self::clean($i), $imeis);

        if (count($clean) !== count(array_unique($clean))) {
            throw new BusinessException(__('يوجد IMEI مكرر في نفس الطلب'), 'duplicate_imei', 409);
        }

        // IMEI1 or IMEI2 of a dual-SIM device
        $rows = $this->resolve($clean, true);

        foreach ($clean as $imei) {
            $row = $rows->get($imei);
            if (! $row) {
                throw new BusinessException(__('IMEI غير موجود: :imei', ['imei' => $imei]), 'imei_not_found');
            }
            if ($row->product_id !== $productId) {
                throw new BusinessException(__('IMEI :imei لا يتبع هذا المنتج', ['imei' => $imei]), 'imei_product_mismatch');
            }
            if ($row->branch_id !== $branchId || $row->status !== ProductImei::IN_STOCK) {
                throw new BusinessException(__('IMEI :imei غير متوفر في هذا الفرع (الحالة: :status)', ['imei' => $imei, 'status' => $row->status]), 'imei_unavailable', 409, ['imei' => $imei, 'status' => $row->status, 'branch_id' => $row->branch_id]);
            }
        }

        if ($rows->values()->unique('id')->count() !== count($clean)) {
            throw new BusinessException(__('تم إدخال IMEI1 و IMEI2 لنفس الجهاز — امسح رقماً واحداً لكل جهاز'), 'duplicate_imei', 409);
        }

        return $rows->values()->unique('id')->values();
    }

    /** Lineage: source → transfers → sale/warranty → returns, oldest first. */
    public function lineage(ProductImei $row): array
    {
        $this->guard->require('imei');
        $kind = [
            'purchased' => 'source', 'opening' => 'source', 'created' => 'source', 'adjusted' => 'adjustment', 'stocktake_lost' => 'adjustment',
            'transfer_out' => 'transfer', 'transfer_in' => 'transfer', 'transfer_rejected' => 'transfer',
            'sold' => 'sale', 'sale_voided' => 'return', 'sale_edited' => 'sale', 'returned' => 'return',
            'returned_supplier' => 'supplier_return', 'reserved_app' => 'reservation', 'reservation_accepted' => 'reservation', 'reservation_rejected' => 'reservation', 'reservation_released' => 'reservation',
        ];

        return $row->histories->map(fn ($h) => [
            'stage' => $kind[$h->event] ?? 'other', 'event' => $h->event, 'at' => $h->created_at,
            'branch' => $h->branch?->name, 'from' => $h->fromBranch?->name, 'to' => $h->toBranch?->name,
            'customer' => $h->customer?->name, 'by' => $h->user?->name, 'reference' => $h->reference?->number ?? null, 'notes' => $h->notes,
        ])->values()->all();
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
                'product:id,name,name_en,barcode,warranty_period,warranty_unit,warranty_type', 'branch:id,code,name', 'customer:id,name,phone',
                'purchaseInvoice:id,number,supplier_id,branch_id,invoice_date,created_at', 'purchaseInvoice.supplier:id,name', 'purchaseInvoice.branch:id,code,name',
                'saleInvoice:id,number,created_at,total,branch_id,user_id', 'saleInvoice.branch:id,code,name', 'saleInvoice.user:id,name',
                'histories.branch:id,code,name', 'histories.fromBranch:id,code,name', 'histories.toBranch:id,code,name',
                'histories.customer:id,name,phone', 'histories.user:id,name', 'histories.reference',
            ])->first();

        if (! $row) {
            throw new BusinessException(__('IMEI غير موجود'), 'imei_not_found', 404);
        }

        // Last sale event (also after a return the invoice stays in the history)
        $lastSale = $row->histories->where('event', 'sold')->last();
        $lastReturn = $row->histories->whereIn('event', ['sale_voided', 'returned'])->last();
        $soldAt = $row->sold_at ?? $lastSale?->created_at;
        $until = $row->status === ProductImei::SOLD ? $row->product?->warrantyUntil($soldAt) : null;

        return [
            'imei' => $row,
            'summary' => [
                'came_from' => [
                    'purchase' => $row->purchaseInvoice?->only(['id', 'number', 'invoice_date']),
                    'supplier' => $row->purchaseInvoice?->supplier?->name,
                    'branch' => $row->purchaseInvoice?->branch?->name,
                    'date' => $row->purchaseInvoice?->created_at ?? $row->created_at,
                ],
                'went_to' => $row->status === ProductImei::SOLD ? [
                    'sale' => $row->saleInvoice?->only(['id', 'number']),
                    'customer' => $row->customer?->only(['id', 'name', 'phone']),
                    'branch' => $row->saleInvoice?->branch?->name,
                    'cashier' => $row->saleInvoice?->user?->name,
                    'date' => $soldAt,
                ] : null,
                'last_return' => $lastReturn ? [
                    'event' => $lastReturn->event, 'date' => $lastReturn->created_at, 'notes' => $lastReturn->notes,
                    'reference' => $lastReturn->reference?->number ?? null, 'customer' => $lastReturn->customer?->only(['id', 'name', 'phone']),
                ] : null,
                'warranty' => $row->product?->warranty_period ? [
                    'period' => $row->product->warranty_period, 'unit' => $row->product->warranty_unit, 'type' => $row->product->warranty_type,
                    'until' => $until?->toDateString(), 'active' => $until ? $until->isFuture() : false,
                ] : null,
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
            'lineage' => $this->lineage($row),
            'statuses' => array_map(fn ($l) => __($l), ProductImei::STATUSES),
        ];
    }
}
