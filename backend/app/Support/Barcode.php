<?php

namespace App\Support;

use Picqer\Barcode\Renderers\SvgRenderer;
use Picqer\Barcode\Types\TypeCode128;

/** Inline SVG barcodes (no external service). */
class Barcode
{
    public static function code128(string $value, int $width, int $height): string
    {
        $svg = (new SvgRenderer())->render((new TypeCode128())->getBarcode($value), $width, $height);

        return preg_replace('/^<\?xml[^>]*>\s*(<!DOCTYPE[^>]*>\s*)?/', '', $svg);
    }
}
