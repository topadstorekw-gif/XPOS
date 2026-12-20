<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Request language: Arabic (default) or English.
 * Order: ?lang= (shared links) → the xpos_lang cookie (web app) → Accept-Language as sent by
 * the XPOS web / iOS app ("en" or "ar" alone; a browser's "en-US,en;q=0.9" list is ignored so a
 * shop's customers still get Arabic unless the link says otherwise).
 * Messages are keyed by their Arabic text (lang/en.json); a missing key falls back to Arabic.
 */
class SetLocale
{
    public const SUPPORTED = ['ar', 'en'];

    public function handle(Request $request, Closure $next): Response
    {
        App::setLocale(self::detect($request));

        $response = $next($request);
        $response->headers->set('Content-Language', App::getLocale());

        return $response;
    }

    public static function detect(Request $request): string
    {
        $q = strtolower((string) $request->query('lang', ''));
        if (in_array($q, self::SUPPORTED, true)) {
            return $q;
        }
        $c = strtolower((string) $request->cookie('xpos_lang', ''));
        if (in_array($c, self::SUPPORTED, true)) {
            return $c;
        }
        $h = strtolower(trim((string) $request->header('Accept-Language', '')));
        if ($h !== '' && ! str_contains($h, ',')) {
            $h = substr($h, 0, 2);
            if (in_array($h, self::SUPPORTED, true)) {
                return $h;
            }
        }

        return 'ar';
    }
}
