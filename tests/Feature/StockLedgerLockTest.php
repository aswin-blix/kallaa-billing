<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Stock\StockLedger;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * StockLedger::lock() takes every stock row of a document in one fixed order, so two documents
 * moving the same products wait for each other instead of deadlocking. (Shown with two real
 * processes when it was added; tests share one connection, so here only its contract is checked.)
 */
class StockLedgerLockTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    public function test_lock_creates_missing_rows_and_keeps_existing_ones(): void
    {
        $this->makeShop();
        $this->shopUser(User::ROLE_MANAGER);
        $new = $this->stockedProduct(['name' => 'New'], '0');
        $old = $this->stockedProduct(['name' => 'Old'], '5');
        $ledger = app(StockLedger::class);

        $this->inShop($this->shop, function () use ($ledger, $new, $old) {
            $this->assertSame(0, DB::table('product_stocks')->where('product_id', $new->id)->count());

            DB::transaction(fn () => $ledger->lock([$old->id, $new->id, $old->id]));
            $this->assertSame(1, DB::table('product_stocks')->where('product_id', $new->id)->count());
            $this->assertSame('5.000', DB::table('product_stocks')->where('product_id', $old->id)->value('qty'));

            DB::transaction(fn () => $ledger->lock([])); // nothing to do
        });
    }
}
