<?php

namespace Tests;

use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /**
     * Read or write tenant data from a test without an account context
     * (row-level security would otherwise hide every row).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function asSystem(callable $callback): mixed
    {
        return app(TenantContext::class)->runAsSystem($callback);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
