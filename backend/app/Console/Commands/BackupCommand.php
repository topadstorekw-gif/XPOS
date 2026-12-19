<?php

namespace App\Console\Commands;

use App\Models\Backup;
use App\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Scheduled backup (daily) — keeps the last N scheduled copies. */
class BackupCommand extends Command
{
    protected $signature = 'xpos:backup {--keep=14}';

    protected $description = 'Create a scheduled XPOS backup (database + attachments)';

    public function handle(BackupService $service): int
    {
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
