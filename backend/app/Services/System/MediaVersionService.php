<?php

namespace App\Services\System;

use App\Models\Setting;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\Http;

/**
 * Home / store page images: one version for everything the page shows, so a new release or a
 * replaced image never keeps an old copy in the browser, the app, LiteSpeed or a CDN.
 *
 *   media_version = hash(showcase.json + VERSION + manual bump) — changes with every publish
 *   image URLs    = content-hashed file names (scripts/showcase/capture.cjs) + ?v=<media_version>
 */
class MediaVersionService
{
    public const SALT = 'media.version_salt';

    public const PUBLISHED = 'media.published_at';

    public function manifestPath(): string
    {
        return public_path('showcase/showcase.json');
    }

    /** The store manifest with the current version, ready for the store page and the app. */
    public function home(): array
    {
        $path = $this->manifestPath();
        $raw = is_file($path) ? (string) file_get_contents($path) : '';
        $manifest = $raw !== '' ? (json_decode($raw, true) ?: []) : [];
        $version = $this->version($raw);
        $published = Setting::get(self::PUBLISHED);
        $updated = collect([$manifest['generated_at'] ?? null, $published, is_file($path) ? date(DATE_ATOM, filemtime($path)) : null])
            ->filter()->map(fn ($d) => strtotime($d))->max();

        $url = fn (?string $p) => $p ? '/showcase/'.ltrim($p, '/').(str_contains($p, '?') ? '&' : '?').'v='.$version : null;
        $shots = fn (array $list, array $keys) => array_map(function ($s) use ($url, $keys) {
            foreach ($keys as $k) {
                if (! empty($s[$k])) {
                    $s[$k.'_url'] = $url($s[$k]);
                }
            }

            return $s;
        }, $list);

        return [
            'build' => $this->build(),
            'media_version' => $version,
            'updated_at' => $updated ? date(DATE_ATOM, $updated) : null,
            'version' => $manifest['version'] ?? null,
            'generated_at' => $manifest['generated_at'] ?? null,
            'web' => $shots($manifest['web'] ?? [], ['desktop', 'mobile']),
            'app' => $shots($manifest['app'] ?? [], ['image']),
            'app_icon' => $manifest['app_icon'] ?? null,
            'app_icon_url' => $url($manifest['app_icon'] ?? null),
        ];
    }

    public function version(?string $raw = null): string
    {
        $raw ??= is_file($this->manifestPath()) ? (string) file_get_contents($this->manifestPath()) : '';

        return substr(sha1($raw.'|'.$this->build().'|'.Setting::get(self::SALT, '')), 0, 12);
    }

    public function build(): string
    {
        $file = base_path('VERSION');

        return is_file($file) ? trim((string) file_get_contents($file)) : (string) config('app.version', 'dev');
    }

    /**
     * After a release or an image replacement: new version for every client, then purge the
     * server / reverse-proxy / CDN caches. Returns what was purged (for the audit log and the UI).
     */
    public function publish(string $reason = 'manual'): array
    {
        Setting::put(self::SALT, bin2hex(random_bytes(6)));
        Setting::put(self::PUBLISHED, now()->toAtomString());
        $purged = ['litespeed' => true, 'cdn' => $this->purgeCdn()];
        $version = $this->version();
        app(ActivityLogger::class)->log('system.media_published', null, ['reason' => $reason, 'media_version' => $version, 'purged' => $purged]);

        return ['media_version' => $version, 'purged' => $purged];
    }

    /** Response headers that make LiteSpeed (LSCache) drop everything it holds for this site. */
    public static function purgeHeaders(): array
    {
        return ['X-LiteSpeed-Purge' => '*'];
    }

    /** Headers for responses that must never be served from a cache (manifest, version). */
    public static function noStoreHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'X-LiteSpeed-Cache-Control' => 'no-cache',
        ];
    }

    /** Cloudflare (optional: XPOS_CDN_CLOUDFLARE_ZONE + XPOS_CDN_CLOUDFLARE_TOKEN). */
    protected function purgeCdn(): string
    {
        $zone = config('xpos.cdn.cloudflare_zone');
        $token = config('xpos.cdn.cloudflare_token');
        if (! $zone || ! $token) {
            return 'not_configured';
        }
        try {
            $r = Http::withToken($token)->timeout(10)
                ->post("https://api.cloudflare.com/client/v4/zones/{$zone}/purge_cache", ['purge_everything' => true]);

            return $r->successful() && $r->json('success') ? 'purged' : 'failed';
        } catch (\Throwable) {
            return 'failed';
        }
    }
}
