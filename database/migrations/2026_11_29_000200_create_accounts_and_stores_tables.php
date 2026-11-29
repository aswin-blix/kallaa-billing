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
        // The paying business. An independent shop is one account with one store;
        // a chain is one account with many stores.
        Schema::create('accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('contact_name')->nullable();
            $table->string('contact_email')->nullable();
            $table->string('contact_phone', 20)->nullable();
            $table->string('status', 20)->default('active'); // active | suspended
            $table->timestampsTz();
        });

        Schema::create('stores', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained()->restrictOnDelete();
            // Typed by managers at login together with their username. Unique across the platform.
            $table->string('login_code', 12)->unique();
            $table->string('name');
            $table->string('name_ta')->nullable();
            $table->string('gstin', 15)->nullable();
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('state_code', 2)->nullable(); // GST state code, e.g. 33 = Tamil Nadu
            $table->string('pincode', 6)->nullable();
            $table->string('phone', 20)->nullable();
            // 1-3 character prefix for this store's bill numbers. With a 1-character counter code the
            // number looks like SK1A/2627/0123 and never exceeds GST's 16-character limit.
            $table->string('invoice_prefix', 3);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            // Lets child tables use composite foreign keys (account_id, store_id),
            // so a row can never point at another account's store.
            $table->unique(['account_id', 'id']);
            $table->unique(['account_id', 'invoice_prefix']);
        });

        DB::statement('ALTER TABLE accounts ADD CONSTRAINT accounts_status_check CHECK (status IN (\'active\', \'suspended\'))');

        Rls::forAccountTable('accounts', 'id');
        Rls::forAccountTable('stores');
    }

    public function down(): void
    {
        Schema::dropIfExists('stores');
        Schema::dropIfExists('accounts');
    }
};
