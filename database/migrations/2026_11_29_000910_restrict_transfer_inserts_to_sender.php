<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Re-apply the two-store policies so only the sending store can insert transfer rows
 * (adds the restrictive sender_inserts policy to databases migrated before it existed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Rls::forTwoStoreTable('stock_transfers');
        Rls::forTwoStoreTable('stock_transfer_items');
    }

    public function down(): void
    {
        foreach (['stock_transfers', 'stock_transfer_items'] as $table) {
            DB::statement("DROP POLICY IF EXISTS sender_inserts ON {$table}");
        }
    }
};
