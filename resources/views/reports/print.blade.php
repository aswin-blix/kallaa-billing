@php
    /** @var list<\App\Support\Reports\Column> $columns */
    $format = function (\App\Support\Reports\Column $column, $value) {
        if ($value === null || $value === '') {
            return '';
        }
        return match ($column->type) {
            'money' => number_format((float) $value, 2),
            'qty' => rtrim(rtrim(number_format((float) $value, 3, '.', ','), '0'), '.') ?: '0',
            'int' => number_format((float) $value),
            'pct' => number_format((float) $value, 1),
            'date' => date('d-m-Y', strtotime((string) $value)),
            default => $value,
        };
    };
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $heading[0] ?? 'Report' }}</title>
    <style>
        @page { size: A4 landscape; margin: 10mm; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f4f1ea; color: #111; font: 11px/1.4 system-ui, -apple-system, "Segoe UI", "Noto Sans Tamil", "Latha", sans-serif; }
        .paper { max-width: 277mm; margin: 12px auto; background: #fff; padding: 10mm; box-shadow: 0 1px 4px rgba(0,0,0,.15); }
        h1 { font-size: 18px; margin: 0 0 2px; }
        .muted { color: #555; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { padding: 4px 6px; border-bottom: 1px solid #ddd; vertical-align: top; }
        th { text-align: left; background: #efebe0; font-size: 10px; text-transform: uppercase; letter-spacing: .03em; }
        .r { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        tfoot td { font-weight: 700; border-top: 2px solid #111; border-bottom: 0; }
        tr { break-inside: avoid; }
        thead { display: table-header-group; }
        .note { margin-top: 8px; color: #555; }
        .actions { text-align: center; margin: 12px; }
        .actions button { font: inherit; padding: 8px 16px; border-radius: 8px; border: 1px solid #ccc; background: #fff; cursor: pointer; }
        @media print { body { background: #fff; } .paper { margin: 0; box-shadow: none; padding: 0; max-width: none; } .actions { display: none; } }
    </style>
</head>
<body>
<div class="actions">
    <button type="button" onclick="window.print()">{{ $label('Print / save as PDF') }}</button>
</div>
<div class="paper">
    <h1>{{ $heading[0] ?? '' }}</h1>
    @foreach (array_slice($heading, 1) as $line)
        <div class="muted">{{ $line }}</div>
    @endforeach

    <table>
        <thead>
        <tr>
            @foreach ($columns as $column)
                <th class="{{ $column->isNumeric() ? 'r' : '' }}">{{ $label($column->label) }}</th>
            @endforeach
        </tr>
        </thead>
        <tbody>
        @forelse ($rows as $row)
            <tr>
                @foreach ($columns as $column)
                    <td class="{{ $column->isNumeric() ? 'r' : '' }}">{{ $format($column, $row[$column->key] ?? null) }}</td>
                @endforeach
            </tr>
        @empty
            <tr><td colspan="{{ count($columns) }}" class="muted">{{ $label('Nothing to show for these filters.') }}</td></tr>
        @endforelse
        </tbody>
        @if ($totals !== [] && $rows !== [])
            <tfoot>
            <tr>
                @foreach ($columns as $i => $column)
                    <td class="{{ $column->isNumeric() ? 'r' : '' }}">{{ isset($totals[$column->key]) ? $format($column, $totals[$column->key]) : ($i === 0 ? $label('Total') : '') }}</td>
                @endforeach
            </tr>
            </tfoot>
        @endif
    </table>

    @if ($note)
        <p class="note">{{ $note }}</p>
    @endif
    @if ($truncated)
        <p class="note">{{ $label('Only the first 5,000 rows are shown. Narrow the dates to see the rest.') }}</p>
    @endif
    <p class="note">Kallaa Billing · {{ now()->format('d-m-Y H:i') }}</p>
</div>
<script>window.addEventListener('load', () => setTimeout(() => window.print(), 200));</script>
</body>
</html>
