<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\CashSession;
use App\Models\DrawerOpen;
use App\Models\ManagerOverride;
use App\Models\SaleInvoice;
use App\Models\User;
use App\Services\License\LicenseGuard;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Anti-fraud controls:
 * - manager override: one-time approval (manager credentials) for a manual price / selling below cost
 * - no-sale drawer opens with a mandatory reason
 * - instant manager alerts: repeated removal of scanned items, consecutive voids
 * Every event is written to the audit log.
 */
class ControlService
{
    public function __construct(
        protected LicenseGuard $guard,
        protected AlertService $alerts,
        protected ActivityLogger $logger,
        protected CashSessionService $cash,
    ) {}

    /** Manager types username + password on the cashier's screen → one-time token for this cashier & branch. */
    public function issueOverride(User $cashier, string $login, string $password, string $reason, int $branchId, string $action = 'sale_price', array $details = []): array
    {
        $this->guard->require('sales');
        $manager = User::query()->where('username', trim($login))->orWhere('email', trim($login))->orWhere('phone', trim($login))->first();
        if (! $manager || ! Hash::check($password, $manager->password)) {
            $this->logger->log('sales.override_denied', null, ['login' => $login, 'branch_id' => $branchId, 'reason' => $reason]);
            throw new BusinessException(__('بيانات المدير غير صحيحة'), 'invalid_credentials', 422);
        }
        if (! $manager->is_active || ! $manager->hasPermission('sales.price_override') || ! $manager->canAccessBranch($branchId)) {
            $this->logger->log('sales.override_denied', $manager, ['branch_id' => $branchId, 'reason' => $reason]);
            throw new BusinessException(__('هذا المستخدم لا يملك صلاحية موافقة المدير في هذا الفرع'), 'forbidden', 403);
        }

        $token = Str::random(48);
        $override = ManagerOverride::create([
            'token_hash' => hash('sha256', $token), 'manager_id' => $manager->id, 'cashier_id' => $cashier->id, 'branch_id' => $branchId,
            'action' => $action, 'reason' => $reason, 'details' => $details ?: null,
            'expires_at' => now()->addMinutes(max((int) config('xpos.fraud.override_minutes'), 1)),
        ]);
        $this->logger->log('sales.override_granted', $override, ['manager' => $manager->name, 'cashier' => $cashier->name, 'reason' => $reason, 'branch_id' => $branchId] + $details);

        return ['token' => $token, 'manager' => $manager->only(['id', 'name']), 'expires_at' => $override->expires_at];
    }

    /** Validates (and locks) an unused, unexpired token of this cashier & branch. */
    public function findOverride(?string $token, User $cashier, int $branchId): ?ManagerOverride
    {
        if (! $token) {
            return null;
        }

        return ManagerOverride::query()->where('token_hash', hash('sha256', $token))->where('cashier_id', $cashier->id)
            ->where('branch_id', $branchId)->whereNull('used_at')->where('expires_at', '>', now())->lockForUpdate()->first();
    }

    /** Marks the token used on an invoice; audit + alert so the manager sees every approval. */
    public function consumeOverride(ManagerOverride $override, \Illuminate\Database\Eloquent\Model $invoice, User $cashier, array $lines, ?string $link = null): void
    {
        $override->update(['used_at' => now(), 'reference_type' => $invoice->getMorphClass(), 'reference_id' => $invoice->id, 'details' => array_merge($override->details ?? [], ['lines' => $lines])]);
        $manager = $override->manager;
        $this->alerts->raise('manager_override', __('موافقة مدير على سعر يدوي — :number', ['number' => $invoice->number]),
            __('وافق :manager للكاشير :cashier: :reason · ', ['manager' => $manager?->name, 'cashier' => $cashier->name, 'reason' => $override->reason]).collect($lines)->map(fn ($l) => "{$l['product']} ".number_format($l['price'], 3).($l['below_cost'] ? ' '.__('(أقل من التكلفة :cost)', ['cost' => number_format($l['cost'], 3)]) : ''))->implode(__('، ')),
            $invoice->branch_id, $cashier, ['invoice' => $invoice->number, 'manager_id' => $manager?->id, 'lines' => $lines],
            $link ?? '/sales?search='.$invoice->number, 'info', $invoice);
    }

