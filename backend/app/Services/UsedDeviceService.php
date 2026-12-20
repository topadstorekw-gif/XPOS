<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductImei;
use App\Models\UsedPurchase;
use App\Models\User;
use App\Services\License\LicenseGuard;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Used devices (قسم المستعمل): buying a device from a customer.
 * Each device becomes its own product (condition = used, category "قسم المستعمل") with one IMEI / serial,
 * enters the branch stock at its purchase cost (capital / inventory value) and is paid out of the drawer.
 * It is then sold from the POS like any device; profit = sale price − purchase cost.
 */
class UsedDeviceService
{
    public function __construct(
        protected LicenseGuard $guard,
        protected InventoryService $inventory,
        protected ImeiService $imeis,
        protected CashSessionService $cash,
        protected NumberGenerator $numbers,
        protected ActivityLogger $logger,
        protected PriceHistoryService $prices,
    ) {}

    /** $data: name, cost, sale_price, imei?, imei2?, serial?, ram?, source?, seller_name, seller_phone?, customer_id?, inspection_notes?, payment_method; $photos: stored paths */
    public function purchase(array $data, array $photos, User $user, int $branchId): UsedPurchase
    {
        $this->guard->require('purchases');
        $this->guard->require('imei');

        $imei1 = ImeiService::clean($data['imei'] ?? null);
        $imei2 = ImeiService::clean($data['imei2'] ?? null);
        $serial = ImeiService::clean($data['serial'] ?? null);
        if ($imei1 === '' && $serial === '') {
            throw new BusinessException(__('أدخل IMEI1 أو السيريال'), 'imei_required', 422);
        }
        if ($imei1 === '' && $imei2 !== '') {
            throw new BusinessException(__('أدخل IMEI1 قبل IMEI2'), 'imei_required', 422);
        }
        $code = $imei1 !== '' ? $imei1 : $serial; // the device number used everywhere (scan / search)
        $this->imeis->assertNew([$code], $imei2 !== '' ? [$imei2] : []);
        if ($serial !== '' && ProductImei::query()->where('serial', $serial)->exists()) {
            throw new BusinessException(__('السيريال :serial مسجل مسبقاً', ['serial' => $serial]), 'duplicate_imei', 422, ['duplicates' => [$serial]]);
        }

        $cost = Money::round($data['cost']);
        $price = Money::round($data['sale_price']);
        if ($cost <= 0) {
            throw new BusinessException(__('سعر الشراء يجب أن يكون أكبر من صفر'), 'invalid_amount');
        }
        $method = $data['payment_method'] ?? Payment::CASH;

        return DB::transaction(function () use ($data, $photos, $user, $branchId, $code, $imei2, $serial, $cost, $price, $method) {
            $branch = Branch::query()->findOrFail($branchId);
            if (! $branch->is_active) {
                throw new BusinessException(__('الفرع موقوف'), 'branch_inactive', 409);
            }

            // paid from the open drawer (cash), with enough cash in it
            $session = $this->cash->sessionFor($user, $branchId, $method === Payment::CASH);
            if ($method === Payment::CASH) {
                if (! $session) {
                    throw new BusinessException(__('افتح الوردية لصرف قيمة الجهاز نقداً'), 'cash_session_required');
                }
                $inDrawer = $this->cash->summary($session)['expected_cash'];
                if ($cost > $inDrawer + 0.0005) {
                    throw new BusinessException(__('الكاش في الدرج (:cash) لا يكفي — ادفع كي نت / تحويل', ['cash' => number_format($inDrawer, 3)]), 'insufficient_drawer_cash', 409, ['in_drawer' => $inDrawer]);
                }
            }

            $customerId = $data['customer_id'] ?? null;
            if (! $customerId && ! empty($data['seller_phone'])) {
                $customerId = Customer::query()->where('phone', $data['seller_phone'])->orWhere('phone_alt', $data['seller_phone'])->value('id');
            }

            $category = Category::query()->firstOrCreate(['name' => UsedPurchase::CATEGORY], ['is_active' => true, 'name_en' => 'Used devices']);
            $product = Product::create([
                'name' => trim($data['name']), 'category_id' => $category->id, 'condition' => 'used', 'tracks_imei' => true,
                'cost_price' => $cost, 'sale_price' => $price, 'image_path' => $photos[0] ?? null, 'is_active' => true,
                'description' => trim(implode(' · ', array_filter([
                    ! empty($data['ram']) ? 'RAM '.$data['ram'] : null, $data['inspection_notes'] ?? null,
                ]))) ?: null,
            ]);

            $used = UsedPurchase::create([
                'number' => $this->numbers->next('USD', $branch), 'branch_id' => $branchId, 'product_id' => $product->id,
                'user_id' => $user->id, 'cash_session_id' => $session?->id, 'customer_id' => $customerId,
                'seller_name' => trim($data['seller_name']), 'seller_phone' => $data['seller_phone'] ?? null,
                'source' => $data['source'] ?? null, 'ram' => $data['ram'] ?? null, 'cost' => $cost, 'sale_price' => $price,
                'payment_method' => $method, 'inspection_notes' => $data['inspection_notes'] ?? null, 'photos' => $photos ?: null,
            ]);

            $imei = ProductImei::create([
                'product_id' => $product->id, 'imei' => $code, 'imei2' => $imei2 !== '' ? $imei2 : null, 'serial' => $serial !== '' ? $serial : null,
                'branch_id' => $branchId, 'status' => ProductImei::IN_STOCK, 'cost' => $cost,
            ]);
            $used->update(['product_imei_id' => $imei->id]);

            // capital: the device enters the branch stock at its purchase cost
            $this->inventory->increase($branchId, $product, 1, $cost, 'used_purchase', $used, $user, $used->number);
            $this->imeis->log($imei, 'purchased', $used, $user, ['customer_id' => $customerId, 'notes' => __('مستعمل من ').$used->seller_name]);

            // money out of the drawer / account
            Payment::create([
                'branch_id' => $branchId, 'user_id' => $user->id, 'cash_session_id' => $session?->id, 'used_purchase_id' => $used->id,
                'customer_id' => $customerId, 'method' => $method, 'amount' => -$cost, 'reference' => $used->number,
            ]);

            $this->prices->record($product, 'purchase_cost', null, $cost, $user, $used, $branchId, $used->number);
            $this->prices->record($product, 'sale_price', null, $price, $user, $used, $branchId, $used->number);
            $this->logger->log('used.purchased', $used, ['imei' => $code, 'cost' => $cost, 'sale_price' => $price, 'seller' => $used->seller_name, 'method' => $method]);

            return $used;
        });
    }

