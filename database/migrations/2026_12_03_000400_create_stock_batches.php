<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12E: batch and expiry (medical stores).
 *
 *  - products.track_batches: this product's stock is kept per batch (goods with stock only).
 *  - stock_batches: per store, product and batch number: expiry date, MRP and quantity. One row per
 *    product and store has batch_no NULL ("no batch"): stock from before batches were recorded, or
 *    that came in without a batch. Only that row may go below zero.
 *  - stock_movements.batch_id: the batch each movement moved; source_line_id: the document line.
 *  - stock_transfer_batches: which batches a transfer carries, readable by both stores, so the
 *    receiving store gets the same batch numbers and expiry dates.
 *  - stock_adjustment_items.batch_id: a count or wastage line for one batch (expired goods).
 *
 * Kept by the database, not by application code:
 *  - stock_movements_batch_required: a movement of a batch-tracked product must name its batch.
 *  - stock_batches_total (deferred, checked at commit): for a batch-tracked product, the batches of a
 *    store add up to that store's stock (product_stocks.qty).
 *
 * Cost stays the weighted average per product (StockLedger); batches carry quantity, expiry and MRP.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('track_batches')->default(false);
        });
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_batches_check CHECK (NOT track_batches OR track_stock)');

        Schema::create('stock_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('product_id');
            $table->string('batch_no', 30)->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('mrp', 12, 2)->nullable();
            $table->decimal('qty', 14, 3)->default(0);
            $table->timestampsTz();

            $table->unique(['account_id', 'id']);
            $table->index(['store_id', 'product_id', 'expiry_date']);
            $table->index(['store_id', 'expiry_date']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'product_id'])->references(['account_id', 'id'])->on('products')->restrictOnDelete();
        });
        // One row per batch number (and one "no batch" row) per product and store.
        DB::statement('ALTER TABLE stock_batches ADD CONSTRAINT stock_batches_unique UNIQUE NULLS NOT DISTINCT (store_id, product_id, batch_no)');
        DB::statement("ALTER TABLE stock_batches ADD CONSTRAINT stock_batches_check CHECK (
            (batch_no IS NULL AND expiry_date IS NULL AND mrp IS NULL)
            OR (batch_no IS NOT NULL AND btrim(batch_no) <> '' AND qty >= 0)
        )");
        Rls::forStoreTable('stock_batches');

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->uuid('batch_id')->nullable();
            $table->uuid('source_line_id')->nullable();
            $table->foreign(['account_id', 'batch_id'])->references(['account_id', 'id'])->on('stock_batches')->restrictOnDelete();
            $table->index('batch_id');
            $table->index('source_line_id');
        });

        Schema::create('stock_transfer_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('to_store_id');
            $table->uuid('stock_transfer_item_id');
            $table->string('batch_no', 30)->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('mrp', 12, 2)->nullable();
            $table->decimal('qty', 14, 3);
            $table->timestampsTz();

            $table->index('stock_transfer_item_id');
            $table->foreign('stock_transfer_item_id')->references('id')->on('stock_transfer_items')->cascadeOnDelete();
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'to_store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE stock_transfer_batches ADD CONSTRAINT stock_transfer_batches_qty_check CHECK (qty > 0)');
        Rls::forTwoStoreTable('stock_transfer_batches');

        Schema::table('stock_adjustment_items', function (Blueprint $table) {
            $table->uuid('batch_id')->nullable();
            $table->foreign(['account_id', 'batch_id'])->references(['account_id', 'id'])->on('stock_batches')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION stock_movements_batch_required() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.batch_id IS NULL AND EXISTS (SELECT 1 FROM products WHERE id = NEW.product_id AND track_batches) THEN
        RAISE EXCEPTION 'stock movement of a batch-tracked product needs its batch' USING ERRCODE = 'check_violation';
    END IF;
    IF NEW.batch_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM stock_batches WHERE id = NEW.batch_id AND store_id = NEW.store_id AND product_id = NEW.product_id
    ) THEN
        RAISE EXCEPTION 'stock movement batch belongs to another product or store' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER stock_movements_batch_required BEFORE INSERT ON stock_movements
    FOR EACH ROW EXECUTE FUNCTION stock_movements_batch_required();

CREATE OR REPLACE FUNCTION stock_batches_check_total() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    stock numeric;
    batches numeric;
BEGIN
    IF NOT EXISTS (SELECT 1 FROM products WHERE id = NEW.product_id AND track_batches) THEN
        RETURN NULL;
    END IF;
    SELECT coalesce(max(qty), 0) INTO stock FROM product_stocks WHERE store_id = NEW.store_id AND product_id = NEW.product_id;
    SELECT coalesce(sum(qty), 0) INTO batches FROM stock_batches WHERE store_id = NEW.store_id AND product_id = NEW.product_id;
    IF stock <> batches THEN
        RAISE EXCEPTION 'batches (%) do not add up to the stock (%) of product % in store %', batches, stock, NEW.product_id, NEW.store_id
            USING ERRCODE = 'check_violation';
    END IF;
    RETURN NULL;
END;
$$;

CREATE CONSTRAINT TRIGGER stock_batches_total AFTER INSERT OR UPDATE ON stock_batches
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION stock_batches_check_total();
CREATE CONSTRAINT TRIGGER product_stocks_batches_total AFTER INSERT OR UPDATE ON product_stocks
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION stock_batches_check_total();
SQL);

        $app = (string) config('database.connections.pgsql.username');
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $app)) {
            // Batches are a running balance: rows are never removed, only brought to zero.
            DB::statement("REVOKE DELETE, TRUNCATE ON stock_batches FROM {$app}");
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON stock_transfer_batches FROM {$app}");
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS stock_movements_batch_required ON stock_movements;
DROP FUNCTION IF EXISTS stock_movements_batch_required();
DROP TRIGGER IF EXISTS stock_batches_total ON stock_batches;
DROP TRIGGER IF EXISTS product_stocks_batches_total ON product_stocks;
DROP FUNCTION IF EXISTS stock_batches_check_total();
SQL);
        Schema::table('stock_adjustment_items', function (Blueprint $table) {
            $table->dropForeign(['account_id', 'batch_id']);
            $table->dropColumn('batch_id');
        });
        Rls::drop('stock_transfer_batches');
        Schema::dropIfExists('stock_transfer_batches');
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropForeign(['account_id', 'batch_id']);
            $table->dropColumn(['batch_id', 'source_line_id']);
        });
        Rls::drop('stock_batches');
        Schema::dropIfExists('stock_batches');
        DB::statement('ALTER TABLE products DROP CONSTRAINT IF EXISTS products_batches_check');
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('track_batches');
        });
    }
};
