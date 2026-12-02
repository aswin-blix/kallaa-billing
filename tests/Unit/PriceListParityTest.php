<?php

namespace Tests\Unit;

use App\Support\Sales\PriceLists;
use PHPUnit\Framework\TestCase;

/**
 * The billing screen (resources/js/lib/priceList.ts) must give a customer the same rate as the server.
 * tests/fixtures/price-list-parity.json holds the examples; resources/js/lib/priceList.test.ts checks the browser side.
 */
class PriceListParityTest extends TestCase
{
    public function test_the_server_gives_the_recorded_rates(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../fixtures/price-list-parity.json'), true);
        $this->assertNotEmpty($fixture['cases']);

        foreach ($fixture['cases'] as $i => $case) {
            $this->assertSame($case['expected'], PriceLists::price($case['storePrice'], $case['discountPct'], $case['fixed']), "case {$i}");
        }
    }
}
