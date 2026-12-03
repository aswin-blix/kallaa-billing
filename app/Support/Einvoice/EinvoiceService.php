<?php

namespace App\Support\Einvoice;

use App\Models\Customer;
use App\Models\Einvoice;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * E-invoices for bills to customers with a GSTIN, when the store has e-invoicing switched on.
 *
 *  - queue():      inside the bill's transaction, makes the "pending" row, so no such bill is ever
 *                  without one. Nothing is sent from inside a database transaction.
 *  - send():       after the bill is saved: builds the JSON, checks it, registers it with the portal and
 *                  stores the IRN, acknowledgement and QR text. Safe to repeat; a failure leaves the bill as
 *                  it is and the row as "failed" with the reason, to send again later.
 *  - afterCancel(): a cancelled bill's IRN is cancelled on the portal while that is still allowed (until
 *                  the end of the next day); otherwise the bill's credit note is registered instead.
 *  - onReturn():   items returned from a bill that has (or is about to have) an IRN get their own credit
 *                  note e-invoice, linked to the return.
 */
class EinvoiceService
{
    public function __construct(private readonly EinvoicePayload $payloads) {}

    public function provider(): EinvoiceProvider
    {
        return match (config('einvoice.provider')) {
            'practice' => new PracticeProvider,
            default => throw new InvalidArgumentException('Unknown e-invoice provider. Set EINVOICE_PROVIDER.'),
        };
    }

    public function applies(Store $store, Sale $sale): bool
    {
        return $store->einvoice_enabled && $store->chargesGst() && $sale->is_tax_invoice
            && $sale->customer_gstin !== null && $sale->customer_gstin !== '';
    }

    /** Call inside the bill's transaction. */
    public function queue(Store $store, Sale $sale, string $docType, string $number, string $date, ?SaleReturn $return = null): ?Einvoice
    {
        if (! $this->applies($store, $sale)) {
            return null;
        }

        return Einvoice::query()->create([
            'store_id' => $sale->store_id,
            'sale_id' => $sale->id,
            'sale_return_id' => $return?->id,
            'doc_type' => $docType,
            'doc_number' => $number,
            'doc_date' => $date,
            'status' => Einvoice::PENDING,
            'provider' => $this->provider()->key(),
        ]);
    }

    /**
     * Inside the return's transaction: a bill with an e-invoice (registered or still waiting to be)
     * needs a credit note e-invoice for the items returned.
     */
    public function onReturn(Store $store, Sale $sale, SaleReturn $return): void
    {
        $invoice = Einvoice::query()->where('sale_id', $sale->id)->where('doc_type', Einvoice::INVOICE)->first();
        if ($invoice === null || $invoice->status === Einvoice::CANCELLED) {
            return;
        }
        $this->queue($store, $sale, Einvoice::CREDIT_NOTE, $return->number, $return->return_date->toDateString(), $return);
    }

    /** Register one document. Returns it refreshed; never throws for portal or data problems. */
    public function send(Einvoice $einvoice): Einvoice
    {
        // One sender at a time per document, so two clicks can't register it twice.
        return DB::transaction(function () use ($einvoice): Einvoice {
            /** @var Einvoice $row */
            $row = Einvoice::query()->whereKey($einvoice->id)->lockForUpdate()->firstOrFail();
            if (! in_array($row->status, [Einvoice::PENDING, Einvoice::FAILED], true)) {
                return $row;
            }

            /** @var Sale $sale */
            $sale = Sale::query()->with('items.product.unit')->findOrFail($row->sale_id);
            $return = $row->sale_return_id ? SaleReturn::query()->with('items.product.unit')->findOrFail($row->sale_return_id) : null;
            /** @var Store $store */
            $store = Store::query()->findOrFail($row->store_id);
            $customer = $sale->customer_id ? Customer::query()->find($sale->customer_id) : null;
            $provider = $this->provider();

            try {
                $payload = $this->payloads->build($row, $sale, $store, $customer, $return);
                $result = $provider->generate($payload, $store);
                $row->forceFill([
                    'status' => Einvoice::GENERATED,
                    'provider' => $provider->key(),
                    'irn' => $result->irn,
                    'ack_no' => $result->ackNo,
                    'ack_at' => $result->ackAt,
                    'signed_qr' => $result->signedQr,
                    'error' => null,
                ]);
            } catch (EinvoiceNotReady|EinvoiceRejected $e) {
                $row->forceFill(['status' => Einvoice::FAILED, 'error' => mb_substr($e->getMessage(), 0, 500)]);
            } catch (Throwable $e) {
                Log::error('E-invoice send failed', ['einvoice' => $row->id, 'error' => $e->getMessage()]);
                $row->forceFill(['status' => Einvoice::FAILED, 'error' => mb_substr(__('Could not reach the e-invoice portal. Try again later.'), 0, 500)]);
            }
            $row->attempts++;
            $row->save();

            return $row;
        });
    }

