<?php

namespace App\Services\System;

use App\Exceptions\BusinessException;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\BackupService;
use App\Services\License\LicenseGuard;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use ZipArchive;

/**
 * In-app update from the GitHub releases of the XPOS repository.
 *
 *   check()  → current version + latest release
 *   apply()  → safety backup, download, sha256 check, copy the new files (keeps .env and storage/)
 *   finish() → runs in a NEW request (new code loaded): migrations + caches + new permissions
 *
 * Data is never deleted: the database is only migrated forward, and a backup is taken first.
 */
class UpdateService
{
    /** Never overwritten: settings, data, uploads, aaPanel's locked file. */
    protected const KEEP = ['.env', 'storage', 'public/storage', 'public/.user.ini', 'bootstrap/cache'];

    public function __construct(protected LicenseGuard $guard, protected BackupService $backups) {}

    public function currentVersion(): string
    {
        $f = $this->root('VERSION');

        return is_file($f) ? trim(file_get_contents($f)) : '1.0.0';
    }

    public function check(): array
    {
        $this->guard->require('settings');
        $latest = $this->latest();
        $current = $this->currentVersion();

        return [
            'current' => $current,
            'latest' => $latest['version'],
            'available' => version_compare($latest['version'], $current, '>'),
            'notes' => $latest['notes'],
            'published_at' => $latest['published_at'],
            'size' => $latest['size'],
            'pending_finish' => is_file($this->dir('pending')),
            'writable' => $this->notWritable() === [],
        ];
    }

    public function apply(User $user): array
    {
        $this->guard->require('settings');
        @set_time_limit(0);
        ignore_user_abort(true);

        $latest = $this->latest();
        $from = $this->currentVersion();
        if (! version_compare($latest['version'], $from, '>')) {
            throw new BusinessException(__('النظام محدّث لآخر نسخة'), 'already_latest', 409);
        }
        if ($bad = $this->notWritable()) {
            throw new BusinessException(__('ملفات النظام غير قابلة للكتابة. نفّذ مرة واحدة: chown -R www:www ').$this->root(), 'update_not_writable', 422, ['paths' => $bad]);
        }

        $backup = $this->backups->create($user, 'pre_update');
        if ($backup->status !== 'success') {
            throw new BusinessException(__('تعذّر أخذ نسخة احتياطية قبل التحديث: ').$backup->message, 'backup_failed', 500);
        }

        File::ensureDirectoryExists($this->dir());
        $zipPath = $this->dir("xpos-{$latest['version']}.zip");
        $staging = $this->dir('staging');
        File::deleteDirectory($staging);

        try {
            $this->download($latest['zip_url'], $zipPath);
            $sum = $latest['sha256'] ?? trim((string) strtok($this->http()->get($latest['sha_url'])->throw()->body(), " \n"));
            if (! hash_equals(strtolower($sum), hash_file('sha256', $zipPath))) {
                throw new BusinessException(__('ملف التحديث تالف (البصمة غير مطابقة)'), 'update_corrupt', 422);
            }

            $zip = new ZipArchive();
            if ($zip->open($zipPath) !== true || ! $zip->extractTo($staging)) {
                throw new BusinessException(__('تعذّر فك ملف التحديث'), 'update_corrupt', 422);
            }
            $zip->close();
            $src = $this->packageRoot($staging);

            // hashed web-app files and store images (content-hashed names) of the old version
            $before = ['public/assets' => $this->list($this->root('public/assets')), 'public/showcase' => $this->list($this->root('public/showcase'))];
            $copied = $this->copyTree($src, $this->root());
            foreach ($before as $dir => $files) {
                if (! is_dir($src.'/'.$dir)) {
                    continue;
                }
                foreach (array_diff($files, $this->list($src.'/'.$dir)) as $old) {
                    @unlink($this->root($dir.'/'.$old));
                }
            }

            file_put_contents($this->dir('pending'), json_encode(['from' => $from, 'to' => $latest['version'], 'backup_id' => $backup->id]));
            $this->resetOpcache();
            app(ActivityLogger::class)->log('system.updated', null, ['from' => $from, 'to' => $latest['version'], 'files' => $copied, 'backup_id' => $backup->id]);
        } finally {
            File::deleteDirectory($staging);
            @unlink($zipPath);
        }

        return ['from' => $from, 'to' => $latest['version'], 'files' => $copied, 'backup_id' => $backup->id, 'pending_finish' => true];
    }

