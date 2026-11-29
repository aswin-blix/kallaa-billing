<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SQL helpers read by every row-level security policy.
 * Values are set per connection by App\Support\Tenancy\TenantContext.
 * An unset or empty value means "no access" (policies fail closed).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION app_bypass() RETURNS boolean
LANGUAGE sql STABLE AS $$
  SELECT coalesce(current_setting('app.bypass', true), '') = 'on'
$$;

CREATE OR REPLACE FUNCTION app_account_id() RETURNS uuid
LANGUAGE sql STABLE AS $$
  SELECT nullif(current_setting('app.account_id', true), '')::uuid
$$;

CREATE OR REPLACE FUNCTION app_store_ids() RETURNS uuid[]
LANGUAGE sql STABLE AS $$
  SELECT coalesce(
    string_to_array(nullif(current_setting('app.store_ids', true), ''), ',')::uuid[],
    '{}'::uuid[]
  )
$$;
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS app_store_ids(); DROP FUNCTION IF EXISTS app_account_id(); DROP FUNCTION IF EXISTS app_bypass();');
    }
};
