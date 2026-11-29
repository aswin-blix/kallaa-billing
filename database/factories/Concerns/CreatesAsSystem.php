<?php

namespace Database\Factories\Concerns;

use App\Support\Tenancy\TenantContext;

/**
 * Factories write straight to tenant tables, which row-level security blocks
 * without an account context. Test and seed data is created as a system task.
 */
trait CreatesAsSystem
{
    public function create($attributes = [], $parent = null)
    {
        return app(TenantContext::class)->runAsSystem(fn () => parent::create($attributes, $parent));
    }

    public function createQuietly($attributes = [], $parent = null)
    {
        return app(TenantContext::class)->runAsSystem(fn () => parent::createQuietly($attributes, $parent));
    }
}
