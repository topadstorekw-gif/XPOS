<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\StockMovement;
use App\Models\Stocktake;
use App\Models\StocktakeDevice;
use App\Models\StocktakeItem;
use App\Models\User;
use App\Services\License\LicenseGuard;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * الجرد: counting → submitted → approved (or cancelled); a manager may reopen a submitted one.
 *
 * Sales go on during the count, so nothing is compared with the snapshot alone:
 *  - quantity products: system_qty is the branch quantity at the moment of the count, difference = counted − system_qty,
 *    and the approval applies that DIFFERENCE to the current quantity; stock that moves while a product is being counted
 *    (or before a count kept on the phone arrives) sets moved: the approver is told to have it counted again;
 *  - IMEI products: missing = devices of the snapshot never scanned AND still in the branch when it is evaluated.
 * A product nobody counted is left untouched, unless the approver asks to treat the uncounted as zero.
 * Unexpected devices (unknown, sold, of another branch…) are only listed: a purchase, a return or a transfer fixes them.
 */
class StocktakeService
{
    /** Devices physically in the shop (transferred, sold, inspected… ones are not expected). */
    public const PHYSICAL = [ProductImei::IN_STOCK, ProductImei::RESERVED_APP];

    protected const CHUNK = 500;

    /** Seconds: a step older than this when it arrives was kept on the phone (no connection). */
    protected const LATE = 5;

    public function __construct(
        protected LicenseGuard $guard,
        protected InventoryService $inventory,
        protected ImeiService $imeis,
        protected NumberGenerator $numbers,
        protected ActivityLogger $logger,
    ) {}

    // ------------------------------------------------------------------ start

    public function start(int $branchId, string $scope, ?int $categoryId, ?string $notes, User $user): Stocktake
    {
        $this->guard->require('inventory');
        @set_time_limit(0);

        try {
            return DB::transaction(function () use ($branchId, $scope, $categoryId, $notes, $user) {
                $branch = Branch::query()->findOrFail($branchId);
                $this->assertNoneOpen($branch->id);
                $stocktake = Stocktake::create([
                    'number' => $this->numbers->next('CNT', $branch), 'branch_id' => $branch->id, 'open_branch_id' => $branch->id, 'user_id' => $user->id,
                    'scope' => $scope, 'category_id' => $scope === 'category' ? $categoryId : null, 'notes' => $notes,
                ]);
                $this->snapshot($stocktake);
                $this->logger->log('stocktake.created', $stocktake, ['number' => $stocktake->number, 'scope' => $scope, 'category_id' => $stocktake->category_id, 'items' => $stocktake->items()->count()]);

                return $stocktake;
            });
        } catch (UniqueConstraintViolationException $e) { // two started at the same moment: the other one is visible only after the rollback
            $this->assertNoneOpen($branchId);
            throw $e;
        }
    }

    protected function assertNoneOpen(int $branchId): void
    {
        if ($open = Stocktake::query()->where('open_branch_id', $branchId)->first()) {
            throw new BusinessException(__('يوجد جرد مفتوح في هذا الفرع: :number — أنهِه أو ألغِه أولاً', ['number' => $open->number]), 'stocktake_open', 409, ['id' => $open->id, 'number' => $open->number]);
        }
    }

    /** What the system has in the branch right now, in the scope. Plain reads: sales are not blocked meanwhile. */
    protected function snapshot(Stocktake $s): void
    {
        $now = now();
        $common = ['stocktake_id' => $s->id, 'created_at' => $now, 'updated_at' => $now];

        $this->inScope(DB::table('branch_stocks')->join('products', 'products.id', '=', 'branch_stocks.product_id'), $s)
            ->where('branch_stocks.branch_id', $s->branch_id)->where('branch_stocks.quantity', '!=', 0)->where('products.tracks_imei', false)
            ->select('branch_stocks.id', 'branch_stocks.product_id', 'branch_stocks.quantity', 'branch_stocks.avg_cost')
            ->chunkById(self::CHUNK, fn ($rows) => DB::table('stocktake_items')->insert($rows->map(fn ($r) => $common + [
                'product_id' => $r->product_id, 'tracks_imei' => false, 'expected_qty' => $r->quantity, 'unit_cost' => $r->avg_cost,
            ])->all()), 'branch_stocks.id', 'id');

        $devices = fn () => $this->inScope(DB::table('product_imeis')->join('products', 'products.id', '=', 'product_imeis.product_id'), $s)
            ->where('product_imeis.branch_id', $s->branch_id)->whereIn('product_imeis.status', self::PHYSICAL)->where('products.tracks_imei', true);

        $devices()->groupBy('product_imeis.product_id')->selectRaw('product_imeis.product_id, COUNT(*) as devices, AVG(product_imeis.cost) as cost')
            ->get()->chunk(self::CHUNK)->each(fn ($rows) => DB::table('stocktake_items')->insert($rows->map(fn ($r) => $common + [
                'product_id' => $r->product_id, 'tracks_imei' => true, 'expected_qty' => $r->devices, 'unit_cost' => Money::round($r->cost),
            ])->values()->all()));

        $items = $s->items()->where('tracks_imei', true)->pluck('id', 'product_id');
        $devices()->select('product_imeis.id', 'product_imeis.product_id', 'product_imeis.imei', 'product_imeis.cost')
            ->chunkById(self::CHUNK, fn ($rows) => DB::table('stocktake_devices')->insert($rows->filter(fn ($r) => isset($items[$r->product_id]))->map(fn ($r) => $common + [
                'stocktake_item_id' => $items[$r->product_id], 'product_id' => $r->product_id, 'product_imei_id' => $r->id, 'code' => $r->imei,
                'in_snapshot' => true, 'state' => StocktakeDevice::EXPECTED, 'cost' => $r->cost,
            ])->values()->all()), 'product_imeis.id', 'id');
    }

