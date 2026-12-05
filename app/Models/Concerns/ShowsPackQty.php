<?php

namespace App\Models\Concerns;

use App\Models\Product;
use App\Support\Stock\PackQty;
use App\Support\Stock\StockLedger;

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
        return $this->labelOf($this->qty);
    }

    /**
     * Any quantity of this line (free, returned) read the same way as its qty.
     *
     * @param  numeric-string  $qty  in stock units
     */
    public function labelOf(string $qty): string
    {
        return PackQty::label($qty, $this->unit_factor, $this->product?->unit?->short_name, $this->product?->secondaryUnit?->short_name);
    }

    /**
     * The unit to show this line in when it is opened again: 'pack' when it was typed in packs of the
     * product's current size, otherwise 'base' (stock units).
     */
    public function typedUnit(): string
    {
        $pack = $this->product?->secondary_unit_factor;

        return bccomp($this->unit_factor, '1', 4) !== 0 && $pack !== null && bccomp($this->unit_factor, StockLedger::dec($pack, 4), 4) === 0
            ? 'pack' : 'base';
    }

    /**
     * A quantity of this line (qty, free_qty, a returned qty) in the unit it was typed in.
     *
     * @param  numeric-string  $qty  in stock units
     * @return numeric-string
     */
    public function inTypedUnit(string $qty): string
    {
        return $this->typedUnit() === 'pack' ? bcdiv($qty, $this->unit_factor, 3) : StockLedger::dec($qty, 3);
    }

    /**
     * A quantity typed against this line (a return) in stock units. 'pack' counts in the pack size the
     * line itself was typed in, whatever the product's pack is today.
     *
     * @param  numeric-string  $qty
     * @return numeric-string
     */
    public function fromTypedUnit(string $qty, mixed $unit): string
    {
        return $unit === 'pack' && bccomp($this->unit_factor, '1', 4) !== 0 ? bcmul($qty, $this->unit_factor, 3) : $qty;
    }

    /**
     * The pack this line was typed in and its size at the time (for a return in strips); nulls when it
     * was typed in stock units.
     *
     * @return array{pack_unit: string|null, pack_size: string|null}
     */
    public function typedPack(): array
    {
        $pack = bccomp($this->unit_factor, '1', 4) !== 0 ? $this->product?->secondaryUnit?->short_name : null;

        return ['pack_unit' => $pack, 'pack_size' => $pack !== null ? $this->unit_factor : null];
    }

    /** The pack the rate is for ("strip"), or null for a rate per stock unit. */
    public function rateUnit(): ?string
    {
        return bccomp($this->rate_per, '1', 4) === 0 ? null : $this->product?->secondaryUnit?->short_name;
    }
}
