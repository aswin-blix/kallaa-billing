<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12C: office invoice, quotation, sales order, delivery challan.
 *
 *  - sale_documents / sale_document_items: quotations, orders and delivery challans of one store.
 *    Amounts are worked out by SaleCalculator, exactly as on a bill. Status: open → done (an order,
 *    challan or invoice was made from it) or cancelled. A delivery challan takes stock out when it is
 *    saved (the goods leave with it); the invoice made from it then takes no stock again.
 *  - next_document_id / sale_id: what was made from the document (one follow-on at a time; cancelling
 *    the follow-on opens the document again). source_document_id: the document it was made from.
 *  - sales.due_date: when an unpaid invoice should be paid (office invoices).
 *  - sales.source_document_id: the quotation, order or challan an invoice was made from.
 *  - Office invoices are ordinary bills in the store's "0" series (SK10/2627/0001): counters use
 *    A–Z and 1–9, never 0. mode = 'office', counter_code = '0', no device.
 *
 * Documents are cancelled, never deleted: the app role has no DELETE on sale_documents, and may delete
 * lines only of an open quotation or order (saving changes to it replaces its lines).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->string('kind', 10); // quotation | order | challan
            $table->string('number', 17);
            $table->string('status', 10)->default('open'); // open | done | cancelled
            $table->date('doc_date');
            $table->date('valid_until')->nullable(); // quotation: offer good until
            $table->uuid('customer_id')->nullable();
            $table->string('customer_name', 120)->nullable();
            $table->string('customer_phone', 15)->nullable();
            $table->string('customer_gstin', 15)->nullable();
            $table->string('price_list_name', 60)->nullable();
            $table->boolean('is_tax_invoice')->default(true);
            $table->boolean('is_interstate')->default(false);
            $table->unsignedSmallInteger('item_count')->default(0);
            $table->decimal('total_qty', 14, 3)->default(0);
            $table->decimal('gross_amount', 14, 2)->default(0);
            $table->decimal('line_discount', 14, 2)->default(0);
            $table->decimal('bill_discount', 14, 2)->default(0);
            $table->decimal('taxable_amount', 14, 2)->default(0);
            $table->decimal('cgst_amount', 14, 2)->default(0);
            $table->decimal('sgst_amount', 14, 2)->default(0);
            $table->decimal('igst_amount', 14, 2)->default(0);
            $table->decimal('round_off', 8, 2)->default(0);
            $table->decimal('grand_total', 14, 2)->default(0);
            $table->string('notes', 500)->nullable();
            $table->uuid('source_document_id')->nullable();
            $table->uuid('next_document_id')->nullable();
            $table->uuid('sale_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->string('cancel_reason', 200)->nullable();
            $table->timestampsTz();

            $table->unique(['account_id', 'id']);
            $table->unique(['store_id', 'number']);
            $table->index(['store_id', 'kind', 'doc_date']);
            $table->index(['store_id', 'customer_id']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'customer_id'])->references(['account_id', 'id'])->on('customers')->restrictOnDelete();
            $table->foreign(['account_id', 'source_document_id'])->references(['account_id', 'id'])->on('sale_documents')->restrictOnDelete();
            $table->foreign(['account_id', 'next_document_id'])->references(['account_id', 'id'])->on('sale_documents')->restrictOnDelete();
            $table->foreign(['account_id', 'sale_id'])->references(['account_id', 'id'])->on('sales')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE sale_documents ADD CONSTRAINT sale_documents_kind_check CHECK (kind IN ('quotation', 'order', 'challan'))");
        DB::statement("ALTER TABLE sale_documents ADD CONSTRAINT sale_documents_status_check CHECK (status IN ('open', 'done', 'cancelled'))");
        // Done means something was made from it; never both a document and a bill.
        DB::statement("ALTER TABLE sale_documents ADD CONSTRAINT sale_documents_done_check CHECK ((status = 'done') = (next_document_id IS NOT NULL OR sale_id IS NOT NULL) AND NOT (next_document_id IS NOT NULL AND sale_id IS NOT NULL))");

        Schema::create('sale_document_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('sale_document_id');
            $table->uuid('product_id');
            $table->unsignedSmallInteger('line_no');
            $table->string('name', 120);
            $table->string('name_ta', 120)->nullable();
            $table->string('hsn', 8)->nullable();
            $table->boolean('is_service')->default(false);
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
            $table->decimal('unit_cost', 14, 4)->default(0); // challan: average cost when the goods left
            $table->timestampsTz();

            $table->unique(['sale_document_id', 'line_no']);
            $table->index(['store_id', 'product_id']);
            $table->foreign(['account_id', 'sale_document_id'])->references(['account_id', 'id'])->on('sale_documents')->cascadeOnDelete();
            $table->foreign(['account_id', 'product_id'])->references(['account_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->date('due_date')->nullable();
            $table->uuid('source_document_id')->nullable();
            $table->foreign(['account_id', 'source_document_id'])->references(['account_id', 'id'])->on('sale_documents')->restrictOnDelete();
        });

        // Office invoices: mode 'office', counter code '0' and no device; counter bills never use '0'.
        DB::statement('ALTER TABLE sales DROP CONSTRAINT sales_mode_check');
        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_mode_check CHECK (mode IN ('simple', 'quick', 'expert', 'office'))");
        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_office_check CHECK ((mode = 'office') = (counter_code = '0') AND (mode <> 'office' OR device_id IS NULL))");

        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_type_check');
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_type_check CHECK (type IN ('opening', 'purchase', 'purchase_cancel', 'purchase_return', 'sale', 'sale_cancel', 'sale_return', 'adjustment', 'wastage', 'transfer_in', 'transfer_out', 'processing_in', 'processing_out', 'challan', 'challan_cancel'))");

        Rls::forStoreTable('sale_documents');
        Rls::forStoreTable('sale_document_items');

        $app = $this->appRole();
        DB::statement("REVOKE DELETE ON sale_documents FROM {$app}");
        // Changing an open quotation or order replaces its lines; nothing else is ever deleted.
        DB::statement("CREATE POLICY delete_editable_lines_only ON sale_document_items AS RESTRICTIVE FOR DELETE
            USING (EXISTS (SELECT 1 FROM sale_documents d WHERE d.id = sale_document_items.sale_document_id AND d.status = 'open' AND d.kind <> 'challan'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sales DROP CONSTRAINT IF EXISTS sales_office_check');
        DB::statement('ALTER TABLE sales DROP CONSTRAINT sales_mode_check');
        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_mode_check CHECK (mode IN ('simple', 'quick', 'expert'))");
        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_type_check');
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_type_check CHECK (type IN ('opening', 'purchase', 'purchase_cancel', 'purchase_return', 'sale', 'sale_cancel', 'sale_return', 'adjustment', 'wastage', 'transfer_in', 'transfer_out', 'processing_in', 'processing_out'))");
        Schema::table('sales', function (Blueprint $table) {
            $table->dropForeign(['account_id', 'source_document_id']);
            $table->dropColumn(['due_date', 'source_document_id']);
        });
        Schema::dropIfExists('sale_document_items');
        Schema::dropIfExists('sale_documents');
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
