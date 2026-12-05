<?php

namespace App\Models\Concerns;

use App\Models\Product;
use App\Support\Stock\PackQty;

/**
 * A bill, document or purchase line typed in packs reads "2 strip + 5 pcs"; its rate "per strip"
 * (decisions #108, #111). Needs product.unit and product.secondaryUnit loaded.
 *
 * @property numeric-string $qty
 * @property numeric-string $rate_per
 * @property numeric-string $unit_factor
 * @property-read Product|null $product
 */
trait ShowsPackQty
{
    /** "2 strip + 5 pcs", or "5 pcs" for a line typed in stock units. */
    public function qtyLabel(): string
    {
        return PackQty::label($this->qty, $this->unit_factor, $this->product?->unit?->short_name, $this->product?->secondaryUnit?->short_name);
    }

    /** The pack the rate is for ("strip"), or null for a rate per stock unit. */
    public function rateUnit(): ?string
    {
        return bccomp($this->rate_per, '1', 4) === 0 ? null : $this->product?->secondaryUnit?->short_name;
    }
}
