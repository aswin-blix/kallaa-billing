<?php

namespace Tests\Unit;

use App\Support\Stock\StockLedger;
use PHPUnit\Framework\TestCase;

class StockLedgerDecTest extends TestCase
{
    public function test_floats_are_rounded_once_from_their_decimal_form(): void
    {
        $this->assertSame('1.00', StockLedger::dec(1.00499, 2));
        $this->assertSame('1.01', StockLedger::dec(1.005, 2));
        $this->assertSame('0.000', StockLedger::dec(0.00001, 3));
        $this->assertSame('-2.50', StockLedger::dec(-2.4999999, 2));
        $this->assertSame('12345678.90', StockLedger::dec(12345678.9, 2));
        $this->assertSame('1.25', StockLedger::dec('1.245', 2));
        $this->assertSame('0.00', StockLedger::dec(null, 2));
    }
}
