<?php

namespace App\Support\Einvoice;

use DateTimeInterface;

/** What the portal returns for a registered document. */
final readonly class EinvoiceResult
{
    public function __construct(
        public string $irn,
        public string $ackNo,
        public DateTimeInterface $ackAt,
        public string $signedQr,
    ) {}
}
