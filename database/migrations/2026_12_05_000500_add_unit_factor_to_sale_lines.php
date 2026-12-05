<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 12G step 5 (d): bills (and office documents) typed in packs, as purchases are (decision #111).
 * A counter line of "2 strips" is kept as 30 tablets; unit_factor remembers the pack size it was typed
 * in (15, or 1), so the bill prints "2 strip" and a loose line "5 pcs".
 */
return new class extends Migration
{
    private const TABLES = ['sale_items', 'sale_document_items'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            DB::statement("ALTER TABLE {$name} ADD COLUMN unit_factor numeric(12,4) NOT NULL DEFAULT 1");
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_unit_factor_check CHECK (unit_factor > 0)");
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            DB::statement("ALTER TABLE {$name} DROP COLUMN unit_factor");
        }
    }
};
