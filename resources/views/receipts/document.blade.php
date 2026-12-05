@php
    /** @var \App\Models\SaleDocument $doc */
    /** @var \App\Models\Store $store */
    $money = fn ($v) => number_format((float) $v, 2);
    $qty = function ($v) {
        $s = rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
        return $s === '' ? '0' : $s;
    };
    $title = match ($doc->kind) {
        'quotation' => 'QUOTATION',
        'order' => 'SALES ORDER',
        default => 'DELIVERY CHALLAN',
    };
    $cancelled = $doc->status === \App\Models\SaleDocument::CANCELLED;
    $taxRows = $doc->items
        ->groupBy(fn ($i) => $i->gst_rate)
        ->map(fn ($items, $rate) => [
            'rate' => \App\Http\Controllers\ProductLookupController::rate((string) $rate),
            'taxable' => $items->sum(fn ($i) => (float) $i->taxable_amount),
            'tax' => $items->sum(fn ($i) => (float) $i->tax_amount),
        ])
        ->filter(fn (array $r) => $r['tax'] > 0)
        ->sortKeys()
        ->values();
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $doc->number }} · {{ $store->name }}</title>
    <style>
        @page { size: A4; margin: 10mm; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f4f1ea; color: #111; font: 12px/1.4 system-ui, -apple-system, "Segoe UI", "Noto Sans Tamil", sans-serif; }
        .paper { width: 190mm; margin: 12px auto; background: #fff; padding: 10mm; box-shadow: 0 1px 4px rgba(0,0,0,.15); position: relative; }
        h1 { font-size: 1.5em; margin: 0; }
        .r { text-align: right; }
        .muted { color: #555; }
        .b { font-weight: 700; }
        .head { display: flex; justify-content: space-between; gap: 12px; border-bottom: 2px solid #111; padding-bottom: 8px; }
        .doc { font-size: 1.25em; font-weight: 800; letter-spacing: .06em; }
        .parties { display: flex; justify-content: space-between; gap: 12px; margin: 10px 0; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 4px 6px; vertical-align: top; }
        .lines th { text-align: left; background: #f1efe9; border-bottom: 1px solid #999; }
        .lines td { border-bottom: 1px solid #e3e0d8; }
        .lines th.r { text-align: right; }
        .totals { width: 55%; margin-left: auto; margin-top: 8px; }
        .grand td { font-size: 1.3em; font-weight: 800; border-top: 2px solid #111; }
        .stamp { position: absolute; top: 35%; left: 0; right: 0; text-align: center; font-size: 3em; font-weight: 900; color: rgba(200,0,0,.3); transform: rotate(-18deg); pointer-events: none; }
        .sign { display: flex; justify-content: space-between; margin-top: 40px; }
        .actions { text-align: center; margin: 12px; }
        .actions button { font: inherit; padding: 8px 16px; border-radius: 8px; border: 1px solid #ccc; background: #fff; cursor: pointer; }
        @media print { body { background: #fff; } .paper { margin: 0; box-shadow: none; width: auto; } .actions { display: none; } }
    </style>
</head>
<body>
<div class="paper">
    @if ($cancelled)
        <div class="stamp">CANCELLED</div>
    @endif

    <div class="head">
        <div>
            <h1>{{ $store->name }}</h1>
            @if ($store->name_ta)<div>{{ $store->name_ta }}</div>@endif
            <div class="muted">
                {{ collect([$store->address, $store->city, $store->pincode])->filter()->implode(', ') }}
                @if ($store->phone)<br>Ph: {{ $store->phone }}@endif
                @if ($store->gstin)<br>GSTIN: {{ $store->gstin }}@endif
                @if ($store->drug_licence_no)<br>D.L. No: {{ $store->drug_licence_no }}@endif
            </div>
        </div>
        <div class="r">
            <div class="doc">{{ $title }}</div>
            <div>No. <span class="b">{{ $doc->number }}</span></div>
            <div>Date {{ $doc->doc_date->format('d-m-Y') }}</div>
            @if ($doc->valid_until)<div>Valid until {{ $doc->valid_until->format('d-m-Y') }}</div>@endif
            @if ($doc->source)<div class="muted">Ref. {{ $doc->source->number }}</div>@endif
        </div>
    </div>

    <div class="parties">
        <div>
            <div class="muted">{{ $doc->kind === 'challan' ? 'Delivered to' : 'To' }}</div>
            <div class="b">{{ $doc->customer_name }}</div>
            @if ($doc->customer_phone)<div>{{ $doc->customer_phone }}</div>@endif
            @if ($doc->customer_gstin)<div>GSTIN: {{ $doc->customer_gstin }}</div>@endif
            @if ($doc->customer_drug_licence_no)<div>D.L. No: {{ $doc->customer_drug_licence_no }}</div>@endif
        </div>
        @if ($doc->kind === 'challan')
            <div class="r muted" style="max-width:55%">Goods sent on approval / for supply. Not a tax invoice: the invoice follows.</div>
        @endif
    </div>

    <table class="lines">
        <thead>
        <tr>
            <th style="width:6%">#</th>
            <th>Item</th>
            <th style="width:11%">HSN/SAC</th>
            <th class="r" style="width:12%">Qty</th>
            <th class="r" style="width:12%">Rate</th>
            @if ($doc->is_tax_invoice)<th class="r" style="width:8%">GST</th>@endif
            <th class="r" style="width:14%">Amount</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($doc->items as $item)
            <tr>
                <td>{{ $item->line_no }}</td>
                <td>{{ $item->name }}@if (isset($batches[$item->id]))<br><span class="muted">Batch {{ $batches[$item->id] }}</span>@endif @if ((float) $item->discount_amount > 0)<br><span class="muted">disc {{ rtrim(rtrim($item->discount_pct, '0'), '.') }}% −{{ $money($item->discount_amount) }}</span>@endif</td>
                <td>{{ $item->hsn }}</td>
                <td class="r">{{ $item->qtyLabel() }}</td>
                <td class="r">{{ $money($item->rate) }}@if ($item->rateUnit()) / {{ $item->rateUnit() }}@endif</td>
                @if ($doc->is_tax_invoice)<td class="r">{{ \App\Http\Controllers\ProductLookupController::rate((string) $item->gst_rate) }}%</td>@endif
                <td class="r">{{ $money($item->line_total) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr><td>Items {{ $doc->item_count }} · Qty {{ $qty($doc->total_qty) }}</td><td class="r">{{ $money($doc->gross_amount) }}</td></tr>
        @if ((float) $doc->line_discount + (float) $doc->bill_discount > 0)
            <tr><td>Discount</td><td class="r">−{{ $money((float) $doc->line_discount + (float) $doc->bill_discount) }}</td></tr>
        @endif
        @if ($doc->is_tax_invoice)
            <tr><td>Taxable value</td><td class="r">{{ $money($doc->taxable_amount) }}</td></tr>
            @foreach ($taxRows as $row)
                @if ($doc->is_interstate)
                    <tr><td class="muted">IGST {{ $row['rate'] }}%</td><td class="r">{{ $money($row['tax']) }}</td></tr>
                @else
                    @php $half = round($row['tax'] / 2, 2); @endphp
                    <tr><td class="muted">CGST {{ (float) $row['rate'] / 2 }}% + SGST {{ (float) $row['rate'] / 2 }}%</td><td class="r">{{ $money($half) }} + {{ $money($row['tax'] - $half) }}</td></tr>
                @endif
            @endforeach
        @endif
        @if ((float) $doc->round_off != 0)
            <tr><td>Round off</td><td class="r">{{ $money($doc->round_off) }}</td></tr>
        @endif
        <tr class="grand"><td>TOTAL</td><td class="r">₹{{ $money($doc->grand_total) }}</td></tr>
    </table>

    @if ($doc->notes)
        <p><span class="b">Notes:</span> {{ $doc->notes }}</p>
    @endif

    <div class="sign">
        <div>{{ $doc->kind === 'challan' ? 'Received the above goods in good condition' : '' }}<br><br><span class="muted">{{ $doc->kind === 'challan' ? 'Receiver\'s signature' : '' }}</span></div>
        <div class="r">For {{ $store->name }}<br><br><span class="muted">Authorised signatory</span></div>
    </div>
</div>

<div class="actions">
    <button type="button" onclick="window.print()">Print / Save as PDF</button>
    <button type="button" onclick="window.close()">Close</button>
</div>

@if ($autoPrint)
    <script>window.addEventListener('load', () => setTimeout(() => window.print(), 150));</script>
@endif
</body>
</html>
