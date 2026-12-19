<?php

namespace App\Console\Commands;

use App\Services\System\UpdateService;
use Illuminate\Console\Command;

class UpdateFinishCommand extends Command
{
    protected $signature = 'xpos:update-finish';

    protected $description = 'Second step of xpos:update: migrations and caches with the new code';

    public function handle(UpdateService $service): int
    {
        $r = $service->finish();
        $this->info("XPOS is now {$r['version']}.");

        return self::SUCCESS;
    }
}
