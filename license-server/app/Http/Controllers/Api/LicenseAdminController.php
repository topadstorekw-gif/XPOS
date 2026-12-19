<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\License;
use App\Models\LicenseActivation;
use App\Models\LicenseEvent;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Admin API for the XPOS team: issue, renew, suspend and monitor customer licenses. */
class LicenseAdminController extends Controller
{
    public function stats()
    {
        return response()->json([
            'total' => License::count(),
            'active' => License::where('status', 'active')->count(),
            'suspended' => License::where('status', 'suspended')->count(),
            'expired' => License::where('status', 'expired')->count(),
            'expiring_7_days' => License::where('status', 'active')->whereBetween('expires_at', [now(), now()->addDays(7)])->count(),
            'by_plan' => License::selectRaw('plan, COUNT(*) as count')->groupBy('plan')->pluck('count', 'plan'),
            'installations' => LicenseActivation::count(),
        ]);
    }

    /** GET /admin/licenses?status=&plan=&search=&expiring_days= */
    public function index(Request $request)
    {
        return response()->json(License::query()->withCount('activations')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('plan'), fn ($q) => $q->where('plan', $request->plan))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('key', 'like', "%{$request->search}%")
                ->orWhere('customer_name', 'like', "%{$request->search}%")->orWhere('domain', 'like', "%{$request->search}%")))
            ->when($request->filled('expiring_days'), fn ($q) => $q->whereBetween('expires_at', [now(), now()->addDays((int) $request->expiring_days)]))
            ->latest('id')->paginate(min((int) $request->input('per_page', 25), 200)));
    }

    public function show(License $license)
    {
        return response()->json($license->load('activations')->setRelation('events', $license->events()->limit(50)->get()));
    }

    /**
     * POST /admin/licenses
     * { customer_name, domain, plan: monthly|yearly|lifetime, months?, expires_at?, max_branches, max_instances?, ... }
     */
    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['key'] = License::generateKey();
        $data['starts_at'] ??= now();
        $data['expires_at'] = $this->expiry($data, now());
        unset($data['months']);

        $license = License::create($data);
        LicenseEvent::record($license, 'created', $data);

        return response()->json($license, 201);
    }

    public function update(Request $request, License $license)
    {
        $data = $this->validated($request, true);
        unset($data['months']);
        $license->update($data);
        LicenseEvent::record($license, 'updated', $data);

        return response()->json($license);
    }

    /** POST /admin/licenses/{license}/renew { months?: 1, expires_at?: date } */
    public function renew(Request $request, License $license)
    {
        $data = $request->validate(['months' => 'nullable|integer|min:1|max:120', 'expires_at' => 'nullable|date|after:now']);
        $base = $license->expires_at && $license->expires_at->isFuture() ? $license->expires_at : now();

        $license->update([
            'expires_at' => $data['expires_at'] ?? $base->copy()->addMonths($data['months'] ?? ($license->plan === 'yearly' ? 12 : 1)),
            'status' => 'active',
        ]);
        LicenseEvent::record($license, 'renewed', ['expires_at' => $license->expires_at]);

        return response()->json($license);
    }

    /** POST /admin/licenses/{license}/suspend { reason } — client stops within one check interval */
    public function suspend(Request $request, License $license)
    {
        $data = $request->validate(['reason' => 'nullable|string|max:255']);
        $license->update(['status' => 'suspended']);
        LicenseEvent::record($license, 'suspended', $data);

        return response()->json($license);
    }

    public function activate(License $license)
    {
        $license->update(['status' => 'active']);
        LicenseEvent::record($license, 'activated');

        return response()->json(['license' => $license, 'effective_status' => $license->effectiveStatus()]);
    }

    /** DELETE /admin/licenses/{license}/activations/{activation} — free an installation slot */
    public function removeActivation(License $license, LicenseActivation $activation)
    {
        abort_unless($activation->license_id === $license->id, 404);
        $activation->delete();
        LicenseEvent::record($license, 'activation_removed', ['instance_id' => $activation->instance_id]);

        return response()->json(['success' => true]);
    }

    /** POST /admin/licenses/{license}/activations/{activation}/block */
    public function blockActivation(License $license, LicenseActivation $activation)
    {
        abort_unless($activation->license_id === $license->id, 404);
        $activation->update(['is_blocked' => ! $activation->is_blocked]);
        LicenseEvent::record($license, $activation->is_blocked ? 'activation_blocked' : 'activation_unblocked', ['instance_id' => $activation->instance_id]);

        return response()->json($activation);
    }

    public function destroy(License $license)
    {
        $license->delete();
        LicenseEvent::record($license, 'deleted');

        return response()->json(['success' => true]);
    }

    protected function validated(Request $request, bool $update = false): array
    {
        $req = $update ? 'sometimes' : 'required';

        return $request->validate([
            'customer_name' => "{$req}|string|max:255",
            'customer_email' => 'nullable|email',
            'customer_phone' => 'nullable|string|max:30',
            'domain' => "{$req}|string|max:255",
            'plan' => [$req, Rule::in(License::PLANS)],
            'status' => ['sometimes', Rule::in(License::STATUSES)],
            'months' => 'nullable|integer|min:1|max:120',
            'starts_at' => 'nullable|date',
            'expires_at' => 'nullable|date',
            'max_branches' => 'sometimes|integer|min:1',
            'max_users' => 'nullable|integer|min:1',
            'max_instances' => 'sometimes|integer|min:1',
            'features' => 'nullable|array',
            'price' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
        ]);
    }

    protected function expiry(array $data, $from)
    {
        if ($data['plan'] === 'lifetime') {
            return null;
        }
        if (! empty($data['expires_at'])) {
            return $data['expires_at'];
        }

        return $from->copy()->addMonths($data['months'] ?? ($data['plan'] === 'yearly' ? 12 : 1));
    }
}
