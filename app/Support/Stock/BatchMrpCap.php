<?php

namespace App\Support\Stock;

use App\Models\Product;
use App\Support\Money\Price;

/**
 * The expected rate of each line of one bill or document, kept at or below the MRP of the batches
 * the line will be sold from (Phase 12E). An older batch can carry a lower MRP than the product's
 * current one, and shops may not sell above the MRP printed on the pack. Lines of the same product
 * are taken one after another, first expiry first, as StockLedger will. The counter does the same
 * (resources/js/lib/batches.ts).
 */
final class BatchMrpCap
{
    /** @var array<string, list<object{id: string, batch_no: string|null, expiry_date: string|null, mrp: string|null, qty: string}>> */
    private array $rows = [];

    /** @var array<string, numeric-string> */
    private array $taken = [];

    public function __construct(private readonly string $storeId, private readonly string $date) {}

    /**
     * @param  numeric-string  $expected
     * @param  numeric-string  $qty
     * @return numeric-string
     */
    public function apply(Product $product, string $expected, string $qty): string
    {
        if (! $product->track_batches) {
            return $expected;
        }
        $this->rows[$product->id] ??= Batches::fefoRows($this->storeId, $product->id, $this->date);
        $cap = Batches::coverMrp($this->rows[$product->id], $this->taken[$product->id] ?? '0', $qty);
        $this->taken[$product->id] = bcadd($this->taken[$product->id] ?? '0', $qty, 3);

        return $cap !== null && Price::compare($expected, $cap) > 0 ? $cap : $expected;
    }
}
