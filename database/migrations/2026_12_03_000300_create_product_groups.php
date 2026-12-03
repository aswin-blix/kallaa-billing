<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12F: product groups and sizes (chilli powder 50 g / 100 g / 1 kg; a tablet in 500 mg / 650 mg).
 *
 *  - product_groups: what the sizes share, typed once: name, Tamil name, category, brand, picture,
 *    and what the sizes are called ("Size", "Strength", and an optional second one such as "Colour").
 *  - products.group_id + option1_value / option2_value: a size IS a product. It keeps its own code,
 *    barcode, prices, GST rate, HSN, unit and stock, so bills, stock, GST and offline work as before.
 *
 * One source of truth, kept by the database (not by application code):
 *  - products_group_fields (BEFORE INSERT OR UPDATE on products) writes a grouped product's name,
 *    name_ta, category, brand and picture from its group. Whatever the application sends for those
 *    columns is replaced, so a size can never differ from its group.
 *  - product_groups_push_down (AFTER UPDATE on product_groups) touches the group's products, which
 *    fires the trigger above: a change on the group reaches every size in the same transaction.
 *
 * Lengths: group name 80 + two values of 18 + spaces fit products.name (120) and sale_items.name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('name_ta', 80)->nullable();
            $table->uuid('category_id')->nullable();
            $table->uuid('brand_id')->nullable();
            $table->string('image_path')->nullable();
            $table->string('option1_name', 20);
            $table->string('option2_name', 20)->nullable();
            $table->timestampsTz();
            $table->unique(['account_id', 'id']);
        });
        DB::statement('CREATE UNIQUE INDEX product_groups_name_unique ON product_groups (account_id, lower(name))');
        // SET NULL on the one column only: account_id must stay.
        DB::statement('ALTER TABLE product_groups ADD CONSTRAINT product_groups_category_fk FOREIGN KEY (account_id, category_id) REFERENCES categories (account_id, id) ON DELETE SET NULL (category_id)');
        DB::statement('ALTER TABLE product_groups ADD CONSTRAINT product_groups_brand_fk FOREIGN KEY (account_id, brand_id) REFERENCES brands (account_id, id) ON DELETE SET NULL (brand_id)');
        DB::statement("ALTER TABLE product_groups ADD CONSTRAINT product_groups_names_check CHECK (btrim(name) <> '' AND btrim(option1_name) <> '' AND (option2_name IS NULL OR btrim(option2_name) <> ''))");
        Rls::forAccountTable('product_groups');

        Schema::table('products', function (Blueprint $table) {
            $table->uuid('group_id')->nullable();
            $table->string('option1_value', 18)->nullable();
            $table->string('option2_value', 18)->nullable();
            // A group that still has sizes can't be deleted.
            $table->foreign(['account_id', 'group_id'])->references(['account_id', 'id'])->on('product_groups')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_group_values_check CHECK (
            (group_id IS NULL AND option1_value IS NULL AND option2_value IS NULL)
            OR (group_id IS NOT NULL AND option1_value IS NOT NULL AND btrim(option1_value) <> '')
        )");
        // The same size twice in one group makes no sense ("100 g" and "100 G" are the same).
        DB::statement("CREATE UNIQUE INDEX products_group_size_unique ON products (group_id, lower(option1_value), lower(coalesce(option2_value, ''))) WHERE group_id IS NOT NULL");

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION products_take_group_fields() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    g product_groups%ROWTYPE;
    label text;
BEGIN
    IF NEW.group_id IS NULL THEN
        RETURN NEW;
    END IF;

    SELECT * INTO g FROM product_groups WHERE id = NEW.group_id AND account_id = NEW.account_id;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'product group % not found for this account', NEW.group_id;
    END IF;

    NEW.option1_value := btrim(NEW.option1_value);
    NEW.option2_value := CASE WHEN g.option2_name IS NULL THEN NULL ELSE nullif(btrim(NEW.option2_value), '') END;
    label := concat_ws(' ', NEW.option1_value, NEW.option2_value);

    NEW.name := g.name || ' ' || label;
    NEW.name_ta := CASE WHEN g.name_ta IS NULL THEN NULL ELSE g.name_ta || ' ' || label END;
    NEW.category_id := g.category_id;
    NEW.brand_id := g.brand_id;
    NEW.image_path := g.image_path;

    RETURN NEW;
END;
$$;

CREATE TRIGGER products_group_fields BEFORE INSERT OR UPDATE ON products
    FOR EACH ROW EXECUTE FUNCTION products_take_group_fields();

CREATE OR REPLACE FUNCTION product_groups_push_down() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE products SET updated_at = now() WHERE group_id = NEW.id;
    RETURN NULL;
END;
$$;

CREATE TRIGGER product_groups_push_down AFTER UPDATE ON product_groups
    FOR EACH ROW EXECUTE FUNCTION product_groups_push_down();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS products_group_fields ON products;
DROP FUNCTION IF EXISTS products_take_group_fields();
DROP TRIGGER IF EXISTS product_groups_push_down ON product_groups;
DROP FUNCTION IF EXISTS product_groups_push_down();
DROP INDEX IF EXISTS products_group_size_unique;
ALTER TABLE products DROP CONSTRAINT IF EXISTS products_group_values_check;
SQL);

        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['account_id', 'group_id']);
            $table->dropColumn(['group_id', 'option1_value', 'option2_value']);
        });

        Rls::drop('product_groups');
        Schema::dropIfExists('product_groups');
    }
};
