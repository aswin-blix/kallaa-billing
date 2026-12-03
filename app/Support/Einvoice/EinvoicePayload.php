<?php

namespace App\Support\Einvoice;

use App\Models\Customer;
use App\Models\Einvoice;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\Store;
use App\Support\Gst\Gstin;
use App\Support\Gst\Gstr1Builder;
use App\Support\Gst\Num;

/**
 * Builds the e-invoice JSON for a bill or its credit note in the standard schema every IRP takes
 * (INV-01, version 1.1): TranDtls, DocDtls, SellerDtls, BuyerDtls, ItemList, ValDtls and, for a credit
 * note, RefDtls with the original bill. Before building, it checks what the portal will refuse, so the
 * manager sees a plain list of what to fix instead of a portal error code.
 *
 * Amounts per line: AssAmt is the taxable value; Discount is the line and bill discount without tax;
 * TotAmt = AssAmt + Discount; UnitPrice = TotAmt / Qty (3 decimals). Totals in ValDtls are the sums
 * of the lines; RndOffAmt makes TotInvVal equal the bill total.
 */
class EinvoicePayload
{
    public const VERSION = '1.1';

    /** @return array<string, mixed> */
    public function build(Einvoice $einvoice, Sale $sale, Store $store, ?Customer $customer, ?SaleReturn $return = null): array
    {
        // A return's credit note carries only the items that came back, and its own total.
        $lines = $return !== null ? $return->items : $sale->items;
        $this->check($sale, $store, $customer, $lines);
        /** @var Customer $customer */
        $buyerGstin = Gstin::normalise($sale->customer_gstin);
        $buyerState = (string) Gstin::stateCode($buyerGstin);
        $sellerState = (string) ($store->state_code ?: Gstin::stateCode($store->gstin));
        $interstate = $sale->is_interstate;

        $items = [];
        $totals = ['ass' => '0.00', 'cgst' => '0.00', 'sgst' => '0.00', 'igst' => '0.00', 'disc' => '0.00'];
        foreach ($lines as $i => $item) {
            /** @var SaleItem|SaleReturnItem $item */
            $taxable = Num::add($item->taxable_amount, 0);
            $tax = Num::add($item->tax_amount, 0);
            $split = Gstr1Builder::split($tax, $interstate);
            $discount = Num::add($item->discount_amount, $item->bill_discount_share);
            if ($item->price_includes_tax && Num::cmp($item->gst_rate, 0) > 0) {
                $discount = Num::div(Num::mul($discount, 100, 6), Num::add($item->gst_rate, 100, 6), 2);
            }
            $total = Num::add($taxable, $discount);
            $qty = Num::add($item->qty, 0, 3);
            $unit = strtoupper((string) ($item->product->unit->code ?? ''));

            $items[] = [
                'SlNo' => (string) ($i + 1),
                'PrdDesc' => mb_substr($item->name, 0, 300),
                'IsServc' => $item->is_service ? 'Y' : 'N',
                'HsnCd' => (string) $item->hsn,
                'Qty' => (float) $qty,
                'Unit' => Gstr1Builder::UQC[$unit] ?? 'OTH',
                'UnitPrice' => (float) Num::div($total, Num::cmp($qty, 0, 3) > 0 ? $qty : '1', 3),
                'TotAmt' => (float) $total,
                'Discount' => (float) $discount,
                'AssAmt' => (float) $taxable,
                'GstRt' => (float) $item->gst_rate,
                'IgstAmt' => (float) $split['igst'],
                'CgstAmt' => (float) $split['cgst'],
                'SgstAmt' => (float) $split['sgst'],
                'CesRt' => 0,
                'CesAmt' => 0,
                'CesNonAdvlAmt' => 0,
                'StateCesRt' => 0,
                'StateCesAmt' => 0,
                'StateCesNonAdvlAmt' => 0,
                'OthChrg' => 0,
                'TotItemVal' => (float) Num::add($taxable, $tax),
            ];
            $totals['ass'] = Num::add($totals['ass'], $taxable);
            $totals['disc'] = Num::add($totals['disc'], $discount);
            foreach (['cgst', 'sgst', 'igst'] as $k) {
                $totals[$k] = Num::add($totals[$k], $split[$k]);
            }
        }
        $beforeRound = Num::add(Num::add(Num::add($totals['ass'], $totals['cgst']), $totals['sgst']), $totals['igst']);
        $grand = Num::add($return !== null ? $return->grand_total : $sale->grand_total, 0);

        $isCredit = $einvoice->doc_type === Einvoice::CREDIT_NOTE;
        $payload = [
            'Version' => self::VERSION,
            'TranDtls' => ['TaxSch' => 'GST', 'SupTyp' => 'B2B', 'RegRev' => 'N', 'EcmGstin' => null, 'IgstOnIntra' => 'N'],
            'DocDtls' => ['Typ' => $einvoice->doc_type, 'No' => $einvoice->doc_number, 'Dt' => $einvoice->doc_date->format('d/m/Y')],
            'SellerDtls' => self::party([
                'Gstin' => Gstin::normalise($store->gstin),
                'LglNm' => $store->gst_legal_name ?: $store->name,
                'TrdNm' => $store->name,
                'Addr1' => $store->address,
                'Loc' => $store->city,
                'Pin' => (int) $store->pincode,
                'Stcd' => $sellerState,
                'Ph' => self::phone($store->phone),
            ]),
            'BuyerDtls' => self::party([
                'Gstin' => $buyerGstin,
                'LglNm' => $customer->name,
                'Pos' => $interstate ? $buyerState : $sellerState,
                'Addr1' => $customer->address,
                'Loc' => $customer->city,
                'Pin' => (int) $customer->pincode,
                'Stcd' => $buyerState,
                'Ph' => self::phone($customer->phone),
                'Em' => $customer->email ?: null,
            ]),
            'ItemList' => $items,
            'ValDtls' => [
                'AssVal' => (float) $totals['ass'],
                'CgstVal' => (float) $totals['cgst'],
                'SgstVal' => (float) $totals['sgst'],
                'IgstVal' => (float) $totals['igst'],
                'CesVal' => 0,
                'StCesVal' => 0,
                'Discount' => 0,
                'OthChrg' => 0,
                'RndOffAmt' => (float) Num::sub($grand, $beforeRound),
                'TotInvVal' => (float) $grand,
            ],
        ];
        if ($isCredit) {
            $payload['RefDtls'] = ['PrecDocDtls' => [['InvNo' => $sale->number, 'InvDt' => $sale->sale_date->format('d/m/Y')]]];
        }

        return $payload;
    }

