<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Company-level settings saved by the first-time setup (name, timezone, currency...).
 * Cached, and applied to the runtime config on every boot.
 */
final class CompanySettings
{
    public const CACHE_KEY = 'xpos.settings';

    public static function all(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, fn () => Setting::query()->pluck('value', 'key')->all());
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::all()[$key] ?? $default;
    }

    public static function put(array $values): void
    {
        app(\App\Services\License\LicenseGuard::class)->require('settings');

        foreach ($values as $key => $value) {
            Setting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        }
        self::flush();
    }

    public static function forget(string $key): void
    {
        app(\App\Services\License\LicenseGuard::class)->require('settings');

        Setting::query()->where('key', $key)->delete();
        self::flush();
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** Overrides timezone / currency config with the values chosen at setup. */
    public static function apply(): void
    {
        try {
            if (! Schema::hasTable('settings')) {
                return;
            }
            $s = self::all();
        } catch (\Throwable) {
            return; // database not ready yet (fresh install)
        }

        if (! empty($s['company.timezone'])) {
            config(['app.timezone' => $s['company.timezone']]);
            date_default_timezone_set($s['company.timezone']);
        }
        if (! empty($s['company.currency'])) {
            $currency = $s['company.currency'];
            config([
                'xpos.currency' => $currency,
                'xpos.decimals' => (int) (config("xpos.currencies.{$currency}") ?? 3),
            ]);
        }
    }
}
