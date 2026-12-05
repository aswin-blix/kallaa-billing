<?php

namespace App\Support\Stock;

use App\Models\Product;
use App\Models\StockMovement;
use App\Support\Money\Price;
use Illuminate\Support\Facades\DB;

/**
 * Reading batch stock (Phase 12E). Only StockLedger changes it.
 *
 * First expiry first: the "no batch" row (stock of unknown age, from before batches were recorded)
 * goes first, then batches that have not expired on the day, nearest expiry first. A batch is good
 * through its expiry date.
 */
final class Batches
{
    /** Batch numbers are kept trimmed and in capitals, so "ab12 " and "AB12" are one batch. */
    public static function normalise(?string $batchNo): ?string
    {
        $batchNo = $batchNo === null ? '' : mb_strtoupper(trim($batchNo));

        return $batchNo === '' ? null : mb_substr($batchNo, 0, 30);
    }

    /**
     * Batches of a product in a store that can be sold on this day, in the order they are used.
     *
     * @return list<object{id: string, batch_no: string|null, expiry_date: string|null, mrp: string|null, qty: string}>
     */
    public static function fefoRows(string $storeId, string $productId, string $date): array
    {
        /** @var list<object{id: string, batch_no: string|null, expiry_date: string|null, mrp: string|null, qty: string}> */
        return DB::select(
            'SELECT id, batch_no, expiry_date, mrp, qty FROM stock_batches
             WHERE store_id = ? AND product_id = ? AND qty > 0 AND (expiry_date IS NULL OR expiry_date >= ?)
             ORDER BY (batch_no IS NOT NULL), expiry_date NULLS LAST, created_at, id',
            [$storeId, $productId, $date],
        );
    }

    /** @return numeric-string stock of a product in a store whose batches expired before this day */
    public static function expiredQty(string $storeId, string $productId, string $date): string
    {
        $row = DB::selectOne(
            'SELECT coalesce(sum(qty), 0) AS qty FROM stock_batches WHERE store_id = ? AND product_id = ? AND qty > 0 AND expiry_date < ?',
            [$storeId, $productId, $date],
        );

        return StockLedger::dec($row->qty ?? '0', 3);
    }

    /**
     * The lowest MRP among the batches that would cover this quantity, after `$skip` already taken
     * (an earlier line of the same bill), going first expiry first. Null when none has an MRP.
     * Shops may not sell above the MRP printed on the pack, and an older batch can carry a lower one.
     *
     * @param  list<object{qty: string, mrp: string|null}>  $rows  from fefoRows()
     * @return numeric-string|null
     */
    public static function coverMrp(array $rows, string $skip, string $qty): ?string
    {
        $from = StockLedger::dec($skip, 3);
        $to = bcadd($from, StockLedger::dec($qty, 3), 3);
        $at = '0';
        $mrp = null;
        foreach ($rows as $row) {
            $end = bcadd($at, StockLedger::dec($row->qty, 3), 3);
            $rowMrp = $row->mrp === null ? null : Price::show($row->mrp);
            if (bccomp($end, $from, 3) > 0 && bccomp($at, $to, 3) < 0 && $rowMrp !== null
                && ($mrp === null || Price::compare($rowMrp, $mrp) < 0)) {
                $mrp = $rowMrp;
            }
            $at = $end;
            if (bccomp($at, $to, 3) >= 0) {
                break;
            }
        }

        return $mrp;
    }

    /**
     * The lowest MRP of the batches these movements came from, and that batch's number.
     *
     * @param  iterable<StockMovement>  $movements
     * @return array{mrp: numeric-string, batch_no: string|null}|null
     */
    public static function lowestMrp(iterable $movements): ?array
    {
        $ids = [];
        foreach ($movements as $m) {
            if ($m->batch_id !== null) {
                $ids[] = $m->batch_id;
            }
        }
        if ($ids === []) {
            return null;
        }
        $row = DB::selectOne(
            'SELECT mrp, batch_no FROM stock_batches WHERE id = ANY (?::uuid[]) AND mrp IS NOT NULL ORDER BY mrp, batch_no LIMIT 1',
            ['{'.implode(',', array_unique($ids)).'}'],
        );

        return $row === null ? null : ['mrp' => Price::show($row->mrp), 'batch_no' => $row->batch_no];
    }

    /**
     * The ids of the batch-tracked products among these.
     *
     * @param  iterable<Product>  $products
     * @return list<string>
     */
    public static function trackedIds(iterable $products): array
    {
        $ids = [];
        foreach ($products as $product) {
            if ($product->track_batches) {
                $ids[] = $product->id;
            }
        }

        return $ids;
    }

    /**
     * For stock counts, write-offs and transfers: every batch row of these products in the store that
     * holds stock, expired ones too, "no batch" first and then by expiry. The "no batch" row is listed
     * when it is not zero (it may be below zero).
     *
     * @param  list<string>  $productIds
     * @return array<string, list<array{id: string, batch_no: string|null, expiry_date: string|null, mrp: string|null, qty: string}>>
     */
    public static function onHand(string $storeId, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $rows = DB::select(
            'SELECT b.id, b.product_id, b.batch_no, b.expiry_date, b.mrp, b.qty FROM stock_batches b
             JOIN products p ON p.id = b.product_id AND p.track_batches
             WHERE b.store_id = ? AND b.product_id = ANY (?::uuid[]) AND (b.qty > 0 OR (b.batch_no IS NULL AND b.qty <> 0))
             ORDER BY b.product_id, (b.batch_no IS NOT NULL), b.expiry_date NULLS LAST, b.created_at, b.id',
            [$storeId, '{'.implode(',', array_unique($productIds)).'}'],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->product_id][] = [
                'id' => (string) $r->id,
                'batch_no' => $r->batch_no,
                'expiry_date' => $r->expiry_date,
                'mrp' => $r->mrp === null ? null : Price::show($r->mrp),
                'qty' => StockLedger::dec($r->qty, 3),
            ];
        }

        return $out;
    }

    /**
     * For the counter: each product's batches that can be sold on this day, in the order they are
     * used, with what the screen shows (resources/js/lib/batches.ts).
     *
     * @param  list<string>|null  $productIds  only batch-tracked products need be given; null = every product of the store
     * @return array<string, list<array{batch_no: string|null, expiry_date: string|null, mrp: string|null, qty: string}>>
     */
    public static function forProducts(string $storeId, ?array $productIds, string $date): array
    {
        if ($productIds === []) {
            return [];
        }
        $rows = DB::select(
            'SELECT b.product_id, b.batch_no, b.expiry_date, b.mrp, b.qty FROM stock_batches b
             JOIN products p ON p.id = b.product_id AND p.track_batches
             WHERE b.store_id = ? AND (?::uuid[] IS NULL OR b.product_id = ANY (?::uuid[])) AND b.qty > 0 AND (b.expiry_date IS NULL OR b.expiry_date >= ?)
             ORDER BY b.product_id, (b.batch_no IS NOT NULL), b.expiry_date NULLS LAST, b.created_at, b.id',
            [$storeId, $ids = $productIds === null ? null : '{'.implode(',', array_unique($productIds)).'}', $ids, $date],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->product_id][] = [
                'batch_no' => $r->batch_no,
                'expiry_date' => $r->expiry_date,
                'mrp' => $r->mrp === null ? null : Price::show($r->mrp),
                'qty' => StockLedger::dec($r->qty, 3),
            ];
        }

        return $out;
    }
}