    /** Products of the stocktake's scope (query joined with products). */
    protected function inScope($query, Stocktake $s)
    {
        return $query->whereNull('products.deleted_at')
            ->when($s->scope === 'category', fn ($q) => $q->where('products.category_id', $s->category_id))
            ->when($s->scope === 'used', fn ($q) => $q->where('products.condition', 'used'))
            ->when($s->scope === 'parts', fn ($q) => $q->where('products.is_spare_part', true));
    }

    protected function assertInScope(Stocktake $s, ?Product $product): void
    {
        $ok = $product && match ($s->scope) {
            'category' => (int) $product->category_id === (int) $s->category_id,
            'used' => $product->condition === 'used',
            'parts' => $product->is_spare_part,
            default => true,
        };
        if (! $ok) {
            throw new BusinessException(__('خارج نطاق هذا الجرد: :name', ['name' => $product?->name ?? '—']), 'stocktake_out_of_scope', 422, ['product_id' => $product?->id]);
        }
    }

    // ------------------------------------------------------------------ count

    /**
     * One scan: a device number (IMEI1, IMEI2, serial), or the barcode / SKU of a quantity product (+$quantity).
     * $at: when the clerk scanned it, for a scan sent later (null = now).
     *
     * @return array{kind: string, message: string, item: ?StocktakeItem, device: ?StocktakeDevice}
     */
    public function scan(Stocktake $stocktake, string $code, float $quantity, User $user, ?CarbonInterface $at = null): array
    {
        $this->guard->require('inventory');
        $clean = ImeiService::clean($code);
        if ($clean === '') {
            throw new BusinessException(__('امسح باركود المنتج أو رقم الجهاز'), 'validation_error', 422);
        }

        // Looked up before the transaction: its first read is then the stock lock, so quantity and movements always agree
        $imei = $this->findDevice($stocktake, $clean);
        $product = $imei ? null : $this->findProduct(trim($code), $clean);

        return DB::transaction(function () use ($stocktake, $imei, $product, $clean, $quantity, $user, $at) {
            $s = $this->lockCounting($stocktake);

            return match (true) {
                $imei !== null => $this->scanDevice($s, $imei, $user),
                $product !== null => $this->scanProduct($s, $product, $quantity, $user, $at),
                default => $this->scanUnknown($s, $clean, $user),
            };
        }, 3);
    }

    /** IMEI1 / IMEI2 are unique; a serial may repeat: the device still to be found in this stocktake first, then one of the branch. */
    protected function findDevice(Stocktake $s, string $code): ?ProductImei
    {
        if ($row = ProductImei::query()->where('imei', $code)->orWhere('imei2', $code)->first()) {
            return $row;
        }
        $rows = ProductImei::query()->where('serial', $code)->orderBy('id')->limit(20)->get();
        if ($rows->count() < 2) {
            return $rows->first();
        }
        $open = StocktakeDevice::query()->where('stocktake_id', $s->id)->where('state', StocktakeDevice::EXPECTED)->whereIn('product_imei_id', $rows->pluck('id'))->pluck('product_imei_id');

        return $rows->first(fn ($r) => $open->contains($r->id)) ?? $rows->first(fn ($r) => $this->isHere($s, $r)) ?? $rows->first();
    }

    protected function findProduct(string $raw, string $clean): ?Product
    {
        $codes = array_values(array_unique([$raw, $clean]));

        return Product::query()->whereIn('barcode', $codes)->first() ?? Product::query()->whereIn('sku', $codes)->first();
    }

    protected function isHere(Stocktake $s, ProductImei $imei): bool
    {
        return (int) $imei->branch_id === (int) $s->branch_id && in_array($imei->status, self::PHYSICAL, true);
    }

