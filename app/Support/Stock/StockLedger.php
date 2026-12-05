<?php

namespace App\Support\Stock;

use App\Models\Product;
use App\Models\StockMovement;
use App\Support\Money\Price;
use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The only way stock changes. Each call writes immutable stock_movements rows and updates the
 * product_stocks cache (quantity + weighted average cost) under a row lock.
 *
 * Weighted average cost:
 *  - stock in at cost c:   avg = (qty × avg + in × c) / (qty + in); if stock was zero or negative, avg = c
 *  - stock out:            leaves avg unchanged (goes out at the current average)
 *  - reversal of an in:    removes the original cost: avg = (qty × avg − out × c) / (qty − out)
 *
 * Batches (Phase 12E, products with track_batches): stock is also kept per batch in stock_batches,
 * and every movement names its batch. One call can then write several movements, one per batch:
 *  - 'batch_id' given:  exactly that batch, in or out (a write-off of expired goods, a reversal).
 *  - 'batch' given:     that batch number; coming in, it is created on first use.
 *  - neither, coming in: the "no batch" row.
 *  - neither, going out: first expiry first. The "no batch" row goes first (stock of unknown age,
 *    from before batches were recorded), then batches that have not expired on the movement's date,
 *    nearest expiry first. Expired batches are never picked by themselves. A shortfall may go below
 *    zero only on the "no batch" row, and only if negative stock is allowed.
 * Cost stays the weighted average per product; a batch carries quantity, expiry and MRP.
 * The database checks that a product's batches add up to its stock (stock_batches_total).
 *
 * Callers must wrap it in a transaction together with the source document.
 *
 * @phpstan-type BatchSpec array{batch_no: string|null, expiry_date?: string|null, mrp?: string|null}
 * @phpstan-type Movement array{
 *     type: string,
 *     qty: string,
 *     unit_cost?: string|null,
 *     reverses_cost?: bool,
 *     allow_negative?: bool,
 *     batch_id?: string|null,
 *     batch?: BatchSpec|null,
 *     batch_no?: string|null,
 *     expiry_date?: string|null,
 *     source_type?: string|null,
 *     source_id?: string|null,
 *     source_line_id?: string|null,
 *     reference?: string|null,
 *     note?: string|null,
 *     created_by?: int|null,
 *     moved_at?: DateTimeInterface|string|null,
 * }
 */
