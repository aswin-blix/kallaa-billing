<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One licence per store: expiry date and how many counters may bill.
        Schema::create('licences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->string('plan', 30)->default('standard');
            $table->date('starts_on');
            $table->date('expires_on');
            $table->unsignedSmallInteger('max_devices')->default(2);
            $table->string('status', 20)->default('active'); // active | suspended
            $table->timestampsTz();

            $table->unique('store_id');
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });

        // Counters (browsers / tablets). A new device waits for a manager's approval.
        Schema::create('devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('device_key'); // generated in the browser, kept in local storage
            $table->string('name', 60);
            $table->string('status', 20)->default('pending'); // pending | approved | revoked
            // One letter or digit, assigned on approval. Each counter has its own bill series
            // (SK1A/..., SK1B/...), so online and offline counters never clash.
            $table->char('counter_code', 1)->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('last_seen_at')->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestampsTz();

            $table->unique(['store_id', 'device_key']);
            $table->unique(['store_id', 'counter_code']);
            $table->index(['account_id', 'store_id', 'status']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });

        // Consecutive document numbers per store, document type and financial year (GST Rule 46).
        Schema::create('document_sequences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->string('doc_type', 20); // sale, purchase, payment, receipt, expense, ...
            $table->char('series', 1)->default('0'); // counter code for sales; '0' for back-office documents
            $table->char('fiscal_year', 4); // 2627 = April 2026 to March 2027
            $table->unsignedInteger('next_number')->default(1);
            $table->timestampsTz();

            $table->unique(['store_id', 'doc_type', 'series', 'fiscal_year']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });

        DB::statement("ALTER TABLE licences ADD CONSTRAINT licences_status_check CHECK (status IN ('active', 'suspended'))");
        DB::statement("ALTER TABLE devices ADD CONSTRAINT devices_status_check CHECK (status IN ('pending', 'approved', 'revoked'))");

        Rls::forStoreTable('licences');
        Rls::forStoreTable('devices');
        Rls::forStoreTable('document_sequences');
    }

    public function down(): void
    {
        Schema::dropIfExists('document_sequences');
        Schema::dropIfExists('devices');
        Schema::dropIfExists('licences');
    }
};
