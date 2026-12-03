<?php

namespace App\Support\Gst;

use App\Support\BusinessTime;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Input tax credit for a period: the uploaded GSTR-2B lines matched with the purchases in Kallaa.
 *
 * Credit can be taken only for what is in GSTR-2B (CGST Act s.16(2)(aa)), so each line gets a status:
 *  - matched:        in GSTR-2B and in purchases, tax agrees (within ₹1)
 *  - differs:        in both, but the tax differs
 *  - only_2b:        the supplier reported it, there is no purchase entry
 *  - only_books:     a purchase with GST from a registered supplier that is in no uploaded GSTR-2B
 *  - no_gstin:       a purchase with GST from a supplier without a GSTIN (no credit possible)
 *
 * Also lists supplier bills unpaid for close to or more than 180 days: credit taken on them has to
 * be paid back with interest (s.16(2) second proviso, Rule 37).
 */
class ItcMatcher
{
    public const TOLERANCE = '1.00';

    public const WARN_DAYS = 150;

    public const LIMIT_DAYS = 180;

    /**
     * @return array{
     *     uploaded: list<array{period: string, rows: int, at: string|null}>,
     *     missing_periods: list<string>,
     *     rows: list<array<string, mixed>>,
     *     counts: array<string, int>,
     *     credit: array{source: string, igst: string, cgst: string, sgst: string, total: string, not_claimed: string},
     *     unpaid: list<array<string, mixed>>,
     * }
     */
    public function forPeriod(GstScope $scope, GstPeriod $period): array
    {
        $entries = DB::table('gstr2b_entries')
            ->whereIn('store_id', $scope->storeIds)
            ->whereIn('period', $period->months)
            ->orderBy('supplier_name')->orderBy('doc_date')->orderBy('doc_number')
            ->get();

        $uploaded = [];
        foreach ($period->months as $month) {
            $of = $entries->where('period', $month);
            // A statement with no lines still counts as uploaded only if rows exist; an empty month shows as missing.
            if ($of->isNotEmpty()) {
                $uploaded[] = ['period' => $month, 'rows' => $of->count(), 'at' => (string) $of->max('created_at')];
            }
        }
        $missing = array_values(array_diff($period->months, array_column($uploaded, 'period')));

        $purchases = $this->purchases($scope, $period);
        /** @var array<string, stdClass> $byKey supplier GSTIN | document key → purchase */
        $byKey = [];
        foreach ($purchases as $purchase) {
            if ($purchase->gstin !== '' && $purchase->invoice_no !== '') {
                $byKey[$purchase->gstin.'|'.Gstr2bImporter::key($purchase->invoice_no)] ??= $purchase;
            }
        }

        $rows = [];
        $matchedPurchaseIds = [];
        $credit = ['igst' => '0.00', 'cgst' => '0.00', 'sgst' => '0.00'];
        $notClaimed = '0.00';

        foreach ($entries as $entry) {
            $sign = $entry->doc_type === 'C' ? '-1' : '1';
            $tax = Num::add(Num::add((string) $entry->igst_amount, (string) $entry->cgst_amount, 2), (string) $entry->sgst_amount, 2);
            $purchase = $entry->doc_type === 'I' ? ($byKey[$entry->supplier_gstin.'|'.$entry->doc_key] ?? null) : null;
            $noItc = $purchase !== null && $purchase->no_itc;

            if ($purchase !== null) {
                $matchedPurchaseIds[$purchase->id] = true;
                $bookTax = Num::add(Num::add((string) $purchase->igst_amount, (string) $purchase->cgst_amount, 2), (string) $purchase->sgst_amount, 2);
                $diff = Num::sub($tax, $bookTax, 2);
                $status = Num::cmp(Num::abs($diff), self::TOLERANCE, 2) <= 0 ? 'matched' : 'differs';
            } else {
                $bookTax = null;
                $status = $entry->doc_type === 'I' ? 'only_2b' : 'note';
            }

            if ($entry->itc_available && ! $noItc) {
                foreach (['igst', 'cgst', 'sgst'] as $k) {
                    $credit[$k] = Num::add($credit[$k], Num::mul((string) $entry->{$k.'_amount'}, $sign, 2), 2);
                }
            } else {
                $notClaimed = Num::add($notClaimed, Num::mul($tax, $sign, 2), 2);
            }

            $rows[] = [
                'status' => $status,
                'supplier' => $entry->supplier_name ?: ($purchase->supplier ?? ''),
                'gstin' => $entry->supplier_gstin,
                'doc_type' => $entry->doc_type,
                'number' => $entry->doc_number,
                'date' => $entry->doc_date,
                'taxable' => (string) $entry->taxable_amount,
                'tax_2b' => Num::mul($tax, $sign, 2),
                'tax_books' => $bookTax,
                'itc_available' => (bool) $entry->itc_available,
                'reason' => $entry->reason,
                'purchase_id' => $purchase->id ?? null,
                'purchase_number' => $purchase->number ?? null,
                'no_itc' => $noItc,
            ];
        }

        // Purchases dated in the period that no uploaded GSTR-2B (of any month) contains.
        $inPeriod = $purchases->filter(fn (stdClass $p) => $p->doc_date >= $period->from && $p->doc_date <= $period->to && ! isset($matchedPurchaseIds[$p->id]));
        $elsewhere = $this->keysInAnyStatement($scope, array_values(array_unique(array_filter($inPeriod->map(fn (stdClass $p) => (string) $p->gstin)->all()))));
        foreach ($inPeriod as $purchase) {
            $tax = Num::add(Num::add((string) $purchase->igst_amount, (string) $purchase->cgst_amount, 2), (string) $purchase->sgst_amount, 2);
            if (Num::cmp($tax, '0', 2) <= 0) {
                continue;
            }
            if ($purchase->gstin !== '' && isset($elsewhere[$purchase->gstin.'|'.Gstr2bImporter::key($purchase->invoice_no)])) {
                continue; // in another month's statement
            }
            $rows[] = [
                'status' => $purchase->gstin === '' ? 'no_gstin' : 'only_books',
                'supplier' => $purchase->supplier,
                'gstin' => $purchase->gstin,
                'doc_type' => 'I',
                'number' => $purchase->invoice_no !== '' ? $purchase->invoice_no : (string) $purchase->number,
                'date' => $purchase->doc_date,
                'taxable' => (string) $purchase->taxable_amount,
                'tax_2b' => null,
                'tax_books' => $tax,
                'itc_available' => false,
                'reason' => null,
                'purchase_id' => $purchase->id,
                'purchase_number' => $purchase->number,
                'no_itc' => (bool) $purchase->no_itc,
            ];
        }

        $counts = ['matched' => 0, 'differs' => 0, 'only_2b' => 0, 'only_books' => 0, 'no_gstin' => 0, 'note' => 0];
        foreach ($rows as $row) {
            $counts[$row['status']]++;
        }

        // Without any statement for the period, show what the purchase entries say (not yet claimable).
        $source = '2b';
        if ($uploaded === []) {
            $source = 'books';
            foreach ($purchases as $purchase) {
                if ($purchase->gstin !== '' && ! $purchase->no_itc && $purchase->doc_date >= $period->from && $purchase->doc_date <= $period->to) {
                    foreach (['igst', 'cgst', 'sgst'] as $k) {
                        $credit[$k] = Num::add($credit[$k], (string) $purchase->{$k.'_amount'}, 2);
                    }
                }
            }
            // Goods sent back in the period take their tax back off the credit (debit notes, Phase 12D).
            $back = DB::table('purchase_returns as r')
                ->join('purchases as pu', 'pu.id', '=', 'r.purchase_id')
                ->join('suppliers as su', 'su.id', '=', 'r.supplier_id')
                ->whereIn('r.store_id', $scope->storeIds)
                ->whereRaw("coalesce(su.gstin, '') <> ''")
                ->where('pu.no_itc', false)
                ->whereBetween('r.return_date', [$period->from, $period->to])
                ->selectRaw('coalesce(sum(r.igst_amount), 0) as igst, coalesce(sum(r.cgst_amount), 0) as cgst, coalesce(sum(r.sgst_amount), 0) as sgst')
                ->first();
            foreach (['igst', 'cgst', 'sgst'] as $k) {
                $credit[$k] = Num::sub($credit[$k], (string) ($back->{$k} ?? '0'), 2);
            }
        }

        return [
            'uploaded' => $uploaded,
            'missing_periods' => $missing,
            'rows' => $rows,
            'counts' => $counts,
            'credit' => [
                'source' => $source,
                ...$credit,
                'total' => Num::add(Num::add($credit['igst'], $credit['cgst'], 2), $credit['sgst'], 2),
                'not_claimed' => $notClaimed,
            ],
            'unpaid' => $this->unpaid($scope),
        ];
    }

