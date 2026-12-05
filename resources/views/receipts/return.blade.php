@php
    /**
     * A4 credit note (items returned from a bill) or debit note (goods sent back to a supplier).
     *
     * @var \App\Models\Store $store
     * @var list<array{no: int, name: string, hsn: ?string, qty: string, unit: ?string, rate: ?string, gst_rate: string, taxable: string, tax: string, amount: string}> $lines
     */
    $money = fn ($v) => number_format((float) $v, 2);
    $qty = function ($v) {
        $s = rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
        return $s === '' ? '0' : $s;
    };
    $taxRows = collect($lines)
        ->groupBy(fn ($l) => $l['gst_rate'])
        ->map(fn ($rows, $rate) => [
            'rate' => \App\Http\Controllers\ProductLookupController::rate((string) $rate),
            'tax' => $rows->sum(fn ($l) => (float) $l['tax']),
        ])
        ->filter(fn (array $r) => $r['tax'] > 0)
        ->sortKeys()
        ->values();
    $hasRate = collect($lines)->contains(fn ($l) => $l['rate'] !== null);
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $number }} · {{ $store->name }}</title>
    <style>
        @page { size: A4; margin: 10mm; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f4f1ea; color: #111; font: 12px/1.4 system-ui, -apple-system, "Segoe UI", "Noto Sans Tamil", sans-serif; }
        .paper { width: 190mm; margin: 12px auto; background: #fff; padding: 10mm; box-shadow: 0 1px 4px rgba(0,0,0,.15); }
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
        .lines th.r { text-align: right; }
        .lines td { border-bottom: 1px solid #e3e0d8; }
        .totals { width: 55%; margin-left: auto; margin-top: 8px; }
        .grand td { font-size: 1.3em; font-weight: 800; border-top: 2px solid #111; }
        .irn { display: flex; gap: 12px; align-items: center; margin-top: 12px; font-size: .9em; word-break: break-all; }
        .sign { display: flex; justify-content: space-between; margin-top: 40px; }
        .actions { text-align: center; margin: 12px; }
        .actions button { font: inherit; padding: 8px 16px; border-radius: 8px; border: 1px solid #ccc; background: #fff; cursor: pointer; }
        @media print { body { background: #fff; } .paper { margin: 0; box-shadow: none; width: auto; } .actions { display: none; } }
    </style>
</head>
<body>
<div class="paper">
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
            <div>No. <span class="b">{{ $number }}</span></div>
            <div>Date {{ $date->format('d-m-Y') }}</div>
            <div class="muted">{{ $reference }}</div>
        </div>
    </div>

    <div class="parties">
        <div>
            <div class="muted">{{ $partyLabel }}</div>
            <div class="b">{{ $party['name'] ?: '—' }}</div>
            @if ($party['phone'])<div>{{ $party['phone'] }}</div>@endif
            @if ($party['gstin'])<div>GSTIN: {{ $party['gstin'] }}</div>@endif
            @if ($party['drug_licence_no'] ?? null)<div>D.L. No: {{ $party['drug_licence_no'] }}</div>@endif
        </div>
        @if ($reason)
            <div class="r" style="max-width:55%"><span class="muted">Reason:</span> {{ $reason }}</div>
        @endif
    </div>

    <table class="lines">
        <thead>
        <tr>
            <th style="width:6%">#</th>
            <th>Item</th>
            <th style="width:11%">HSN/SAC</th>
            <th class="r" style="width:12%">Qty</th>
            @if ($hasRate)<th class="r" style="width:12%">Rate</th>@endif
            @if ($isTax)<th class="r" style="width:8%">GST</th><th class="r" style="width:13%">Taxable</th>@endif
            <th class="r" style="width:14%">Amount</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($lines as $line)
            <tr>
                <td>{{ $line['no'] }}</td>
                <td>{{ $line['name'] }}</td>
                <td>{{ $line['hsn'] }}</td>
                <td class="r">{{ $qty($line['qty']) }} {{ $line['unit'] }}</td>
                @if ($hasRate)<td class="r">{{ $line['rate'] !== null ? $money($line['rate']) : '' }}</td>@endif
                @if ($isTax)
                    <td class="r">{{ \App\Http\Controllers\ProductLookupController::rate((string) $line['gst_rate']) }}%</td>
                    <td class="r">{{ $money($line['taxable']) }}</td>
                @endif
                <td class="r">{{ $money($line['amount']) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr><td>Items {{ $doc->item_count }} · Qty {{ $qty($doc->total_qty) }}</td><td></td></tr>
        @if ($isTax)
            <tr><td>Taxable value</td><td class="r">{{ $money($doc->taxable_amount) }}</td></tr>
            @foreach ($taxRows as $row)
                @if ($interstate)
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

    @if (! empty($moneyRows))
        <table class="totals">
            @foreach ($moneyRows as [$label, $amount])
                <tr><td class="muted">{{ $label }}</td><td class="r">{{ $money($amount) }}</td></tr>
            @endforeach
        </table>
    @endif

    @if (! empty($einvoice))
        <div class="irn">
            @if (! empty($einvoiceQr))<div>{!! $einvoiceQr !!}</div>@endif
            <div>
                @if ($einvoice->provider === 'practice')<div class="b">PRACTICE e-invoice (not registered with GST)</div>@endif
                <div>IRN: {{ $einvoice->irn }}</div>
                <div>Ack No. {{ $einvoice->ack_no }} · {{ $einvoice->ack_at?->format('d-m-Y H:i') }}</div>
            </div>
        </div>
    @endif

    <div class="sign">
        <div></div>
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