    protected function scanDevice(Stocktake $s, ProductImei $imei, User $user): array
    {
        $codes = array_values(array_filter([$imei->imei, $imei->imei2, $imei->serial]));
        $rows = StocktakeDevice::query()->where('stocktake_id', $s->id)
            ->where(fn ($q) => $q->where('product_imei_id', $imei->id)->orWhere(fn ($w) => $w->whereNull('product_imei_id')->whereIn('code', $codes)))
            ->lockForUpdate()->get();
        $row = $rows->firstWhere('product_imei_id', $imei->id) ?? $rows->first();

        if ($row?->state === StocktakeDevice::FOUND) {
            return $this->result('already', __('هذا الجهاز ممسوح من قبل'), $row->item, $row);
        }
        if (! $row || $row->product_imei_id === null) {
            $this->assertInScope($s, $imei->product()->withTrashed()->first());
        }
        $before = $row?->state;
        $row ??= new StocktakeDevice(['stocktake_id' => $s->id]);
        if ($rows->count() > 1) { // scanned as IMEI1 and as IMEI2 before it was registered: keep one row
            StocktakeDevice::query()->whereKey($rows->pluck('id')->diff([$row->id])->values())->delete();
        }
        $row->fill([
            'product_id' => $imei->product_id, 'product_imei_id' => $imei->id, 'code' => $imei->imei, 'cost' => (float) $imei->cost,
            'reason' => null, 'reason_status' => null, 'reason_branch_id' => null, 'scanned_by' => $user->id, 'scanned_at' => now(),
        ]);

        // Expected, or it entered the branch after the start (purchase, received transfer)
        if ($this->isHere($s, $imei)) {
            $item = $this->item($s, (int) $imei->product_id, true, (float) $imei->cost);
            $item->fill(['scanned_devices' => $item->scanned_devices + 1, 'counted_qty' => null, 'counted_by' => $user->id, 'counted_at' => now()])->save();
            $row->fill(['stocktake_item_id' => $item->id, 'state' => StocktakeDevice::FOUND])->save();

            return $this->result('device', __('تم عدّ الجهاز'), $item, $row);
        }

        [$reason, $branch] = match (true) {
            $imei->status === ProductImei::SOLD => ['sold', null],
            (int) $imei->branch_id !== (int) $s->branch_id => ['other_branch', $imei->branch_id],
            default => ['status', null],
        };
        $row->fill(['state' => StocktakeDevice::UNEXPECTED, 'reason' => $reason, 'reason_status' => $imei->status, 'reason_branch_id' => $branch])->save();

        return $before === StocktakeDevice::UNEXPECTED
            ? $this->result('already', __('هذا الجهاز ممسوح من قبل'), null, $row)
            : $this->result('unexpected', __('جهاز غير متوقع: :reason', ['reason' => $row->reasonLabel()]), null, $row);
    }

    protected function scanUnknown(Stocktake $s, string $code, User $user): array
    {
        $row = StocktakeDevice::query()->where('stocktake_id', $s->id)->where('code', $code)->lockForUpdate()->first();
        if ($row && $row->state !== StocktakeDevice::EXPECTED) {
            return $this->result('already', __('هذا الرقم ممسوح من قبل'), null, $row);
        }
        // (an expected row here = its purchase was cancelled during the count, the device no longer exists)
        $row ??= new StocktakeDevice(['stocktake_id' => $s->id, 'code' => $code]);
        $row->fill(['state' => StocktakeDevice::UNEXPECTED, 'reason' => 'unknown', 'scanned_by' => $user->id, 'scanned_at' => now()])->save();

        return $this->result('unexpected', __('رقم غير مسجل في النظام: :code', ['code' => $code]), null, $row);
    }

    protected function scanProduct(Stocktake $s, Product $product, float $quantity, User $user, ?CarbonInterface $at): array
    {
        if (! $s->items()->where('product_id', $product->id)->lockForUpdate()->first(['id'])) {
            $this->assertInScope($s, $product); // a row of the snapshot stays valid even if its product changed category since
        }
        if ($product->tracks_imei) {
            throw new BusinessException(__('المنتج :name يُجرد بالأجهزة — امسح IMEI أو السيريال لكل جهاز', ['name' => $product->name]), 'stocktake_scan_device', 422, ['product_id' => $product->id]);
        }

        $stock = $this->inventory->lockStock($s->branch_id, $product->id);
        $item = $this->item($s, $product->id, false, (float) $stock->avg_cost);
        if ($item->counted_qty === null) {
            $this->baseline($item, $s, $stock, $at);
            $item->counted_qty = 0;
        } else {
            $this->keepBaseline($item, $s, $at);
        }
        $item->fill(['counted_qty' => round((float) $item->counted_qty + $quantity, 3), 'counted_by' => $user->id, 'counted_at' => now()])->save();

        return $this->result('product', __('تم عدّ المنتج'), $item, null);
    }

