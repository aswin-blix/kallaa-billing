<?php

namespace App\Support\Gst;

use App\Models\Einvoice;
use App\Models\SyncFailure;
use Illuminate\Support\Facades\DB;

/**
 * Things to put right before filing: each issue says what is wrong, how many times and a few
 * examples. "error" will make the portal reject the return or report wrong tax; "warn" should be
 * looked at.
 */
class GstIssues
{
    /**
     * @param  array<string, mixed>  $g1  from Gstr1Builder::build()
     * @return list<array{level: string, code: string, message: string, count: int, examples: list<string>, fix: string|null}>
     */
    public function find(GstScope $scope, GstPeriod $period, array $g1): array
    {
        $issues = [];
        $store = $scope->store;
        $digits = $store->gst_turnover_above_5cr ? 6 : 4;

        if (! Gstin::isValid($store->gstin)) {
            $issues[] = self::issue('error', 'store_gstin', 'The store\'s GSTIN does not pass the GST check. Ask Kallaa support to correct it.', 1, [(string) $store->gstin]);
        }
        if ($scope->hiddenStores > 0) {
            $issues[] = self::issue('error', 'hidden_stores', 'This GSTIN also covers stores you cannot open. The owner must prepare the return so every store is included.', $scope->hiddenStores);
        }
        if (! $period->isOver()) {
            $issues[] = self::issue('warn', 'period_open', 'This period has not ended yet. The figures will change as bills are made.', 1);
        }

        // Products sold without an HSN code, or with one that is too short.
        $missing = [];
        $short = [];
        foreach ([...$g1['hsn_b2b'], ...$g1['hsn_b2c']] as $row) {
            if ($row['hsn'] === '') {
                $missing[] = $row;
            } elseif (! preg_match('/^[0-9]{'.$digits.',8}$/', $row['hsn'])) {
                $short[$row['hsn']] = true;
            }
        }
        if ($missing !== []) {
            $names = DB::table('sale_items as i')
                ->join('sales as s', 's.id', '=', 'i.sale_id')
                ->whereRaw("coalesce(i.hsn, '') = ''")
                ->tap(fn ($q) => Gstr1Builder::invoicesIn($q, $scope, $period))
                ->selectRaw('i.name, count(*) as lines')
                ->groupBy('i.name')
                ->orderByDesc('lines')
                ->limit(200)
                ->pluck('i.name')
                ->map(fn (mixed $name) => is_scalar($name) ? (string) $name : '')
                ->values()
                ->all();
            $issues[] = self::issue('error', 'hsn_missing', 'Products were sold without an HSN code. Add the HSN code under Products; bills already made keep the gap, so type the code on the portal for this period.', count($names), array_slice($names, 0, 8), 'products');
        }
        if ($short !== []) {
            $issues[] = self::issue('error', 'hsn_short', $digits === 6
                ? 'HSN codes must have at least 6 digits when turnover is above ₹5 crore.'
                : 'HSN codes must have at least 4 digits.', count($short), array_slice(array_map('strval', array_keys($short)), 0, 8), 'products');
        }

        // Customer GSTINs that cannot be right.
        $bad = [];
        $own = [];
        foreach ([...$g1['b2b'], ...$g1['cdnr']] as $document) {
            if (! Gstin::isValid($document['gstin'])) {
                $bad[$document['gstin']] = $document['number'];
            } elseif ($document['gstin'] === Gstin::normalise($store->gstin)) {
                $own[] = $document['number'];
            }
        }
        if ($bad !== []) {
            $issues[] = self::issue('error', 'customer_gstin', 'These customers\' GSTINs do not pass the GST check. Correct them under Customers; the bills already made must be fixed on the portal.', count($bad), array_slice(array_map(fn ($g, $n) => "{$g} ({$n})", array_keys($bad), $bad), 0, 8), 'customers');
        }
        if ($own !== []) {
            $issues[] = self::issue('warn', 'own_gstin', 'Bills were made to your own GSTIN.', count($own), array_slice($own, 0, 8));
        }

        foreach ($g1['b2cs'] as $row) {
            if (Num::cmp($row['taxable'], '0', 2) < 0) {
                $issues[] = self::issue('warn', 'negative_b2c', 'Credit notes are more than sales at one GST rate this period, so that rate shows a minus figure. Check with your accountant.', 1, [$row['rate'].'%']);
                break;
            }
        }

        $gaps = 0;
        $series = [];
        foreach ($g1['docs'] as $doc) {
            if ($doc['nature'] === 'invoice' && $doc['cancelled'] > 0) {
                $gaps += $doc['cancelled'];
                $series[] = $doc['series'];
            }
        }
        if ($gaps > 0) {
            $issues[] = self::issue('warn', 'cancelled_numbers', 'Some bill numbers in this period are cancelled or were never used. They are reported as cancelled in the list of documents.', $gaps, array_slice($series, 0, 8));
        }

        $held = SyncFailure::query()->whereIn('store_id', $scope->storeIds)->where('status', 'open')->count();
        if ($held > 0) {
            $issues[] = self::issue('error', 'held_bills', 'Offline bills are waiting under "Offline bills to check". Accept or discard them first, or they will be missing from the return.', $held, [], 'review');
        }

        if ($store->einvoice_enabled) {
            $waiting = Einvoice::query()->whereIn('store_id', $scope->storeIds)->whereIn('status', [Einvoice::PENDING, Einvoice::FAILED])
                ->whereBetween('doc_date', [$period->from, $period->to])->pluck('doc_number')->all();
            if ($waiting !== []) {
                $issues[] = self::issue('error', 'einvoice_waiting', 'Bills or credit notes to GST customers have no IRN yet. Send them from E-invoices; a B2B invoice without an IRN is not a valid invoice.', count($waiting), array_values(array_slice(array_map('strval', $waiting), 0, 8)), 'einvoices');
            }
            $issues[] = self::issue('warn', 'einvoice_autofill', 'The GST portal fills the B2B bills and credit notes that have an IRN into your GSTR-1 by itself. Check them there; upload the file only for the rest, or replace them knowingly.', 1);
        }

        if ($store->state_code === null || $store->state_code === '') {
            $issues[] = self::issue('error', 'store_state', 'The store has no state code. Ask Kallaa support to add it.', 1);
        }

        return $issues;
    }

    /**
     * @param  list<string>  $examples
     * @return array{level: string, code: string, message: string, count: int, examples: list<string>, fix: string|null}
     */
    private static function issue(string $level, string $code, string $message, int $count, array $examples = [], ?string $fix = null): array
    {
        return ['level' => $level, 'code' => $code, 'message' => $message, 'count' => $count, 'examples' => $examples, 'fix' => $fix];
    }
}
