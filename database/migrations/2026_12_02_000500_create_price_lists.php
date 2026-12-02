<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12B: price lists (wholesale and dealer rates per customer).
 *
 *  - price_lists: a named set of rates ("Wholesale", "Dealer"), shared by the account's stores.
 *    discount_pct is the simple rule: "X% below the selling price". 0 means no rule.
 *  - price_list_items: a fixed rate for one item in one list. A fixed rate wins over the rule.
 *  - customers.price_list_id: the list this customer buys at. A list in use can't be deleted
 *    (switch it off instead; a switched-off list means normal prices).
 *  - sales.price_list_name: which list a bill used, as it was named then (for the bill and reports).
 *
 * The rule is App\Support\Sales\PriceLists::price (mirrored in resources/js/lib/priceList.ts).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_lists', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->decimal('discount_pct', 5, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->unique(['account_id', 'name']);
            $table->unique(['account_id', 'id']);
        });
        DB::statement('ALTER TABLE price_lists ADD CONSTRAINT price_lists_discount_check CHECK (discount_pct >= 0 AND discount_pct <= 90)');

        Schema::create('price_list_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('account_id');
            $table->uuid('price_list_id');
            $table->uuid('product_id');
            $table->decimal('price', 12, 2);
            $table->timestampsTz();
            $table->unique(['price_list_id', 'product_id']);
            $table->index(['account_id', 'product_id']);
            $table->foreign(['account_id', 'price_list_id'])->references(['account_id', 'id'])->on('price_lists')->cascadeOnDelete();
            $table->foreign(['account_id', 'product_id'])->references(['account_id', 'id'])->on('products')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE price_list_items ADD CONSTRAINT price_list_items_price_check CHECK (price >= 0)');

        Schema::table('customers', function (Blueprint $table) {
            $table->uuid('price_list_id')->nullable();
            $table->foreign(['account_id', 'price_list_id'])->references(['account_id', 'id'])->on('price_lists')->restrictOnDelete();
            $table->index('price_list_id');
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->string('price_list_name', 60)->nullable();
        });

        Rls::forAccountTable('price_lists');
        Rls::forAccountTable('price_list_items');
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn('price_list_name');
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropForeign(['account_id', 'price_list_id']);
            $table->dropColumn('price_list_id');
        });
        Schema::dropIfExists('price_list_items');
        Schema::dropIfExists('price_lists');
    }
};
