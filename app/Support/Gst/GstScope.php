<?php

namespace App\Support\Gst;

use App\Models\Store;
use App\Support\Tenancy\TenantContext;

/**
 * Whose return is being prepared. A GST return is filed per GSTIN, not per shop: stores of the
 * account that share the current store's GSTIN go into one return. A manager only reaches their
 * own stores, so $hiddenStores says how many stores of the GSTIN are left out.
 */
final readonly class GstScope
{
    /** @param list<string> $storeIds */
    private function __construct(
        public Store $store,
        public array $storeIds,
        public int $hiddenStores,
    ) {}

    public static function current(TenantContext $context): self
    {
        $store = Store::query()->findOrFail($context->requireCurrentStoreId());
        if ($store->gstStatus() === Store::GST_UNREGISTERED) {
            return new self($store, [$store->id], 0);
        }

        /** @var list<string> $sameGstin */
        $sameGstin = Store::query()->where('gstin', $store->gstin)->orderBy('name')->pluck('id')->all();
        $reachable = array_values(array_intersect($sameGstin, $context->storeIds()));

        return new self($store, $reachable, count($sameGstin) - count($reachable));
    }

    /** @return list<string> */
    public function storeNames(): array
    {
        /** @var list<string> $names */
        $names = Store::query()->whereIn('id', $this->storeIds)->orderBy('name')->pluck('name')->all();

        return $names;
    }
}
