<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Money and stock documents are cancelled, never deleted (audit L18). The app role loses DELETE on the
 * ones the app never deletes, and where the app does delete a little, a restrictive policy allows only that:
 *  - purchases / purchase_items: drafts only (Delete draft, re-saving a draft's lines)
 *  - sale_payments: rows that came from a receipt (cancelling a receipt removes its allocations)
 * The app role can't write to migrations at all.
 */
return new class extends Migration
{
    private const NO_DELETE = [
        'sales', 'sale_items', 'receipts', 'purchase_payments', 'stock_movements', 'expenses',
        'stock_adjustments', 'stock_adjustment_items', 'processings', 'processing_items',
        'stock_transfers', 'stock_transfer_items', 'price_changes',
    ];

    public function up(): void
    {
        $app = $this->appRole();

        foreach (self::NO_DELETE as $table) {
            DB::statement("REVOKE DELETE ON {$table} FROM {$app}");
        }
        DB::statement("REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON migrations FROM {$app}");

        DB::statement("CREATE POLICY delete_drafts_only ON purchases AS RESTRICTIVE FOR DELETE USING (status = 'draft')");
        DB::statement("CREATE POLICY delete_draft_lines_only ON purchase_items AS RESTRICTIVE FOR DELETE
            USING (EXISTS (SELECT 1 FROM purchases p WHERE p.id = purchase_items.purchase_id AND p.status = 'draft'))");
        DB::statement('CREATE POLICY delete_receipt_payments_only ON sale_payments AS RESTRICTIVE FOR DELETE USING (receipt_id IS NOT NULL)');
    }

    public function down(): void
    {
        $app = $this->appRole();

        DB::statement('DROP POLICY IF EXISTS delete_receipt_payments_only ON sale_payments');
        DB::statement('DROP POLICY IF EXISTS delete_draft_lines_only ON purchase_items');
        DB::statement('DROP POLICY IF EXISTS delete_drafts_only ON purchases');
        DB::statement("GRANT INSERT, UPDATE, DELETE ON migrations TO {$app}");
        foreach (self::NO_DELETE as $table) {
            DB::statement("GRANT DELETE ON {$table} TO {$app}");
        }
    }

    private function appRole(): string
    {
        $role = (string) config('database.connections.pgsql.username');
        if (! preg_match('/^[a-z_][a-z0-9_]*$/', $role)) {
            throw new RuntimeException('Unexpected app database role name.');
        }

        return $role;
    }
};
