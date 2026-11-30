<?php

namespace App\Support\Numbering;

use App\Support\BusinessTime;
use DateTimeInterface;

/** Indian financial year: 1 April to 31 March. */
final class FiscalYear
{
    /** Four-digit code used in document numbers: 2627 for April 2026 to March 2027 (IST dates). */
    public static function code(DateTimeInterface $date): string
    {
        $date = BusinessTime::local($date);
        $year = (int) $date->format('Y');
        $start = (int) $date->format('n') >= 4 ? $year : $year - 1;

        return sprintf('%02d%02d', $start % 100, ($start + 1) % 100);
    }

    /** Human label: 2026-27. */
    public static function label(DateTimeInterface $date): string
    {
        $code = self::code($date);

        return '20'.substr($code, 0, 2).'-'.substr($code, 2, 2);
    }
}
