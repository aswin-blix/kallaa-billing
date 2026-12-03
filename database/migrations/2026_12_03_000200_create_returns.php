<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12D: sale returns (part of a bill) and purchase returns.
 *
 *  - sale_returns / sale_return_items: a credit note for some items of a completed bill. Numbered in
 *    the store's credit note series (SK10/2627/C0001) shared with whole-bill credit notes, so GSTR-1
 *    Table 13 sees one series without gaps. The money first comes off what is still owed on the bill
 *    (due_reduced); the rest is paid back (refund_amount, with how it was paid back).
 *  - sales.returned_amount: the value of all returns of the bill. What is owed on a bill is now
 *    grand_total − paid_amount − returned_amount; a refund lowers paid_amount (money kept).
 *  - purchase_returns / purchase_return_items: goods sent back to the supplier (a debit note,
 *    SK10/2627/P0001). Same money rule: off the purchase's balance first, the rest the supplier pays back.
 *  - purchases.returned_amount, likewise.
 *  - einvoices.sale_return_id: the credit note e-invoice (CRN) of a return.
 *
 * Returns are final: never edited, cancelled or deleted (the app role has no DELETE on them).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_returns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('sale_id');
            $table->string('number', 16); // credit note number: at most 16 characters (GST Rule 53)
            $table->date('return_date');
            $table->uuid('customer_id')->nullable();
            $table->string('customer_name', 120)->nullable();
            $table->string('customer_gstin', 15)->nullable();
            $table->boolean('is_tax_invoice')->default(true);
            $table->boolean('is_interstate')->default(false);
            $table->unsignedSmallInteger('item_count')->default(0);
            $table->decimal('total_qty', 14, 3)->default(0);
            $table->decimal('taxable_amount', 14, 2)->default(0);
            $table->decimal('cgst_amount', 14, 2)->default(0);
            $table->decimal('sgst_amount', 14, 2)->default(0);
            $table->decimal('igst_amount', 14, 2)->default(0);
            $table->decimal('round_off', 8, 2)->default(0);
            $table->decimal('grand_total', 14, 2)->default(0);
            $table->decimal('due_reduced', 14, 2)->default(0); // came off what was owed on the bill
            $table->decimal('refund_amount', 14, 2)->default(0); // paid back to the customer
            $table->uuid('refund_method_id')->nullable();
            $table->string('refund_kind', 10)->nullable(); // cash | upi | card ... copied from the method
            $table->string('refund_reference', 40)->nullable();
            $table->decimal('cost_amount', 14, 2)->default(0); // stock value of what went back on the shelf
            $table->string('reason', 200)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['account_id', 'id']);
            $table->unique(['store_id', 'number']);
            $table->index(['store_id', 'return_date']);
            $table->index('sale_id');
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'sale_id'])->references(['account_id', 'id'])->on('sales')->restrictOnDelete();
            $table->foreign(['account_id', 'customer_id'])->references(['account_id', 'id'])->on('customers')->restrictOnDelete();
            $table->foreign(['account_id', 'refund_method_id'])->references(['account_id', 'id'])->on('payment_methods')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE sale_returns ADD CONSTRAINT sale_returns_amounts_check CHECK (grand_total >= 0 AND due_reduced >= 0 AND refund_amount >= 0 AND due_reduced + refund_amount = grand_total AND (refund_amount = 0 OR refund_method_id IS NOT NULL))');

        Schema::create('sale_return_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('sale_return_id');
            $table->uuid('sale_item_id');
            $table->uuid('product_id');
            $table->unsignedSmallInteger('line_no');
            $table->string('name', 120);
            $table->string('name_ta', 120)->nullable();
            $table->string('hsn', 8)->nullable();
            $table->boolean('is_service')->default(false);
            $table->decimal('qty', 14, 3);
            $table->decimal('rate', 12, 2);
            $table->boolean('price_includes_tax')->default(true);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('bill_discount_share', 14, 2)->default(0);
            $table->decimal('gst_rate', 5, 2)->default(0);
            $table->decimal('taxable_amount', 14, 2);
            $table->decimal('tax_amount', 14, 2);
            $table->decimal('line_total', 14, 2);
            $table->decimal('unit_cost', 14, 4)->default(0); // cost when sold
            $table->boolean('restock')->default(true); // put back on the shelf (false: damaged, thrown away)
            $table->timestampsTz();

            $table->unique(['sale_return_id', 'line_no']);
            $table->index('sale_item_id');
            $table->foreign(['account_id', 'sale_return_id'])->references(['account_id', 'id'])->on('sale_returns')->cascadeOnDelete();
            $table->foreign('sale_item_id')->references('id')->on('sale_items')->restrictOnDelete();
            $table->foreign(['account_id', 'product_id'])->references(['account_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE sale_return_items ADD CONSTRAINT sale_return_items_qty_check CHECK (qty > 0 AND line_total >= 0)');

        Schema::table('sales', function (Blueprint $table) {
            $table->decimal('returned_amount', 14, 2)->default(0);
        });
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_returned_check CHECK (returned_amount >= 0 AND paid_amount + returned_amount <= grand_total)');
        DB::statement('ALTER TABLE sales DROP CONSTRAINT sales_credit_needs_customer_check');
        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_credit_needs_customer_check CHECK (paid_amount + returned_amount = grand_total OR customer_id IS NOT NULL OR status = 'cancelled')");

        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('purchase_id');
            $table->uuid('supplier_id');
            $table->string('number', 17);
            $table->date('return_date');
            $table->boolean('is_interstate')->default(false);
            $table->unsignedSmallInteger('item_count')->default(0);
            $table->decimal('total_qty', 14, 3)->default(0);
            $table->decimal('taxable_amount', 14, 2)->default(0);
            $table->decimal('cgst_amount', 14, 2)->default(0);
            $table->decimal('sgst_amount', 14, 2)->default(0);
            $table->decimal('igst_amount', 14, 2)->default(0);
            $table->decimal('round_off', 8, 2)->default(0);
            $table->decimal('grand_total', 14, 2)->default(0);
            $table->decimal('due_reduced', 14, 2)->default(0); // came off what the store owed the supplier
            $table->decimal('refund_amount', 14, 2)->default(0); // paid back by the supplier
            $table->uuid('refund_method_id')->nullable();
            $table->string('refund_kind', 10)->nullable();
            $table->string('refund_reference', 40)->nullable();
            $table->decimal('cost_amount', 14, 2)->default(0); // stock value that left
            $table->string('reason', 200)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['account_id', 'id']);
            $table->unique(['store_id', 'number']);
            $table->index(['store_id', 'return_date']);
            $table->index('purchase_id');
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'purchase_id'])->references(['account_id', 'id'])->on('purchases')->restrictOnDelete();
            $table->foreign(['account_id', 'supplier_id'])->references(['account_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->foreign(['account_id', 'refund_method_id'])->references(['account_id', 'id'])->on('payment_methods')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE purchase_returns ADD CONSTRAINT purchase_returns_amounts_check CHECK (grand_total >= 0 AND due_reduced >= 0 AND refund_amount >= 0 AND due_reduced + refund_amount = grand_total AND (refund_amount = 0 OR refund_method_id IS NOT NULL))');

        Schema::create('purchase_return_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('purchase_return_id');
            $table->uuid('purchase_item_id');
            $table->uuid('product_id');
            $table->unsignedSmallInteger('line_no');
            $table->decimal('qty', 14, 3);
            $table->decimal('gst_rate', 5, 2)->default(0);
            $table->decimal('taxable_amount', 14, 2);
            $table->decimal('tax_amount', 14, 2);
            $table->decimal('line_total', 14, 2);
            $table->decimal('unit_cost', 14, 4)->default(0);
            $table->string('batch_no', 30)->nullable();
            $table->timestampsTz();

            $table->unique(['purchase_return_id', 'line_no']);
            $table->index('purchase_item_id');
            $table->foreign(['account_id', 'purchase_return_id'])->references(['account_id', 'id'])->on('purchase_returns')->cascadeOnDelete();
            $table->foreign('purchase_item_id')->references('id')->on('purchase_items')->restrictOnDelete();
            $table->foreign(['account_id', 'product_id'])->references(['account_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE purchase_return_items ADD CONSTRAINT purchase_return_items_qty_check CHECK (qty > 0 AND line_total >= 0)');

        Schema::table('purchases', function (Blueprint $table) {
            $table->decimal('returned_amount', 14, 2)->default(0);
        });
        DB::statement('ALTER TABLE purchases ADD CONSTRAINT purchases_returned_check CHECK (returned_amount >= 0 AND paid_amount + returned_amount <= grand_total)');

        Schema::table('einvoices', function (Blueprint $table) {
            $table->uuid('sale_return_id')->nullable();
            $table->foreign(['account_id', 'sale_return_id'])->references(['account_id', 'id'])->on('sale_returns')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE einvoices ADD CONSTRAINT einvoices_return_check CHECK (sale_return_id IS NULL OR doc_type = 'CRN')");

        foreach (['sale_returns', 'sale_return_items', 'purchase_returns', 'purchase_return_items'] as $table) {
            Rls::forStoreTable($table);
        }

        $app = $this->appRole();
        foreach (['sale_returns', 'sale_return_items', 'purchase_returns', 'purchase_return_items'] as $table) {
            DB::statement("REVOKE DELETE ON {$table} FROM {$app}");
        }
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE einvoices DROP CONSTRAINT IF EXISTS einvoices_return_check');
        Schema::table('einvoices', function (Blueprint $table) {
            $table->dropForeign(['account_id', 'sale_return_id']);
            $table->dropColumn('sale_return_id');
        });
        DB::statement('ALTER TABLE purchases DROP CONSTRAINT IF EXISTS purchases_returned_check');
        Schema::table('purchases', fn (Blueprint $table) => $table->dropColumn('returned_amount'));
        DB::statement('ALTER TABLE sales DROP CONSTRAINT IF EXISTS sales_returned_check');
        DB::statement('ALTER TABLE sales DROP CONSTRAINT sales_credit_needs_customer_check');
        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_credit_needs_customer_check CHECK (paid_amount = grand_total OR customer_id IS NOT NULL OR status = 'cancelled')");
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('returned_amount'));
        Schema::dropIfExists('purchase_return_items');
        Schema::dropIfExists('purchase_returns');
        Schema::dropIfExists('sale_return_items');
        Schema::dropIfExists('sale_returns');
    }

    private function appRole(): string
    {
        $role = (string) config('database.connections.pgsql.username');
        if (! preg_match('/^[a-z_][a-z0-9_]*$/', $role)) {
            throw new RuntimeException('Unexpected app database role name.');
        }

        return $role;
    }
};
