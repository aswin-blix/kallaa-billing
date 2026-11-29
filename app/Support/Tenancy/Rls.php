<?php

namespace App\Support\Tenancy;

use Illuminate\Support\Facades\DB;

/**
 * Row-level security helpers used by migrations.
 *
 * Every tenant table gets FORCE ROW LEVEL SECURITY, so even the schema owner is
 * filtered. Rows are visible only when the session's app.account_id (and, for
 * store tables, app.store_ids) match, or when app.bypass = 'on' (system tasks
 * such as login lookups and seeding, see TenantContext::runAsSystem()).
 */
class Rls
{
    /** Table that belongs to an account (masters, users, licences). */
    public static function forAccountTable(string $table, string $column = 'account_id'): void
    {
        self::apply($table, "app_bypass() OR {$column} = app_account_id()");
    }

    /** Platform-only table (admin audit log): visible to system tasks and the admin area only, never to shops. */
    public static function forPlatformTable(string $table): void
    {
        self::apply($table, 'app_bypass()');
    }

    /** Table that belongs to one store of an account (transactions, devices, sequences). */
    public static function forStoreTable(string $table): void
    {
        self::apply(
            $table,
            'app_bypass() OR (account_id = app_account_id() AND store_id = ANY (app_store_ids()))'
        );
    }

    /**
     * Table whose rows belong to two stores of one account (store-to-store transfers):
     * visible to the sending store (store_id) and the receiving store (to_store_id).
     * Only the sending store may insert rows: a restrictive policy is AND-ed with the one above,
     * so a receiving store cannot invent a transfer "from" another store.
     */
    public static function forTwoStoreTable(string $table): void
    {
        self::apply(
            $table,
            'app_bypass() OR (account_id = app_account_id() AND (store_id = ANY (app_store_ids()) OR to_store_id = ANY (app_store_ids())))'
        );
        DB::statement("DROP POLICY IF EXISTS sender_inserts ON {$table}");
        DB::statement(
            "CREATE POLICY sender_inserts ON {$table} AS RESTRICTIVE FOR INSERT WITH CHECK (app_bypass() OR store_id = ANY (app_store_ids()))"
        );
    }

    public static function drop(string $table): void
    {
        DB::statement("DROP POLICY IF EXISTS tenant_isolation ON {$table}");
        DB::statement("DROP POLICY IF EXISTS sender_inserts ON {$table}");
        DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
    }

    private static function apply(string $table, string $predicate): void
    {
        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        DB::statement("DROP POLICY IF EXISTS tenant_isolation ON {$table}");
        DB::statement(
            "CREATE POLICY tenant_isolation ON {$table} USING ({$predicate}) WITH CHECK ({$predicate})"
        );
    }
}