    /**
     * What the portal would refuse, in words a shop owner understands.
     *
     * @throws EinvoiceNotReady
     */
    /** @param iterable<SaleItem|SaleReturnItem>|null $lines */
    public function check(Sale $sale, Store $store, ?Customer $customer, ?iterable $lines = null): void
    {
        $problems = [];
        $text = fn (?string $v, int $min) => mb_strlen(trim((string) $v)) >= $min;
        $pin = fn (?string $v) => (bool) preg_match('/^[1-9][0-9]{5}$/', (string) $v);

        if (! Gstin::isValid($store->gstin)) {
            $problems[] = __('The store\'s GSTIN does not pass the GST check.');
        }
        if (! $text($store->address, 3) || ! $text($store->city, 3) || ! $pin($store->pincode)) {
            $problems[] = __('The store needs an address, city and 6-digit PIN code. Ask Kallaa support to add them.');
        }
        if ($customer === null) {
            $problems[] = __('The bill has no customer from the customer list.');
        } else {
            if (! Gstin::isValid($sale->customer_gstin)) {
                $problems[] = __('The customer\'s GSTIN does not pass the GST check.');
            } elseif (Gstin::normalise($sale->customer_gstin) === Gstin::normalise($store->gstin)) {
                $problems[] = __('The customer\'s GSTIN is the store\'s own.');
            }
            if (! $text($customer->name, 3) || ! $text($customer->address, 3) || ! $text($customer->city, 3) || ! $pin($customer->pincode)) {
                $problems[] = __('Customer :name needs a name, address, city and 6-digit PIN code (Customers page).', ['name' => $customer->name]);
            }
        }
        $missing = [];
        foreach ($lines ?? $sale->items as $item) {
            if (! preg_match('/^[0-9]{6,8}$/', (string) $item->hsn)) {
                $missing[] = $item->name;
            }
        }
        if ($missing !== []) {
            $problems[] = __('These items need an HSN code of 6 to 8 digits: :items. Fix it under Products, then send again.', ['items' => implode(', ', array_slice(array_unique($missing), 0, 6))]);
        }

        if ($problems !== []) {
            throw new EinvoiceNotReady($problems);
        }
    }

    /**
     * Drop empty optional fields: the schema rejects blank strings.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function party(array $fields): array
    {
        return array_filter($fields, fn (mixed $v) => $v !== null && $v !== '');
    }

    /** 6 to 12 digits, as the schema wants; anything else is left out. */
    private static function phone(?string $phone): ?string
    {
        $digits = (string) preg_replace('/\D/', '', (string) $phone);

        return strlen($digits) >= 6 && strlen($digits) <= 12 ? $digits : null;
    }
}
