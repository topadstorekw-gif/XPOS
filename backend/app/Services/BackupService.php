<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Backup;
use App\Models\User;
use App\Services\License\LicenseGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Portable backup (works the same on MySQL / MariaDB / SQLite):
 *   backup-YYYYmmdd-His.zip
 *     manifest.json           version, tables, row counts, app version
 *     db/<table>.jsonl        one JSON row per line
 *     files/...               uploaded attachments (storage/app/private + public)
 * Kept in storage/app/backups (outside the web root, never executable).
 *
 * Restore: owner only, typed confirmation, and a "pre_restore" backup is always taken first.
 */
class BackupService
{
    public const DIR = 'backups';

    /** Not worth keeping / rebuilt automatically. */
    protected const SKIP_TABLES = ['migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'personal_access_tokens', 'idempotency_keys', 'backups'];

    public function __construct(protected LicenseGuard $guard) {}

    public function create(?User $user, string $type = 'manual'): Backup
    {
        $this->guard->require('settings');
        $disk = Storage::disk('local');
        $disk->makeDirectory(self::DIR);
        $name = 'backup-'.now()->format('Ymd-His').'-'.substr(bin2hex(random_bytes(3)), 0, 6).'.zip';
        $path = $disk->path(self::DIR.'/'.$name);

        try {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('cannot create zip');
            }
            $tables = $this->tables();
            $sums = [];
            $rows = 0;
            $counts = [];
            foreach ($tables as $table) {
                $lines = [];
                foreach (DB::table($table)->orderBy($this->orderColumn($table))->cursor() as $row) {
                    $lines[] = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
                }
                $data = implode("\n", $lines);
                $zip->addFromString("db/{$table}.jsonl", $data);
                $sums["db/{$table}.jsonl"] = hash('sha256', $data);
                $counts[$table] = count($lines);
                $rows += count($lines);
            }

            $files = 0;
            // attachments: local disk (supplier invoices…) + public disk (product / category images)
            foreach (['private' => $disk, 'public' => Storage::disk('public')] as $root => $from) {
                foreach ($from->allFiles() as $file) {
                    if ($root === 'private' && str_starts_with($file, self::DIR.'/')) {
                        continue; // never put older backups inside a backup
                    }
                    $zip->addFile($from->path($file), "files/{$root}/{$file}");
                    $sums["files/{$root}/{$file}"] = hash_file('sha256', $from->path($file));
                    $files++;
                }
            }
            $zip->addFromString('manifest.json', json_encode([
                'app' => 'XPOS', 'format' => 2, 'created_at' => now()->toIso8601String(), 'version' => config('app.version'),
                'driver' => DB::getDriverName(), 'tables' => $counts, 'files' => $files, 'sha256' => $sums,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $zip->close();

            // re-open and check every entry before calling it a success
            $check = $this->verify($path);
            if (! $check['ok']) {
                throw new \RuntimeException('verification failed: '.implode('; ', $check['errors']));
            }

            $backup = Backup::create([
                'file' => self::DIR.'/'.$name, 'size' => filesize($path), 'type' => $type, 'status' => 'success',
                'tables' => count($tables), 'rows' => $rows, 'files' => $files, 'user_id' => $user?->id,
            ]);
            app(ActivityLogger::class)->log('backup.created', $backup, ['type' => $type, 'size' => $backup->size]);

            return $backup;
        } catch (\Throwable $e) {
            @unlink($path);

            return Backup::create(['type' => $type, 'status' => 'failed', 'user_id' => $user?->id, 'message' => mb_substr($e->getMessage(), 0, 500)]);
        }
    }

    public function path(Backup $backup): string
    {
        $this->guard->require('settings');
        if ($backup->status !== 'success' || ! $backup->file || ! Storage::disk('local')->exists($backup->file)) {
            throw new BusinessException(__('ملف النسخة غير موجود'), 'backup_missing', 404);
        }

        return Storage::disk('local')->path($backup->file);
    }

    /**
     * Checks a backup zip: manifest, row counts and SHA-256 of every entry.
     *
     * @return array{ok: bool, errors: string[], tables: int, rows: int, files: int}
     */
    public function verify(string $zipPath): array
    {
        $this->guard->require('settings');
        $errors = [];
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return ['ok' => false, 'errors' => ['cannot open zip'], 'tables' => 0, 'rows' => 0, 'files' => 0];
        }
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        if (! is_array($manifest) || ($manifest['app'] ?? null) !== 'XPOS') {
            $zip->close();

            return ['ok' => false, 'errors' => ['manifest missing'], 'tables' => 0, 'rows' => 0, 'files' => 0];
        }
        $rows = 0;
        foreach ($manifest['tables'] ?? [] as $table => $count) {
            $data = $zip->getFromName("db/{$table}.jsonl");
            if ($data === false) {
                $errors[] = "missing db/{$table}.jsonl";

                continue;
            }
            $lines = count(preg_split('/\n/', $data, -1, PREG_SPLIT_NO_EMPTY));
            if ($lines !== (int) $count) {
                $errors[] = "{$table}: {$lines} rows, manifest says {$count}";
            }
            $rows += $lines;
        }
        foreach ($manifest['sha256'] ?? [] as $entry => $sum) {
            $data = $zip->getFromName($entry);
            if ($data === false || ! hash_equals($sum, hash('sha256', $data))) {
                $errors[] = "checksum mismatch: {$entry}";
            }
        }
        $zip->close();

        return ['ok' => ! $errors, 'errors' => $errors, 'tables' => count($manifest['tables'] ?? []), 'rows' => $rows, 'files' => (int) ($manifest['files'] ?? 0)];
    }

    /** Restore a backup zip (already on disk). Takes a safety backup first; everything runs in one transaction. */
    public function restore(string $zipPath, User $user): Backup
    {
        $this->guard->require('settings');
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true || ($manifest = json_decode((string) $zip->getFromName('manifest.json'), true)) === null
            || ($manifest['app'] ?? null) !== 'XPOS') {
            throw new BusinessException(__('الملف ليس نسخة XPOS صالحة'), 'backup_invalid');
        }

        $check = $this->verify($zipPath);
        if (! $check['ok']) {
            throw new BusinessException(__('النسخة تالفة أو معدّلة — لم يتم أي تغيير'), 'backup_corrupt', 422, ['errors' => array_slice($check['errors'], 0, 10)]);
        }

        $current = $this->tables();
        $tables = array_values(array_intersect(array_keys($manifest['tables'] ?? []), $current));
        if (! in_array('users', $tables, true) || ! in_array('settings', $tables, true)) {
            throw new BusinessException(__('النسخة ناقصة (لا تحتوي المستخدمين أو الإعدادات)'), 'backup_invalid');
        }

        $safety = $this->create($user, 'pre_restore');
        if ($safety->status !== 'success') {
            throw new BusinessException(__('تعذر أخذ نسخة أمان قبل الاسترجاع — لم يتم أي تغيير'), 'backup_failed', 500);
        }

        $rows = 0;
        Schema::disableForeignKeyConstraints();
        try {
            DB::transaction(function () use ($zip, $tables, &$rows) {
                if (DB::getDriverName() === 'sqlite') {
                    DB::statement('PRAGMA defer_foreign_keys = ON'); // FK switch is ignored inside a transaction on SQLite
                }
                // empty everything first, then load: cascades can never wipe rows already restored
                foreach (array_reverse($tables) as $table) {
                    DB::table($table)->delete();
                }
                foreach ($tables as $table) {
                    $chunk = [];
                    foreach (preg_split('/\n/', (string) $zip->getFromName("db/{$table}.jsonl"), -1, PREG_SPLIT_NO_EMPTY) as $line) {
                        $chunk[] = json_decode($line, true);
                        if (count($chunk) === 200) {
                            DB::table($table)->insert($chunk);
                            $rows += 200;
                            $chunk = [];
                        }
                    }
                    if ($chunk) {
                        DB::table($table)->insert($chunk);
                        $rows += count($chunk);
                    }
                }
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        // attachments: add / overwrite, never delete existing files
        $files = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            // data files only: no path tricks, no scripts (the public disk is web reachable)
            if (! preg_match('#^files/(private|public)/(.+[^/])$#', $name, $m) || str_contains($name, '..')
                || preg_match('/\.(php\d?|phtml|phar|pl|py|cgi|sh|htaccess)$/i', $name)) {
                continue;
            }
            Storage::disk($m[1] === 'public' ? 'public' : 'local')->put($m[2], (string) $zip->getFromIndex($i));
            $files++;
        }
        $zip->close();
        \App\Support\CompanySettings::flush();

        $log = Backup::create(['type' => 'restore', 'status' => 'success', 'tables' => count($tables), 'rows' => $rows, 'files' => $files,
            'user_id' => $user->id, 'message' => __('نسخة الأمان قبل الاسترجاع: #').$safety->id]);
        app(ActivityLogger::class)->log('backup.restored', $log, ['tables' => count($tables), 'rows' => $rows, 'safety_backup' => $safety->id]);

        return $log;
    }

    protected function tables(): array
    {
        $all = array_map(fn ($t) => is_array($t) ? $t['name'] : $t, Schema::getTables());

        return array_values(array_filter($all, fn ($t) => ! in_array($t, self::SKIP_TABLES, true) && ! str_starts_with($t, 'sqlite_')));
    }

    protected function orderColumn(string $table): string
    {
        return Schema::hasColumn($table, 'id') ? 'id' : Schema::getColumnListing($table)[0];
    }
}
