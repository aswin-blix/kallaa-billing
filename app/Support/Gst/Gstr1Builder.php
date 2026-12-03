<?php

namespace App\Support\Gst;

use App\Support\Stock\StockLedger;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * GSTR-1 (the return of sales) for a period, worked out from the bills.
 *
 * Which bills count:
 *  - tax invoices dated in the period that are still valid, plus those cancelled later with a
 *    credit note (they stay in their own month; the credit note goes into the month it was made);
 *  - credit notes dated in the period: whole bills cancelled after their month, and returns of some
 *    items (sale_returns, Phase 12D) — both in the store's one credit note series.
 * A bill cancelled in its own month has no credit note and is only counted as "cancelled" in the
 * list of documents (Table 13).
 *
 * Tables produced: B2B invoices (4A), B2C by rate (7, net of credit notes), credit notes to registered
 * customers (9B), exempt / nil sales (8), HSN summary split B2B / B2C (12) and documents issued (13).
 * Kallaa never bills IGST to a customer without a GSTIN (docs/DECISIONS.md #59), so there are no
 * inter-state B2C tables (5, and the inter-state part of 7).
 *
 * All amounts are numeric strings with 2 decimals.
 */
class Gstr1Builder
{
    /** GST unit codes (UQC) for Kallaa's unit codes; anything else is reported as OTH. */
    public const UQC = [
        'PCS' => 'PCS', 'KG' => 'KGS', 'G' => 'GMS', 'LTR' => 'LTR', 'ML' => 'MLT', 'BOX' => 'BOX', 'PKT' => 'PAC',
        'DZ' => 'DOZ', 'BAG' => 'BAG', 'BTL' => 'BTL', 'BDL' => 'BDL', 'MTR' => 'MTR', 'TIN' => 'TIN', 'NOS' => 'NOS',
    ];

    /** Unit code for service lines (SAC) in the HSN summary. */
    public const SERVICE_UQC = 'NA';

    public const MAX_INVOICES = 20000;

    /**
     * @return array{
     *     b2b: list<array<string, mixed>>,
     *     cdnr: list<array<string, mixed>>,
     *     b2cs: list<array<string, string>>,
     *     exempt: array{b2b_intra: string, b2b_inter: string, b2c_intra: string},
     *     hsn_b2b: list<array<string, string>>,
     *     hsn_b2c: list<array<string, string>>,
     *     docs: list<array<string, mixed>>,
     *     totals: array<string, string|int>,
     * }
     */
    public function build(GstScope $scope, GstPeriod $period): array
    {
        $pos = (string) ($scope->store->state_code ?? Gstin::stateCode($scope->store->gstin) ?? '');

        $b2b = $this->documents($scope, $period, false, $pos);
        $cdnr = $this->documents($scope, $period, true, $pos);
        [$b2cs, $exemptB2c] = $this->b2c($scope, $period, $pos);

        $exempt = ['b2b_intra' => '0.00', 'b2b_inter' => '0.00', 'b2c_intra' => $exemptB2c];
        foreach ([[$b2b, '1'], [$cdnr, '-1']] as [$documents, $sign]) {
            foreach ($documents as $document) {
                $key = $document['interstate'] ? 'b2b_inter' : 'b2b_intra';
                $exempt[$key] = Num::add($exempt[$key], Num::mul($document['exempt'], $sign, 2), 2);
            }
        }

        $hsn = $this->hsn($scope, $period);

        $totals = ['invoices' => 0, 'credit_notes' => 0, 'taxable' => '0.00', 'igst' => '0.00', 'cgst' => '0.00', 'sgst' => '0.00', 'exempt' => '0.00'];
        foreach ([[$b2b, '1'], [$cdnr, '-1']] as [$documents, $sign]) {
            foreach ($documents as $document) {
                foreach ($document['rates'] as $rate) {
                    foreach (['taxable', 'igst', 'cgst', 'sgst'] as $k) {
                        $totals[$k] = Num::add($totals[$k], Num::mul($rate[$k], $sign, 2), 2);
                    }
                }
            }
        }
        foreach ($b2cs as $row) {
            foreach (['taxable', 'cgst', 'sgst'] as $k) {
                $totals[$k] = Num::add($totals[$k], $row[$k], 2);
            }
        }
        $totals['exempt'] = Num::add(Num::add($exempt['b2b_intra'], $exempt['b2b_inter'], 2), $exempt['b2c_intra'], 2);
        $totals['tax'] = Num::add(Num::add($totals['igst'], $totals['cgst'], 2), $totals['sgst'], 2);

        $docs = $this->docs($scope, $period);
        foreach ($docs as $doc) {
            $totals[$doc['nature'] === 'invoice' ? 'invoices' : 'credit_notes'] += $doc['net'];
        }

        return [
            'b2b' => $b2b,
            'cdnr' => $cdnr,
            'b2cs' => $b2cs,
            'exempt' => $exempt,
            'hsn_b2b' => $hsn['b2b'],
            'hsn_b2c' => $hsn['b2c'],
            'docs' => $docs,
            'totals' => $totals,
        ];
    }

    /** Tax invoices that belong to the period's return (valid, or cancelled later with a credit note). */
    public static function invoicesIn(Builder $query, GstScope $scope, GstPeriod $period, string $alias = 's'): Builder
    {
        return $query
            ->whereIn("{$alias}.store_id", $scope->storeIds)
            ->where("{$alias}.is_tax_invoice", true)
            ->whereBetween("{$alias}.sale_date", [$period->from, $period->to])
            ->where(fn (Builder $q) => $q->where("{$alias}.status", 'completed')->orWhereNotNull("{$alias}.credit_note_number"));
    }

    /** Credit notes made in the period. */
    public static function creditNotesIn(Builder $query, GstScope $scope, GstPeriod $period, string $alias = 's'): Builder
    {
        return $query
            ->whereIn("{$alias}.store_id", $scope->storeIds)
            ->where("{$alias}.is_tax_invoice", true)
            ->whereNotNull("{$alias}.credit_note_number")
            ->whereBetween("{$alias}.credit_note_date", [$period->from, $period->to]);
    }

    /** Returns (credit notes for some items of a bill) made in the period. */
    public static function returnsIn(Builder $query, GstScope $scope, GstPeriod $period, string $alias = 'r'): Builder
    {
        return $query
            ->whereIn("{$alias}.store_id", $scope->storeIds)
            ->where("{$alias}.is_tax_invoice", true)
            ->whereBetween("{$alias}.return_date", [$period->from, $period->to]);
    }

    /**
     * Half of an intra-state tax amount as CGST (rounded half up); the rest is SGST.
     *
     * @return array{igst: string, cgst: string, sgst: string}
     */
    public static function split(string $tax, bool $interstate): array
    {
        if ($interstate) {
            return ['igst' => $tax, 'cgst' => '0.00', 'sgst' => '0.00'];
        }
        $negative = Num::cmp($tax, '0', 2) < 0;
        $abs = $negative ? Num::mul($tax, '-1', 2) : $tax;
        $cgst = Num::div(Num::add($abs, '0.01', 2), '2', 2);
        $sgst = Num::sub($abs, $cgst, 2);

        return $negative
            ? ['igst' => '0.00', 'cgst' => Num::mul($cgst, '-1', 2), 'sgst' => Num::mul($sgst, '-1', 2)]
            : ['igst' => '0.00', 'cgst' => $cgst, 'sgst' => $sgst];
    }

    /**
     * Invoices (or credit notes) to customers with a GSTIN, one entry per document with its
     * taxable value and tax per rate. Lines at 0% are summed into "exempt".
     *
     * @return list<array<string, mixed>>
     */
    private function documents(GstScope $scope, GstPeriod $period, bool $creditNotes, string $storeState): array
    {
        $query = DB::table('sale_items as i')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->whereRaw("coalesce(s.customer_gstin, '') <> ''")
            ->selectRaw('s.id, s.number, s.sale_date, s.credit_note_number, s.credit_note_date, upper(s.customer_gstin) as gstin')
            ->selectRaw("coalesce(s.customer_name, '') as customer, s.is_interstate, s.grand_total, round(i.gst_rate, 2) as rate")
            ->selectRaw('round(sum(i.taxable_amount), 2) as taxable, round(sum(i.tax_amount), 2) as tax')
            ->groupByRaw('s.id, round(i.gst_rate, 2)')
            ->orderByRaw($creditNotes ? 's.credit_note_date, s.credit_note_number' : 's.sale_date, s.number')
            ->orderByRaw('round(i.gst_rate, 2)')
            ->limit(self::MAX_INVOICES * 4);
        $creditNotes ? self::creditNotesIn($query, $scope, $period) : self::invoicesIn($query, $scope, $period);

        $rows = $query->get()->all();
        if ($creditNotes) {
            // Returns of some items: one credit note each, against the bill they came from.
            $returns = DB::table('sale_return_items as i')
                ->join('sale_returns as r', 'r.id', '=', 'i.sale_return_id')
                ->join('sales as s', 's.id', '=', 'r.sale_id')
                ->whereRaw("coalesce(r.customer_gstin, '') <> ''")
                ->selectRaw('r.id, s.number, s.sale_date, r.number as credit_note_number, r.return_date as credit_note_date, upper(r.customer_gstin) as gstin')
                ->selectRaw("coalesce(r.customer_name, '') as customer, r.is_interstate, r.grand_total, round(i.gst_rate, 2) as rate")
                ->selectRaw('round(sum(i.taxable_amount), 2) as taxable, round(sum(i.tax_amount), 2) as tax')
                ->groupByRaw('r.id, s.number, s.sale_date, round(i.gst_rate, 2)')
                ->orderByRaw('r.return_date, r.number')
                ->orderByRaw('round(i.gst_rate, 2)')
                ->limit(self::MAX_INVOICES * 4);
            self::returnsIn($returns, $scope, $period);
            $rows = [...$rows, ...$returns->get()->all()];
            usort($rows, fn (object $a, object $b) => [(string) $a->credit_note_date, (string) $a->credit_note_number, (float) $a->rate]
                <=> [(string) $b->credit_note_date, (string) $b->credit_note_number, (float) $b->rate]);
        }

        $documents = [];
        foreach ($rows as $row) {
            $interstate = (bool) $row->is_interstate;
            $documents[$row->id] ??= [
                'id' => $row->id,
                'number' => $creditNotes ? $row->credit_note_number : $row->number,
                'date' => $creditNotes ? $row->credit_note_date : $row->sale_date,
                'bill_number' => $row->number,
                'bill_date' => $row->sale_date,
                'gstin' => $row->gstin,
                'customer' => $row->customer,
                'interstate' => $interstate,
                'pos' => $interstate ? (Gstin::stateCode($row->gstin) ?? $storeState) : $storeState,
                'value' => StockLedger::dec($row->grand_total, 2),
                'exempt' => '0.00',
                'rates' => [],
            ];
            if (Num::cmp((string) $row->rate, '0', 2) === 0) {
                $documents[$row->id]['exempt'] = Num::add($documents[$row->id]['exempt'], (string) $row->taxable, 2);

                continue;
            }
            $documents[$row->id]['rates'][] = [
                'rate' => (string) $row->rate,
                'taxable' => StockLedger::dec($row->taxable, 2),
                ...self::split(StockLedger::dec($row->tax, 2), $interstate),
            ];
        }

        return array_values($documents);
    }

    /**
     * Sales to customers without a GSTIN, by rate, less this period's credit notes for such bills.
     *
     * @return array{0: list<array<string, string>>, 1: string} rows for Table 7 and the exempt (0%) value
     */
    private function b2c(GstScope $scope, GstPeriod $period, string $pos): array
    {
        $base = fn () => DB::table('sale_items as i')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->whereRaw("coalesce(s.customer_gstin, '') = ''")
            ->selectRaw('round(i.gst_rate, 2) as rate, round(sum(i.taxable_amount), 2) as taxable, round(sum(i.tax_amount), 2) as tax')
            ->groupByRaw('round(i.gst_rate, 2)');

        $returns = DB::table('sale_return_items as i')
            ->join('sale_returns as r', 'r.id', '=', 'i.sale_return_id')
            ->whereRaw("coalesce(r.customer_gstin, '') = ''")
            ->selectRaw('round(i.gst_rate, 2) as rate, round(sum(i.taxable_amount), 2) as taxable, round(sum(i.tax_amount), 2) as tax')
            ->groupByRaw('round(i.gst_rate, 2)');

        /** @var array<string, array{taxable: string, tax: string}> $byRate */
        $byRate = [];
        foreach ([[self::invoicesIn($base(), $scope, $period), '1'], [self::creditNotesIn($base(), $scope, $period), '-1'], [self::returnsIn($returns, $scope, $period), '-1']] as [$query, $sign]) {
            foreach ($query->get() as $row) {
                $rate = (string) $row->rate;
                $byRate[$rate] ??= ['taxable' => '0.00', 'tax' => '0.00'];
                $byRate[$rate]['taxable'] = Num::add($byRate[$rate]['taxable'], Num::mul((string) $row->taxable, $sign, 2), 2);
                $byRate[$rate]['tax'] = Num::add($byRate[$rate]['tax'], Num::mul((string) $row->tax, $sign, 2), 2);
            }
        }
        uksort($byRate, fn (string $a, string $b) => Num::cmp($a, $b, 2));

        $rows = [];
        $exempt = '0.00';
        foreach ($byRate as $rate => $sum) {
            if (Num::cmp($rate, '0', 2) === 0) {
                $exempt = $sum['taxable'];

                continue;
            }
            if (Num::cmp($sum['taxable'], '0', 2) === 0 && Num::cmp($sum['tax'], '0', 2) === 0) {
                continue;
            }
            $split = self::split($sum['tax'], false);
            $rows[] = ['pos' => $pos, 'rate' => $rate, 'taxable' => $sum['taxable'], 'cgst' => $split['cgst'], 'sgst' => $split['sgst']];
        }

        return [$rows, $exempt];
    }

    /**
     * HSN summary (Table 12), B2B and B2C apart, net of the period's credit notes.
     *
     * @return array{b2b: list<array<string, string>>, b2c: list<array<string, string>>}
     */
    private function hsn(GstScope $scope, GstPeriod $period): array
    {
        $base = fn () => DB::table('sale_items as i')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->selectRaw("coalesce(s.customer_gstin, '') <> '' as b2b, coalesce(i.hsn, '') as hsn, i.is_service, upper(coalesce(u.code, '')) as unit, round(i.gst_rate, 2) as rate")
            ->selectRaw('round(sum(i.qty), 3) as qty, round(sum(i.taxable_amount), 2) as taxable')
            ->selectRaw('round(sum(CASE WHEN s.is_interstate THEN i.tax_amount ELSE 0 END), 2) as igst')
            ->selectRaw('round(sum(CASE WHEN s.is_interstate THEN 0 ELSE i.tax_amount END), 2) as intra')
            ->groupByRaw("coalesce(s.customer_gstin, '') <> '', coalesce(i.hsn, ''), i.is_service, upper(coalesce(u.code, '')), round(i.gst_rate, 2)");

        $returns = DB::table('sale_return_items as i')
            ->join('sale_returns as r', 'r.id', '=', 'i.sale_return_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->selectRaw("coalesce(r.customer_gstin, '') <> '' as b2b, coalesce(i.hsn, '') as hsn, i.is_service, upper(coalesce(u.code, '')) as unit, round(i.gst_rate, 2) as rate")
            ->selectRaw('round(sum(i.qty), 3) as qty, round(sum(i.taxable_amount), 2) as taxable')
            ->selectRaw('round(sum(CASE WHEN r.is_interstate THEN i.tax_amount ELSE 0 END), 2) as igst')
            ->selectRaw('round(sum(CASE WHEN r.is_interstate THEN 0 ELSE i.tax_amount END), 2) as intra')
            ->groupByRaw("coalesce(r.customer_gstin, '') <> '', coalesce(i.hsn, ''), i.is_service, upper(coalesce(u.code, '')), round(i.gst_rate, 2)");

        /** @var array<string, array<string, array<string, string>>> $groups */
        $groups = ['b2b' => [], 'b2c' => []];
        foreach ([[self::invoicesIn($base(), $scope, $period), '1'], [self::creditNotesIn($base(), $scope, $period), '-1'], [self::returnsIn($returns, $scope, $period), '-1']] as [$query, $sign]) {
            foreach ($query->get() as $row) {
                $side = $row->b2b ? 'b2b' : 'b2c';
                // Services are reported with unit "NA" and no quantity.
                $uqc = $row->is_service ? self::SERVICE_UQC : (self::UQC[(string) $row->unit] ?? 'OTH');
                $qty = $row->is_service ? '0' : (string) $row->qty;
                $key = $row->hsn.'|'.$uqc.'|'.$row->rate;
                $groups[$side][$key] ??= ['hsn' => (string) $row->hsn, 'uqc' => $uqc, 'rate' => (string) $row->rate, 'qty' => '0.000', 'taxable' => '0.00', 'igst' => '0.00', 'intra' => '0.00'];
                $groups[$side][$key]['qty'] = Num::add($groups[$side][$key]['qty'], Num::mul($qty, $sign, 3), 3);
                foreach (['taxable', 'igst', 'intra'] as $k) {
                    $groups[$side][$key][$k] = Num::add($groups[$side][$key][$k], Num::mul((string) $row->{$k}, $sign, 2), 2);
                }
            }
        }

        $finish = function (array $rows): array {
            ksort($rows);
            $out = [];
            foreach ($rows as $row) {
                $split = self::split($row['intra'], false);
                unset($row['intra']);
                $row['cgst'] = $split['cgst'];
                $row['sgst'] = $split['sgst'];
                $row['total'] = Num::add(Num::add(Num::add($row['taxable'], $row['igst'], 2), $row['cgst'], 2), $row['sgst'], 2);
                $out[] = $row;
            }

            return $out;
        };

        return ['b2b' => $finish($groups['b2b']), 'b2c' => $finish($groups['b2c'])];
    }

    /**
     * Documents issued (Table 13): for every bill series and for credit notes, the first and last
     * number used in the period, how many numbers that covers, and how many of them are not valid
     * documents (cancelled in the same month, or numbers that were never used).
     *
     * @return list<array{nature: string, series: string, from: string, to: string, total: int, cancelled: int, net: int}>
     */
    private function docs(GstScope $scope, GstPeriod $period): array
    {
        $docs = [];

        $invoices = DB::table('sales as s')
            ->whereIn('s.store_id', $scope->storeIds)
            ->where('s.is_tax_invoice', true)
            ->whereBetween('s.sale_date', [$period->from, $period->to])
            ->selectRaw("split_part(s.number, '/', 1) || '/' || split_part(s.number, '/', 2) as series")
            ->selectRaw("min(split_part(s.number, '/', 3)::int) as first, max(split_part(s.number, '/', 3)::int) as last")
            ->selectRaw("count(*) FILTER (WHERE s.status = 'completed' OR s.credit_note_number IS NOT NULL) as valid")
            ->groupByRaw('1')
            ->orderByRaw('1')
            ->get();
        foreach ($invoices as $row) {
            $docs[] = self::docRow('invoice', (string) $row->series, (int) $row->first, (int) $row->last, (int) $row->valid, '');
        }

        // Whole-bill credit notes and returns share the store's credit note series: counted together,
        // or each would show the other's numbers as gaps.
        $wholeBills = self::creditNotesIn(DB::table('sales as s')->selectRaw('s.credit_note_number as number'), $scope, $period);
        $returns = self::returnsIn(DB::table('sale_returns as r')->selectRaw('r.number'), $scope, $period);
        $notes = DB::query()->fromSub($wholeBills->unionAll($returns), 'n')
            ->selectRaw("split_part(n.number, '/', 1) || '/' || split_part(n.number, '/', 2) as series")
            ->selectRaw("min(substr(split_part(n.number, '/', 3), 2)::int) as first, max(substr(split_part(n.number, '/', 3), 2)::int) as last")
            ->selectRaw('count(*) as valid')
            ->groupByRaw('1')
            ->orderByRaw('1');
        foreach ($notes->get() as $row) {
            $docs[] = self::docRow('credit_note', (string) $row->series, (int) $row->first, (int) $row->last, (int) $row->valid, 'C');
        }

        return $docs;
    }

    /** @return array{nature: string, series: string, from: string, to: string, total: int, cancelled: int, net: int} */
    private static function docRow(string $nature, string $series, int $first, int $last, int $valid, string $mark): array
    {
        $format = fn (int $n) => $series.'/'.$mark.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
        $total = $last - $first + 1;

        return ['nature' => $nature, 'series' => $series, 'from' => $format($first), 'to' => $format($last), 'total' => $total, 'cancelled' => max(0, $total - $valid), 'net' => $valid];
    }
}
