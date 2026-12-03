<?php

namespace App\Support\Reports;

use App\Models\Store;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The filters every report understands, read from the query string.
 *
 *  - from / to: dates (default: this month up to today)
 *  - store:     "current" (default), "all" (every store in the login), or one store id
 *  - by_store:  split rows per store when several stores are included
 *  - category:  optional category id (with its sub-categories)
 *  - sizes_together: one row per product with sizes instead of one per size (Phase 12F)
 */
final readonly class ReportFilters
{
    public const MAX_DAYS = 400;

    /** @param list<string> $storeIds */
    public function __construct(
        public string $from,
        public string $to,
        public string $store,
        public array $storeIds,
        public bool $byStore,
        public ?string $category,
        public bool $sizesTogether = false,
    ) {}

    public static function fromRequest(Request $request, TenantContext $context): self
    {
        $date = fn (mixed $v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
        $today = now()->toDateString();

        $to = min($date($request->query('to')) ?? $today, $today);
        $from = $date($request->query('from')) ?? now()->startOfMonth()->toDateString();
        if ($from > $to) {
            $from = $to;
        }
        // Keep the range sensible so one request can't scan years of data.
        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) > self::MAX_DAYS) {
            $from = Carbon::parse($to)->subDays(self::MAX_DAYS)->toDateString();
        }

        $allowed = $context->storeIds();
        $current = $context->requireCurrentStoreId();
        $store = (string) $request->query('store', 'current');

        [$store, $storeIds] = match (true) {
            $store === 'all' && count($allowed) > 1 => ['all', $allowed],
            in_array($store, $allowed, true) => [$store, [$store]],
            default => ['current', [$current]],
        };

        $category = $request->query('category');

        return new self(
            from: $from,
            to: $to,
            store: $store,
            storeIds: $storeIds,
            byStore: count($storeIds) > 1 && $request->boolean('by_store'),
            category: is_string($category) && $category !== '' ? $category : null,
            sizesTogether: $request->boolean('sizes_together'),
        );
    }

    public function isConsolidated(): bool
    {
        return count($this->storeIds) > 1;
    }

    /** @return array<string, string> store id → name, for the stores in this report */
    public function storeNames(): array
    {
        return Store::query()->whereIn('id', $this->storeIds)->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'store' => $this->store,
            'by_store' => $this->byStore,
            'category' => $this->category,
            'sizes_together' => $this->sizesTogether,
        ];
    }
}
