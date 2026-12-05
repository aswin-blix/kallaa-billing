<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12G step 1: drug licence numbers (Drugs Rules 1945, rule 65).
 *
 *  - stores: the shop's drug licence number(s) as printed on every bill (rule 65(4)(3)), the date the
 *    licence runs out (for a reminder), and the registered pharmacist's name and registration number.
 *  - customers / suppliers: their drug licence number. A wholesale bill must carry the buyer's
 *    (rule 65(5)); purchase records must carry the supplier's (rule 65(4)(4)).
 *  - sales / sale_documents: the buyer's number as it was when the document was made, like customer_gstin.
 *  - accounts.business_type: a new kind, "medical_wholesale" (stock, office documents, batches, drug rules).
 */
return new class extends Migration
{
    private const TYPES = "'grocery', 'retail', 'wholesale', 'medical', 'services', 'mixed'";

    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->string('drug_licence_no', 120)->nullable();
            $table->date('drug_licence_valid_until')->nullable();
            $table->string('pharmacist_name', 120)->nullable();
            $table->string('pharmacist_reg_no', 40)->nullable();
        });

        foreach (['customers', 'suppliers'] as $party) {
            Schema::table($party, function (Blueprint $table) {
                $table->string('drug_licence_no', 120)->nullable();
            });
        }

        foreach (['sales', 'sale_documents'] as $document) {
            Schema::table($document, function (Blueprint $table) {
                $table->string('customer_drug_licence_no', 120)->nullable();
            });
        }

        DB::statement('ALTER TABLE accounts DROP CONSTRAINT accounts_business_type_check');
        DB::statement('ALTER TABLE accounts ALTER COLUMN business_type TYPE varchar(20)');
        DB::statement('ALTER TABLE accounts ADD CONSTRAINT accounts_business_type_check CHECK (business_type IS NULL OR business_type IN ('.self::TYPES.", 'medical_wholesale'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE accounts DROP CONSTRAINT accounts_business_type_check');
        DB::statement("UPDATE accounts SET business_type = 'wholesale' WHERE business_type = 'medical_wholesale'");
        DB::statement('ALTER TABLE accounts ALTER COLUMN business_type TYPE varchar(12)');
        DB::statement('ALTER TABLE accounts ADD CONSTRAINT accounts_business_type_check CHECK (business_type IS NULL OR business_type IN ('.self::TYPES.'))');

        foreach (['sales', 'sale_documents'] as $document) {
            Schema::table($document, function (Blueprint $table) {
                $table->dropColumn('customer_drug_licence_no');
            });
        }

        foreach (['customers', 'suppliers'] as $party) {
            Schema::table($party, function (Blueprint $table) {
                $table->dropColumn('drug_licence_no');
            });
        }

        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn(['drug_licence_no', 'drug_licence_valid_until', 'pharmacist_name', 'pharmacist_reg_no']);
        });
    }
};
