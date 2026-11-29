<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5: billing.
 *
 *  - sales / sale_items: a bill is final when saved (no drafts; held bills stay in the browser).
 *  - sale_payments: money against a bill, paid at the counter or later through a receipt.
 *  - receipts: "Receive" — a customer pays off credit bills; split over bills as sale_payments.
 *  - customers.due_amount: unpaid credit bills across all stores (kept by the services, for credit limits).
 *  - stores: bill settings (UPI ID, receipt paper, weighing-scale label format).
 *  - products.scale_code: item code printed inside weighing-scale barcodes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->string('upi_id', 60)->nullable(); // e.g. sksupermarket@okaxis, for the UPI QR
            $table->unsignedSmallInteger('receipt_width')->default(80); // 58 or 80 mm thermal paper
            $table->string('receipt_footer', 200)->nullable();
            $table->string('scale_prefix', 2)->default('2'); // EAN-13 labels from the scale start with this
            $table->unsignedTinyInteger('scale_item_digits')->default(5);
            $table->string('scale_value', 6)->default('weight'); // weight (grams) | price (paise)
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('scale_code', 6)->nullable();
            $table->unique(['account_id', 'scale_code']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->decimal('due_amount', 14, 2)->default(0);
        });

        Schema::create('sales', function (Blueprint $table) {
            $table->uuid('id')->primary(); // made by the browser, so a repeated submit can't make two bills
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->string('number', 16);
            $table->string('status', 12)->default('completed'); // completed | cancelled
            $table->date('sale_date');
            $table->timestampTz('sold_at');
            $table->char('counter_code', 1);
            $table->uuid('device_id')->nullable();
            $table->string('mode', 8)->default('quick'); // simple | quick | expert (screen used)
            $table->uuid('customer_id')->nullable();
            $table->string('customer_name', 120)->nullable(); // walk-in name / snapshot
            $table->string('customer_phone', 15)->nullable(); // for WhatsApp
            $table->string('customer_gstin', 15)->nullable();
            $table->boolean('is_tax_invoice')->default(true); // false = bill of supply (store has no GSTIN)
            $table->boolean('is_interstate')->default(false);
            $table->unsignedSmallInteger('item_count')->default(0);
            $table->decimal('total_qty', 14, 3)->default(0);
            $table->decimal('gross_amount', 14, 2)->default(0); // qty x rate
            $table->decimal('line_discount', 14, 2)->default(0);
            $table->decimal('bill_discount', 14, 2)->default(0);
            $table->decimal('taxable_amount', 14, 2)->default(0);
            $table->decimal('cgst_amount', 14, 2)->default(0);
            $table->decimal('sgst_amount', 14, 2)->default(0);
            $table->decimal('igst_amount', 14, 2)->default(0);
            $table->decimal('round_off', 8, 2)->default(0);
            $table->decimal('grand_total', 14, 2)->default(0);
            $table->decimal('paid_amount', 14, 2)->default(0); // applied to the bill (after change)
            $table->decimal('tendered_amount', 14, 2)->default(0); // handed over at the counter
            $table->decimal('change_returned', 14, 2)->default(0);
            $table->decimal('refunded_amount', 14, 2)->default(0); // given back on cancel
            $table->decimal('cost_amount', 14, 2)->default(0); // stock value at average cost, for profit
            $table->string('notes', 300)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->string('cancel_reason', 200)->nullable();
            $table->timestampsTz();

            $table->unique(['account_id', 'id']);
            $table->unique(['store_id', 'number']);
            $table->index(['store_id', 'sale_date']);
            $table->index(['store_id', 'customer_id']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'customer_id'])->references(['account_id', 'id'])->on('customers')->restrictOnDelete();
        });

        Schema::create('sale_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('sale_id');
            $table->uuid('product_id');
            $table->unsignedSmallInteger('line_no');
            $table->string('name', 120); // as printed
            $table->string('name_ta', 120)->nullable();
            $table->string('hsn', 8)->nullable();
            $table->decimal('qty', 14, 3);
            $table->decimal('rate', 12, 2);
            $table->decimal('mrp', 12, 2)->nullable();
            $table->boolean('price_includes_tax')->default(true);
            $table->decimal('discount_pct', 5, 2)->default(0);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('bill_discount_share', 14, 2)->default(0);
            $table->decimal('gst_rate', 5, 2)->default(0);
            $table->decimal('taxable_amount', 14, 2);
            $table->decimal('tax_amount', 14, 2);
            $table->decimal('line_total', 14, 2);
            $table->decimal('unit_cost', 14, 4)->default(0); // average cost when sold
            $table->timestampsTz();

            $table->unique(['sale_id', 'line_no']);
            $table->index(['store_id', 'product_id']);
            $table->foreign(['account_id', 'sale_id'])->references(['account_id', 'id'])->on('sales')->cascadeOnDelete();
            $table->foreign(['account_id', 'product_id'])->references(['account_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });

        Schema::create('receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->string('number', 16);
            $table->uuid('customer_id');
            $table->uuid('payment_method_id')->nullable();
            $table->decimal('amount', 14, 2);
            $table->date('received_on');
            $table->string('reference', 40)->nullable();
            $table->string('notes', 300)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['account_id', 'id']);
            $table->unique(['store_id', 'number']);
            $table->index(['store_id', 'received_on']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'customer_id'])->references(['account_id', 'id'])->on('customers')->restrictOnDelete();
            $table->foreign(['account_id', 'payment_method_id'])->references(['account_id', 'id'])->on('payment_methods')->nullOnDelete();
        });

        Schema::create('sale_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('sale_id');
            $table->uuid('receipt_id')->nullable(); // set when paid later through Receive
            $table->uuid('payment_method_id')->nullable();
            $table->string('kind', 10); // cash | upi | card | bank | wallet | other (copied from the method)
            $table->decimal('amount', 14, 2);
            $table->date('paid_on');
            $table->string('reference', 40)->nullable(); // UPI ref, card slip no
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['store_id', 'paid_on']);
            $table->foreign(['account_id', 'sale_id'])->references(['account_id', 'id'])->on('sales')->cascadeOnDelete();
            $table->foreign(['account_id', 'receipt_id'])->references(['account_id', 'id'])->on('receipts')->cascadeOnDelete();
            $table->foreign(['account_id', 'payment_method_id'])->references(['account_id', 'id'])->on('payment_methods')->nullOnDelete();
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE stores ADD CONSTRAINT stores_receipt_width_check CHECK (receipt_width IN (58, 80))');
        DB::statement("ALTER TABLE stores ADD CONSTRAINT stores_scale_check CHECK (scale_value IN ('weight', 'price') AND scale_item_digits BETWEEN 4 AND 6 AND scale_prefix ~ '^[0-9]{1,2}$')");
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_scale_code_check CHECK (scale_code IS NULL OR scale_code ~ '^[0-9]{4,6}$')");
        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_status_check CHECK (status IN ('completed', 'cancelled'))");
        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_mode_check CHECK (mode IN ('simple', 'quick', 'expert'))");
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_amounts_check CHECK (grand_total >= 0 AND paid_amount >= 0 AND paid_amount <= grand_total AND change_returned >= 0 AND bill_discount >= 0)');
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_credit_needs_customer_check CHECK (paid_amount = grand_total OR customer_id IS NOT NULL OR status = \'cancelled\')');
        DB::statement('ALTER TABLE sale_items ADD CONSTRAINT sale_items_qty_check CHECK (qty > 0 AND rate >= 0 AND discount_pct >= 0 AND discount_pct <= 100)');
        DB::statement('ALTER TABLE sale_payments ADD CONSTRAINT sale_payments_amount_check CHECK (amount > 0)');
        DB::statement('ALTER TABLE receipts ADD CONSTRAINT receipts_amount_check CHECK (amount > 0)');
        DB::statement('ALTER TABLE customers ADD CONSTRAINT customers_due_check CHECK (due_amount >= 0)');

        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_type_check');
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_type_check CHECK (type IN ('opening', 'purchase', 'purchase_cancel', 'purchase_return', 'sale', 'sale_cancel', 'sale_return', 'adjustment', 'wastage', 'transfer_in', 'transfer_out', 'processing_in', 'processing_out'))");

        foreach (['sales', 'sale_items', 'receipts', 'sale_payments'] as $storeTable) {
            Rls::forStoreTable($storeTable);
        }
    }

    public function down(): void
    {
        foreach (['sale_payments', 'receipts', 'sale_items', 'sales'] as $table) {
            Schema::dropIfExists($table);
        }

        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_type_check');
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_type_check CHECK (type IN ('opening', 'purchase', 'purchase_cancel', 'purchase_return', 'sale', 'sale_return', 'adjustment', 'wastage', 'transfer_in', 'transfer_out', 'processing_in', 'processing_out'))");

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('due_amount');
        });
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['account_id', 'scale_code']);
            $table->dropColumn('scale_code');
        });
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn(['upi_id', 'receipt_width', 'receipt_footer', 'scale_prefix', 'scale_item_digits', 'scale_value']);
        });
    }
};
