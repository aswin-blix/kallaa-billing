<?php

namespace App\Support\Stock;

use App\Models\Product;
use App\Models\StockMovement;
use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only way stock changes. Each call writes one immutable stock_movements row
 * and updates the product_stocks cache (quantity + weighted average cost) under a row lock.
 *
 * Weighted average cost:
 *  - stock in at cost c:   avg = (qty × avg + in × c) / (qty + in); if stock was zero or negative, avg = c
 *  - stock out:            leaves avg unchanged (goes out at the current average)
 *  - reversal of an in:    removes the original cost: avg = (qty × avg − out × c) / (qty − out)
 *
 * Callers must wrap it in a transaction together with the source document.
 */
class StockLedger
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * Lock the stock rows of these products (creating missing ones) in one fixed order, before any
     * move() in the same transaction. Two documents touching the same products then always wait for
     * each other instead of deadlocking, and a count can read a product's stock knowing nobody else
     * is changing it. Call it at the start of the transaction, with every product the document moves.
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
     * @param  array{
     *     type: string,
     *     qty: string,
     *     unit_cost?: string|null,
     *     reverses_cost?: bool,
     *     allow_negative?: bool,
     *     batch_no?: string|null,
     *     expiry_date?: string|null,
     *     source_type?: string|null,
     *     source_id?: string|null,
     *     reference?: string|null,
     *     note?: string|null,
     *     created_by?: int|null,
     *     moved_at?: DateTimeInterface|string|null,
     * }  $movement
     */
    public function move(Product $product, array $movement): StockMovement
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

        /** @var object{qty: string, avg_cost: string} $row */
        $row = DB::selectOne('SELECT qty, avg_cost FROM product_stocks WHERE store_id = ? AND product_id = ? FOR UPDATE', [$storeId, $product->id]);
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

        $allowNegative = $movement['allow_negative'] ?? $product->allow_negative_stock;
        if (! $isIn && ! $allowNegative && bccomp($newQty, '0', 3) < 0) {
            throw new InsufficientStock($product->name, $oldQty);
        }

        $movedAt = $movement['moved_at'] ?? now();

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
            'batch_no' => $movement['batch_no'] ?? null,
            'expiry_date' => $movement['expiry_date'] ?? null,
            'source_type' => $movement['source_type'] ?? null,
            'source_id' => $movement['source_id'] ?? null,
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