    /**
     * Manual total of one product (null = back to "not counted"). IMEI products: 0 = none found, or null.
     * $relative: the total corrects a running count («−», «+», undo of a scan), it is not a fresh count, so its baseline stays.
     * $at: when it was counted, for a total sent later (null = now).
     */
    public function setCount(Stocktake $stocktake, StocktakeItem $item, ?float $counted, User $user, bool $relative = false, ?CarbonInterface $at = null): StocktakeItem
    {
        $this->guard->require('inventory');

        return DB::transaction(function () use ($stocktake, $item, $counted, $user, $relative, $at) {
            $s = $this->lockCounting($stocktake);
            $item = StocktakeItem::query()->where('stocktake_id', $s->id)->lockForUpdate()->findOrFail($item->id);
            $by = ['counted_by' => $counted === null ? null : $user->id, 'counted_at' => $counted === null ? null : now()];

            if ($item->tracks_imei) {
                if ($counted !== null && $counted !== 0.0) {
                    throw new BusinessException(__('أجهزة IMEI تُعد بالمسح — يمكن فقط تسجيل «لا يوجد أي جهاز»'), 'stocktake_scan_device', 422);
                }
                if ($item->scanned_devices > 0) {
                    throw new BusinessException(__('توجد أجهزة ممسوحة لهذا المنتج — تراجع عن مسحها أولاً'), 'stocktake_has_scans', 409, ['scanned_devices' => $item->scanned_devices]);
                }
                $item->fill(['counted_qty' => $counted] + $by)->save();

                return $item;
            }

            if ($counted === null) {
                $item->fill(['system_qty' => null, 'baseline_movement_id' => null, 'moved' => false]);
            } else {
                $stock = $this->inventory->lockStock($s->branch_id, $item->product_id);
                $relative && $item->counted_qty !== null ? $this->keepBaseline($item, $s, $at) : $this->baseline($item, $s, $stock, $at);
            }
            $item->fill(['counted_qty' => $counted === null ? null : round($counted, 3)] + $by)->save();

            return $item;
        }, 3);
    }

    /** Undo one scan: an expected device goes back to "not scanned", any other row is removed. */
    public function unscan(Stocktake $stocktake, StocktakeDevice $device, User $user): ?StocktakeItem
    {
        $this->guard->require('inventory');

        return DB::transaction(function () use ($stocktake, $device) {
            $s = $this->lockCounting($stocktake);
            $row = StocktakeDevice::query()->where('stocktake_id', $s->id)->lockForUpdate()->findOrFail($device->id);
            if ($row->state === StocktakeDevice::EXPECTED) {
                throw new BusinessException(__('هذا الجهاز غير ممسوح'), 'stocktake_not_scanned', 409);
            }

            $item = $row->stocktake_item_id ? StocktakeItem::query()->lockForUpdate()->find($row->stocktake_item_id) : null;
            if ($item && $row->state === StocktakeDevice::FOUND) {
                $left = max($item->scanned_devices - 1, 0);
                $item->fill(['scanned_devices' => $left] + ($left ? [] : ['counted_by' => null, 'counted_at' => null]))->save();
            }
            if ($row->in_snapshot) {
                $row->fill(['state' => StocktakeDevice::EXPECTED, 'reason' => null, 'reason_status' => null, 'reason_branch_id' => null, 'scanned_by' => null, 'scanned_at' => null])->save();
            } else {
                $row->delete();
            }

            return $item;
        }, 3);
    }

    /** The branch quantity this count is compared with, and the last stock movement at that moment ($stock is locked). */
    protected function baseline(StocktakeItem $item, Stocktake $s, BranchStock $stock, ?CarbonInterface $at): void
    {
        $since = $this->movedSince($s, $item->product_id, $at); // [] unless the count arrives late
        $item->fill([
            'system_qty' => round((float) $stock->quantity - array_sum($since), 3), 'unit_cost' => (float) $stock->avg_cost, 'moved' => $since !== [],
            'baseline_movement_id' => $this->lastMovement($s->branch_id, $item->product_id),
        ]);
    }

    /** One more step of a running count: sold / received meanwhile, and nobody knows which side of the count those pieces are on. */
    protected function keepBaseline(StocktakeItem $item, Stocktake $s, ?CarbonInterface $at): void
    {
        $item->moved = $item->moved || $this->lastMovement($s->branch_id, $item->product_id) > (int) $item->baseline_movement_id
            || $this->movedSince($s, $item->product_id, $at) !== [];
    }

