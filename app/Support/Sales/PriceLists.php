<?php

namespace App\Support\Sales;

use App\Models\Customer;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Support\Stock\StockLedger;

/**
 * Price lists: wholesale and dealer rates per customer.
 *
 * A customer's rate for an item is, in order:
 *  1. the list's fixed rate for that item, if it has one;
 *  2. otherwise the store's selling price less the list's "% below" rule, rounded to the paisa
 *     (half away from zero);
 *  3. otherwise the store's selling price.
 * A switched-off list counts as no list. Rates are on the same basis as the selling price
 * (with or without tax, as the item says). Mirrored by listPrice() in resources/js/lib/priceList.ts;
 * tests/fixtures/price-list-parity.json holds the examples both sides must agree on.
 */
final class PriceLists
{
    /**
     * @return numeric-string
     */
    public static function price(string $storePrice, string $discountPct, ?string $fixed): string
    {
        if ($fixed !== null && $fixed !== '') {
            return StockLedger::dec($fixed, 2);
        }
        $price = StockLedger::dec($storePrice, 2);
        $pct = StockLedger::dec($discountPct, 2);
        if (bccomp($pct, '0', 2) <= 0) {
            return $price;
        }

        /** @var numeric-string */
        return bcround(bcdiv(bcmul($price, bcsub('100', $pct, 2), 8), '100', 8), 2);
    }

    /** The active list a customer buys at, or null. */
    public static function of(?Customer $customer): ?PriceList
    {
        if ($customer === null || $customer->price_list_id === null) {
            return null;
        }
        $list = PriceList::query()->find($customer->price_list_id);

        return $list !== null && $list->is_active ? $list : null;
    }

    /**
     * Fixed rates in a list, by product id (all of them, or only the given products).
     *
     * @param  list<string>|null  $productIds
     * @return array<string, string>
     */
    public static function fixedPrices(PriceList $list, ?array $productIds = null): array
    {
        return PriceListItem::query()
            ->where('price_list_id', $list->id)
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds))
            ->pluck('price', 'product_id')
            ->map(fn ($price) => StockLedger::dec((string) $price, 2))
            ->all();
    }

    /**
     * A list as the billing screen uses it (online and in the offline catalogue).
     *
     * @param  list<string>|null  $productIds
     * @return array{id: string, name: string, discount_pct: string, prices: array<string, string>}
     */
    public static function present(PriceList $list, ?array $productIds = null): array
    {
        return [
            'id' => $list->id,
            'name' => $list->name,
            'discount_pct' => StockLedger::dec((string) $list->discount_pct, 2),
            // An empty map goes out as [] in JSON; the browser reads both the same way.
            'prices' => self::fixedPrices($list, $productIds),
        ];
    }
}
