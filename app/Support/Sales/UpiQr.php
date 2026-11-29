<?php

namespace App\Support\Sales;

use App\Models\Store;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/** UPI "pay" link and QR code for a bill amount, scanned with any UPI app. */
final class UpiQr
{
    public static function link(Store $store, string $amount, ?string $note = null): ?string
    {
        if (! $store->upi_id) {
            return null;
        }

        return 'upi://pay?'.http_build_query([
            'pa' => $store->upi_id,
            'pn' => mb_substr($store->name, 0, 40),
            'am' => number_format((float) $amount, 2, '.', ''),
            'cu' => 'INR',
            'tn' => mb_substr($note ?? 'Bill', 0, 40),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function svg(string $link, int $size = 220): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle($size, 1), new SvgImageBackEnd)))->writeString($link);

        return trim(substr($svg, (int) strpos($svg, "\n") + 1));
    }
}