class StockLedger
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * Lock the stock rows of these products (creating missing ones) in one fixed order, before any
     * move() in the same transaction. Two documents touching the same products then always wait for
     * each other instead of deadlocking, and a count can read a product's stock knowing nobody else
     * is changing it. Call it at the start of the transaction, with every product the document moves.
     * A product's batches are only changed while its stock row is locked, so this covers them too.
     *
     * @param  iterable<string>  $productIds
     */
    public function lock(iterable $productIds): void
    {
        if (DB::transactionLevel() === 0) {
            throw new InvalidArgumentException('StockLedger::lock() must run inside a database transaction.');
        }

        $ids = array_values(array_unique(array_map('strval', is_array($productIds) ? $productIds : iterator_to_array($productIds, false))));
        if ($ids === []) {
            return;
        }
        sort($ids, SORT_STRING);

        $accountId = $this->context->requireAccountId();
        $storeId = $this->context->requireCurrentStoreId();

        foreach ($ids as $id) {
            DB::insert(
                'INSERT INTO product_stocks (account_id, store_id, product_id, qty, avg_cost, created_at, updated_at) VALUES (?, ?, ?, 0, 0, now(), now()) ON CONFLICT (store_id, product_id) DO NOTHING',
                [$accountId, $storeId, $id],
            );
        }

        DB::select(
            'SELECT product_id FROM product_stocks WHERE store_id = ? AND product_id = ANY (?::uuid[]) ORDER BY product_id FOR UPDATE',
            [$storeId, '{'.implode(',', $ids).'}'],
        );
    }

    /**
     * Move stock and return the movement written (for a batch-tracked product split over several
     * batches, the last one; use moveAll() to get each).
     *
     * @param  Movement  $movement
     */
    public function move(Product $product, array $movement): StockMovement
    {
        $all = $this->moveAll($product, $movement);

        return $all[count($all) - 1];
    }

    /**
     * Move stock and return every movement written: one, or one per batch.
     *
     * @param  Movement  $movement
     * @return non-empty-list<StockMovement>
     */
    public function moveAll(Product $product, array $movement): array
    {
        if (! in_array($movement['type'], StockMovement::TYPES, true)) {
            throw new InvalidArgumentException("Unknown stock movement type {$movement['type']}.");
        }

        $qty = self::dec($movement['qty'], 3);
        if (bccomp($qty, '0', 3) === 0) {
            throw new InvalidArgumentException('Stock movement quantity cannot be zero.');
        }

        if (DB::transactionLevel() === 0) {
            throw new InvalidArgumentException('StockLedger::move() must run inside a database transaction.');
        }

        $accountId = $this->context->requireAccountId();
        $storeId = $this->context->requireCurrentStoreId();

        DB::insert(
            'INSERT INTO product_stocks (account_id, store_id, product_id, qty, avg_cost, created_at, updated_at) VALUES (?, ?, ?, 0, 0, now(), now()) ON CONFLICT (store_id, product_id) DO NOTHING',
            [$accountId, $storeId, $product->id],
        );
        DB::selectOne('SELECT 1 FROM product_stocks WHERE store_id = ? AND product_id = ? FOR UPDATE', [$storeId, $product->id]);

        $movedAt = $movement['moved_at'] ?? now();
        $allowNegative = (bool) ($movement['allow_negative'] ?? $product->allow_negative_stock);

        if (! $product->track_batches) {
            $oldQty = $this->stockQty($storeId, $product->id);
            if (bccomp($qty, '0', 3) < 0 && ! $allowNegative && bccomp(bcadd($oldQty, $qty, 3), '0', 3) < 0) {
                throw new InsufficientStock($product->name, $oldQty);
            }

            return [$this->write($product, $storeId, $movement, $qty, $movedAt, null)];
        }

        $movements = [];
        foreach ($this->slices($product, $accountId, $storeId, $movement, $qty, $movedAt, $allowNegative) as [$batch, $sliceQty]) {
            DB::update('UPDATE stock_batches SET qty = qty + ?, updated_at = now() WHERE id = ?', [$sliceQty, $batch->id]);
            $movements[] = $this->write($product, $storeId, $movement, $sliceQty, $movedAt, $batch);
        }

        return $movements;
    }

    /**
     * Which batches a batch-tracked product's movement goes to, and how much each.
     *
     * @param  Movement  $movement
     * @param  numeric-string  $qty
     * @return non-empty-list<array{0: object{id: string, batch_no: string|null, expiry_date: string|null, qty: string}, 1: numeric-string}>
     */
    private function slices(Product $product, string $accountId, string $storeId, array $movement, string $qty, DateTimeInterface|string $movedAt, bool $allowNegative): array
    {
        $isIn = bccomp($qty, '0', 3) > 0;

        if (! empty($movement['batch_id'])) {
            $batch = DB::selectOne(
                'SELECT id, batch_no, expiry_date, qty FROM stock_batches WHERE id = ? AND store_id = ? AND product_id = ?',
                [$movement['batch_id'], $storeId, $product->id],
            );
            if ($batch === null) {
                throw new InvalidArgumentException('That batch belongs to another product or store.');
            }
            $this->guardOut($product, $batch, $qty, $allowNegative);

            return [[$batch, $qty]];
        }

        $spec = $movement['batch'] ?? null;
        $batchNo = Batches::normalise($spec['batch_no'] ?? null);

        if ($batchNo !== null) {
            $batch = $isIn
                ? $this->batchFor($product, $accountId, $storeId, $batchNo, $spec['expiry_date'] ?? null, $spec['mrp'] ?? null)
                : DB::selectOne('SELECT id, batch_no, expiry_date, qty FROM stock_batches WHERE store_id = ? AND product_id = ? AND batch_no = ?', [$storeId, $product->id, $batchNo]);
            if ($batch === null) {
                throw new InsufficientStock($product->name.' ('.__('Batch').' '.$batchNo.')', '0');
            }
            $this->guardOut($product, $batch, $qty, $allowNegative);

            return [[$batch, $qty]];
        }

        if ($isIn) {
            return [[$this->noBatchRow($product, $accountId, $storeId), $qty]];
        }

        // Going out with no batch named: first expiry first.
        $date = Carbon::parse($movedAt)->toDateString();
        $need = bcmul($qty, '-1', 3);
        $slices = [];
        foreach (Batches::fefoRows($storeId, $product->id, $date) as $batch) {
            if (bccomp($need, '0', 3) <= 0) {
                break;
            }
            $have = self::dec($batch->qty, 3);
            $take = bccomp($have, $need, 3) < 0 ? $have : $need;
            $slices[] = [$batch, bcmul($take, '-1', 3)];
            $need = bcsub($need, $take, 3);
        }

        if (bccomp($need, '0', 3) > 0) {
            if (! $allowNegative) {
                $available = bcsub(bcmul($qty, '-1', 3), $need, 3);
                $expired = Batches::expiredQty($storeId, $product->id, $date);
                throw new InsufficientStock($product->name, $available, $expired);
            }
            $noBatch = $this->noBatchRow($product, $accountId, $storeId);
            // Join a slice already taken from the "no batch" row, so one movement covers it.
            foreach ($slices as $i => [$batch, $taken]) {
                if ($batch->id === $noBatch->id) {
                    $slices[$i][1] = bcsub($taken, $need, 3);
                    $need = '0';
                }
            }
            if (bccomp($need, '0', 3) > 0) {
                $slices[] = [$noBatch, bcmul($need, '-1', 3)];
            }
        }

        /** @var non-empty-list<array{0: object{id: string, batch_no: string|null, expiry_date: string|null, qty: string}, 1: numeric-string}> $slices */
        return $slices;
    }

    /**
     * A named batch never goes below zero; the "no batch" row may, if negative stock is allowed.
     *
     * @param  object{id: string, batch_no: string|null, expiry_date: string|null, qty: string}  $batch
     * @param  numeric-string  $qty
     */
    private function guardOut(Product $product, object $batch, string $qty, bool $allowNegative): void
    {
        if (bccomp($qty, '0', 3) >= 0 || bccomp(bcadd(self::dec($batch->qty, 3), $qty, 3), '0', 3) >= 0) {
            return;
        }
        if ($batch->batch_no === null && $allowNegative) {
            return;
        }
        $name = $batch->batch_no === null ? $product->name : $product->name.' ('.__('Batch').' '.$batch->batch_no.')';

        throw new InsufficientStock($name, self::dec($batch->qty, 3));
    }

    /**
     * The batch with this number, created on first use. The same number with another expiry date is
     * refused: it is almost always a typing mistake, and two expiries for one batch would make
     * first-expiry-first wrong. A missing expiry or MRP is filled in from later stock.
     *
     * @return object{id: string, batch_no: string|null, expiry_date: string|null, qty: string}
     */
    private function batchFor(Product $product, string $accountId, string $storeId, string $batchNo, ?string $expiry, ?string $mrp): object
    {
        $expiry = $expiry === null || $expiry === '' ? null : Carbon::parse($expiry)->toDateString();
        $mrp = $mrp === null || $mrp === '' ? null : Price::of($mrp);

        DB::insert(
            'INSERT INTO stock_batches (id, account_id, store_id, product_id, batch_no, expiry_date, mrp, qty, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, now(), now()) ON CONFLICT ON CONSTRAINT stock_batches_unique DO NOTHING',
            [(string) Str::uuid7(), $accountId, $storeId, $product->id, $batchNo, $expiry, $mrp],
        );

        /** @var object{id: string, batch_no: string|null, expiry_date: string|null, mrp: string|null, qty: string} $batch */
        $batch = DB::selectOne('SELECT id, batch_no, expiry_date, mrp, qty FROM stock_batches WHERE store_id = ? AND product_id = ? AND batch_no = ?', [$storeId, $product->id, $batchNo]);

        if ($expiry !== null && $batch->expiry_date !== null && $batch->expiry_date !== $expiry) {
            throw ValidationException::withMessages(['items' => __('Batch :batch of :product already has expiry :expiry. Check the expiry date, or correct the batch under Stock > Expiry.', [
                'batch' => $batchNo,
                'product' => $product->name,
                'expiry' => Carbon::parse($batch->expiry_date)->format('d-m-Y'),
            ])]);
        }
        if (($expiry !== null && $batch->expiry_date === null) || ($mrp !== null && $batch->mrp === null)) {
            DB::update(
                'UPDATE stock_batches SET expiry_date = coalesce(expiry_date, ?), mrp = coalesce(mrp, ?), updated_at = now() WHERE id = ?',
                [$expiry, $mrp, $batch->id],
            );
        }

        return (object) ['id' => $batch->id, 'batch_no' => $batch->batch_no, 'expiry_date' => $batch->expiry_date ?? $expiry, 'qty' => $batch->qty];
    }

    /** @return object{id: string, batch_no: string|null, expiry_date: string|null, qty: string} */
    private function noBatchRow(Product $product, string $accountId, string $storeId): object
    {
        DB::insert(
            'INSERT INTO stock_batches (id, account_id, store_id, product_id, batch_no, qty, created_at, updated_at)
             VALUES (?, ?, ?, ?, NULL, 0, now(), now()) ON CONFLICT ON CONSTRAINT stock_batches_unique DO NOTHING',
            [(string) Str::uuid7(), $accountId, $storeId, $product->id],
        );

        /** @var object{id: string, batch_no: string|null, expiry_date: string|null, qty: string} */
        return DB::selectOne('SELECT id, batch_no, expiry_date, qty FROM stock_batches WHERE store_id = ? AND product_id = ? AND batch_no IS NULL', [$storeId, $product->id]);
    }

    /** @return numeric-string */
    private function stockQty(string $storeId, string $productId): string
    {
        /** @var object{qty: string} $row */
        $row = DB::selectOne('SELECT qty FROM product_stocks WHERE store_id = ? AND product_id = ?', [$storeId, $productId]);

        return self::dec($row->qty, 3);
    }

    /**
     * Write one movement and update the product's stock row (already locked).
     *
     * @param  Movement  $movement
     * @param  numeric-string  $qty
     * @param  object{id: string, batch_no: string|null, expiry_date: string|null, qty: string}|null  $batch
     */
    private function write(Product $product, string $storeId, array $movement, string $qty, DateTimeInterface|string $movedAt, ?object $batch): StockMovement
    {
        /** @var object{qty: string, avg_cost: string} $row */
        $row = DB::selectOne('SELECT qty, avg_cost FROM product_stocks WHERE store_id = ? AND product_id = ?', [$storeId, $product->id]);
        $oldQty = self::dec($row->qty, 3);
        $oldAvg = self::dec($row->avg_cost, 4);
        $newQty = bcadd($oldQty, $qty, 3);

        $cost = isset($movement['unit_cost']) ? self::dec($movement['unit_cost'], 4) : $oldAvg;
        $isIn = bccomp($qty, '0', 3) > 0;

        if ($isIn) {
            $newAvg = bccomp($oldQty, '0', 3) <= 0
                ? $cost
                : bcround(bcdiv(bcadd(bcmul($oldQty, $oldAvg, 8), bcmul($qty, $cost, 8), 8), $newQty, 8), 4);
        } elseif (($movement['reverses_cost'] ?? false) && bccomp($newQty, '0', 3) > 0) {
            $candidate = bcround(bcdiv(bcadd(bcmul($oldQty, $oldAvg, 8), bcmul($qty, $cost, 8), 8), $newQty, 8), 4);
            $newAvg = bccomp($candidate, '0', 4) > 0 ? $candidate : $oldAvg;
        } else {
            $newAvg = $oldAvg;
        }

        DB::update(
            'UPDATE product_stocks SET qty = ?, avg_cost = ?, last_moved_at = ?, updated_at = now() WHERE store_id = ? AND product_id = ?',
            [$newQty, $newAvg, $movedAt, $storeId, $product->id],
        );

        return StockMovement::query()->create([
            'store_id' => $storeId,
            'product_id' => $product->id,
            'type' => $movement['type'],
            'qty' => $qty,
            'unit_cost' => $cost,
            'value' => bcround(bcmul($qty, $cost, 6), 2),
            'qty_after' => $newQty,
            'avg_cost_after' => $newAvg,
            'batch_id' => $batch?->id,
            'batch_no' => $batch !== null ? $batch->batch_no : ($movement['batch_no'] ?? null),
            'expiry_date' => $batch !== null ? $batch->expiry_date : ($movement['expiry_date'] ?? null),
            'source_type' => $movement['source_type'] ?? null,
            'source_id' => $movement['source_id'] ?? null,
            'source_line_id' => $movement['source_line_id'] ?? null,
            'reference' => $movement['reference'] ?? null,
            'note' => $movement['note'] ?? null,
            'created_by' => $movement['created_by'] ?? null,
            'moved_at' => $movedAt,
        ]);
    }

    /**
     * Normalise any numeric input to a bcmath string with the given scale.
     *
     * @return numeric-string
     */
    public static function dec(string|int|float|null $value, int $scale): string
    {
        if ($value === null || $value === '') {
            return bcadd('0', '0', $scale);
        }

        // A float is read as its shortest decimal form (1.00499 stays 1.00499) and rounded once; the old
        // number_format() step rounded it to scale + 2 first, so 1.00499 became 1.0050 and then 1.01.
        // Same reading as dec() in resources/js/lib/decimal.ts.
        $string = is_float($value) ? self::floatText($value) : (string) $value;
        if (! is_numeric($string)) {
            throw new InvalidArgumentException("Not a number: {$string}");
        }

        return bcround($string, $scale);
    }

    private static function floatText(float $value): string
    {
        if (! is_finite($value)) {
            return 'NAN';
        }
        $text = (string) $value;

        return stripos($text, 'E') === false ? $text : rtrim(rtrim(sprintf('%.20F', $value), '0'), '.');
    }
}
