<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\RepairScrap;
use App\Models\RepairTicket;
use App\Models\RepairTicketPart;
use App\Models\User;
use App\Services\License\LicenseGuard;
use App\Services\MediaLibraryService;
use App\Services\RepairService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** قسم الصيانة: tickets, reserved parts, damaged log, quote link, delivery invoice. Branch-isolated. */
class RepairController extends Controller
{
    public const MAX_PHOTOS = 8;

    public function __construct(protected RepairService $service) {}

    /** GET /repairs?status=&search=&technician_id=&branch_id= (+ counts per status) */
    public function index(Request $request)
    {
        app(LicenseGuard::class)->require('repairs');
        $user = $request->user();
        $branchId = $this->branchId($request, true);
        $search = trim((string) $request->query('search', ''));

        $base = RepairTicket::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when(! $branchId && ! $user->hasAllBranches(), fn ($q) => $q->whereIn('branch_id', $user->branchIds()))
            ->when($request->filled('technician_id'), fn ($q) => $q->where('technician_id', $request->integer('technician_id')))
            ->when($request->boolean('mine'), fn ($q) => $q->where('technician_id', $user->id))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', "%{$search}%")->orWhere('customer_name', 'like', "%{$search}%")
                ->orWhere('customer_phone', 'like', "%{$search}%")->orWhere('device_model', 'like', "%{$search}%")
                ->orWhere('imei', 'like', "%{$search}%")->orWhere('imei2', 'like', "%{$search}%")->orWhere('serial', 'like', "%{$search}%")));
        $counts = (clone $base)->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status');

        $page = (clone $base)
            ->when($request->filled('status'), fn ($q) => $request->status === 'open' ? $q->whereIn('status', RepairTicket::OPEN) : $q->where('status', $request->status))
            ->with('branch:id,code,name', 'technician:id,name', 'user:id,name', 'parts', 'scraps', 'invoice:id,number')
            ->latest('id')->paginate($this->perPage($request));

        $out = [];
        foreach (RepairTicket::STATUSES as $s) {
            $out[$s] = (int) ($counts[$s] ?? 0);
        }
        $out['open'] = array_sum(array_intersect_key($out, array_flip(RepairTicket::OPEN)));
        $out['all'] = array_sum(array_intersect_key($out, array_flip(RepairTicket::STATUSES)));
        $out['scraps_pending'] = RepairScrap::query()->where('status', RepairScrap::PENDING)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when(! $branchId && ! $user->hasAllBranches(), fn ($q) => $q->whereIn('branch_id', $user->branchIds()))->count();

        return response()->json(['success' => true, 'message' => null, 'data' => array_map(fn ($t) => $this->present($t, $user, false), $page->items()), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(), 'counts' => $out,
        ]]);
    }

    /** GET /repairs/meta — statuses, device types, checks and the branch's technicians */
    public function meta(Request $request)
    {
        app(LicenseGuard::class)->require('repairs');
        $branchId = $this->branchId($request);
        $techs = User::query()->with('role')->where('is_active', true)->orderBy('name')->get()
            ->filter(fn (User $u) => $u->canAccessBranch($branchId) && ($u->hasPermission('repairs.parts') || $u->hasPermission('repairs.manage')))
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role?->name])->values();

        return $this->ok([
            'statuses' => collect(RepairTicket::STATUSES)->map(fn ($s) => ['key' => $s, 'label' => RepairTicket::statusLabel($s), 'next' => RepairTicket::FLOW[$s] ?? []]),
            'device_types' => RepairTicket::DEVICE_TYPES,
            'checks' => RepairTicket::CHECKS,
            'technicians' => $techs,
        ]);
    }

    public function show(Request $request, RepairTicket $repair)
    {
        app(LicenseGuard::class)->require('repairs');
        $this->authorizeBranch($request, $repair->branch_id);
        $repair->refresh()->load('branch:id,code,name,phone', 'technician:id,name', 'user:id,name', 'deliveredBy:id,name', 'cancelledBy:id,name', 'customer:id,name,phone,balance',
            'invoice:id,number,total,paid_amount,due_amount,created_at', 'parts.product:id,name,name_en,sku,barcode,image_path,updated_at', 'parts.technician:id,name',
            'scraps.product:id,name,name_en', 'scraps.technician:id,name', 'scraps.user:id,name', 'scraps.decider:id,name');

        return $this->ok($this->present($repair, $request->user(), true));
    }

    /** POST /repairs (multipart: photos[] / media_ids[]; Idempotency-Key) */
    public function store(Request $request)
    {
        app(LicenseGuard::class)->require('repairs');
        $data = $request->validate($this->rules(true) + [
            'deposit' => 'nullable|numeric|min:0',
            'deposit_method' => 'nullable|in:'.implode(',', config('xpos.payment_methods')),
            'deposit_reference' => 'nullable|string|max:100',
            'photos' => 'nullable|array|max:'.self::MAX_PHOTOS,
            'photos.*' => 'image|mimes:jpg,jpeg,png,webp|max:8192',
            'media_ids' => 'nullable|array|max:'.self::MAX_PHOTOS,
            'media_ids.*' => 'integer',
        ], [], $this->names());
        if (count($request->file('photos', [])) + count($data['media_ids'] ?? []) > self::MAX_PHOTOS) {
            throw new BusinessException(__('الحد الأقصى :max صور', ['max' => self::MAX_PHOTOS]), 'too_many_photos', 422);
        }
        if (! empty($data['technician_id']) && ! $request->user()->hasPermission('repairs.manage') && (int) $data['technician_id'] !== $request->user()->id) {
            throw new BusinessException(__('تعيين الفني يحتاج صلاحية إدارة التذاكر'), 'forbidden', 403);
        }
        $branchId = $this->branchId($request);
        $paths = $this->storePhotos($request, $data['media_ids'] ?? []);
        unset($data['photos'], $data['media_ids']);
        try {
            $ticket = $this->service->create($data, $paths, $request->user(), $branchId);
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($paths);
            throw $e;
        }

        return $this->created($this->present($ticket->load('branch:id,code,name', 'technician:id,name', 'user:id,name'), $request->user(), true), __('تم فتح تذكرة الصيانة :number', ['number' => $ticket->number]));
    }

    /** PUT|POST /repairs/{repair} — intake & diagnosis fields, technician, labor, discount (+ more photos, multipart) */
    public function update(Request $request, RepairTicket $repair)
    {
        app(LicenseGuard::class)->require('repairs');
        $this->authorizeBranch($request, $repair->branch_id);
        $data = $request->validate($this->rules(false) + [
            'discount' => 'sometimes|numeric|min:0',
            'diagnosis' => 'sometimes|nullable|string|max:2000',
            'photos' => 'nullable|array|max:'.self::MAX_PHOTOS,
            'photos.*' => 'image|mimes:jpg,jpeg,png,webp|max:8192',
            'media_ids' => 'nullable|array|max:'.self::MAX_PHOTOS,
            'media_ids.*' => 'integer',
            'remove_photos' => 'nullable|array',
            'remove_photos.*' => 'string',
        ], [], $this->names());

        $photos = $repair->photos ?? [];
        $removed = array_values(array_filter($photos, fn ($p) => in_array(Storage::disk('public')->url($p), $data['remove_photos'] ?? [], true) || in_array($p, $data['remove_photos'] ?? [], true)));
        $added = [];
        if ($request->hasFile('photos') || ! empty($data['media_ids'])) {
            if (count($photos) - count($removed) + count($request->file('photos', [])) + count($data['media_ids'] ?? []) > self::MAX_PHOTOS) {
                throw new BusinessException(__('الحد الأقصى :max صور', ['max' => self::MAX_PHOTOS]), 'too_many_photos', 422);
            }
            $added = $this->storePhotos($request, $data['media_ids'] ?? []);
        }
        if ($added || $removed) {
            $data['photos'] = array_values(array_merge(array_diff($photos, $removed), $added)) ?: null;
        }
        unset($data['media_ids'], $data['remove_photos']);
        try {
            $ticket = $this->service->update($repair, $data, $request->user());
            if (array_key_exists('photos', $data)) {
                $ticket->update(['photos' => $data['photos']]);
            }
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($added);
            throw $e;
        }
        Storage::disk('public')->delete($removed);

        return $this->show($request, $ticket);
    }

    public function status(Request $request, RepairTicket $repair)
    {
        app(LicenseGuard::class)->require('repairs');
        $this->authorizeBranch($request, $repair->branch_id);
        $data = $request->validate(['status' => ['required', Rule::in([RepairTicket::RECEIVED, RepairTicket::AWAITING, RepairTicket::IN_REPAIR, RepairTicket::READY])], 'note' => 'nullable|string|max:255']);
        $this->service->setStatus($repair, $data['status'], $request->user(), $data['note'] ?? null);

        return $this->show($request, $repair);
    }

    /** POST /repairs/{repair}/quote — inspection summary + quote: link and WhatsApp text for the customer's approval */
    public function quote(Request $request, RepairTicket $repair)
    {
        app(LicenseGuard::class)->require('repairs');
        $this->authorizeBranch($request, $repair->branch_id);
        $lang = $request->input('lang') === 'en' ? 'en' : ($request->input('lang') === 'ar' ? 'ar' : null);

        return $this->ok($this->service->quote($repair, $request->user(), $lang), __('تم تجهيز عرض السعر'));
    }

    public function deposit(Request $request, RepairTicket $repair)
    {
        app(LicenseGuard::class)->require('repairs');
        $this->authorizeBranch($request, $repair->branch_id);
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.001', 'method' => 'required|in:'.implode(',', config('xpos.payment_methods')),
            'reference' => 'nullable|string|max:100',
        ]);
        $this->service->addDeposit($repair, (float) $data['amount'], $data['method'], $request->user(), $data['reference'] ?? null);

        return $this->show($request, $repair);
    }

    public function addPart(Request $request, RepairTicket $repair)
    {
        app(LicenseGuard::class)->require('repairs');
        $this->authorizeBranch($request, $repair->branch_id);
        $data = $request->validate([
            'product_id' => 'required|integer', 'quantity' => 'nullable|numeric|min:0.001|max:100000',
            'unit_price' => 'nullable|numeric|min:0', 'override_token' => 'nullable|string|max:100',
        ]);
        $this->service->addPart($repair, $data, $request->user());

        return $this->show($request, $repair);
    }

    public function updatePart(Request $request, RepairTicket $repair, RepairTicketPart $part)
    {
        app(LicenseGuard::class)->require('repairs');
        $this->authorizeBranch($request, $repair->branch_id);
        abort_unless($part->repair_ticket_id === $repair->id, 404);
        $data = $request->validate(['unit_price' => 'required|numeric|min:0', 'override_token' => 'nullable|string|max:100']);
        $this->service->updatePart($part, (float) $data['unit_price'], $request->user(), $data['override_token'] ?? null);

        return $this->show($request, $repair);
    }

    public function removePart(Request $request, RepairTicket $repair, RepairTicketPart $part)
    {
        app(LicenseGuard::class)->require('repairs');
        $this->authorizeBranch($request, $repair->branch_id);
        abort_unless($part->repair_ticket_id === $repair->id, 404);
        $this->service->removePart($part, $request->user());

        return $this->show($request, $repair);
    }

    public function scrap(Request $request, RepairTicket $repair, RepairTicketPart $part)
    {
        app(LicenseGuard::class)->require('repairs');
        $this->authorizeBranch($request, $repair->branch_id);
        abort_unless($part->repair_ticket_id === $repair->id, 404);
        $data = $request->validate(['quantity' => 'nullable|numeric|min:0.001', 'reason' => 'required|string|max:255'], [], ['reason' => __('السبب')]);
        $this->service->reportScrap($part, (float) ($data['quantity'] ?? $part->quantity), $data['reason'], $request->user());

        return $this->show($request, $repair);
    }

    /** GET /repairs/scraps?status=pending — damaged log of the branch */
    public function scraps(Request $request)
    {
        app(LicenseGuard::class)->require('repairs');
        $user = $request->user();
        $branchId = $this->branchId($request, true);
        $page = RepairScrap::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when(! $branchId && ! $user->hasAllBranches(), fn ($q) => $q->whereIn('branch_id', $user->branchIds()))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->with('ticket:id,number,device_model,customer_name', 'product:id,name,name_en', 'technician:id,name', 'user:id,name', 'decider:id,name', 'branch:id,name')
            ->latest('id')->paginate($this->perPage($request));
        $cost = $user->hasPermission('products.view_cost');

        return response()->json(['success' => true, 'message' => null, 'data' => array_map(fn (RepairScrap $s) => [
            'id' => $s->id, 'status' => $s->status, 'quantity' => (float) $s->quantity, 'reason' => $s->reason, 'created_at' => $s->created_at,
            'unit_cost' => $cost ? (float) $s->unit_cost : null, 'total_cost' => $cost ? round($s->quantity * $s->unit_cost, 3) : null,
            'product' => ['id' => $s->product_id, 'name' => $s->product?->name], 'ticket' => $s->ticket?->only(['id', 'number', 'device_model', 'customer_name']),
            'technician' => $s->technician?->only(['id', 'name']), 'user' => $s->user?->name, 'decider' => $s->decider?->name, 'decided_at' => $s->decided_at,
            'decision_notes' => $s->decision_notes, 'branch' => $s->branch?->name,
        ], $page->items()), 'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    public function decideScrap(Request $request, RepairScrap $scrap)
    {
        app(LicenseGuard::class)->require('repairs');
        $this->authorizeBranch($request, $scrap->branch_id);
        $data = $request->validate(['approve' => 'required|boolean', 'notes' => 'nullable|string|max:255']);
        $s = $this->service->decideScrap($scrap, (bool) $data['approve'], $data['notes'] ?? null, $request->user());

        return $this->ok(['id' => $s->id, 'status' => $s->status], $s->status === RepairScrap::APPROVED ? __('تم اعتماد التالف') : __('تم رفض التالف وإرجاع القطعة'));
    }

    /** POST /repairs/{repair}/deliver — final invoice (Idempotency-Key): payments, warranty */
    public function deliver(Request $request, RepairTicket $repair)
    {
        app(LicenseGuard::class)->require('repairs');
        $this->authorizeBranch($request, $repair->branch_id);
        $data = $request->validate([
            'payments' => 'nullable|array',
            'payments.*.method' => 'required|in:'.implode(',', config('xpos.payment_methods')),
            'payments.*.amount' => 'required|numeric|min:0',
            'payments.*.reference' => 'nullable|string|max:100',
            'warranty_days' => 'nullable|integer|min:0|max:3650',
            'warranty_terms' => 'nullable|string|max:500',
            'notes' => 'nullable|string|max:500',
        ]);
        $ticket = $this->service->deliver($repair, $data, $request->user());
        $change = (float) $ticket->getAttribute('change_due');

        $res = $this->show($request, RepairTicket::query()->findOrFail($ticket->id));
        $payload = $res->getData(true);
        $payload['data']['change_due'] = $change;
        $payload['message'] = __('تم التسليم وإصدار فاتورة الصيانة');

        return response()->json($payload, 200);
    }

    public function cancel(Request $request, RepairTicket $repair)
    {
        app(LicenseGuard::class)->require('repairs');
        $this->authorizeBranch($request, $repair->branch_id);
        $data = $request->validate(['reason' => 'required|string|max:255', 'refund_deposit' => 'nullable|boolean'], [], ['reason' => __('السبب')]);
        $this->service->cancel($repair, $data['reason'], $request->user(), (bool) ($data['refund_deposit'] ?? true));

        return $this->show($request, $repair);
    }

    /** GET /repairs/{repair}/print — intake receipt for the customer (80mm) */
    public function print(Request $request, RepairTicket $repair)
    {
        app(LicenseGuard::class)->require('repairs');
        $this->authorizeBranch($request, $repair->branch_id);
        $repair->load('branch', 'technician:id,name', 'user:id,name', 'parts.product:id,name,name_en');

        $docs = app(\App\Services\InvoiceDocumentService::class);
        $settings = \App\Support\CompanySettings::class;
        $currency = config('xpos.currency');
        $decimals = (int) (config('xpos.currencies')[$currency] ?? 3);

        return response(view('repairs.ticket', [
            'ticket' => $repair, 'totals' => $this->service->totals($repair), 'currency' => $currency,
            'money' => fn ($n) => number_format((float) $n, $decimals),
            'company' => [
                'name' => $settings::get('company.name', config('app.name')),
                'phone' => $repair->branch->phone ?: $settings::get('company.phone'),
                'address' => $repair->branch->address ?: $settings::get('company.address'),
            ],
            'width' => (int) ($settings::get('printer.width') ?: 80) === 58 ? 58 : 80,
            'terms' => $settings::get('repairs.terms') ?: __('الجهاز يُسلَّم بموجب هذا الإيصال. المحل غير مسؤول عن البيانات أو عن الأجهزة غير المستلمة بعد 30 يوماً من إشعار الجاهزية.'),
            'barcode' => $docs->barcode($repair->number, 260, 46),
            'qr' => $docs->qr($repair->publicUrl()),
            'checks' => $this->checkLabels(),
        ])->render(), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    // ------------------------------------------------------------------

    protected function rules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => ($create ? 'required_without:customer_id|nullable' : 'sometimes').'|string|max:120',
            'customer_phone' => 'nullable|string|max:30',
            'device_type' => [$create ? 'nullable' : 'sometimes', Rule::in(RepairTicket::DEVICE_TYPES)],
            'device_model' => "$req|string|max:120",
            'imei' => 'nullable|string|max:40',
            'imei2' => 'nullable|string|max:40',
            'serial' => 'nullable|string|max:60',
            'passcode' => 'nullable|string|max:60',
            'issue' => "$req|string|max:2000",
            'checklist' => 'nullable|array',
            'checklist.*' => 'nullable|in:ok,fault,na',
            'accessories' => 'nullable|string|max:255',
            'technician_id' => 'nullable|integer',
            'labor' => 'nullable|numeric|min:0',
            'promised_at' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
        ];
    }

    public static function checkLabels(): array
    {
        return ['screen' => __('الشاشة'), 'touch' => __('اللمس'), 'network' => __('الشبكة'), 'battery' => __('البطارية'), 'fingerprint' => __('البصمة / Face ID'),
            'camera' => __('الكاميرا'), 'speaker' => __('السماعة / المايك'), 'charging' => __('الشحن')];
    }

    protected function names(): array
    {
        return ['customer_name' => __('اسم العميل'), 'device_model' => __('موديل الجهاز'), 'issue' => __('وصف العطل'), 'photos.*' => __('الصورة'), 'labor' => __('أجور الصيانة')];
    }

    protected function storePhotos(Request $request, array $mediaIds): array
    {
        $paths = [];
        $media = app(MediaLibraryService::class);
        try {
            foreach ($mediaIds as $id) {
                $paths[] = $media->attach($media->usable((int) $id, $request->user()), 'repairs', 'public', ['image/jpeg', 'image/png', 'image/webp'])['path'];
            }
            foreach ($request->file('photos', []) as $file) {
                $paths[] = $file->store('repairs', 'public');
            }
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($paths);
            throw $e;
        }

        return $paths;
    }

    /** Ticket for the UI. Cost, scrap cost and profit only with products.view_cost. */
    public function present(RepairTicket $t, User $viewer, bool $full): array
    {
        $totals = $this->service->totals($t);
        $cost = $viewer->hasPermission('products.view_cost');
        if (! $cost) {
            unset($totals['parts_cost'], $totals['scrap_cost'], $totals['profit']);
        }
        $out = [
            'id' => $t->id, 'number' => $t->number, 'status' => $t->status, 'status_label' => RepairTicket::statusLabel($t->status),
            'branch' => $t->branch?->only(['id', 'code', 'name']), 'customer_id' => $t->customer_id, 'customer_name' => $t->customer_name, 'customer_phone' => $t->customer_phone,
            'device_type' => $t->device_type, 'device_model' => $t->device_model, 'imei' => $t->imei, 'imei2' => $t->imei2, 'serial' => $t->serial,
            'issue' => $t->issue, 'technician' => $t->technician?->only(['id', 'name']), 'user' => $t->user?->name,
            'promised_at' => $t->promised_at?->toDateString(), 'created_at' => $t->created_at, 'updated_at' => $t->updated_at,
            'customer_decision' => $t->customer_decision, 'customer_decided_at' => $t->customer_decided_at, 'quote_sent_at' => $t->quote_sent_at,
            'approved_at' => $t->approved_at, 'approved_via' => $t->approved_via,
            'invoice' => $t->invoice?->only(['id', 'number']), 'delivered_at' => $t->delivered_at, 'cancelled_at' => $t->cancelled_at, 'cancel_reason' => $t->cancel_reason,
            'warranty' => \App\Services\RepairService::warrantyState($t), 'photo_urls' => $t->photo_urls, 'totals' => $totals,
            'parts_count' => $t->parts->whereIn('status', [RepairTicketPart::RESERVED, RepairTicketPart::CONSUMED])->count(),
            'scraps_pending' => $t->scraps->where('status', RepairScrap::PENDING)->count(),
            'next' => RepairTicket::FLOW[$t->status] ?? [],
        ];
        if (! $full) {
            return $out;
        }

        return $out + [
            'passcode' => $viewer->hasPermission('repairs.manage') || $viewer->hasPermission('repairs.parts') ? $t->passcode : null,
            'checklist' => $t->checklist ?? (object) [], 'accessories' => $t->accessories, 'diagnosis' => $t->diagnosis, 'notes' => $t->notes,
            'customer' => $t->customer?->only(['id', 'name', 'phone', 'balance']), 'delivered_by' => $t->deliveredBy?->name, 'cancelled_by' => $t->cancelledBy?->name,
            'invoice_full' => $t->invoice?->only(['id', 'number', 'total', 'paid_amount', 'due_amount', 'created_at']),
            'public_url' => $t->publicUrl(),
            'parts' => $t->parts->sortBy('id')->values()->map(fn (RepairTicketPart $p) => [
                'id' => $p->id, 'status' => $p->status, 'quantity' => (float) $p->quantity, 'unit_price' => (float) $p->unit_price,
                'unit_cost' => $cost ? (float) $p->unit_cost : null, 'total' => round($p->quantity * $p->unit_price, 3),
                'product' => ['id' => $p->product_id, 'name' => $p->product?->name, 'sku' => $p->product?->sku, 'image_url' => $p->product?->image_url],
                'technician' => $p->technician?->name, 'created_at' => $p->created_at, 'consumed_at' => $p->consumed_at, 'released_at' => $p->released_at,
            ]),
            'scraps' => $t->scraps->sortBy('id')->values()->map(fn (RepairScrap $s) => [
                'id' => $s->id, 'status' => $s->status, 'quantity' => (float) $s->quantity, 'reason' => $s->reason,
                'unit_cost' => $cost ? (float) $s->unit_cost : null, 'product' => $s->product?->name, 'technician' => $s->technician?->name,
                'user' => $s->user?->name, 'decider' => $s->decider?->name, 'decided_at' => $s->decided_at, 'created_at' => $s->created_at,
            ]),
            'activity' => \App\Models\ActivityLog::query()->where('subject_type', $t->getMorphClass())->where('subject_id', $t->id)
                ->with('user:id,name')->latest('id')->limit(60)->get()
                ->map(fn ($a) => ['action' => $a->action, 'user' => $a->user?->name, 'at' => $a->created_at, 'properties' => $this->safeProps($a->properties ?? [], $cost)]),
        ];
    }

    protected function safeProps(array $p, bool $cost): array
    {
        if (! $cost) {
            unset($p['cost'], $p['profit'], $p['after']['cost'], $p['before']['cost']);
        }

        return $p;
    }
}
