<?php

namespace App\Support;

/** KWD uses 3 decimals (fils). All amounts are rounded through here. */
final class Money
{
    public static function round(float|int|string|null $value): float
    {
        return round((float) $value, (int) config('xpos.decimals', 3));
    }

    public static function isZero(float $value): bool
    {
        return abs($value) < 0.0005;
    }
}
