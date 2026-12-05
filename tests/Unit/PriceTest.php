<?php

namespace Tests\Unit;

use App\Support\Money\Price;
use PHPUnit\Framework\TestCase;

/** Phase 12G step 5: prices are kept to 6 decimals and read back with only the decimals they have. */
class PriceTest extends TestCase
{
    public function test_prices_keep_six_decimals_and_show_at_least_two(): void
    {
        $this->assertSame('3.333333', Price::of('3.3333333'));
        $this->assertSame('3.333334', Price::of('3.3333335'));
        $this->assertSame('3.333333', Price::show('3.333333'));
        $this->assertSame('50.00', Price::show('50.000000'));
        $this->assertSame('8.25', Price::show('8.250000'));
        $this->assertSame('0.00', Price::show('0'));
        $this->assertSame('12.5005', Price::show(12.5005));
    }

    public function test_prices_compare_to_six_decimals(): void
    {
        $this->assertSame(1, Price::compare('3.333334', '3.333333'));
        $this->assertSame(0, Price::compare('50', '50.000000'));
        $this->assertSame(-1, Price::compare('3.33', '3.333333'));
    }
}
