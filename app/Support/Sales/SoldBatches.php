<?php

namespace App\Support\Sales;

use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\SaleDocumentItem;
use App\Models\SaleItem;
use App\Support\Money\Price;
use App\Support\Stock\StockLedger;
use Illuminate\Support\Facades\DB;

/**
 * Which batches a bill's or challan's goods went out of (Phase 12E), read back from the stock
 * movements (`source_line_id` is the line the goods left with). Shown on the bill page and printed.
 * A bill made from a delivery challan took its goods with the challan line of the same line number.
 */
final class SoldBatches
{
    /** The line one bill line's goods left with: itself, or the challan line. */
    public static function sourceLine(Sale $sale, SaleItem $item): string
    {
        if ($sale->source_document_id === null) {
            return $item->id;
        }
        $challanLine = SaleDocumentItem::query()
            ->where('sale_document_id', $sale->source_document_id)
            ->where('line_no', $item->line_no)
            ->value('id');

        return is_string($challanLine) ? $challanLine : $item->id;
    }

    /**
     * For each line of the bill, the line its goods left with: itself, or the challan line.
     *
     * @return array<string, string> sale item id => source line id
     */
    public static function sourceLines(Sale $sale): array
    {
        $challanLines = $sale->source_document_id === null ? [] : SaleDocumentItem::query()
            ->where('sale_document_id', $sale->source_document_id)
            ->pluck('id', 'line_no')->all();

        $out = [];
        foreach ($sale->items as $item) {
            /** @var SaleItem $item */
            $out[$item->id] = (string) ($challanLines[$item->line_no] ?? $item->id);
        }

        return $out;
    }

    /**
     * The named batches each bill line was sold from, nearest expiry first. Lines from stock with
     * no batch, or of products without batches, are left out.
     *
     * @return array<string, list<array{batch_no: string, expiry_date: string|null, mrp: numeric-string|null, qty: numeric-string}>>
     */
    public static function forSale(Sale $sale): array
    {
        $sources = self::sourceLines($sale);
        $byLine = self::forLines(array_values($sources));

        $out = [];
        foreach ($sources as $itemId => $lineId) {
            if (isset($byLine[$lineId])) {
                $out[$itemId] = $byLine[$lineId];
            }
        }

        return $out;
    }

    /**
     * The named batches each line of a delivery challan took. Other documents take no stock.
     *
     * @return array<string, list<array{batch_no: string, expiry_date: string|null, mrp: numeric-string|null, qty: numeric-string}>>
     */
    public static function forDocument(SaleDocument $document): array
    {
        $ids = [];
        foreach ($document->items as $item) {
            /** @var SaleDocumentItem $item */
            $ids[] = $item->id;
        }

        return self::forLines($ids);
    }

    /**
     * @param  list<string>  $lineIds  sale item or challan item ids
     * @return array<string, list<array{batch_no: string, expiry_date: string|null, mrp: numeric-string|null, qty: numeric-string}>>
     */
    public static function forLines(array $lineIds): array
    {
        if ($lineIds === []) {
            return [];
        }
        $rows = DB::select(
            "SELECT m.source_line_id, b.batch_no, b.expiry_date, b.mrp, -sum(m.qty) AS qty
             FROM stock_movements m JOIN stock_batches b ON b.id = m.batch_id
             WHERE m.source_line_id = ANY (?::uuid[]) AND m.type IN ('sale', 'challan') AND b.batch_no IS NOT NULL
             GROUP BY m.source_line_id, b.batch_no, b.expiry_date, b.mrp
             ORDER BY m.source_line_id, b.expiry_date NULLS LAST, b.batch_no",
            ['{'.implode(',', array_unique($lineIds)).'}'],
        );

        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->source_line_id][] = [
                'batch_no' => (string) $r->batch_no,
                'expiry_date' => $r->expiry_date,
                'mrp' => $r->mrp === null ? null : Price::show($r->mrp),
                'qty' => StockLedger::dec($r->qty, 3),
            ];
        }

        return $out;
    }

    /**
     * One line of print: "B2 Exp 01/27" or, across batches, "B2 Exp 01/27 ×4, B3 Exp 12/27 ×2".
     *
     * @param  list<array{batch_no: string, expiry_date: string|null, qty: string}>  $batches
     */
    public static function text(array $batches): string
    {
        $many = count($batches) > 1;

        return implode(', ', array_map(function (array $b) use ($many): string {
            $text = $b['batch_no'];
            if ($b['expiry_date'] !== null) {
                $text .= ' Exp '.self::expiry($b['expiry_date']);
            }
            if ($many) {
                $text .= ' ×'.(str_contains($b['qty'], '.') ? (rtrim(rtrim($b['qty'], '0'), '.') ?: '0') : $b['qty']);
            }

            return $text;
        }, $batches));
    }

    /** "2027-01-31" → "01/27", as printed on strips. */
    public static function expiry(string $date): string
    {
        return substr($date, 5, 2).'/'.substr($date, 2, 2);
    }
}
