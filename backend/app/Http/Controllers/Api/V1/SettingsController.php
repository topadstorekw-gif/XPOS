<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ActivityLogger;
use App\Services\License\LicenseGuard;
use App\Support\CompanySettings;
use Illuminate\Http\Request;

/**
 * Print & money settings shared by the screen, A4 and the 80mm receipt, plus WhatsApp status.
 * GET is open to every signed-in user (the POS needs it to format); PUT needs settings.manage.
 */
class SettingsController extends Controller
{
    public const DEFAULTS = [
        'company.currency' => 'KWD',
        'money.decimals' => 3,
        'money.rounding' => '0',          // 0 = none, or 0.005 / 0.01 / 0.05 / 0.1 / 0.25 / 0.5 / 1
        'printer.width' => '80',          // 58 | 80
        'invoice.header' => '',
        'invoice.footer' => '',
        'invoice.terms' => '',
        'invoice.show_qr' => '1',
        'invoice.default_format' => '80mm',
        'pricing.target_margin' => '',    // % margin for the suggested price when a purchase cost changes ('' = keep the product's margin)
    ];

    public function show()
    {
        app(LicenseGuard::class)->require('settings');

        return $this->ok(self::current());
    }

    public function update(Request $request, ActivityLogger $logger)
    {
        app(LicenseGuard::class)->require('settings');
        $data = $request->validate([
            'company.currency' => 'sometimes|string|in:'.implode(',', array_keys(config('xpos.currencies'))),
            'money.rounding' => 'sometimes|in:0,0.005,0.01,0.05,0.1,0.25,0.5,1',
            'printer.width' => 'sometimes|in:58,80',
            'invoice.header' => 'sometimes|nullable|string|max:500',
            'invoice.footer' => 'sometimes|nullable|string|max:500',
            'invoice.terms' => 'sometimes|nullable|string|max:2000',
            'invoice.show_qr' => 'sometimes|boolean',
            'invoice.default_format' => 'sometimes|in:80mm,a4',
            'pricing.target_margin' => 'sometimes|nullable|numeric|min:0|max:95',
        ]);
        $flat = [];
        foreach (\Illuminate\Support\Arr::dot($data) as $k => $v) {
            $flat[$k] = is_bool($v) ? ($v ? '1' : '0') : (string) ($v ?? '');
        }
        $before = array_intersect_key(self::current(), $flat);
        CompanySettings::put($flat);
        CompanySettings::apply();
        $logger->change('settings.updated', null, $before, $flat);

        return $this->ok(self::current(), __('تم حفظ الإعدادات'));
    }

    public static function current(): array
    {
        $s = array_merge(self::DEFAULTS, array_intersect_key(CompanySettings::all(), self::DEFAULTS));
        $s['money.decimals'] = (int) (config('xpos.currencies')[$s['company.currency']] ?? 3);
        $s['invoice.show_qr'] = (bool) (int) $s['invoice.show_qr'];
        $s['whatsapp'] = ['driver' => config('xpos.whatsapp.driver'), 'enabled' => (bool) config('xpos.whatsapp.enabled')];

        return $s;
    }

    /** Rounds a payable amount to the configured cash step (e.g. 0.005 KWD). */
    public static function roundCash(float $amount): float
    {
        $step = (float) (CompanySettings::get('money.rounding') ?: 0);

        return $step > 0 ? round(round($amount / $step) * $step, 3) : round($amount, 3);
    }
}
