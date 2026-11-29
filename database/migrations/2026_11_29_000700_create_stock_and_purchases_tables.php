<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4: stock ledger per store and supplier purchases.
 *
 * stock_movements is the source of truth (one row per change, never edited);
 * product_stocks caches on-hand quantity and weighted average cost per store.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_stocks', function (Blueprint $table) {
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('product_id');
            $table->decimal('qty', 14, 3)->default(0);
            $table->decimal('avg_cost', 14, 4)->default(0); // per base unit
            $table->timestampTz('last_moved_at')->nullable();
            $table->timestampsTz();
            $table->primary(['store_id', 'product_id']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'product_id'])->references(['account_id', 'id'])->on('products')->cascadeOnDelete();
        });

        Schema::create('purchases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->string('number', 16)->nullable(); // given when posted
            $table->string('status', 12)->default('draft'); // draft | posted | cancelled
            $table->uuid('supplier_id');
            $table->string('supplier_invoice_no', 30)->nullable();
            $table->date('supplier_invoice_date')->nullable();
            $table->date('purchase_date');
            $table->boolean('is_interstate')->default(false); // IGST instead of CGST + SGST
            $table->boolean('prices_include_tax')->default(false);
            $table->decimal('gross_amount', 14, 2)->default(0); // qty x rate before discount
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('taxable_amount', 14, 2)->default(0);
            $table->decimal('cgst_amount', 14, 2)->default(0);
            $table->decimal('sgst_amount', 14, 2)->default(0);
            $table->decimal('igst_amount', 14, 2)->default(0);
            $table->decimal('other_charges', 14, 2)->default(0); // freight, loading
            $table->decimal('round_off', 8, 2)->default(0);
            $table->decimal('grand_total', 14, 2)->default(0);
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->string('notes', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestampTz('posted_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampsTz();

            $table->unique(['account_id', 'id']);
            $table->unique(['store_id', 'number']);
            $table->index(['store_id', 'purchase_date']);
            $table->index(['account_id', 'supplier_id']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'supplier_id'])->references(['account_id', 'id'])->on('suppliers')->restrictOnDelete();
        });

        Schema::create('purchase_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('purchase_id');
            $table->uuid('product_id');
            $table->unsignedSmallInteger('line_no');
            $table->decimal('qty', 14, 3);
            $table->decimal('free_qty', 14, 3)->default(0);
            $table->decimal('rate', 14, 4); // per unit, as on the supplier bill
            $table->decimal('discount_pct', 5, 2)->default(0);
            $table->decimal('gst_rate', 5, 2)->default(0);
            $table->decimal('taxable_amount', 14, 2);
            $table->decimal('tax_amount', 14, 2);
            $table->decimal('line_total', 14, 2);
            $table->decimal('unit_cost', 14, 4); // landed cost per unit incl. free qty, used for average cost
            $table->string('batch_no', 30)->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('mrp', 12, 2)->nullable();
            $table->decimal('selling_price', 12, 2)->nullable(); // optional new catalogue price
            $table->timestampsTz();

            $table->unique(['purchase_id', 'line_no']);
            $table->index(['store_id', 'product_id']);
            $table->foreign(['account_id', 'purchase_id'])->references(['account_id', 'id'])->on('purchases')->cascadeOnDelete();
            $table->foreign(['account_id', 'product_id'])->references(['account_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });

        Schema::create('purchase_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('purchase_id');
            $table->uuid('supplier_id');
            $table->uuid('payment_method_id')->nullable();
            $table->decimal('amount', 14, 2);
            $table->date('paid_on');
            $table->string('reference', 40)->nullable(); // UPI ref, cheque no
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['account_id', 'supplier_id']);
            $table->foreign(['account_id', 'purchase_id'])->references(['account_id', 'id'])->on('purchases')->cascadeOnDelete();
            $table->foreign(['account_id', 'supplier_id'])->references(['account_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->foreign(['account_id', 'payment_method_id'])->references(['account_id', 'id'])->on('payment_methods')->nullOnDelete();
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('product_id');
            $table->string('type', 20);
            $table->decimal('qty', 14, 3); // + in, - out, in the product's base unit
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('value', 14, 2); // qty x unit_cost, signed
            $table->decimal('qty_after', 14, 3);
            $table->decimal('avg_cost_after', 14, 4);
            $table->string('batch_no', 30)->nullable();
            $table->date('expiry_date')->nullable();
            $table->string('source_type', 20)->nullable(); // purchase | sale | adjustment ...
            $table->uuid('source_id')->nullable();
            $table->string('reference', 40)->nullable(); // document number shown in history
            $table->string('note', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampTz('moved_at');
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['store_id', 'product_id', 'moved_at']);
            $table->index(['store_id', 'moved_at']);
            $table->index(['source_type', 'source_id']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'product_id'])->references(['account_id', 'id'])->on('products')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE purchases ADD CONSTRAINT purchases_status_check CHECK (status IN ('draft', 'posted', 'cancelled'))");
        DB::statement("ALTER TABLE purchases ADD CONSTRAINT purchases_posted_number_check CHECK (status = 'draft' OR number IS NOT NULL)");
        DB::statement('ALTER TABLE purchases ADD CONSTRAINT purchases_paid_check CHECK (paid_amount >= 0)');
        DB::statement('ALTER TABLE purchase_items ADD CONSTRAINT purchase_items_qty_check CHECK (qty > 0 AND free_qty >= 0 AND rate >= 0 AND discount_pct >= 0 AND discount_pct <= 100)');
        DB::statement('ALTER TABLE purchase_payments ADD CONSTRAINT purchase_payments_amount_check CHECK (amount > 0)');
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_type_check CHECK (type IN ('opening', 'purchase', 'purchase_cancel', 'purchase_return', 'sale', 'sale_return', 'adjustment', 'wastage', 'transfer_in', 'transfer_out', 'processing_in', 'processing_out'))");
        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_qty_check CHECK (qty <> 0)');

        foreach (['product_stocks', 'purchases', 'purchase_items', 'purchase_payments', 'stock_movements'] as $storeTable) {
            Rls::forStoreTable($storeTable);
        }

        // The ledger is append-only for the app: corrections are new movements.
        $appRole = config('database.connections.pgsql.username');
        if (is_string($appRole) && preg_match('/^[a-z_][a-z0-9_]*$/', $appRole)) {
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON stock_movements FROM {$appRole}");
        }
    }

    public function down(): void
    {
        foreach (['stock_movements', 'purchase_payments', 'purchase_items', 'purchases', 'product_stocks'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