    /** Edit name / sale price / RAM / source / notes (the purchase cost and number stay). */
    public function update(UsedPurchase $used, array $data, User $user): UsedPurchase
    {
        $this->guard->require('purchases');

        return DB::transaction(function () use ($used, $data, $user) {
            $used = UsedPurchase::query()->lockForUpdate()->findOrFail($used->id);
            $product = $used->product;
            $before = $used->only(['sale_price', 'ram', 'source', 'inspection_notes', 'seller_name', 'seller_phone']) + ['name' => $product->name];

            if (array_key_exists('sale_price', $data) && $used->imei?->status === ProductImei::SOLD) {
                throw new BusinessException(__('الجهاز مباع — لا يمكن تغيير سعره'), 'already_sold', 409);
            }
            $used->update(array_intersect_key($data, array_flip(['sale_price', 'ram', 'source', 'inspection_notes', 'seller_name', 'seller_phone'])));
            $old = (float) $product->sale_price;
            $product->update(array_filter([
                'name' => isset($data['name']) ? trim($data['name']) : null,
                'sale_price' => $data['sale_price'] ?? null,
            ], fn ($v) => $v !== null));
            if (isset($data['sale_price'])) {
                $this->prices->record($product, 'sale_price', $old, (float) $data['sale_price'], $user, $used, $used->branch_id, $used->number);
            }
            $this->logger->change('used.updated', $used, $before, $used->only(array_keys($before)) + ['name' => $product->name]);

            return $used->fresh();
        });
    }

    /** available = in stock · sold · returned = back from a customer / defective / returned to supplier */
    public static function state(?string $imeiStatus): string
    {
        return match ($imeiStatus) {
            ProductImei::IN_STOCK, ProductImei::RESERVED_TRANSFER, ProductImei::RESERVED_APP => 'available',
            ProductImei::SOLD => 'sold',
            default => 'returned',
        };
    }
}
