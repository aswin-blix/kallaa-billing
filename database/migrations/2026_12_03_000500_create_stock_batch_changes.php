<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12E: a batch's expiry date or MRP corrected by hand (Stock > Expiry), with what it was, what it
 * became, who and when. A correction changes whether the goods can be sold, so it is kept, and never
 * changed or removed afterwards.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_batch_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('batch_id');
            $table->string('field', 20);
            $table->string('old_value', 20)->nullable();
            $table->string('new_value', 20)->nullable();
            $table->unsignedBigInteger('changed_by')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['batch_id', 'created_at']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
            $table->foreign(['account_id', 'batch_id'])->references(['account_id', 'id'])->on('stock_batches')->cascadeOnDelete();
        });
        DB::statement("ALTER TABLE stock_batch_changes ADD CONSTRAINT stock_batch_changes_field_check CHECK (field IN ('expiry_date', 'mrp'))");
        Rls::forStoreTable('stock_batch_changes');

        $app = (string) config('database.connections.pgsql.username');
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $app)) {
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON stock_batch_changes FROM {$app}");
        }
    }

    public function down(): void
    {
        Rls::drop('stock_batch_changes');
        Schema::dropIfExists('stock_batch_changes');
    }
};
