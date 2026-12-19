<?php

namespace App\Console\Commands;

use App\Models\License;
use App\Models\LicenseEvent;
use Illuminate\Console\Command;

class ExpireLicenses extends Command
{
    protected $signature = 'license:expire';

    protected $description = 'Mark subscriptions past their expiry date as expired';

    public function handle(): int
    {
        $count = 0;
        License::query()->where('status', 'active')->whereNotNull('expires_at')->where('expires_at', '<', now())
            ->each(function (License $l) use (&$count) {
                $l->update(['status' => 'expired']);
                LicenseEvent::record($l, 'expired');
                $count++;
            });
        $this->info("{$count} license(s) expired.");

        return self::SUCCESS;
    }
}
