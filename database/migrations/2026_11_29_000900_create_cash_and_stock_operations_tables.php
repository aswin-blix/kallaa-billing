<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6: cash & stock operations.
 *
 *  - expenses: money spent from the store (rent, tea, transport), by category.
 *  - stock_adjustments (+ items): a stock count (set to counted qty) or wastage (remove with a reason).
 *  - processings (+ items): turn raw items into finished ones (yield), cost carried to the outputs.
 *  - stock_transfers (+ items): send stock to another store of the account; visible to both stores.
 *  - day_closings: cash expected vs counted for one store and day, with the float carried forward.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->string('number', 16);
            $table->uuid('expense_category_id');
            $table->uuid('payment_method_id')->nullable();
            $table->decimal('amount', 14, 2);
            $table->date('spent_on');
            $table->string('paid_to', 120)->nullable();
            $table->string('reference', 40)->nullable();
            $table->string('notes', 300)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampsTz();

            $table->unique(['store_id', 'number']);
            $table->index(['store_id', 'spent_on']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'expense_category_id'])->references(['account_id', 'id'])->on('expense_categories')->restrictOnDelete();
            $table->foreign(['account_id', 'payment_method_id'])->references(['account_id', 'id'])->on('payment_methods')->nullOnDelete();
        });

        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->string('number', 16);
            $table->string('kind', 10); // count | wastage
            $table->date('adjusted_on');
            $table->unsignedSmallInteger('item_count')->default(0);
            $table->decimal('value', 14, 2)->default(0); // signed: stock value added (+) or lost (−)
            $table->string('notes', 300)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['account_id', 'id']);
            $table->unique(['store_id', 'number']);
            $table->index(['store_id', 'adjusted_on']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });

        Schema::create('stock_adjustment_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('stock_adjustment_id');
            $table->uuid('product_id');
            $table->unsignedSmallInteger('line_no');
            $table->decimal('qty_before', 14, 3); // system stock when saved
            $table->decimal('counted_qty', 14, 3)->nullable(); // stock count only
            $table->decimal('qty', 14, 3); // change: + found, − missing / wasted
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('value', 14, 2);
            $table->string('reason', 20)->nullable(); // wastage: expired | damaged | spoiled | theft | other
            $table->timestampsTz();

            $table->unique(['stock_adjustment_id', 'line_no']);
            $table->foreign(['account_id', 'stock_adjustment_id'])->references(['account_id', 'id'])->on('stock_adjustments')->cascadeOnDelete();
            $table->foreign(['account_id', 'product_id'])->references(['account_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });

        Schema::create('processings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->string('number', 16);
            $table->date('processed_on');
            $table->decimal('input_qty', 14, 3)->default(0);
            $table->decimal('output_qty', 14, 3)->default(0);
            $table->decimal('input_value', 14, 2)->default(0);
            $table->decimal('yield_pct', 6, 2)->default(0); // output qty ÷ input qty
            $table->string('notes', 300)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['account_id', 'id']);
            $table->unique(['store_id', 'number']);
            $table->index(['store_id', 'processed_on']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });

        Schema::create('processing_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('processing_id');
            $table->string('direction', 3); // in (raw used) | out (made)
            $table->uuid('product_id');
            $table->unsignedSmallInteger('line_no');
            $table->decimal('qty', 14, 3);
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('value', 14, 2);
            $table->decimal('cost_share_pct', 6, 2)->nullable(); // outputs: share of the input cost
            $table->timestampsTz();

            $table->unique(['processing_id', 'line_no']);
            $table->foreign(['account_id', 'processing_id'])->references(['account_id', 'id'])->on('processings')->cascadeOnDelete();
            $table->foreign(['account_id', 'product_id'])->references(['account_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id'); // sending store
            $table->uuid('to_store_id'); // receiving store
            $table->string('number', 16);
            $table->string('status', 12)->default('in_transit'); // in_transit | received | cancelled
            $table->date('sent_on');
            $table->unsignedSmallInteger('item_count')->default(0);
            $table->decimal('value', 14, 2)->default(0); // at the sending store's average cost
            $table->string('notes', 300)->nullable();
            $table->unsignedBigInteger('sent_by')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->timestampTz('received_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampsTz();

            $table->unique(['account_id', 'id']);
            $table->unique(['store_id', 'number']);
            $table->index(['to_store_id', 'status']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'to_store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });

        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('to_store_id');
            $table->uuid('stock_transfer_id');
            $table->uuid('product_id');
            $table->unsignedSmallInteger('line_no');
            $table->decimal('qty', 14, 3);
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('value', 14, 2);
            $table->timestampsTz();

            $table->unique(['stock_transfer_id', 'line_no']);
            $table->foreign(['account_id', 'stock_transfer_id'])->references(['account_id', 'id'])->on('stock_transfers')->cascadeOnDelete();
            $table->foreign(['account_id', 'product_id'])->references(['account_id', 'id'])->on('products')->restrictOnDelete();
        });

        Schema::create('day_closings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->date('closing_date');
            $table->decimal('opening_cash', 14, 2)->default(0); // float left from the previous closing
            $table->decimal('cash_sales', 14, 2)->default(0);
            $table->decimal('cash_received', 14, 2)->default(0); // Receive (credit paid back) in cash
            $table->decimal('cash_refunds', 14, 2)->default(0); // cancelled bills paid in cash
            $table->decimal('cash_expenses', 14, 2)->default(0);
            $table->decimal('cash_supplier_payments', 14, 2)->default(0);
            $table->decimal('expected_cash', 14, 2)->default(0);
            $table->decimal('counted_cash', 14, 2)->default(0);
            $table->decimal('difference', 14, 2)->default(0); // counted − expected
            $table->decimal('handed_over', 14, 2)->default(0); // taken out (bank / owner)
            $table->decimal('closing_float', 14, 2)->default(0); // left in the drawer for tomorrow
            $table->json('summary')->nullable(); // sales by payment kind, bill counts, credit given
            $table->string('notes', 300)->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestampsTz();

            $table->unique(['store_id', 'closing_date']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE expenses ADD CONSTRAINT expenses_amount_check CHECK (amount > 0)');
        DB::statement("ALTER TABLE stock_adjustments ADD CONSTRAINT stock_adjustments_kind_check CHECK (kind IN ('count', 'wastage'))");
        DB::statement("ALTER TABLE stock_adjustment_items ADD CONSTRAINT stock_adjustment_items_reason_check CHECK (reason IS NULL OR reason IN ('expired', 'damaged', 'spoiled', 'theft', 'sample', 'other'))");
        DB::statement("ALTER TABLE processing_items ADD CONSTRAINT processing_items_check CHECK (direction IN ('in', 'out') AND qty > 0)");
        DB::statement("ALTER TABLE stock_transfers ADD CONSTRAINT stock_transfers_check CHECK (status IN ('in_transit', 'received', 'cancelled') AND store_id <> to_store_id)");
        DB::statement('ALTER TABLE stock_transfer_items ADD CONSTRAINT stock_transfer_items_qty_check CHECK (qty > 0)');
        DB::statement('ALTER TABLE day_closings ADD CONSTRAINT day_closings_cash_check CHECK (counted_cash >= 0 AND handed_over >= 0 AND handed_over <= counted_cash)');

        foreach (['expenses', 'stock_adjustments', 'stock_adjustment_items', 'processings', 'processing_items', 'day_closings'] as $storeTable) {
            Rls::forStoreTable($storeTable);
        }
        Rls::forTwoStoreTable('stock_transfers');
        Rls::forTwoStoreTable('stock_transfer_items');
    }

    public function down(): void
    {
        foreach (['day_closings', 'stock_transfer_items', 'stock_transfers', 'processing_items', 'processings', 'stock_adjustment_items', 'stock_adjustments', 'expenses'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