    /** Cash drawer opened without a sale ("No Sale") — reason required, counted in the shift. */
    public function drawerOpen(User $user, int $branchId, string $reason): DrawerOpen
    {
        $this->guard->require('cash');
        $session = $this->cash->current($user, $branchId) ?? throw new BusinessException(__('افتح الوردية أولاً'), 'cash_session_required');
        $open = DrawerOpen::create(['cash_session_id' => $session->id, 'branch_id' => $branchId, 'user_id' => $user->id, 'reason' => $reason]);
        $this->logger->log('cash.drawer_opened', $session, ['reason' => $reason, 'branch_id' => $branchId]);

        $count = DrawerOpen::query()->where('cash_session_id', $session->id)->count();
        $limit = (int) config('xpos.fraud.drawer_opens.count');
        if ($limit > 0 && $count >= $limit && ! $this->alertedSince('no_sale_drawer', $user->id, $session->opened_at)) {
            $this->alerts->raise('no_sale_drawer', __('فتح الدرج بدون بيع :count مرات — :name', ['count' => $count, 'name' => $user->name]),
                __('آخر سبب: :reason', ['reason' => $reason]), $branchId, $user, ['cash_session_id' => $session->id, 'count' => $count], '/shifts', 'warning', $session);
        }

        return $open;
    }

    /** POS reports a scanned item taken out of the cart (or the cart cleared). Alert over the threshold. */
    public function cartEvent(User $user, int $branchId, string $type, array $data): array
    {
        $this->guard->require('sales');
        $this->logger->log('pos.'.$type, null, $data + ['branch_id' => $branchId]);

        $minutes = (int) config('xpos.fraud.cart_removals.minutes');
        $limit = (int) config('xpos.fraud.cart_removals.count');
        $since = now()->subMinutes($minutes);
        $count = ActivityLog::query()->where('user_id', $user->id)->whereIn('action', ['pos.scanned_item_removed', 'pos.cart_cleared'])->where('created_at', '>=', $since)->count();
        $alerted = false;
        if ($limit > 0 && $count >= $limit && ! $this->alertedSince('fraud_cart_removals', $user->id, $since)) {
            $this->alerts->raise('fraud_cart_removals', __('إزالة أصناف ممسوحة من السلة :count مرات — :name', ['count' => $count, 'name' => $user->name]),
                __('خلال :minutes دقيقة · آخرها: :item', ['minutes' => $minutes, 'item' => $data['product'] ?? '—']).(isset($data['imei']) ? " ({$data['imei']})" : ''),
                $branchId, $user, ['count' => $count, 'minutes' => $minutes] + $data, '/audit?action=pos.', 'danger');
            $alerted = true;
        }

        return ['count' => $count, 'alerted' => $alerted];
    }

    /** After a void: consecutive voids by the same user, or of the same cashier's invoices → alert. */
    public function afterVoid(SaleInvoice $invoice, User $by): void
    {
        $minutes = (int) config('xpos.fraud.voids.minutes');
        $limit = (int) config('xpos.fraud.voids.count');
        if ($limit <= 0) {
            return;
        }
        $since = now()->subMinutes($minutes);
        $byUser = SaleInvoice::query()->where('voided_by', $by->id)->where('voided_at', '>=', $since)->count();
        $ofCashier = SaleInvoice::query()->where('user_id', $invoice->user_id)->where('status', SaleInvoice::VOIDED)->where('voided_at', '>=', $since)->count();
        $count = max($byUser, $ofCashier);
        if ($count >= $limit && ! $this->alertedSince('fraud_voids', $by->id, $since)) {
            $cashier = $invoice->user?->name;
            $this->alerts->raise('fraud_voids', __('إلغاء فواتير متتالية (:count) — :name', ['count' => $count, 'name' => $by->name]),
                __('خلال :minutes دقيقة · آخرها :number (:total) · سبب: :reason', ['minutes' => $minutes, 'number' => $invoice->number, 'total' => number_format((float) $invoice->total, 3), 'reason' => $invoice->void_reason ?? '—']).($cashier && $cashier !== $by->name ? __(' · فواتير الكاشير :cashier', ['cashier' => $cashier]) : ''),
                $invoice->branch_id, $by, ['count' => $count, 'minutes' => $minutes, 'invoice' => $invoice->number, 'cashier_id' => $invoice->user_id],
                '/sales?status=voided', 'danger', $invoice);
        }
    }

    protected function alertedSince(string $type, int $userId, $since): bool
    {
        return Alert::query()->where('type', $type)->where('user_id', $userId)->where('created_at', '>=', $since)->exists();
    }
}
