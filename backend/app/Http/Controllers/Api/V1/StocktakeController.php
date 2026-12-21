<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\ProductImei;
use App\Models\Stocktake;
use App\Models\StocktakeDevice;
use App\Models\StocktakeItem;
use App\Models\User;
use App\Services\License\LicenseGuard;
use App\Services\StocktakeService;
use App\Support\CompanySettings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * الجرد. BLIND COUNT: without stocktake.approve no answer holds the system's quantities, the differences, the missing
 * devices or their totals (present() / presentItem() / presentDevice() and the print sheet leave them out; the "diff" and
 * "missing" filters answer 403). Costs only with products.view_cost. Branch-isolated.
 */
class StocktakeController extends Controller
{
    public function __construct(protected StocktakeService $service) {}

    /** GET /stocktakes?branch_id=&status= */
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('inventory');
        $request->validate(['status' => ['nullable', Rule::in(Stocktake::STATUSES)]]);
        $user = $request->user();
        $branchId = $this->branchId($request, true);

        $page = Stocktake::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when(! $branchId && ! $user->hasAllBranches(), fn ($q) => $q->whereIn('branch_id', $user->branchIds()))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->with($this->relations())->latest('id')->paginate($this->perPage($request));
        $progress = $this->service->progress($page->getCollection()->modelKeys());

