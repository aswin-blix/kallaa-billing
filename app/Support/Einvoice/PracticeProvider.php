<?php

namespace App\Support\Einvoice;

use App\Models\Store;
use Carbon\CarbonImmutable;

/**
 * Practice mode: nothing is sent anywhere. The IRN is the real formula, the acknowledgement number and
 * the QR text are marked as practice, and printed bills say so. For trying the flow before the shop
 * has API credentials for a real portal.
 */
class PracticeProvider implements EinvoiceProvider
{
    public const QR_PREFIX = 'PRACTICE E-INVOICE - NOT REGISTERED WITH GST';

    public function key(): string
    {
        return 'practice';
    }

    public function isLive(): bool
    {
        return false;
    }

    public function generate(array $payload, Store $store): EinvoiceResult
    {
        $doc = is_array($payload['DocDtls'] ?? null) ? $payload['DocDtls'] : [];
        $date = CarbonImmutable::createFromFormat('!d/m/Y', (string) ($doc['Dt'] ?? '')) ?: CarbonImmutable::now();
        $irn = Irn::compute((string) $store->gstin, $date, (string) ($doc['Typ'] ?? 'INV'), (string) ($doc['No'] ?? ''));

        return new EinvoiceResult($irn, 'PRACTICE-'.strtoupper(substr($irn, 0, 10)), CarbonImmutable::now(), self::QR_PREFIX.' | '.($doc['No'] ?? '').' | '.$irn);
    }

    public function cancel(string $irn, string $reason, Store $store): void
    {
        // Nothing to undo.
    }
}
