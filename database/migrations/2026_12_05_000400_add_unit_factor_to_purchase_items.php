<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 12G step 5 (c): purchases typed in packs. A line of "10 strips + 1 free" is kept in stock units
 * (150 + 15 tablets, as before); unit_factor remembers the unit it was typed in (15, or 1), so the
 * purchase shows again as 10 strips.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE purchase_items ADD COLUMN unit_factor numeric(12,4) NOT NULL DEFAULT 1');
        DB::statement('ALTER TABLE purchase_items ADD CONSTRAINT purchase_items_unit_factor_check CHECK (unit_factor > 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE purchase_items DROP COLUMN unit_factor');
    }
};