    /** Second step, in a fresh request so the new code runs it. Safe to run again. */
    public function finish(): array
    {
        $this->guard->require('settings');
        @set_time_limit(0);
        $this->resetOpcache();
        Artisan::call('migrate', ['--force' => true]);
        $migrate = trim(Artisan::output());
        if (! app()->runningUnitTests()) {
            Artisan::call('optimize:clear');
            foreach (['config:cache', 'route:cache', 'view:cache'] as $cmd) {
                Artisan::call($cmd);
            }
        }
        // On every update: permission keys the migrations of this or an earlier update missed (they ran with the old
        // cached config) are created and granted to their default roles; nothing the owner changed is touched
        (new PermissionSeeder())->run();
        $info = is_file($this->dir('pending')) ? json_decode(file_get_contents($this->dir('pending')), true) : [];
        @unlink($this->dir('pending'));
        $this->resetOpcache();
        // new store / home images for every browser and app + LiteSpeed / CDN purge (headers set by the controller)
        $media = app(MediaVersionService::class)->publish('release');

        return ['version' => $this->currentVersion(), 'from' => $info['from'] ?? null, 'migrations' => $migrate, 'media' => $media];
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * Public repository: releases/latest/download/latest.json (plain download, no API rate limit).
     * Private repository (XPOS_UPDATE_TOKEN set): the GitHub releases API.
     */
    protected function latest(): array
    {
        $repo = config('xpos.update.repo');
        if (! config('xpos.update.token')) {
            try {
                $r = $this->http()->get("https://github.com/{$repo}/releases/latest/download/latest.json");
            } catch (\Throwable) {
                throw new BusinessException(__('تعذّر الاتصال بخادم التحديثات'), 'update_unreachable', 503);
            }
            if ($r->status() === 404) {
                throw new BusinessException(__('لا توجد نسخة منشورة بعد'), 'update_none', 404);
            }
            $j = $r->successful() ? $r->json() : null;
            if (! is_array($j) || empty($j['version']) || empty($j['zip']) || empty($j['sha256'])) {
                throw new BusinessException(__('تعذّر قراءة آخر نسخة من خادم التحديثات'), 'update_unreachable', 503);
            }
            $v = ltrim((string) $j['version'], 'v');

            return [
                'version' => $v,
                'notes' => (string) ($j['notes'] ?? ''),
                'published_at' => $j['published_at'] ?? null,
                'size' => $j['size'] ?? null,
                'zip_url' => "https://github.com/{$repo}/releases/download/v{$v}/".basename((string) $j['zip']),
                'sha256' => strtolower((string) $j['sha256']),
            ];
        }

        try {
            $r = $this->http()->get("https://api.github.com/repos/{$repo}/releases/latest");
        } catch (\Throwable) {
            throw new BusinessException(__('تعذّر الاتصال بخادم التحديثات'), 'update_unreachable', 503);
        }
        if ($r->status() === 404) {
            throw new BusinessException(__('لا توجد نسخة منشورة بعد'), 'update_none', 404);
        }
        if (! $r->successful()) {
            throw new BusinessException(__('تعذّر قراءة آخر نسخة من خادم التحديثات'), 'update_unreachable', 503);
        }
        $j = $r->json();
        $assets = collect($j['assets'] ?? []);
        $zip = $assets->first(fn ($a) => str_ends_with($a['name'], '-install.zip'));
        $sha = $assets->first(fn ($a) => str_ends_with($a['name'], '-install.zip.sha256'));
        if (! $zip || ! $sha) {
            throw new BusinessException(__('النسخة المنشورة ناقصة الملفات'), 'update_none', 404);
        }

        return [
            'version' => ltrim((string) $j['tag_name'], 'v'),
            'notes' => (string) ($j['body'] ?? ''),
            'published_at' => $j['published_at'] ?? null,
            'size' => $zip['size'] ?? null,
            // API asset URLs work for private repositories
            'zip_url' => $zip['url'],
            'sha_url' => $sha['url'],
        ];
    }

    protected function http()
    {
        $h = Http::timeout(30)->withHeaders(['User-Agent' => 'XPOS-Updater', 'Accept' => 'application/vnd.github+json']);

        return config('xpos.update.token') ? $h->withToken(config('xpos.update.token')) : $h;
    }

    protected function download(string $url, string $to): void
    {
        $this->http()->timeout(600)->withHeaders(['Accept' => 'application/octet-stream'])
            ->withOptions(['sink' => $to])->get($url)->throw();
    }

    /** The zip holds one folder (xpos-<version>/) with the app inside. */
    protected function packageRoot(string $staging): string
    {
        $dirs = File::directories($staging);
        $root = count($dirs) === 1 ? $dirs[0] : $staging;
        foreach (['artisan', 'VERSION', 'vendor/autoload.php', 'public/index.php'] as $must) {
            if (! file_exists("$root/$must")) {
                throw new BusinessException(__('ملف التحديث غير صالح'), 'update_corrupt', 422);
            }
        }

        return $root;
    }

    protected function copyTree(string $src, string $dest): int
    {
        $n = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $item) {
            $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($src) + 1));
            if ($this->kept($rel)) {
                continue;
            }
            $target = "$dest/$rel";
            if ($item->isDir()) {
                File::ensureDirectoryExists($target);
                continue;
            }
            $tmp = $target.'.xpos-new';
            if (! @copy($item->getPathname(), $tmp) || ! @rename($tmp, $target)) {
                @unlink($tmp);
                throw new BusinessException(__('تعذّر نسخ الملف: :rel', ['rel' => $rel]), 'update_copy_failed', 500);
            }
            $n++;
        }

        return $n;
    }

    protected function kept(string $rel): bool
    {
        foreach (self::KEEP as $k) {
            if ($rel === $k || str_starts_with($rel, $k.'/')) {
                return true;
            }
        }

        return false;
    }

    protected function notWritable(): array
    {
        $bad = [];
        foreach (['', 'app', 'vendor', 'public', 'public/assets', 'routes', 'database/migrations', 'bootstrap/cache'] as $p) {
            $path = $this->root($p);
            if (file_exists($path) && ! is_writable($path)) {
                $bad[] = $p === '' ? '/' : $p;
            }
        }

        return $bad;
    }

    protected function list(string $dir): array
    {
        return is_dir($dir) ? array_map(fn ($f) => $f->getRelativePathname(), File::allFiles($dir)) : [];
    }

    /** The installed app (config only so tests can use a temp folder). */
    protected function root(string $path = ''): string
    {
        $root = rtrim(config('xpos.update.root') ?: base_path(), '/');

        return $path === '' ? $root : $root.'/'.$path;
    }

    protected function dir(string $name = ''): string
    {
        return storage_path('app/updates'.($name ? '/'.$name : ''));
    }

    protected function resetOpcache(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }
}
