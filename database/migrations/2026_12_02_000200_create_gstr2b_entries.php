<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10A (GST filing help), part 2: input tax credit.
 *
 *  - gstr2b_entries: the lines of a GSTR-2B statement the owner downloaded from the GST portal and
 *    uploaded here (one row per supplier invoice, credit note or debit note). Input tax credit may be
 *    claimed only for what is in GSTR-2B (CGST Act s.16(2)(aa)), so purchases are matched against it.
 *  - purchases.no_itc: the owner marked this supplier bill as "do not claim credit"
 *    (for example goods for personal use, CGST Act s.17(5)).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gstr2b_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->char('period', 7); // YYYY-MM the statement is for
            $table->string('supplier_gstin', 15);
            $table->string('supplier_name', 160)->nullable();
            $table->char('doc_type', 1)->default('I'); // I invoice | C credit note | D debit note
            $table->string('doc_number', 40);
            $table->string('doc_key', 40); // number in capitals without punctuation or leading zeros, for matching
            $table->date('doc_date')->nullable();
            $table->decimal('doc_value', 14, 2)->default(0);
            $table->decimal('taxable_amount', 14, 2)->default(0);
            $table->decimal('igst_amount', 14, 2)->default(0);
            $table->decimal('cgst_amount', 14, 2)->default(0);
            $table->decimal('sgst_amount', 14, 2)->default(0);
            $table->decimal('cess_amount', 14, 2)->default(0);
            $table->boolean('itc_available')->default(true);
            $table->string('reason', 200)->nullable(); // why credit is not available, as the portal says
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestampsTz();

            $table->index(['store_id', 'period']);
            $table->index(['store_id', 'supplier_gstin', 'doc_key']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });
        DB::statement("ALTER TABLE gstr2b_entries ADD CONSTRAINT gstr2b_entries_doc_type_check CHECK (doc_type IN ('I', 'C', 'D'))");
        Rls::forStoreTable('gstr2b_entries');

        Schema::table('purchases', function (Blueprint $table) {
            $table->boolean('no_itc')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->dropColumn('no_itc');
        });
        Schema::dropIfExists('gstr2b_entries');
    }
};
