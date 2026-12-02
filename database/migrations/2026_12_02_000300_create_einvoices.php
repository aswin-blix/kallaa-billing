<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10B (GST e-invoice).
 *
 *  - stores.einvoice_enabled: bills (and credit notes) to customers with a GSTIN must be registered with
 *    the government's Invoice Registration Portal (IRP), which returns an IRN and a signed QR code.
 *    Required once turnover has crossed ₹5 crore in any year (CGST Rules, Rule 48(4)).
 *  - stores.gst_legal_name: the name on the GST registration when it differs from the shop's name.
 *  - einvoices: one row per document to register, with what the IRP answered. A row is made in the same
 *    transaction as the bill, so a bill that needs an IRN can never be without its row; sending happens
 *    after the bill is saved and can be repeated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->boolean('einvoice_enabled')->default(false);
            $table->string('gst_legal_name', 100)->nullable();
        });

        Schema::create('einvoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('sale_id');
            $table->char('doc_type', 3); // INV invoice | CRN credit note
            $table->string('doc_number', 16);
            $table->date('doc_date');
            $table->string('status', 12)->default('pending'); // pending | generated | failed | cancelled
            $table->string('provider', 12); // practice | iris ...
            $table->char('irn', 64)->nullable();
            $table->string('ack_no', 30)->nullable();
            $table->timestampTz('ack_at')->nullable();
            $table->text('signed_qr')->nullable(); // the text inside the QR code printed on the invoice
            $table->string('error', 500)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampsTz();

            $table->unique(['store_id', 'doc_type', 'doc_number']);
            $table->index(['store_id', 'status']);
            $table->index('sale_id');
            $table->foreign(['account_id', 'sale_id'])->references(['account_id', 'id'])->on('sales')->cascadeOnDelete();
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });
        DB::statement("ALTER TABLE einvoices ADD CONSTRAINT einvoices_doc_type_check CHECK (doc_type IN ('INV', 'CRN'))");
        DB::statement("ALTER TABLE einvoices ADD CONSTRAINT einvoices_status_check CHECK (status IN ('pending', 'generated', 'failed', 'cancelled'))");
        Rls::forStoreTable('einvoices');

        // A record of what was registered with the government: the app may add and update, never delete.
        $app = (string) config('database.connections.pgsql.username');
        if (! preg_match('/^[a-z_][a-z0-9_]*$/', $app)) {
            throw new RuntimeException('Unexpected app database role name.');
        }
        DB::statement("REVOKE DELETE ON einvoices FROM {$app}");
    }

    public function down(): void
    {
        Schema::dropIfExists('einvoices');
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn(['einvoice_enabled', 'gst_legal_name']);
        });
    }
};
