<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(\App\Services\License\LicenseService::class);
    }

    public function boot(): void
    {
        \App\Support\CompanySettings::apply();

        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        $rate = config('xpos.rate_limits');
        RateLimiter::for('login', fn (Request $r) => Limit::perMinute($rate['login'])->by($r->input('username').'|'.$r->ip()));
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute($rate['api'])->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('search', fn (Request $r) => Limit::perMinute($rate['search'])->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('sensitive', fn (Request $r) => Limit::perMinute($rate['sensitive'])->by($r->user()?->id ?: $r->ip()));
    }
}
