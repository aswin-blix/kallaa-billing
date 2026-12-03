<?php

namespace App\Support\Stock;

use App\Models\Product;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Switching batch and expiry tracking on or off for a product (Phase 12E). The switch is on the
 * product, so it covers every store of the account.
 *
 *  - On:  in each store, the stock that has no batch yet goes to the "no batch" row (it is sold first),
 *         so the batches add up to the stock straight away.
 *  - Off: only when no store has stock left in a named batch; otherwise expiry dates would be lost.
 *
 * Runs inside the transaction that saves the product, with each store's stock row locked.
 */
final class BatchTracking
{
    public function __construct(private readonly TenantContext $context) {}

    public function change(Product $product, bool $before, bool $after): void
    {
        if ($before === $after) {
            return;
        }
        $accountId = $this->context->requireAccountId();

        // Every store of the account: stock rows are store-scoped, the product is not.
        $this->context->runAsSystem(function () use ($product, $accountId, $after): void {
            $stocks = DB::select(
                'SELECT store_id, qty FROM product_stocks WHERE account_id = ? AND product_id = ? ORDER BY store_id FOR UPDATE',
                [$accountId, $product->id],
            );

            if (! $after) {
                $left = DB::selectOne(
                    'SELECT 1 AS x FROM stock_batches WHERE account_id = ? AND product_id = ? AND batch_no IS NOT NULL AND qty <> 0 LIMIT 1',
                    [$accountId, $product->id],
                );
                if ($left !== null) {
                    throw ValidationException::withMessages(['track_batches' => __('Some batches of this product still have stock. Sell them, write them off, or count them to zero before switching batches off.')]);
                }

                return;
            }

            foreach ($stocks as $stock) {
                $named = DB::selectOne(
                    'SELECT coalesce(sum(qty), 0) AS qty FROM stock_batches WHERE store_id = ? AND product_id = ? AND batch_no IS NOT NULL',
                    [$stock->store_id, $product->id],
                );
                $rest = bcsub(StockLedger::dec($stock->qty, 3), StockLedger::dec($named->qty ?? '0', 3), 3);
                DB::insert(
                    'INSERT INTO stock_batches (id, account_id, store_id, product_id, batch_no, qty, created_at, updated_at)
                     VALUES (?, ?, ?, ?, NULL, ?, now(), now())
                     ON CONFLICT ON CONSTRAINT stock_batches_unique DO UPDATE SET qty = EXCLUDED.qty, updated_at = now()',
                    [(string) Str::uuid7(), $accountId, $stock->store_id, $product->id, $rest],
                );
            }
        });
    }
}
