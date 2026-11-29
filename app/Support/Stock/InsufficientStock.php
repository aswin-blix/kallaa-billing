<?php

namespace App\Support\Stock;

use RuntimeException;

class InsufficientStock extends RuntimeException
{
    public function __construct(public readonly string $productName, public readonly string $available)
    {
        parent::__construct(__('Not enough stock of :product (only :qty left).', ['product' => $productName, 'qty' => str_contains($available, '.') ? (rtrim(rtrim($available, '0'), '.') ?: '0') : $available]));
    }
}
