<?php

namespace App\Support;

/** Request language helpers (ar default, en via App\Http\Middleware\SetLocale). */
class Locale
{
    public static function isEn(): bool
    {
        return app()->getLocale() === 'en';
    }

    /** The English text when the request is in English and it is set, else the Arabic one. */
    public static function pick(?string $ar, ?string $en): ?string
    {
        return self::isEn() && filled($en) ? $en : $ar;
    }
}
