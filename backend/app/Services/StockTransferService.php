<?php

namespace App\Services;

use App\Services\License\LicenseGuard;
use App\Exceptions\BusinessException;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\StockTransfer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Branch to branch transfers.
 *  pending  (قيد الإرسال)  : stock leaves the source immediately, IMEIs are "in_transit"
 *  received (تم الاستلام) : stock enters the destination at the source average cost
 *  rejected (مرفوض)       : stock returns to the source
 */
class StockTransferService
{
    public function __construct(
        protected LicenseGuard $guard,
        protected InventoryService $inventory,
        protected ImeiService $imeis,
        protected NumberGenerator $numbers,
        protected ActivityLogger $logger,
    ) {}

    /** $data = [from_branch_id, to_branch_id, notes?, items: [{product_id, quantity?, imeis?: []}]] */
    public function create(array $data, User $user): StockTransfer
    {
        $this->guard->require('transfers');
        if ((int) $data['from_branch_id'] === (int) $data['to_branch_id']) {
            throw new BusinessException(__('لا يمكن النقل لنفس الفرع'), 'same_branch');
        }

        return DB::transaction(function () use ($data, $user) {
            $from = Branch::findOrFail($data['from_branch_id']);
            $to = Branch::query()->findOrFail($data['to_branch_id']);
            if (! $to->is_active) {
                throw new BusinessException(__('الفرع المستلم موقوف — لا يمكن النقل إليه'), 'branch_inactive', 409);
            }

            $transfer = StockTransfer::create([
                'number' => $this->numbers->next('TRF', $from),
                'from_branch_id' => $from->id, 'to_branch_id' => $to->id,
                'status' => StockTransfer::PENDING, 'created_by' => $user->id, 'notes' => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $item) {
                $product = Product::findOrFail($item['product_id']);
                $imeiRows = collect();

                if ($product->tracks_imei) {
                    $imeiRows = $this->imeis->lockAvailable($product->id, $from->id, $item['imeis'] ?? []);
                    if ($imeiRows->isEmpty()) {
                        throw new BusinessException(__('يجب تحديد IMEI للمنتج :name', ['name' => $product->name]), 'imei_required');
                    }
                    $qty = $imeiRows->count();
                } else {
                    $qty = (float) $item['quantity'];
                }

                $unitCost = $this->inventory->decrease($from->id, $product, $qty, 'transfer_out', $transfer, $user, null, false);

                $line = $transfer->items()->create([
                    'product_id' => $product->id, 'quantity' => $qty,
                    'unit_cost' => $product->tracks_imei ? round($imeiRows->avg('cost'), 3) : $unitCost,
                ]);

                foreach ($imeiRows as $imei) {
                    $line->imeis()->attach($imei->id);
                    $imei->update(['status' => ProductImei::RESERVED_TRANSFER]);
                    $this->imeis->log($imei, 'transfer_out', $transfer, $user, ['from_branch_id' => $from->id, 'to_branch_id' => $to->id]);
                }
            }

            return $transfer->load('items.product:id,name,name_en', 'items.imeis:id,imei', 'fromBranch:id,name', 'toBranch:id,name');
        });
    }

    public function receive(StockTransfer $transfer, User $user): StockTransfer
    {
        $this->guard->require('transfers');
        return $this->process($transfer, $user, true);
    }

    public function reject(StockTransfer $transfer, User $user, string $reason): StockTransfer
    {
        $this->guard->require('transfers');
        return $this->process($transfer, $user, false, $reason);
    }

    protected function process(StockTransfer $transfer, User $user, bool $accept, ?string $reason = null): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $user, $accept, $reason) {
            $transfer = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
            if ($transfer->status !== StockTransfer::PENDING) {
                throw new BusinessException(__('تمت معالجة هذا النقل مسبقاً'), 'transfer_processed');
            }

            $targetBranch = $accept ? $transfer->to_branch_id : $transfer->from_branch_id;
            $type = $accept ? 'transfer_in' : 'transfer_return';

            foreach ($transfer->items()->with('product', 'imeis')->get() as $line) {
                if ($line->product->tracks_imei) {
                    foreach ($line->imeis as $imei) {
                        $this->inventory->increase($targetBranch, $line->product, 1, (float) $imei->cost, $type, $transfer, $user, $imei->imei);
                        $imei->update(['status' => ProductImei::IN_STOCK, 'branch_id' => $targetBranch]);
                        $this->imeis->log($imei, $accept ? 'transfer_in' : 'transfer_rejected', $transfer, $user, [
                            'from_branch_id' => $transfer->from_branch_id, 'to_branch_id' => $transfer->to_branch_id, 'notes' => $reason,
                        ]);
                    }
                } else {
                    $this->inventory->increase($targetBranch, $line->product, (float) $line->quantity, (float) $line->unit_cost, $type, $transfer, $user, $reason);
                }
            }

            $transfer->update([
                'status' => $accept ? StockTransfer::RECEIVED : StockTransfer::REJECTED,
                'processed_by' => $user->id, 'processed_at' => now(), 'reject_reason' => $reason,
            ]);
            $this->logger->change($accept ? 'transfer.received' : 'transfer.rejected', $transfer, ['status' => StockTransfer::PENDING], ['status' => $transfer->status], ['reason' => $reason, 'branch_id' => $transfer->to_branch_id]);

            return $transfer->load('items.product:id,name,name_en', 'items.imeis:id,imei,status,branch_id');
        });
    }
}
