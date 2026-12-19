<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use App\Services\System\UpdateService;
use Illuminate\Console\Command;

/** php artisan xpos:update [--check] — same update as Settings → System update, from the terminal. */
class UpdateCommand extends Command
{
    protected $signature = 'xpos:update {--check : only show the latest version}';

    protected $description = 'Update XPOS to the latest GitHub release (backup first, keeps .env and storage)';

    public function handle(UpdateService $service): int
    {
        $c = $service->check();
        $this->line("Current: {$c['current']}  Latest: {$c['latest']}");
        if ($this->option('check')) {
            return self::SUCCESS;
        }
        if (! $c['available'] && ! $c['pending_finish']) {
            $this->info('Already up to date.');

            return self::SUCCESS;
        }
        if ($c['available']) {
            $owner = User::query()->whereHas('role', fn ($q) => $q->where('slug', Role::OWNER))->first();
            $r = $service->apply($owner);
            $this->line("Copied {$r['files']} files (backup #{$r['backup_id']}).");
        }
        // a fresh process runs the new code for migrations + caches
        passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('artisan')).' xpos:update-finish', $code);

        return $code === 0 ? self::SUCCESS : self::FAILURE;
    }
}