    /** Quantities of the stock movements between a count kept on the phone and its arrival. */
    protected function movedSince(Stocktake $s, int $productId, ?CarbonInterface $at): array
    {
        if (! $at || $at->gt(now()->subSeconds(self::LATE))) {
            return [];
        }

        return StockMovement::query()->where('branch_id', $s->branch_id)->where('product_id', $productId)
            ->where('created_at', '>=', $at->max($s->created_at->addSecond())->setTimezone(config('app.timezone'))) // nothing is counted before the start
            ->pluck('quantity')->all();
    }

    protected function lastMovement(int $branchId, int $productId): int
    {
        return (int) StockMovement::query()->where('branch_id', $branchId)->where('product_id', $productId)->max('id');
    }

    /** The product's row; one that was not in stock at the start is added with expected 0. */
    protected function item(Stocktake $s, int $productId, bool $imei, float $unitCost): StocktakeItem
    {
        return StocktakeItem::query()->where('stocktake_id', $s->id)->where('product_id', $productId)->lockForUpdate()->first()
            ?? StocktakeItem::create(['stocktake_id' => $s->id, 'product_id' => $productId, 'tracks_imei' => $imei, 'unit_cost' => $unitCost]);
    }

    protected function result(string $kind, string $message, ?StocktakeItem $item, ?StocktakeDevice $device): array
    {
        return ['kind' => $kind, 'message' => $message, 'item' => $item, 'device' => $device];
    }

    // ------------------------------------------------------------------ status

    public function submit(Stocktake $stocktake, User $user): Stocktake
    {
        $this->guard->require('inventory');

        return DB::transaction(function () use ($stocktake, $user) {
            $s = $this->lockCounting($stocktake);
            $s->update(['status' => Stocktake::SUBMITTED, 'submitted_at' => now(), 'submitted_by' => $user->id]);
            $this->logger->change('stocktake.submitted', $s, ['status' => Stocktake::COUNTING], ['status' => $s->status], ['number' => $s->number] + $this->progress([$s->id])[$s->id]);

            return $s;
        });
    }

    /** Back to the counter: recount what the manager doubts. */
    public function reopen(Stocktake $stocktake, User $user): Stocktake
    {
        $this->guard->require('inventory');

        return DB::transaction(function () use ($stocktake) {
            $s = $this->lockSubmitted($stocktake);
            $s->update(['status' => Stocktake::COUNTING, 'submitted_at' => null, 'submitted_by' => null]);
            $this->logger->change('stocktake.reopened', $s, ['status' => Stocktake::SUBMITTED], ['status' => $s->status], ['number' => $s->number]);

            return $s;
        });
    }

    /**
     * SENSITIVE: corrects the stock, all or nothing. The status is checked again under the lock, so it is never applied twice.
     * $uncountedAsZero: what nobody counted is treated as "none found" (else it is left untouched).
     */
    public function approve(Stocktake $stocktake, bool $uncountedAsZero, ?string $notes, User $user): Stocktake
    {
        $this->guard->require('inventory');
        @set_time_limit(0);

        return DB::transaction(function () use ($stocktake, $uncountedAsZero, $notes, $user) {
            $s = $this->lockSubmitted($stocktake);
            $reason = __('جرد :number', ['number' => $s->number]);
            $short = []; // products whose shortage is larger than what is left

            $zeroed = $uncountedAsZero
                ? $s->items()->where('tracks_imei', true)->whereNull('counted_qty')->where('scanned_devices', 0)->update(['counted_qty' => 0]) : 0;

            // 1) devices: same lock order as a sale (devices, then stock)
            $lost = $this->missingDevices($s);
            foreach ($lost as $imei) {
                try {
                    $this->inventory->stocktake($s->branch_id, $imei->product, -1, $s, $user, $imei->imei, false);
                } catch (BusinessException $e) {
                    $short[$imei->product_id] = $this->belowZero($e);

                    continue;
                }
                $imei->update(['status' => ProductImei::LOST]);
                $this->imeis->log($imei, 'stocktake_lost', $s, $user, ['notes' => $reason]);
            }

            // 2) quantity products: the difference, not the absolute count
            $items = $s->items()->with('product')->where('tracks_imei', false)
                ->where(fn ($q) => $q->whereColumn('counted_qty', '!=', 'system_qty')->when($uncountedAsZero, fn ($w) => $w->orWhereNull('counted_qty')))
                ->orderBy('product_id')->get();
            foreach ($items as $item) {
                if ($item->counted_qty === null) {
                    $stock = $this->inventory->lockStock($s->branch_id, $item->product_id);
                    $item->fill(['counted_qty' => 0, 'system_qty' => (float) $stock->quantity, 'unit_cost' => (float) $stock->avg_cost]);
                    $zeroed++;
                }
                $difference = round($item->counted_qty - $item->system_qty, 3);
                if ($difference !== 0.0) {
                    try {
                        $stock = $this->inventory->stocktake($s->branch_id, $item->product, $difference, $s, $user, $reason);
                    } catch (BusinessException $e) {
                        $short[$item->product_id] = $this->belowZero($e);

                        continue;
                    }
                    $item->unit_cost = (float) $stock->avg_cost;
                }
                $item->save();
            }

            if ($short) { // everything above is rolled back
                throw new BusinessException(
                    __('لا يمكن الاعتماد: النقص أكبر من الكمية الحالية — أعد عدّ: :names', ['names' => implode('، ', array_slice(array_column($short, 'name'), 0, 10))]),
                    'stocktake_below_zero', 409, ['products' => array_values($short)]
                );
            }

            return $this->close($s, [
                'status' => Stocktake::APPROVED, 'approved_at' => now(), 'approved_by' => $user->id, 'approval_notes' => $notes, 'uncounted_as_zero' => $uncountedAsZero,
            ], ['uncounted_as_zero' => $zeroed, 'lost_imeis' => $lost->pluck('imei')->take(self::CHUNK)->all()]);
        }, 3);
    }