    /**
     * Posted purchases from a year before the period up to its end (a supplier may report a bill late).
     *
     * @return Collection<int, stdClass>
     */
    private function purchases(GstScope $scope, GstPeriod $period)
    {
        $from = date('Y-m-d', (int) strtotime($period->from.' -12 months'));

        return DB::table('purchases as pu')
            ->join('suppliers as su', 'su.id', '=', 'pu.supplier_id')
            ->whereIn('pu.store_id', $scope->storeIds)
            ->where('pu.status', 'posted')
            ->whereRaw('coalesce(pu.supplier_invoice_date, pu.purchase_date) BETWEEN ? AND ?', [$from, $period->to])
            ->selectRaw("pu.id, pu.number, upper(coalesce(su.gstin, '')) as gstin, su.name as supplier, coalesce(pu.supplier_invoice_no, '') as invoice_no")
            ->selectRaw('coalesce(pu.supplier_invoice_date, pu.purchase_date)::text as doc_date, pu.taxable_amount, pu.igst_amount, pu.cgst_amount, pu.sgst_amount, pu.no_itc')
            ->orderByRaw('coalesce(pu.supplier_invoice_date, pu.purchase_date)')
            ->limit(20000)
            ->get();
    }

    /**
     * @param  list<string>  $gstins
     * @return array<string, true> supplier GSTIN | document key, over every uploaded statement
     */
    private function keysInAnyStatement(GstScope $scope, array $gstins): array
    {
        if ($gstins === []) {
            return [];
        }
        $keys = [];
        $rows = DB::table('gstr2b_entries')->whereIn('store_id', $scope->storeIds)->whereIn('supplier_gstin', $gstins)->where('doc_type', 'I')->get(['supplier_gstin', 'doc_key']);
        foreach ($rows as $row) {
            $keys[$row->supplier_gstin.'|'.$row->doc_key] = true;
        }

        return $keys;
    }

