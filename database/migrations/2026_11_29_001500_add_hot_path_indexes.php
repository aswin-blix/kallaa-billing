<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Indexes for queries that ran as sequential scans (found in the 2026-11-29 audit):
 *  - a bill's / purchase's payments (bill detail, print, day cash), receipt allocations
 *  - the sales list and sales register (newest first per store)
 *  - weighing-scale labels: products.scale_key (the code without leading zeros, generated) with a
 *    unique index, matched by plain equality. "0123" and "123" are now the same code.
 *
 * Not added: indexes on lower(name) (pg_trgm) or ltrim(scale_code). Under row-level security
 * Postgres only uses an index condition built from leakproof functions, and lower(), ltrim() and
 * LIKE are not, so those indexes would never be used by the app (checked with EXPLAIN as kallaa_app's
 * policies vs. a superuser). Name searches scan one account's products, narrowed by account_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX IF NOT EXISTS sale_payments_sale_id_index ON sale_payments (sale_id)');
        DB::statement('CREATE INDEX IF NOT EXISTS sale_payments_receipt_id_index ON sale_payments (receipt_id) WHERE receipt_id IS NOT NULL');
        DB::statement('CREATE INDEX IF NOT EXISTS purchase_payments_purchase_id_index ON purchase_payments (purchase_id)');
        DB::statement('CREATE INDEX IF NOT EXISTS sales_store_id_sold_at_index ON sales (store_id, sold_at DESC)');

        DB::statement("ALTER TABLE products ADD COLUMN scale_key varchar(6) GENERATED ALWAYS AS (CASE WHEN scale_code IS NULL THEN NULL ELSE coalesce(nullif(ltrim(scale_code, '0'), ''), '0') END) STORED");
        DB::statement('CREATE UNIQUE INDEX products_account_id_scale_key_unique ON products (account_id, scale_key)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS products_account_id_scale_key_unique');
        DB::statement('ALTER TABLE products DROP COLUMN IF EXISTS scale_key');
        foreach (['sale_payments_sale_id_index', 'sale_payments_receipt_id_index', 'purchase_payments_purchase_id_index', 'sales_store_id_sold_at_index'] as $index) {
            DB::statement("DROP INDEX IF EXISTS {$index}");
        }
    }
};
