<?php

namespace App\Support\Einvoice;

use App\Support\Numbering\FiscalYear;
use DateTimeInterface;

/**
 * The Invoice Reference Number: a 64-character SHA-256 hash of the supplier's GSTIN, the financial
 * year (2026-27), the document type (INV / CRN / DBN) and the document number. The portal works it
 * out the same way, so the same document always gets the same IRN.
 */
final class Irn
{
    public static function compute(string $gstin, DateTimeInterface $date, string $docType, string $docNumber): string
    {
        return hash('sha256', strtoupper($gstin).FiscalYear::label($date).strtoupper($docType).strtoupper($docNumber));
    }
}
