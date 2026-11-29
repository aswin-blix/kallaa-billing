<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\RefreshDatabase as BaseRefreshDatabase;

/**
 * Laravel's RefreshDatabase, but migrations run as the schema owner
 * (pgsql_owner) while tests talk to the database as the app role, exactly as
 * in production. That way row-level security is active in every test.
 */
trait RefreshDatabase
{
    use BaseRefreshDatabase {
        migrateFreshUsing as baseMigrateFreshUsing;
    }

    /** @return array<string, mixed> */
    protected function migrateFreshUsing(): array
    {
        return [...$this->baseMigrateFreshUsing(), '--database' => 'pgsql_owner'];
    }
}