    /**
     * Send every waiting document of these stores (oldest first).
     *
     * @param  list<string>  $storeIds
     */
    public function sendWaiting(array $storeIds, int $limit = 50): int
    {
        $sent = 0;
        $rows = Einvoice::query()->whereIn('store_id', $storeIds)->whereIn('status', [Einvoice::PENDING, Einvoice::FAILED])
            ->orderBy('doc_date')->orderBy('created_at')->limit($limit)->get();
        foreach ($rows as $row) {
            if ($this->send($row)->status === Einvoice::GENERATED) {
                $sent++;
            }
        }

        return $sent;
    }

    /** Send what a just-saved bill needs, without ever breaking billing. */
    public function sendFor(Sale $sale): void
    {
        try {
            foreach (Einvoice::query()->where('sale_id', $sale->id)->whereIn('status', [Einvoice::PENDING, Einvoice::FAILED])->get() as $row) {
                $this->send($row);
            }
        } catch (Throwable $e) {
            Log::error('E-invoice after bill failed', ['sale' => $sale->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Inside the cancel transaction: what happens to the bill's e-invoice.
     * Returns whether its IRN stands (registered and too late to cancel), so a credit note is needed.
     */
    public function irnStands(Sale $sale): bool
    {
        return Einvoice::query()->where('sale_id', $sale->id)->where('doc_type', Einvoice::INVOICE)
            ->where('status', Einvoice::GENERATED)->get()
            ->contains(fn (Einvoice $e) => ! $e->canCancelOnPortal());
    }

    /**
     * Inside the cancel transaction, after the credit note (if any) was given.
     * A bill never registered just closes its row; a credit note against a registered bill is queued.
     */
    public function onCancel(Store $store, Sale $sale): void
    {
        $invoice = Einvoice::query()->where('sale_id', $sale->id)->where('doc_type', Einvoice::INVOICE)->lockForUpdate()->first();
        if ($invoice === null) {
            return;
        }
        if (in_array($invoice->status, [Einvoice::PENDING, Einvoice::FAILED], true)) {
            $invoice->forceFill(['status' => Einvoice::CANCELLED, 'cancelled_at' => now(), 'error' => __('Bill cancelled before it was registered.')])->save();

            return;
        }
        if ($invoice->status === Einvoice::GENERATED && $sale->credit_note_number !== null && $sale->credit_note_date !== null) {
            $this->queue($store, $sale, Einvoice::CREDIT_NOTE, $sale->credit_note_number, $sale->credit_note_date->toDateString());
        }
    }

    /**
     * After the cancel transaction: cancel the IRN on the portal (bill without a credit note), or register
     * the credit note. Returns a warning for the manager, or null.
     */
    public function afterCancel(Sale $sale): ?string
    {
        $invoice = Einvoice::query()->where('sale_id', $sale->id)->where('doc_type', Einvoice::INVOICE)->first();
        if ($invoice === null || $invoice->status !== Einvoice::GENERATED) {
            return null;
        }

        if ($sale->credit_note_number !== null) {
            $this->sendFor($sale);
            $note = Einvoice::query()->where('sale_id', $sale->id)->where('doc_type', Einvoice::CREDIT_NOTE)->whereNull('sale_return_id')->first();

            return $note !== null && $note->status !== Einvoice::GENERATED
                ? (string) __('The credit note could not be registered yet: :error', ['error' => (string) $note->error])
                : null;
        }

        /** @var Store $store */
        $store = Store::query()->findOrFail($invoice->store_id);
        try {
            $this->provider()->cancel((string) $invoice->irn, 'Order cancelled', $store);
            $invoice->forceFill(['status' => Einvoice::CANCELLED, 'cancelled_at' => now(), 'error' => null])->save();

            return null;
        } catch (Throwable $e) {
            $invoice->forceFill(['error' => mb_substr(__('Cancel on the portal failed: :error', ['error' => $e->getMessage()]), 0, 500)])->save();

            return (string) __('The bill is cancelled here, but its IRN could not be cancelled on the e-invoice portal. Cancel it there by the end of tomorrow.');
        }
    }
}
