<?php

namespace App\Support\Stock;

use RuntimeException;

class InsufficientStock extends RuntimeException
{
    /**
     * @param  string  $available  stock that could be used
     * @param  string  $expired  more stock of this product that has expired (batches, Phase 12E): it is never sold by itself
     */
    public function __construct(public readonly string $productName, public readonly string $available, public readonly string $expired = '0')
    {
        parent::__construct(bccomp(StockLedger::dec($expired, 3), '0', 3) > 0
            ? __('Not enough stock of :product (only :qty left; :expired more has expired).', ['product' => $productName, 'qty' => self::trim($available), 'expired' => self::trim($expired)])
            : __('Not enough stock of :product (only :qty left).', ['product' => $productName, 'qty' => self::trim($available)]));
    }

    private static function trim(string $qty): string
    {
        return str_contains($qty, '.') ? (rtrim(rtrim($qty, '0'), '.') ?: '0') : $qty;
    }
}
