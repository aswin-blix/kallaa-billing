<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10A (GST filing help), part 1.
 *
 *  - stores: how the shop is registered for GST. A shop with no GSTIN is unregistered; with a GSTIN it is
 *    either a regular taxpayer (tax invoices, GSTR-1 / GSTR-3B, input tax credit) or under the composition
 *    scheme (bills of supply, no tax shown, no input credit, CMP-08 every quarter).
 *    gst_filing: GSTR-1 monthly or quarterly (QRMP). gst_turnover_above_5cr decides the HSN digits
 *    (4 up to ₹5 crore, 6 above) and whether e-invoicing applies.
 *  - sales: a bill cancelled in a later month than its date gets a credit note (CGST Act s.34), because
 *    the month it belongs to may already be filed. The bill stays in that month's GSTR-1 and the credit
 *    note goes into the month of cancellation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->string('gst_scheme', 12)->default('regular'); // regular | composition (only with a GSTIN)
            $table->string('gst_filing', 10)->default('monthly'); // monthly | quarterly
            $table->boolean('gst_turnover_above_5cr')->default(false);
        });
        DB::statement("ALTER TABLE stores ADD CONSTRAINT stores_gst_scheme_check CHECK (gst_scheme IN ('regular', 'composition'))");
        DB::statement("ALTER TABLE stores ADD CONSTRAINT stores_gst_filing_check CHECK (gst_filing IN ('monthly', 'quarterly'))");

        Schema::table('sales', function (Blueprint $table) {
            $table->string('credit_note_number', 16)->nullable();
            $table->date('credit_note_date')->nullable();
        });
        DB::statement('CREATE UNIQUE INDEX sales_credit_note_number_idx ON sales (store_id, credit_note_number) WHERE credit_note_number IS NOT NULL');
        DB::statement('CREATE INDEX sales_credit_note_date_idx ON sales (store_id, credit_note_date) WHERE credit_note_number IS NOT NULL');
        DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_credit_note_check CHECK ((credit_note_number IS NULL) = (credit_note_date IS NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sales DROP CONSTRAINT IF EXISTS sales_credit_note_check');
        DB::statement('DROP INDEX IF EXISTS sales_credit_note_date_idx');
        DB::statement('DROP INDEX IF EXISTS sales_credit_note_number_idx');
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn(['credit_note_number', 'credit_note_date']);
        });
        DB::statement('ALTER TABLE stores DROP CONSTRAINT IF EXISTS stores_gst_filing_check');
        DB::statement('ALTER TABLE stores DROP CONSTRAINT IF EXISTS stores_gst_scheme_check');
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn(['gst_scheme', 'gst_filing', 'gst_turnover_above_5cr']);
        });
    }
};