        return $this->ok($page->through(fn (Stocktake $s) => $this->present($s, $user, $progress[$s->id])));
    }

    /** GET /stocktakes/categories — for the start form (a clerk may not have products.view) */
    public function categories()
    {
        app(LicenseGuard::class)->require('inventory');

        return $this->ok(Category::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'name_en'])
            ->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->name])->values());
    }

    /** POST /stocktakes { branch_id?, scope: all|category|used|parts, category_id?, notes? } (Idempotency-Key) */
    public function store(Request $request)
    {
        app(LicenseGuard::class)->require('inventory');
        $data = $request->validate([
            'branch_id' => 'nullable|integer',
            'scope' => ['required', Rule::in(Stocktake::SCOPES)],
            'category_id' => ['nullable', 'required_if:scope,category', 'integer', Rule::exists('categories', 'id')->whereNull('deleted_at')],
            'notes' => 'nullable|string|max:1000',
        ], [], ['category_id' => __('التصنيف')]);
        $stocktake = $this->service->start($this->branchId($request), $data['scope'], $data['category_id'] ?? null, $data['notes'] ?? null, $request->user());

        return $this->created($this->full($stocktake, $request->user()), __('بدأ الجرد :number', ['number' => $stocktake->number]));
    }

    /** GET /stocktakes/{stocktake} */
    public function show(Request $request, Stocktake $stocktake)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->authorizeBranch($request, $stocktake->branch_id);

        return $this->ok($this->full($stocktake, $request->user()));
    }

    /** GET /stocktakes/{stocktake}/items?filter=all|counted|uncounted|diff&search= (diff: approvers) */
    public function items(Request $request, Stocktake $stocktake)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->authorizeBranch($request, $stocktake->branch_id);
        $data = $request->validate(['filter' => 'nullable|in:all,counted,uncounted,diff', 'search' => 'nullable|string|max:100']);
        $filter = $data['filter'] ?? 'all';
        if ($filter === 'diff') {
            $this->approverOnly($request->user());
        }
        $page = $this->service->items($stocktake, $this->approver($request->user()), $filter, trim($data['search'] ?? ''))->paginate($this->perPage($request));

        return $this->ok($page->through(fn (StocktakeItem $i) => $this->presentItem($i, $request->user())));
    }

    /** GET /stocktakes/{stocktake}/devices?filter=found|missing|unexpected&search= (missing: approvers) */
    public function devices(Request $request, Stocktake $stocktake)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->authorizeBranch($request, $stocktake->branch_id);
        $data = $request->validate(['filter' => 'nullable|in:found,missing,unexpected', 'search' => 'nullable|string|max:100']);
        $filter = $data['filter'] ?? 'found';
        if ($filter === 'missing') {
            $this->approverOnly($request->user());
        }
        $page = $this->service->devices($stocktake, $filter, trim($data['search'] ?? ''))->paginate($this->perPage($request));

        return $this->ok($page->through(fn (StocktakeDevice $d) => $this->presentDevice($d, $request->user())));
    }

    /**
     * POST /stocktakes/{stocktake}/scan { code, quantity?, counted_at? } (Idempotency-Key: a repeated request never counts twice)
     * counted_at = when it was scanned, by the server's clock (server_time): it stays the same in every retry, unlike an age.
     */
    public function scan(Request $request, Stocktake $stocktake)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->authorizeBranch($request, $stocktake->branch_id);
        $data = $request->validate(['code' => 'required|string|max:64', 'quantity' => 'nullable|numeric|min:0.001|max:100000', 'counted_at' => 'nullable|date']);
        $user = $request->user();
        $r = $this->service->scan($stocktake, $data['code'], (float) ($data['quantity'] ?? 1), $user, $this->countedAt($data));

        return $this->ok([
            'kind' => $r['kind'], 'message' => $r['message'],
            'item' => $r['item'] ? $this->oneItem($stocktake, $r['item'], $user) : null,
            'device' => $r['device'] ? $this->presentDevice($r['device']->load('product:id,name,name_en,deleted_at', 'imei:id,imei,imei2,serial,status', 'reasonBranch:id,name', 'scannedBy:id,name'), $user) : null,
            'progress' => $this->progress($stocktake),
        ], $r['message']);
    }

    /**
     * PUT /stocktakes/{stocktake}/items/{item} { counted_qty: number | null, relative?, counted_at? } — null = back to "not counted".
     * relative = the total corrects the running count (−, +, undo), it is not a fresh count of the product.
     */
    public function updateItem(Request $request, Stocktake $stocktake, StocktakeItem $item)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->authorizeBranch($request, $stocktake->branch_id);
        abort_unless((int) $item->stocktake_id === (int) $stocktake->id, 404);
        $data = $request->validate([
            'counted_qty' => 'present|nullable|numeric|min:0|max:1000000', 'relative' => 'nullable|boolean', 'counted_at' => 'nullable|date',
        ], [], ['counted_qty' => __('العدد')]);
        $item = $this->service->setCount(
            $stocktake, $item, $data['counted_qty'] === null ? null : (float) $data['counted_qty'], $request->user(), (bool) ($data['relative'] ?? false), $this->countedAt($data)
        );

        return $this->ok(['item' => $this->oneItem($stocktake, $item, $request->user()), 'progress' => $this->progress($stocktake)], __('تم الحفظ'));
    }

    /** DELETE /stocktakes/{stocktake}/devices/{device} — undo a scan */
    public function destroyDevice(Request $request, Stocktake $stocktake, StocktakeDevice $device)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->authorizeBranch($request, $stocktake->branch_id);
        abort_unless((int) $device->stocktake_id === (int) $stocktake->id, 404);
        $item = $this->service->unscan($stocktake, $device, $request->user());

        return $this->ok(['item' => $item ? $this->oneItem($stocktake, $item, $request->user()) : null, 'progress' => $this->progress($stocktake)], __('تم التراجع عن المسح'));
    }

    public function submit(Request $request, Stocktake $stocktake)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->authorizeBranch($request, $stocktake->branch_id);

        return $this->ok($this->full($this->service->submit($stocktake, $request->user()), $request->user()), __('تم إرسال الجرد للاعتماد'));
    }

    public function reopen(Request $request, Stocktake $stocktake)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->authorizeBranch($request, $stocktake->branch_id);

        return $this->ok($this->full($this->service->reopen($stocktake, $request->user()), $request->user()), __('أُعيد فتح الجرد للعدّ'));
    }

    /** POST /stocktakes/{stocktake}/approve { uncounted_as_zero?, notes? } — SENSITIVE (stocktake.approve, Idempotency-Key) */
    public function approve(Request $request, Stocktake $stocktake)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->authorizeBranch($request, $stocktake->branch_id);
        $data = $request->validate(['uncounted_as_zero' => 'nullable|boolean', 'notes' => 'nullable|string|max:1000']);
        $done = $this->service->approve($stocktake, (bool) ($data['uncounted_as_zero'] ?? false), $data['notes'] ?? null, $request->user());

        return $this->ok($this->full($done, $request->user()), __('تم اعتماد الجرد وتعديل المخزون'));
    }

    /** POST /stocktakes/{stocktake}/cancel { reason } — a submitted one needs stocktake.approve */
    public function cancel(Request $request, Stocktake $stocktake)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->authorizeBranch($request, $stocktake->branch_id);
        $data = $request->validate(['reason' => 'required|string|max:255'], [], ['reason' => __('السبب')]);

        return $this->ok($this->full($this->service->cancel($stocktake, $data['reason'], $request->user()), $request->user()), __('تم إلغاء الجرد'));
    }

    /** GET /stocktakes/{stocktake}/print — A4: the count sheet for a clerk, the differences report for an approver */
    public function print(Request $request, Stocktake $stocktake)
    {
        app(LicenseGuard::class)->require('inventory');
        $this->authorizeBranch($request, $stocktake->branch_id);
        $user = $request->user();
        $approver = $this->approver($user);
        $stocktake->load($this->relations());

        $items = fn (string $filter) => $this->service->items($stocktake, $approver, $filter)->get()->map(fn ($i) => $this->presentItem($i, $user));
        $devices = fn (string $filter) => $this->service->devices($stocktake, $filter)->get()->map(fn ($d) => $this->presentDevice($d, $user));
        $currency = config('xpos.currency');
        $decimals = (int) (config('xpos.currencies')[$currency] ?? 3);

        return response(view('stocktakes.sheet', [
            's' => $stocktake, 'doc' => $this->present($stocktake, $user, $this->progress($stocktake)),
            'approver' => $approver, 'cost' => $user->hasPermission('products.view_cost'),
            // the blind sheet holds nothing of the system: every product with its count (or an empty box to write it)
            'items' => $approver ? collect() : $items('all'),
            'diff' => $approver ? $items('diff') : collect(),
            'uncounted' => $approver ? $items('uncounted') : collect(),
            'missing' => $approver ? $devices('missing') : collect(),
            'unexpected' => $devices('unexpected'),
            'currency' => $currency, 'money' => fn ($n) => number_format((float) $n, $decimals),
            'qty' => fn ($n) => $n === null ? '—' : rtrim(rtrim(number_format((float) $n, 3, '.', ''), '0'), '.'),
            'by' => $user->name,
            'company' => [
                'name' => CompanySettings::get('company.name', config('app.name')),
                'phone' => $stocktake->branch->phone ?: CompanySettings::get('company.phone'),
                'address' => $stocktake->branch->address ?: CompanySettings::get('company.address'),
            ],
        ])->render(), 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    // ------------------------------------------------------------------

    protected function countedAt(array $data): ?Carbon
    {
        return isset($data['counted_at']) ? Carbon::parse($data['counted_at']) : null;
    }

    protected function approver(User $user): bool
    {
        return $user->hasPermission('stocktake.approve');
    }

    protected function approverOnly(User $user): void
    {
        if (! $this->approver($user)) {
            throw new BusinessException(__('الفروقات تظهر لمن يعتمد الجرد فقط'), 'forbidden', 403);
        }
    }

    protected function relations(): array
    {
        return ['branch:id,code,name,phone,address,deleted_at', 'category:id,name,name_en,deleted_at', 'user:id,name', 'submittedBy:id,name', 'approvedBy:id,name'];
    }

    protected function progress(Stocktake $s): array
    {
        return $this->service->progress([$s->id])[$s->id];
    }

    protected function full(Stocktake $s, User $viewer): array
    {
        return $this->present($s->load($this->relations()), $viewer, $this->progress($s));
    }

    protected function present(Stocktake $s, User $viewer, array $progress): array
    {
        $approver = $this->approver($viewer);
        $out = [
            'id' => $s->id, 'number' => $s->number, 'status' => $s->status, 'status_label' => Stocktake::statusLabel($s->status),
            'scope' => $s->scope, 'scope_label' => $s->scopeLabel(), 'category' => $s->category?->only(['id', 'name']),
            'branch' => $s->branch?->only(['id', 'code', 'name']), 'user' => $s->user?->only(['id', 'name']), 'notes' => $s->notes, 'created_at' => $s->created_at,
            'submitted_at' => $s->submitted_at, 'submitted_by' => $s->submittedBy?->only(['id', 'name']),
            'approved_at' => $s->approved_at, 'approved_by' => $s->approvedBy?->only(['id', 'name']), 'approval_notes' => $s->approval_notes,
            'cancelled_at' => $s->cancelled_at, 'cancel_reason' => $s->cancel_reason,
            'blind' => ! $approver, 'progress' => $progress, 'server_time' => now(), // the clock counted_at is written with
        ];
        if ($approver) {
            $totals = $this->service->totals($s);
            if (! $viewer->hasPermission('products.view_cost')) {
                unset($totals['missing_cost'], $totals['extra_cost'], $totals['net_cost']);
            }
            $out += ['uncounted_as_zero' => (bool) $s->uncounted_as_zero, 'totals' => $totals];
        }

        return $out;
    }

    /** The row reloaded with what the approver sees (missing devices are computed by the query). */
    protected function oneItem(Stocktake $s, StocktakeItem $item, User $viewer): array
    {
        return $this->presentItem($this->service->items($s, $this->approver($viewer))->where('stocktake_items.id', $item->id)->firstOrFail(), $viewer);
    }

    protected function presentItem(StocktakeItem $i, User $viewer): array
    {
        $p = $i->product;
        $cost = $viewer->hasPermission('products.view_cost');
        // IMEI products: the count is the number of scanned devices, 0 only when "none found" was marked
        $counted = $i->tracks_imei && $i->scanned_devices > 0 ? (float) $i->scanned_devices : $i->counted_qty;
        $out = [
            'id' => $i->id,
            'product' => [
                'id' => $i->product_id, 'name' => $p?->name, 'name_en' => $p?->name_en, 'barcode' => $p?->barcode, 'sku' => $p?->sku,
                'image' => $p?->image_url, 'tracks_imei' => $i->tracks_imei,
            ],
            'tracks_imei' => $i->tracks_imei, 'counted_qty' => $counted, 'scanned_devices' => $i->scanned_devices,
            'counted_by' => $i->countedBy?->only(['id', 'name']), 'counted_at' => $i->counted_at,
        ];
        if ($cost) {
            $out['unit_cost'] = $i->unit_cost;
        }
        if ($this->approver($viewer)) {
            $missing = (int) $i->missing_devices;
            $system = $i->tracks_imei ? ($counted === null ? null : (float) ($i->scanned_devices + $missing)) : $i->system_qty;
            $out += [
                'expected_qty' => $i->expected_qty, 'system_qty' => $system,
                'difference' => $counted === null || $system === null ? null : round($counted - $system, 3), 'moved' => $i->moved,
            ];
            if ($cost) {
                $out['value'] = match (true) {
                    $out['difference'] === null => null,
                    $i->tracks_imei => round(0 - (float) $i->missing_cost, 3),
                    default => round($out['difference'] * $i->unit_cost, 3),
                };
            }
        }

        return $out;
    }

    protected function presentDevice(StocktakeDevice $d, User $viewer): array
    {
        // Rows not scanned reach this point only through the approver's "missing" list
        $missing = $d->state === StocktakeDevice::EXPECTED;
        $reserved = $missing && ($d->result ? $d->result === StocktakeDevice::RESERVED : $d->imei?->status === ProductImei::RESERVED_APP);
        $out = [
            'id' => $d->id, 'code' => $d->code, 'imei' => $d->imei?->imei, 'imei2' => $d->imei?->imei2, 'serial' => $d->imei?->serial,
            'product' => $d->product?->only(['id', 'name']), 'state' => $missing ? 'missing' : $d->state,
            'reason' => $reserved ? 'reserved' : $d->reason, 'reason_label' => $reserved ? __(ProductImei::STATUSES[ProductImei::RESERVED_APP]) : $d->reasonLabel(),
            'scanned_at' => $d->scanned_at, 'scanned_by' => $d->scannedBy?->only(['id', 'name']),
        ];
        if ($d->product_imei_id && $viewer->hasPermission('products.view_cost')) {
            $out['cost'] = $d->cost;
        }

        return $out;
    }
}