    public function cancel(Stocktake $stocktake, string $reason, User $user): Stocktake
    {
        $this->guard->require('inventory');

        return DB::transaction(function () use ($stocktake, $reason, $user) {
            $s = $this->lock($stocktake);
            if ($s->isClosed()) {
                throw $this->processed($s);
            }
            if ($s->status === Stocktake::SUBMITTED && ! $user->hasPermission('stocktake.approve')) {
                throw new BusinessException(__('الجرد بانتظار الاعتماد — إلغاؤه يحتاج صلاحية اعتماد الجرد'), 'forbidden', 403);
            }

            return $this->close($s, ['status' => Stocktake::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason], ['reason' => $reason]);
        });
    }

    /** The missing devices of the counted products, locked and still in stock in the branch. */
    protected function missingDevices(Stocktake $s): Collection
    {
        $lost = collect();
        $ids = $this->unscanned($s)->lockForUpdate()->pluck('product_imei_id', 'id');
        foreach ($ids->sort()->chunk(self::CHUNK) as $chunk) {
            $rows = ProductImei::query()->with(['product' => fn ($q) => $q->withTrashed()])->whereIn('id', $chunk->values())->orderBy('id')->lockForUpdate()->get();
            $lost = $lost->concat($rows->filter(fn ($r) => $r->status === ProductImei::IN_STOCK && (int) $r->branch_id === (int) $s->branch_id));
            $this->fix($rows, $s);
        }

        return $lost->sortBy('product_id')->values();
    }

    /** Writes on the stocktake rows what each unscanned device was on closing: missing, reserved for an app order, or nothing (sold / moved meanwhile). */
    protected function fix($rows, Stocktake $s): void
    {
        $here = $rows->filter(fn ($r) => (int) $r->branch_id === (int) $s->branch_id);
        foreach ([ProductImei::IN_STOCK => StocktakeDevice::MISSING, ProductImei::RESERVED_APP => StocktakeDevice::RESERVED] as $status => $result) {
            $match = $here->where('status', $status)->pluck('id')->all();
            if ($match) {
                StocktakeDevice::query()->where('stocktake_id', $s->id)->whereIn('product_imei_id', $match)->update(['result' => $result]);
            }
        }
    }

    protected function close(Stocktake $s, array $change, array $log): Stocktake
    {
        $from = $s->status;
        if ($change['status'] === Stocktake::CANCELLED) { // keep what the count had found
            foreach ($this->unscanned($s)->pluck('product_imei_id', 'id')->chunk(self::CHUNK) as $chunk) {
                $this->fix(ProductImei::query()->whereIn('id', $chunk->values())->get(['id', 'status', 'branch_id']), $s);
            }
        }
        $s->fill($change + ['open_branch_id' => null]);
        $totals = $this->compute($s);
        $s->fill($totals)->save();
        $this->logger->change('stocktake.'.$s->status, $s, ['status' => $from], ['status' => $s->status], ['number' => $s->number, 'totals' => $totals] + $log);

        return $s;
    }

    protected function belowZero(BusinessException $e): array
    {
        return $e->errorCode === 'stocktake_below_zero' ? $e->context : throw $e;
    }

    protected function lock(Stocktake $stocktake): Stocktake
    {
        return Stocktake::query()->lockForUpdate()->findOrFail($stocktake->id);
    }

    protected function lockCounting(Stocktake $stocktake): Stocktake
    {
        $s = $this->lock($stocktake);
        if ($s->status !== Stocktake::COUNTING) {
            throw $s->isClosed() ? $this->processed($s) : new BusinessException(__('الجرد مُرسل للاعتماد — لا يمكن تعديل العدّ'), 'stocktake_not_counting', 409, ['status' => $s->status]);
        }

        return $s;
    }