    /**
     * Supplier bills with GST that are still unpaid WARN_DAYS or more after the bill date.
     *
     * @return list<array<string, mixed>>
     */
    private function unpaid(GstScope $scope): array
    {
        $today = BusinessTime::local(now())->format('Y-m-d');

        $rows = DB::table('purchases as pu')
            ->join('suppliers as su', 'su.id', '=', 'pu.supplier_id')
            ->whereIn('pu.store_id', $scope->storeIds)
            ->where('pu.status', 'posted')
            ->where('pu.no_itc', false)
            ->whereRaw("coalesce(su.gstin, '') <> ''")
            ->whereRaw('pu.grand_total > pu.paid_amount + pu.returned_amount')
            ->whereRaw('(pu.igst_amount + pu.cgst_amount + pu.sgst_amount) > 0')
            ->whereRaw('?::date - coalesce(pu.supplier_invoice_date, pu.purchase_date) >= ?', [$today, self::WARN_DAYS])
            ->selectRaw("pu.id, pu.number, su.name as supplier, coalesce(pu.supplier_invoice_no, '') as invoice_no, coalesce(pu.supplier_invoice_date, pu.purchase_date)::text as doc_date")
            ->selectRaw('?::date - coalesce(pu.supplier_invoice_date, pu.purchase_date) as days', [$today])
            ->selectRaw('pu.grand_total, pu.grand_total - pu.paid_amount - pu.returned_amount as unpaid')
            ->selectRaw('round((pu.igst_amount + pu.cgst_amount + pu.sgst_amount) * (pu.grand_total - pu.paid_amount - pu.returned_amount) / pu.grand_total, 2) as credit_at_risk')
            ->orderByDesc('days')
            ->limit(200)
            ->get();

        return array_values($rows->map(fn (stdClass $r) => [
            'purchase_id' => $r->id,
            'number' => $r->number,
            'supplier' => $r->supplier,
            'invoice_no' => $r->invoice_no,
            'date' => $r->doc_date,
            'days' => (int) $r->days,
            'overdue' => (int) $r->days > self::LIMIT_DAYS,
            'unpaid' => (string) $r->unpaid,
            'credit_at_risk' => (string) $r->credit_at_risk,
        ])->all());
    }
}
