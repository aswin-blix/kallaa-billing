<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12G step 2: what kind of medicine a product is (App\Support\Catalogue\DrugDetails).
 *
 *  - drug_schedule: H, H1, X or C under the Drugs Rules, 1945; null for everything else.
 *  - manufacturer: who made it. Rule 65 asks for it in sale records of scheduled medicines and in
 *    purchase records. Not the same as the brand.
 *  - composition: the salt ("Paracetamol 500 mg"), so the same medicine from another maker can be found.
 *  - is_narcotic: also under the NDPS Act (a medicine can be Schedule H1 and narcotic).
 *
 * On product_groups too: the sizes of one medicine share all four, and the database copies them onto
 * every size like the name and brand (products_take_group_fields is replaced here).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['products', 'product_groups'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('drug_schedule', 2)->nullable();
                $table->string('manufacturer', 120)->nullable();
                $table->string('composition', 200)->nullable();
                $table->boolean('is_narcotic')->default(false);
            });
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_drug_schedule_check CHECK (drug_schedule IS NULL OR drug_schedule IN ('H', 'H1', 'X', 'C'))");
        }
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_service_no_drug_check CHECK (item_type = 'goods' OR (drug_schedule IS NULL AND NOT is_narcotic))");

        DB::unprepared($this->groupFieldsFunction(<<<'SQL'
    NEW.drug_schedule := g.drug_schedule;
    NEW.manufacturer := g.manufacturer;
    NEW.composition := g.composition;
    NEW.is_narcotic := g.is_narcotic;
SQL));
        // Sizes already in a group take the group's (empty) values through the trigger.
        DB::statement('UPDATE products SET updated_at = updated_at WHERE group_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::unprepared($this->groupFieldsFunction(''));
        DB::statement('ALTER TABLE products DROP CONSTRAINT IF EXISTS products_service_no_drug_check');
        foreach (['products', 'product_groups'] as $name) {
            DB::statement("ALTER TABLE {$name} DROP CONSTRAINT IF EXISTS {$name}_drug_schedule_check");
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['drug_schedule', 'manufacturer', 'composition', 'is_narcotic']);
            });
        }
    }

    /**
     * The function from 2026_12_03_000300, with extra shared fields.
     *
     * @param  literal-string  $extra
     * @return literal-string
     */
    private function groupFieldsFunction(string $extra): string
    {
        return <<<SQL
CREATE OR REPLACE FUNCTION products_take_group_fields() RETURNS trigger LANGUAGE plpgsql AS \$\$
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
{$extra}

    RETURN NEW;
END;
\$\$;
SQL;
    }
};