    protected function lockSubmitted(Stocktake $stocktake): Stocktake
    {
        $s = $this->lock($stocktake);
        if ($s->status !== Stocktake::SUBMITTED) {
            throw $s->isClosed() ? $this->processed($s) : new BusinessException(__('الجرد ما زال قيد العدّ — أرسله للاعتماد أولاً'), 'stocktake_not_submitted', 409, ['status' => $s->status]);
        }

        return $s;
    }

    protected function processed(Stocktake $s): BusinessException
    {
        return new BusinessException(
            $s->status === Stocktake::APPROVED ? __('تم اعتماد هذا الجرد مسبقاً') : __('هذا الجرد ملغى'), 'stocktake_processed', 409, ['status' => $s->status]
        );
    }

    // ------------------------------------------------------------------ read

    /** @return array<int, array{items: int, counted_items: int, devices_scanned: int, unexpected: int}> safe for a blind count */
    public function progress(array $ids): array
    {
        $this->guard->require('inventory');
        $items = StocktakeItem::query()->whereIn('stocktake_id', $ids)->groupBy('stocktake_id')
            ->selectRaw('stocktake_id, COUNT(*) as items, SUM(CASE WHEN counted_qty IS NOT NULL OR scanned_devices > 0 THEN 1 ELSE 0 END) as counted, SUM(scanned_devices) as devices')
            ->toBase()->get()->keyBy('stocktake_id');
        $unexpected = StocktakeDevice::query()->whereIn('stocktake_id', $ids)->where('state', StocktakeDevice::UNEXPECTED)
            ->groupBy('stocktake_id')->selectRaw('stocktake_id, COUNT(*) as c')->toBase()->pluck('c', 'stocktake_id');

        return collect($ids)->mapWithKeys(fn ($id) => [$id => [
            'items' => (int) ($items->get($id)->items ?? 0), 'counted_items' => (int) ($items->get($id)->counted ?? 0),
            'devices_scanned' => (int) ($items->get($id)->devices ?? 0), 'unexpected' => (int) ($unexpected[$id] ?? 0),
        ]])->all();
    }

    /** APPROVERS ONLY. Live while open, the stored ones once closed. Quantities are positive; net_cost = extra − missing. */
    public function totals(Stocktake $s): array
    {
        $this->guard->require('inventory');
        if ($s->isClosed()) {
            return $s->only(['missing_qty', 'extra_qty', 'uncounted', 'reserved_missing', 'moved', 'missing_cost', 'extra_cost', 'net_cost']);
        }

        return $this->compute($s);
    }

