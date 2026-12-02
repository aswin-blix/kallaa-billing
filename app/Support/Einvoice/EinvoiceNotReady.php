<?php

namespace App\Support\Einvoice;

use RuntimeException;

/** The bill can't be sent yet because details the e-invoice needs are missing (shown to the manager). */
class EinvoiceNotReady extends RuntimeException
{
    /** @param list<string> $problems already translated */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode(' ', $problems));
    }
}
