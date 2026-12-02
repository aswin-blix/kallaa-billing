<?php

namespace App\Support\Einvoice;

use App\Models\Store;

/** A connection to an Invoice Registration Portal. */
interface EinvoiceProvider
{
    /** Short name stored with each e-invoice, e.g. "practice". */
    public function key(): string;

    /** True when documents are really registered with the government. */
    public function isLive(): bool;

    /**
     * Register a document. $payload is the standard e-invoice JSON (schema INV-01).
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws EinvoiceRejected
     */
    public function generate(array $payload, Store $store): EinvoiceResult;

    /**
     * Cancel a registered document (only possible until the end of the next day).
     *
     * @throws EinvoiceRejected
     */
    public function cancel(string $irn, string $reason, Store $store): void;
}
