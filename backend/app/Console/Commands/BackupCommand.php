<?php

namespace App\Console\Commands;

use App\Models\Backup;
use App\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Scheduled backup (daily) — keeps the last N scheduled copies. */
class BackupCommand extends Command
{
    protected $signature = 'xpos:backup {--keep=14} {--verify : Only check the latest successful backup (manifest, rows, SHA-256)}';

    protected $description = 'Create a scheduled XPOS backup (database + attachments)';

    public function handle(BackupService $service): int
    {
        if ($this->option('verify')) {
            $last = Backup::query()->where('status', 'success')->whereNotNull('file')->orderByDesc('id')->first();
            if (! $last) {
                $this->error('No backup found');

                return self::FAILURE;
            }
            $r = $service->verify($service->path($last));
            $r['ok'] ? $this->info("Backup #{$last->id} OK: {$r['tables']} tables, {$r['rows']} rows, {$r['files']} files")
                : $this->error("Backup #{$last->id} BROKEN: ".implode('; ', $r['errors']));

            return $r['ok'] ? self::SUCCESS : self::FAILURE;
        }

        $backup = $service->create(null, 'scheduled');
        if ($backup->status !== 'success') {
            $this->error('Backup failed: '.$backup->message);

            return self::FAILURE;
        }
        $this->info("Backup #{$backup->id} created ({$backup->size} bytes)");

        $old = Backup::query()->where('type', 'scheduled')->where('status', 'success')->orderByDesc('id')->skip((int) $this->option('keep'))->take(1000)->get();
        foreach ($old as $b) {
            Storage::disk('local')->delete($b->file);
            $b->update(['status' => 'expired']);
        }

        return self::SUCCESS;
    }
}
