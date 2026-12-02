<?php

namespace App\Support\Gst;

/** GSTIN checks: the 15-character pattern and its last (check) character. */
final class Gstin
{
    private const CHARS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public static function normalise(?string $gstin): string
    {
        return strtoupper(trim((string) $gstin));
    }

    /** State code + PAN + entity number + "Z" + check character, with a correct check character. */
    public static function isValid(?string $gstin): bool
    {
        $gstin = self::normalise($gstin);
        if (! preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $gstin)) {
            return false;
        }

        return self::checkCharacter(substr($gstin, 0, 14)) === $gstin[14];
    }

    /** The 15th character for the first 14 (the portal's mod-36 scheme). */
    public static function checkCharacter(string $first14): string
    {
        $sum = 0;
        foreach (str_split(strtoupper($first14)) as $i => $char) {
            $product = (int) strpos(self::CHARS, $char) * ($i % 2 === 0 ? 1 : 2);
            $sum += intdiv($product, 36) + $product % 36;
        }

        return self::CHARS[(36 - $sum % 36) % 36];
    }

    public static function stateCode(?string $gstin): ?string
    {
        $gstin = self::normalise($gstin);

        return preg_match('/^[0-9]{2}/', $gstin) ? substr($gstin, 0, 2) : null;
    }
}
