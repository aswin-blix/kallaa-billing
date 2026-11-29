<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9 (offline billing).
 *
 *  - sales: where the bill was made (online / offline), when an offline bill reached the server,
 *    the number printed on paper if the server had to give a new one, and anything a manager
 *    should look at (stock went below zero, price had changed, credit limit passed...).
 *  - sync_failures: offline bills the server could not save (e.g. a cashier's price that was never
 *    the store price). Kept on the server so nothing is lost; a manager accepts or discards them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->string('origin', 8)->default('online'); // online | offline
            $table->timestampTz('synced_at')->nullable();
            $table->string('printed_number', 16)->nullable(); // set when the server renumbered an offline bill
            $table->json('sync_issues')->nullable(); // list of {code, message}
            $table->timestampTz('reviewed_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
        });
        DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_origin_check CHECK (origin IN ('online', 'offline'))");
        DB::statement('CREATE INDEX sales_review_idx ON sales (store_id) WHERE sync_issues IS NOT NULL AND reviewed_at IS NULL');

        Schema::create('sync_failures', function (Blueprint $table) {
            $table->uuid('id')->primary(); // the bill id made by the counter
            $table->uuid('account_id');
            $table->uuid('store_id');
            $table->uuid('device_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable(); // who made the bill
            $table->string('number', 16)->nullable(); // number printed on paper
            $table->decimal('grand_total', 14, 2)->nullable(); // as the counter worked it out
            $table->json('payload');
            $table->string('error', 500);
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->string('status', 12)->default('open'); // open | accepted | discarded
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->string('resolution_note', 200)->nullable();
            $table->timestampsTz();

            $table->index(['store_id', 'status']);
            $table->foreign(['account_id', 'store_id'])->references(['account_id', 'id'])->on('stores')->cascadeOnDelete();
        });
        DB::statement("ALTER TABLE sync_failures ADD CONSTRAINT sync_failures_status_check CHECK (status IN ('open', 'accepted', 'discarded'))");
        Rls::forStoreTable('sync_failures');
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_failures');
        DB::statement('DROP INDEX IF EXISTS sales_review_idx');
        DB::statement('ALTER TABLE sales DROP CONSTRAINT IF EXISTS sales_origin_check');
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn(['origin', 'synced_at', 'printed_number', 'sync_issues', 'reviewed_at', 'reviewed_by']);
        });
    }
};
