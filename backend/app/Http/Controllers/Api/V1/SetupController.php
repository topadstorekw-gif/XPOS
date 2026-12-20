<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use App\Services\License\LicenseGuard;
use App\Services\License\LicenseService;
use App\Support\CompanySettings;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * First-time setup (company registration). Available only while the system has no users.
 */
class SetupController extends Controller
{
    /** GET /setup/status */
    public function status(LicenseService $license)
    {
        $state = $license->state();

        return $this->ok([
            'setup_required' => ! User::query()->exists(),
            'license' => [
                'valid' => $state['valid'],
                'code' => $state['code'],
                'message' => $state['message'],
                // The form shows a "license key" field only when this is true
                'requires_key' => $license->enforced() && ! $license->key(),
            ],
            'defaults' => [
                'timezone' => config('app.timezone'),
                'currency' => config('xpos.currency'),
            ],
            'currencies' => collect(config('xpos.currencies'))->map(fn ($d, $code) => ['code' => $code, 'decimals' => $d])->values(),
        ]);
    }

    /**
     * POST /setup
     * Creates: company settings, main branch, owner account. Returns a token (auto login).
     */
    public function store(Request $request, LicenseService $license, LicenseGuard $guard)
    {
        $data = $request->validate([
            'company_name' => 'required|string|max:150',
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9\s\-]{6,20}$/'],
            'email' => 'required|email:rfc|max:150',
            'address' => 'nullable|string|max:255',
            'owner_name' => 'required|string|max:150',
            'timezone' => ['required', Rule::in(timezone_identifiers_list())],
            'currency' => ['required', Rule::in(array_keys(config('xpos.currencies')))],
            'password' => 'required|string|min:8|max:100|confirmed',
            'license_key' => 'nullable|string|max:64',
        ], [
            'phone.regex' => __('رقم الهاتف غير صحيح'),
        ]);

        // One setup at a time, and never twice
        $lock = Cache::lock('xpos:setup', 30);
        if (! $lock->get()) {
            throw new BusinessException(__('عملية التهيئة قيد التنفيذ، حاول بعد قليل'), 'setup_in_progress', 409);
        }

        try {
            if (User::query()->exists()) {
                throw new BusinessException(__('تمت تهيئة النظام مسبقاً، يرجى تسجيل الدخول'), 'setup_completed', 409);
            }

            $this->activateLicense($license, $data['license_key'] ?? null);
            // Setup runs outside the global gate: establish the signed context for this request
            $guard->establish($request);

            $user = DB::transaction(function () use ($data) {
                (new PermissionSeeder())->run();

                CompanySettings::put([
                    'company.name' => $data['company_name'],
                    'company.phone' => $data['phone'],
                    'company.email' => $data['email'],
                    'company.address' => $data['address'] ?? null,
                    'company.timezone' => $data['timezone'],
                    'company.currency' => $data['currency'],
                    'setup.completed_at' => now()->toIso8601String(),
                ]);

                $branch = Branch::query()->firstOrCreate(['code' => 'B01'], [
                    'name' => __('الفرع الرئيسي'),
                    'phone' => $data['phone'],
                    'address' => $data['address'] ?? null,
                ]);

                return User::create([
                    'name' => $data['owner_name'],
                    'username' => $this->usernameFrom($data['email']),
                    'email' => strtolower($data['email']),
                    'phone' => $data['phone'],
                    'password' => $data['password'],
                    'role_id' => Role::query()->where('slug', Role::OWNER)->value('id'),
                    'branch_id' => $branch->id,
                ]);
            });
        } finally {
            $lock->release();
        }

        CompanySettings::apply();

        return $this->created(array_merge(
            AuthController::issueToken($user, 'setup'),
            ['company' => $this->company()]
        ), __('تم إنشاء حساب الشركة بنجاح'));
    }

    protected function activateLicense(LicenseService $license, ?string $key): void
    {
        if (! $license->enforced()) {
            return;
        }

        if (! $license->key()) {
            if (! $key) {
                throw new BusinessException(__('يرجى إدخال مفتاح الترخيص'), 'license_key_required', 422, ['field' => 'license_key']);
            }
            // Stored before the guard can run (the key IS what unlocks the guard)
            \App\Models\Setting::query()->updateOrCreate(['key' => 'license.key'], ['value' => strtoupper(trim($key))]);
            CompanySettings::flush();
            $license->forgetCache();
        }

        $state = $license->state(true);
        if (! $state['valid']) {
            if ($key) {
                \App\Models\Setting::query()->where('key', 'license.key')->delete();
                CompanySettings::flush();
                $license->forgetCache();
            }
            // Not a running system yet → a form error on the key field, not a lock screen
            throw new BusinessException($state['message'], 'license_key_invalid', 422, ['field' => 'license_key', 'reason' => $state['code']]);
        }
    }

    protected function usernameFrom(string $email): string
    {
        $base = Str::of($email)->before('@')->lower()->replaceMatches('/[^a-z0-9._-]/', '')->limit(40, '')->value() ?: 'owner';

        return User::withTrashed()->where('username', $base)->exists() ? $base.'_'.Str::lower(Str::random(4)) : $base;
    }

    protected function company(): array
    {
        return [
            'name' => CompanySettings::get('company.name'),
            'phone' => CompanySettings::get('company.phone'),
            'email' => CompanySettings::get('company.email'),
            'address' => CompanySettings::get('company.address'),
            'timezone' => CompanySettings::get('company.timezone'),
            'currency' => CompanySettings::get('company.currency'),
        ];
    }
}