    protected function compute(Stocktake $s): array
    {
        $q = $s->items()->toBase()->selectRaw('
            SUM(CASE WHEN counted_qty < system_qty THEN system_qty - counted_qty ELSE 0 END) as missing_qty,
            SUM(CASE WHEN counted_qty > system_qty THEN counted_qty - system_qty ELSE 0 END) as extra_qty,
            SUM(CASE WHEN counted_qty < system_qty THEN (system_qty - counted_qty) * unit_cost ELSE 0 END) as missing_cost,
            SUM(CASE WHEN counted_qty > system_qty THEN (counted_qty - system_qty) * unit_cost ELSE 0 END) as extra_cost,
            SUM(CASE WHEN counted_qty IS NULL AND scanned_devices = 0 THEN 1 ELSE 0 END) as uncounted,
            SUM(CASE WHEN moved = 1 THEN 1 ELSE 0 END) as moved')->first();
        $devices = $this->missing($s, StocktakeDevice::MISSING)->toBase()->selectRaw('COUNT(*) as c, SUM(stocktake_devices.cost) as cost')->first();
        $missing = Money::round((float) $q->missing_cost + (float) $devices->cost);
        $extra = Money::round($q->extra_cost);

        return [
            'missing_qty' => round((float) $q->missing_qty + (int) $devices->c, 3), 'extra_qty' => round((float) $q->extra_qty, 3),
            'uncounted' => (int) $q->uncounted, 'reserved_missing' => $this->missing($s, StocktakeDevice::RESERVED)->count(), 'moved' => (int) $q->moved,
            'missing_cost' => $missing, 'extra_cost' => $extra, 'net_cost' => Money::round($extra - $missing),
        ];
    }

    /** Snapshot devices nobody scanned, of products that were counted (at least one scan, or marked "none found"). */
    protected function unscanned(Stocktake $s): Builder
    {
        return StocktakeDevice::query()->where('stocktake_devices.stocktake_id', $s->id)
            ->where('stocktake_devices.state', StocktakeDevice::EXPECTED)->whereNotNull('stocktake_devices.product_imei_id')
            ->whereExists(fn ($q) => $q->from('stocktake_items as si')->selectRaw('1')->whereColumn('si.id', 'stocktake_devices.stocktake_item_id')
                ->where(fn ($w) => $w->whereNotNull('si.counted_qty')->orWhere('si.scanned_devices', '>', 0)));
    }

    /** APPROVERS ONLY. Missing devices ($kind: missing | reserved | null = both): evaluated now while open, as fixed once closed. */
    public function missing(Stocktake $s, ?string $kind = null): Builder
    {
        if ($s->isClosed()) {
            return StocktakeDevice::query()->where('stocktake_devices.stocktake_id', $s->id)
                ->when($kind, fn ($q) => $q->where('stocktake_devices.result', $kind), fn ($q) => $q->whereNotNull('stocktake_devices.result'));
        }
        $statuses = match ($kind) {
            StocktakeDevice::MISSING => [ProductImei::IN_STOCK],
            StocktakeDevice::RESERVED => [ProductImei::RESERVED_APP],
            default => self::PHYSICAL,
        };

        return $this->unscanned($s)->whereExists(fn ($q) => $q->from('product_imeis as pi')->selectRaw('1')->whereColumn('pi.id', 'stocktake_devices.product_imei_id')
            ->where('pi.branch_id', $s->branch_id)->whereIn('pi.status', $statuses));
    }

    /**
     * Items of the stocktake. $approver adds missing_devices / missing_cost (IMEI products) and allows $filter = diff;
     * without it nothing here depends on what the system expects.
     */
    public function items(Stocktake $s, bool $approver, string $filter = 'all', string $search = ''): Builder
    {
        $this->guard->require('inventory');
        $missing = fn () => $this->missing($s, StocktakeDevice::MISSING)->whereColumn('stocktake_devices.stocktake_item_id', 'stocktake_items.id');
        $counted = fn ($q) => $q->whereNotNull('stocktake_items.counted_qty')->orWhere('stocktake_items.scanned_devices', '>', 0);

        return StocktakeItem::query()->select('stocktake_items.*')->where('stocktake_items.stocktake_id', $s->id)
            ->join('products', 'products.id', '=', 'stocktake_items.product_id')
            ->with('product:id,name,name_en,barcode,sku,image_path,tracks_imei,updated_at,deleted_at', 'countedBy:id,name')
            ->when($approver, fn ($q) => $q->addSelect([
                'missing_devices' => $missing()->selectRaw('COUNT(*)'),
                'missing_cost' => $missing()->selectRaw('COALESCE(SUM(stocktake_devices.cost), 0)'),
            ]))
            ->when($filter === 'counted', fn ($q) => $q->where($counted)->orderByDesc('stocktake_items.counted_at')->orderByDesc('stocktake_items.id'))
            ->when($filter === 'uncounted', fn ($q) => $q->whereNull('stocktake_items.counted_qty')->where('stocktake_items.scanned_devices', 0))
            ->when($approver && $filter === 'diff', fn ($q) => $q->where(fn ($w) => $w
                ->whereColumn('stocktake_items.counted_qty', '!=', 'stocktake_items.system_qty')
                ->when(! $s->isClosed(), fn ($x) => $x->orWhere('stocktake_items.moved', true)) // to be counted again, whatever its difference says
                ->orWhere(fn ($x) => $x->where('stocktake_items.tracks_imei', true)->whereExists($missing()->selectRaw('1')->toBase()))))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('products.name', 'like', "%{$search}%")->orWhere('products.name_en', 'like', "%{$search}%")
                ->orWhere('products.barcode', 'like', "%{$search}%")->orWhere('products.sku', 'like', "%{$search}%")))
            ->orderBy('products.name')->orderBy('stocktake_items.id');
    }

    /** $filter: found | unexpected | missing (approvers only). */
    public function devices(Stocktake $s, string $filter, string $search = ''): Builder
    {
        $this->guard->require('inventory');
        $code = ImeiService::clean($search);

        return ($filter === 'missing' ? $this->missing($s)->orderBy('stocktake_devices.product_id')->orderBy('stocktake_devices.id')
            : StocktakeDevice::query()->where('stocktake_devices.stocktake_id', $s->id)
                ->where('stocktake_devices.state', $filter === 'unexpected' ? StocktakeDevice::UNEXPECTED : StocktakeDevice::FOUND)
                ->orderByDesc('stocktake_devices.scanned_at')->orderByDesc('stocktake_devices.id'))
            ->with('product:id,name,name_en,deleted_at', 'imei:id,imei,imei2,serial,status', 'reasonBranch:id,name', 'scannedBy:id,name')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('stocktake_devices.code', 'like', "%{$code}%")
                ->orWhereHas('imei', fn ($i) => $i->where('imei2', 'like', "%{$code}%")->orWhere('serial', 'like', "%{$code}%"))
                ->orWhereHas('product', fn ($p) => $p->where(fn ($x) => $x->where('name', 'like', "%{$search}%")->orWhere('name_en', 'like', "%{$search}%")))));
    }
}
