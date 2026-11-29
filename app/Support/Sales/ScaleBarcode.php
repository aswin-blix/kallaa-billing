<?php

namespace App\Support\Sales;

use App\Models\Store;

/**
 * Reads EAN-13 labels printed by a weighing scale:
 *   {prefix}{item code}{value}{check digit}
 * The prefix (e.g. "2") and item-code length come from the store's bill settings;
 * the value fills the rest and is either the weight in grams or the price in paise.
 */
final class ScaleBarcode
{
    /**
     * @return array{scale_code: string, value: string, kind: 'weight'|'price'}|null
     */
    public static function parse(string $code, Store $store): ?array
    {
        if (! preg_match('/^\d{13}$/', $code) || ! str_starts_with($code, $store->scale_prefix)) {
            return null;
        }

        if (! self::checkDigitOk($code)) {
            return null;
        }

        $prefixLength = strlen($store->scale_prefix);
        $itemDigits = $store->scale_item_digits;
        $valueDigits = 12 - $prefixLength - $itemDigits;
        if ($valueDigits < 3) {
            return null;
        }

        $item = substr($code, $prefixLength, $itemDigits);
        $raw = (int) substr($code, $prefixLength + $itemDigits, $valueDigits);
        if ($raw === 0) {
            return null;
        }

        $kind = $store->scale_value === 'price' ? 'price' : 'weight';
        // grams → kg (3 decimals), paise → rupees (2 decimals)
        $value = $kind === 'weight'
            ? bcdiv((string) $raw, '1000', 3)
            : bcdiv((string) $raw, '100', 2);

        // Leading zeros are dropped so "00042" on the label matches scale code "0042" on the product.
        return ['scale_code' => ltrim($item, '0') ?: '0', 'value' => $value, 'kind' => $kind];
    }

    public static function checkDigitOk(string $code): bool
    {
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $code[$i] * ($i % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10 === (int) $code[12];
    }
}
