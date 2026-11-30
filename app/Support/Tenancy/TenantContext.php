<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Who the current request (or queue job) is acting for.
 *
 * The values are mirrored into PostgreSQL session settings (app.account_id,
 * app.store_ids, app.bypass) that the row-level security policies read, and
 * into Eloquent global scopes (BelongsToAccount / BelongsToStore). Both layers
 * fail closed: with no context, tenant tables return no rows.
 *
 * Settings are session-level on the connection, so they are cleared at the end
 * of every request and around every queue job (see AppServiceProvider).
 * Do not put a transaction-pooling proxy (PgBouncer) in front of the app.
 */
class TenantContext
{
    private ?string $accountId = null;

    /** @var list<string> */
    private array $storeIds = [];

    private ?string $currentStoreId = null;

    private int $systemDepth = 0;

    /**
     * @param  list<string>  $storeIds  stores the user may see
     */
    public function set(string $accountId, array $storeIds, ?string $currentStoreId = null): void
    {
        if ($currentStoreId !== null && ! in_array($currentStoreId, $storeIds, true)) {
            throw new RuntimeException('The current store must be one of the allowed stores.');
        }

        $this->accountId = $accountId;
        $this->storeIds = $storeIds;
        $this->currentStoreId = $currentStoreId;
        $this->apply();
    }

    /** Narrow the view to a single store (e.g. a manager switching stores). */
    public function switchStore(string $storeId): void
    {
        if (! in_array($storeId, $this->storeIds, true)) {
            throw new RuntimeException('That store is not available to this user.');
        }

        $this->currentStoreId = $storeId;
    }

    public function clear(): void
    {
        $this->accountId = null;
        $this->storeIds = [];
        $this->currentStoreId = null;
        $this->systemDepth = 0;
        $this->apply();
    }

    /**
     * Run trusted platform code (login lookups, seeding, platform admin) without
     * tenant filtering. Keep the callback small.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function runAsSystem(callable $callback): mixed
    {
        $this->systemDepth++;
        $this->apply();

        try {
            return $callback();
        } finally {
            $this->systemDepth--;
            $this->apply();
        }
    }

    /**
     * Run code as a given account and stores, then restore the previous context.
     *
     * @template T
     *
     * @param  list<string>  $storeIds
     * @param  callable(): T  $callback
     * @return T
     */
    public function runAs(string $accountId, array $storeIds, ?string $currentStoreId, callable $callback): mixed
    {
        $previous = [$this->accountId, $this->storeIds, $this->currentStoreId, $this->systemDepth];
        $this->systemDepth = 0;
        $this->set($accountId, $storeIds, $currentStoreId);

        try {
            return $callback();
        } finally {
            [$this->accountId, $this->storeIds, $this->currentStoreId, $this->systemDepth] = $previous;
            $this->apply();
        }
    }

    public function accountId(): ?string
    {
        return $this->accountId;
    }

    /** @return list<string> */
    public function storeIds(): array
    {
        return $this->storeIds;
    }

    public function currentStoreId(): ?string
    {
        return $this->currentStoreId;
    }

    public function hasAccount(): bool
    {
        return $this->accountId !== null;
    }

    public function isSystem(): bool
    {
        return $this->systemDepth > 0;
    }

    public function requireAccountId(): string
    {
        return $this->accountId ?? throw new RuntimeException('No account selected for this request.');
    }

    public function requireCurrentStoreId(): string
    {
        return $this->currentStoreId ?? throw new RuntimeException('No store selected for this request.');
    }

    /** Push the current values into the database session. */
    public function apply(?Connection $connection = null): void
    {
        $connection ??= DB::connection();

        // Row-level security is what keeps accounts apart; on any other database it simply isn't there,
        // so refuse to run rather than serve every account's rows.
        if ($connection->getDriverName() !== 'pgsql') {
            throw new RuntimeException("Kallaa needs PostgreSQL (row-level security); connection '{$connection->getName()}' is {$connection->getDriverName()}.");
        }

        $connection->select(
            "select set_config('app.account_id', ?, false), set_config('app.store_ids', ?, false), set_config('app.bypass', ?, false)",
            [
                $this->accountId ?? '',
                implode(',', $this->storeIds),
                $this->isSystem() ? 'on' : '',
            ],
        );
    }

    /** True when there is something to restore on a fresh database connection. */
    public function isActive(): bool
    {
        return $this->accountId !== null || $this->isSystem();
    }
}
