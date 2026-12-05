<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12G step 5 (b): a price is kept with the pack it is for (decision #108).
 *
 * A medical store keeps stock in tablets but its prices are printed per strip: ₹50 MRP for a strip of 15.
 * Like SAP's "price unit" and Tally's "rate per", the price stays as printed and says what it is for:
 *
 *  - products.prices_per_pack: the selling price, MRP and purchase price (and the store's own price,
 *    price-list rates and batch MRPs, which follow the product) are per pack, the product's second unit.
 *  - products.price_per: what one price is for, in stock units (15, or 1). Generated, so SQL and PHP
 *    read the same value.
 *  - rate_per on bill, document, purchase and return lines: what that line's rate is for. A line's
 *    amount is qty × rate ÷ rate_per (App\Support\Money\LineAmount). 1 for every line before this.
 *
 * Once a product has stock, its stock unit, its pack size (when prices are per pack) and the price
 * basis can't change: stock, batch MRPs and prices would silently mean something else. Refused here
 * (products_pack_locked) as well as by the product form.
 */
return new class extends Migration
{
    private const LINE_TABLES = ['sale_items', 'sale_document_items', 'purchase_items', 'sale_return_items'];

    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('prices_per_pack')->default(false);
        });
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_pack_prices_need_pack CHECK (NOT prices_per_pack OR (secondary_unit_id IS NOT NULL AND secondary_unit_factor > 0))');
        DB::statement('ALTER TABLE products ADD COLUMN price_per numeric(12,4) GENERATED ALWAYS AS (CASE WHEN prices_per_pack THEN secondary_unit_factor ELSE 1 END) STORED');

        foreach (self::LINE_TABLES as $name) {
            DB::statement("ALTER TABLE {$name} ADD COLUMN rate_per numeric(12,4) NOT NULL DEFAULT 1");
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_rate_per_check CHECK (rate_per > 0)");
        }

        // "Has this product any stock?" is asked by product, across stores.
        DB::statement('CREATE INDEX product_stocks_product_id_index ON product_stocks (product_id)');
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION products_pack_locked() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF (NEW.unit_id IS DISTINCT FROM OLD.unit_id
        OR NEW.prices_per_pack IS DISTINCT FROM OLD.prices_per_pack
        OR (NEW.prices_per_pack AND NEW.secondary_unit_factor IS DISTINCT FROM OLD.secondary_unit_factor))
       AND EXISTS (SELECT 1 FROM product_stocks WHERE product_id = NEW.id) THEN
        RAISE EXCEPTION 'product % has stock: its unit, pack size and price basis can''t change', NEW.id
            USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER products_pack_locked BEFORE UPDATE OF unit_id, prices_per_pack, secondary_unit_factor ON products
    FOR EACH ROW EXECUTE FUNCTION products_pack_locked();
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS products_pack_locked ON products; DROP FUNCTION IF EXISTS products_pack_locked();');
        DB::statement('DROP INDEX IF EXISTS product_stocks_product_id_index');
        foreach (self::LINE_TABLES as $name) {
            DB::statement("ALTER TABLE {$name} DROP COLUMN rate_per");
        }
        DB::statement('ALTER TABLE products DROP COLUMN price_per');
        DB::statement('ALTER TABLE products DROP CONSTRAINT products_pack_prices_need_pack');
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('prices_per_pack');
        });
    }
};
