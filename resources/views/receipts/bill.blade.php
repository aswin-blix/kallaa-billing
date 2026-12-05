@php
    /** @var \App\Models\Sale $sale */
    /** @var \App\Models\Store $store */
    $money = fn ($v) => number_format((float) $v, 2);
    $qty = function ($v) {
        $s = rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
        return $s === '' ? '0' : $s;
    };
    $isA4 = $paper === 'a4';
    $width = $isA4 ? '190mm' : ($paper === '58' ? '48mm' : '72mm');
    $cancelled = $sale->status === \App\Models\Sale::CANCELLED;
    $creditNote = ($creditNote ?? false) && $sale->credit_note_number !== null;
    $composition = ! $sale->is_tax_invoice && $store->gstStatus() === \App\Models\Store::GST_COMPOSITION;
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $creditNote ? $sale->credit_note_number : $sale->number }} · {{ $store->name }}</title>
    <style>
        @page { size: {{ $isA4 ? 'A4' : $width.' auto' }}; margin: {{ $isA4 ? '10mm' : '2mm' }}; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f4f1ea; color: #111; font: {{ $paper === '58' ? '11px' : '12px' }}/1.35 ui-monospace, "SFMono-Regular", Menlo, Consolas, "Noto Sans Tamil", monospace; }
        .paper { width: {{ $width }}; margin: 12px auto; background: #fff; padding: {{ $isA4 ? '10mm' : '3mm' }}; box-shadow: 0 1px 4px rgba(0,0,0,.15); position: relative; }
        h1 { font-size: 1.35em; margin: 0; text-align: center; }
        .c { text-align: center; }
        .r { text-align: right; }
        .muted { color: #555; }
        .b { font-weight: 700; }
        hr { border: 0; border-top: 1px dashed #000; margin: 4px 0; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 1px 0; vertical-align: top; }
        th { text-align: left; font-weight: 700; border-bottom: 1px dashed #000; }
        .grand { font-size: 1.4em; font-weight: 800; }
        .doc { display: inline-block; border: 1px solid #000; padding: 0 4px; margin: 3px 0; font-weight: 700; letter-spacing: .05em; }
        .stamp { position: absolute; top: 35%; left: 0; right: 0; text-align: center; font-size: 2.2em; font-weight: 900; color: rgba(200,0,0,.35); transform: rotate(-18deg); pointer-events: none; }
        .qr svg { width: 34mm; height: 34mm; }
        .einv { font-size: .85em; }
        .einv-qr svg { width: 40mm; height: 40mm; }
        .actions { text-align: center; margin: 12px; font-family: system-ui, sans-serif; }
        .actions button { font: inherit; padding: 8px 16px; border-radius: 8px; border: 1px solid #ccc; background: #fff; cursor: pointer; }
        @media print { body { background: #fff; } .paper { margin: 0; box-shadow: none; width: auto; } .actions { display: none; } }
    </style>
</head>
<body>
<div class="paper">
    @if ($cancelled && ! $creditNote)
        <div class="stamp">CANCELLED</div>
    @endif

    <h1>{{ $store->name }}</h1>
    @if ($store->name_ta)
        <div class="c">{{ $store->name_ta }}</div>
    @endif
    <div class="c muted">
        {{ collect([$store->address, $store->city, $store->pincode])->filter()->implode(', ') }}
        @if ($store->phone)<br>Ph: {{ $store->phone }}@endif
        @if ($store->gstin)<br>GSTIN: {{ $store->gstin }}@endif
        @if ($store->drug_licence_no)<br>D.L. No: {{ $store->drug_licence_no }}@endif
    </div>
    @if ($composition)
        <div class="c" style="font-size:.85em">Composition taxable person, not eligible to collect tax on supplies</div>
    @endif
    <div class="c"><span class="doc">{{ $creditNote ? 'CREDIT NOTE' : ($sale->is_tax_invoice ? 'TAX INVOICE' : 'BILL OF SUPPLY') }}</span></div>

    <table>
        @if ($creditNote)
            <tr><td style="white-space:nowrap">Credit note <span class="b">{{ $sale->credit_note_number }}</span></td><td class="r" style="white-space:nowrap">{{ $sale->credit_note_date->format('d-m-y') }}</td></tr>
            <tr><td colspan="2">Against bill {{ $sale->number }} of {{ $sale->sale_date->format('d-m-y') }}</td></tr>
            @if ($sale->cancel_reason)
                <tr><td colspan="2" class="muted">Reason: {{ $sale->cancel_reason }}</td></tr>
            @endif
        @endif
        <tr><td style="white-space:nowrap">Bill <span class="b">{{ $sale->number }}</span></td><td class="r" style="white-space:nowrap">{{ $sale->sold_at->timezone(\App\Support\BusinessTime::ZONE)->format('d-m-y') }}</td></tr>
        <tr><td class="muted">{{ $sale->isOffice() ? 'Office' : ($counterName ?? 'Counter '.$sale->counter_code) }}@if ($sale->createdBy && ! $public) · {{ $sale->createdBy->name }}@endif</td><td class="r muted" style="white-space:nowrap">{{ $sale->sold_at->timezone(\App\Support\BusinessTime::ZONE)->format('h:i A') }}</td></tr>
        @if ($sale->customer_name || $sale->customer_phone)
            <tr><td colspan="2">To: {{ $sale->customer_name }} {{ $public && $sale->customer_phone ? '******'.substr($sale->customer_phone, -4) : $sale->customer_phone }}</td></tr>
        @endif
        @if ($sale->customer_gstin)
            <tr><td colspan="2">GSTIN: {{ $sale->customer_gstin }}</td></tr>
        @endif
        @if ($sale->customer_drug_licence_no)
            <tr><td colspan="2">D.L. No: {{ $sale->customer_drug_licence_no }}</td></tr>
        @endif
        @if ($sale->sourceDocument)
            <tr><td colspan="2" class="muted">Ref. {{ $sale->sourceDocument->number }}</td></tr>
        @endif
    </table>

    <table style="margin-top:4px">
        <thead>
        <tr>
            <th>Item</th>
            @if ($isA4)<th>HSN/SAC</th>@endif
            <th class="r">Qty</th>
            <th class="r">Rate</th>
            <th class="r">Amt</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($sale->items as $item)
            <tr>
                <td colspan="{{ $isA4 ? 1 : 4 }}">{{ $item->name }}@if ($item->name_ta && ! $isA4)<br><span class="muted">{{ $item->name_ta }}</span>@endif @if (isset($batches[$item->id]))<br><span class="muted">Batch {{ $batches[$item->id] }}</span>@endif</td>
                @if ($isA4)
                    <td>{{ $item->hsn }}</td>
                    <td class="r">{{ $item->qtyLabel() }}</td>
                    <td class="r">{{ $money($item->rate) }}@if ($item->rateUnit()) / {{ $item->rateUnit() }}@endif</td>
                    <td class="r">{{ $money($item->line_total) }}</td>
                @endif
            </tr>
            @unless ($isA4)
                <tr>
                    <td class="muted">@if ($item->mrp && (float) $item->mrp > (float) $item->rate)MRP {{ $money($item->mrp) }}@endif</td>
                    <td class="r">{{ (float) $item->unit_factor !== 1.0 ? $item->qtyLabel() : $qty($item->qty) }}</td>
                    <td class="r">{{ $money($item->rate) }}@if ($item->rateUnit())/{{ $item->rateUnit() }}@endif</td>
                    <td class="r">{{ $money($item->line_total) }}</td>
                </tr>
            @endunless
            @if ((float) $item->discount_amount > 0)
                <tr><td colspan="{{ $isA4 ? 5 : 4 }}" class="muted r">disc {{ rtrim(rtrim($item->discount_pct, '0'), '.') }}% −{{ $money($item->discount_amount) }}</td></tr>
            @endif
        @endforeach
        </tbody>
    </table>
    <hr>
    <table>
        <tr><td>Items {{ $sale->item_count }} · Qty {{ $qty($sale->total_qty) }}</td><td class="r">{{ $money($sale->gross_amount) }}</td></tr>
        @if ((float) $sale->line_discount + (float) $sale->bill_discount > 0)
            <tr><td>Discount</td><td class="r">−{{ $money((float) $sale->line_discount + (float) $sale->bill_discount) }}</td></tr>
        @endif
        @if ((float) $sale->round_off != 0)
            <tr><td>Round off</td><td class="r">{{ $money($sale->round_off) }}</td></tr>
        @endif
        <tr class="grand"><td>TOTAL</td><td class="r">₹{{ $money($sale->grand_total) }}</td></tr>
    </table>

    @if ($sale->is_tax_invoice && $taxRows->isNotEmpty())
        <hr>
        <table>
            <tr><th>GST%</th><th class="r">Taxable</th>@if ($sale->is_interstate)<th class="r">IGST</th>@else<th class="r">CGST</th><th class="r">SGST</th>@endif</tr>
            @foreach ($taxRows as $row)
                @php $half = round((float) $row['tax'] / 2, 2); @endphp
                <tr>
                    <td>{{ $row['rate'] }}%</td>
                    <td class="r">{{ $money($row['taxable']) }}</td>
                    @if ($sale->is_interstate)
                        <td class="r">{{ $money($row['tax']) }}</td>
                    @else
                        <td class="r">{{ $money($half) }}</td>
                        <td class="r">{{ $money((float) $row['tax'] - $half) }}</td>
                    @endif
                </tr>
            @endforeach
        </table>
    @endif

    @if ($creditNote)
        <hr>
        <table>
            <tr class="b"><td>Credit to customer</td><td class="r">₹{{ $money($sale->grand_total) }}</td></tr>
            @if ((float) $sale->refunded_amount > 0)
                <tr><td>Paid back</td><td class="r">{{ $money($sale->refunded_amount) }}</td></tr>
            @endif
        </table>
    @else
    <hr>
    <table>
        @foreach ($sale->payments as $payment)
            <tr><td>{{ $payment->paymentMethod?->name ?? ucfirst($payment->kind) }}@if ($payment->receipt_id) ({{ $payment->paid_on->format('d-m') }})@endif</td><td class="r">{{ $money($payment->amount) }}</td></tr>
        @endforeach
        @if ((float) $sale->change_returned > 0)
            <tr><td>Cash given</td><td class="r">{{ $money($sale->tendered_amount) }}</td></tr>
            <tr><td>Change</td><td class="r">{{ $money($sale->change_returned) }}</td></tr>
        @endif
        @if ((float) $sale->balance_due > 0)
            <tr class="b"><td>BALANCE DUE</td><td class="r">₹{{ $money($sale->balance_due) }}</td></tr>
            @if ($sale->due_date)
                <tr><td>Please pay by</td><td class="r">{{ $sale->due_date->format('d-m-Y') }}</td></tr>
            @endif
        @endif
    </table>

    @if ($upiSvg)
        <div class="c qr" style="margin-top:4px">{!! $upiSvg !!}<br><span class="muted">Scan to pay by UPI</span></div>
    @endif
    @endif

    @if (! empty($einvoice))
        <hr>
        <div class="einv">
            @if ($einvoice->provider === 'practice')
                <div class="c b">PRACTICE E-INVOICE · NOT REGISTERED WITH GST</div>
            @endif
            @if ($einvoice->status === \App\Models\Einvoice::CANCELLED)
                <div class="c b">IRN CANCELLED</div>
            @endif
            <div style="word-break:break-all">IRN: {{ $einvoice->irn }}</div>
            <div>Ack No: {{ $einvoice->ack_no }} · Ack Date: {{ $einvoice->ack_at?->timezone(\App\Support\BusinessTime::ZONE)->format('d-m-Y H:i') }}</div>
            @if ($einvoiceQr)
                <div class="c qr einv-qr" style="margin-top:4px">{!! $einvoiceQr !!}</div>
            @endif
        </div>
    @endif

    <hr>
    <div class="c">{{ $store->receipt_footer ?: 'Thank you! Visit again.' }}</div>
    <div class="c muted" style="font-size:.85em">Kallaa Billing</div>
</div>

<div class="actions">
    <button type="button" onclick="window.print()">Print</button>
    @unless ($public)
        <button type="button" onclick="window.close()">Close</button>
    @endunless
</div>

@if ($autoPrint)
    <script>window.addEventListener('load', () => setTimeout(() => window.print(), 150));</script>
@endif
</body>
</html>
