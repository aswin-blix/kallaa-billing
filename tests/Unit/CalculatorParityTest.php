<?php

namespace Tests\Unit;

use App\Support\Purchases\PurchaseCalculator;
use App\Support\Sales\SaleCalculator;
use PHPUnit\Framework\TestCase;

/**
 * The billing screen and purchase form (resources/js/lib/sale.ts, purchase.ts) must show the same
 * paise as the server. tests/fixtures/calculator-parity.json holds inputs with the server's answers;
 * this test checks the PHP side, resources/js/lib/calculators.test.ts checks the browser side.
 *
 * After a deliberate change to the maths, regenerate it:  UPDATE_PARITY_FIXTURE=1 php artisan test --filter=CalculatorParity
 */
class CalculatorParityTest extends TestCase
{
    private const FIXTURE = __DIR__.'/../fixtures/calculator-parity.json';

    public function test_server_calculators_still_give_the_recorded_answers(): void
    {
        if (getenv('UPDATE_PARITY_FIXTURE')) {
            // One case per line: small, and a change shows up as a readable diff.
            $data = $this->generate();
            $lines = fn (array $cases) => implode(",\n", array_map(fn ($c) => '    '.json_encode($c, JSON_UNESCAPED_SLASHES), $cases));
            file_put_contents(self::FIXTURE, "{\n\"sales\": [\n".$lines($data['sales'])."\n],\n\"purchases\": [\n".$lines($data['purchases'])."\n]\n}\n");
        }

        $fixture = json_decode((string) file_get_contents(self::FIXTURE), true);
        $this->assertNotEmpty($fixture['sales']);

        foreach ($fixture['sales'] as $i => $case) {
            $this->assertSame($case['expected'], $this->sale($case['input']), "sale case {$i}");
        }
        foreach ($fixture['purchases'] as $i => $case) {
            $this->assertSame($case['expected'], $this->purchase($case['input']), "purchase case {$i}");
        }
    }

    public function test_shares_add_up_and_never_push_a_line_below_zero(): void
    {
        $fixture = json_decode((string) file_get_contents(self::FIXTURE), true);

        foreach ($fixture['sales'] as $i => $case) {
            $r = (new SaleCalculator)->calculate($case['input']['lines'], $case['input']['billDiscount'], $case['input']['isTaxInvoice'], $case['input']['isInterstate']);
            $shares = '0';
            foreach ($r['lines'] as $line) {
                $shares = bcadd($shares, $line['bill_discount_share'], 2);
                $this->assertGreaterThanOrEqual(0, bccomp($line['taxable_amount'], '0', 2), "sale case {$i}: line went negative");
                $this->assertGreaterThanOrEqual(0, bccomp($line['bill_discount_share'], '0', 2), "sale case {$i}");
            }
            $this->assertSame($r['totals']['bill_discount'], $shares, "sale case {$i}: shares don't add up");
        }

        foreach ($fixture['purchases'] as $i => $case) {
            $r = (new PurchaseCalculator)->calculate($case['input']['lines'], $case['input']['pricesIncludeTax'], $case['input']['isInterstate'], $case['input']['otherCharges'], $case['input']['claimsInputTax']);
            foreach ($r['lines'] as $line) {
                $this->assertGreaterThanOrEqual(0, bccomp($line['unit_cost'], '0', 4), "purchase case {$i}: negative cost");
            }
        }
    }

    public function test_a_deduction_bigger_than_the_goods_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new PurchaseCalculator)->calculate([['qty' => '1', 'rate' => '10', 'gst_rate' => '0']], false, false, '-10.01', true);
    }

    /** @return array<string, mixed> */
    private function sale(array $input): array
    {
        $r = (new SaleCalculator)->calculate($input['lines'], $input['billDiscount'], $input['isTaxInvoice'], $input['isInterstate']);

        return [
            'lines' => array_map(fn ($l) => [
                'gross' => $l['gross_amount'], 'discount' => $l['discount_amount'], 'billDiscountShare' => $l['bill_discount_share'],
                'taxable' => $l['taxable_amount'], 'tax' => $l['tax_amount'], 'total' => $l['line_total'],
            ], $r['lines']),
            'totals' => [
                'qty' => $r['totals']['total_qty'], 'gross' => $r['totals']['gross_amount'], 'lineDiscount' => $r['totals']['line_discount'],
                'billDiscount' => $r['totals']['bill_discount'], 'taxable' => $r['totals']['taxable_amount'],
                'cgst' => $r['totals']['cgst_amount'], 'sgst' => $r['totals']['sgst_amount'], 'igst' => $r['totals']['igst_amount'],
                'roundOff' => $r['totals']['round_off'], 'grandTotal' => $r['totals']['grand_total'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function purchase(array $input): array
    {
        $r = (new PurchaseCalculator)->calculate($input['lines'], $input['pricesIncludeTax'], $input['isInterstate'], $input['otherCharges'], $input['claimsInputTax']);

        return [
            'lines' => array_map(fn ($l) => [
                'gross' => $l['gross_amount'], 'discount' => $l['discount_amount'], 'taxable' => $l['taxable_amount'],
                'tax' => $l['tax_amount'], 'total' => $l['line_total'], 'unitCost' => $l['unit_cost'],
            ], $r['lines']),
            'totals' => [
                'gross' => $r['totals']['gross_amount'], 'discount' => $r['totals']['discount_amount'], 'taxable' => $r['totals']['taxable_amount'],
                'cgst' => $r['totals']['cgst_amount'], 'sgst' => $r['totals']['sgst_amount'], 'igst' => $r['totals']['igst_amount'],
                'other' => $r['totals']['other_charges'], 'roundOff' => $r['totals']['round_off'], 'grandTotal' => $r['totals']['grand_total'],
            ],
        ];
    }

    /** Hand-picked cases from the 2026-11-29 audit plus seeded random bills. */
    private function generate(): array
    {
        mt_srand(20261129);
        $rates = ['0', '5', '12', '18', '28', '40', '3', '0.25'];
        $money = fn (int $max, int $places = 2) => number_format(mt_rand(1, $max * 10 ** $places) / 10 ** $places, $places, '.', '');

        $sales = [
            ['lines' => [['qty' => '1.005', 'rate' => '1.00', 'discount_pct' => '0', 'gst_rate' => '5', 'price_includes_tax' => true]], 'billDiscount' => '0', 'isTaxInvoice' => true, 'isInterstate' => false],
            ['lines' => [['qty' => '5', 'rate' => '186.77', 'discount_pct' => '0', 'gst_rate' => '18', 'price_includes_tax' => true]], 'billDiscount' => '0', 'isTaxInvoice' => true, 'isInterstate' => false],
            ['lines' => [
                ['qty' => '4.254', 'rate' => '7.74', 'discount_pct' => '17.88', 'gst_rate' => '5', 'price_includes_tax' => true],
                ['qty' => '4.979', 'rate' => '390.47', 'discount_pct' => '0', 'gst_rate' => '40', 'price_includes_tax' => true],
                ['qty' => '4', 'rate' => '391.30', 'discount_pct' => '0', 'gst_rate' => '12', 'price_includes_tax' => true],
                ['qty' => '3.050', 'rate' => '40.90', 'discount_pct' => '0', 'gst_rate' => '3', 'price_includes_tax' => false],
            ], 'billDiscount' => '11.35', 'isTaxInvoice' => true, 'isInterstate' => false],
            ['lines' => [['qty' => '1.0005', 'rate' => '10.005', 'discount_pct' => '2.505', 'gst_rate' => '18', 'price_includes_tax' => false]], 'billDiscount' => '0', 'isTaxInvoice' => true, 'isInterstate' => true],
            // Bill discount remainder must not push a tiny or free last line below zero.
            ['lines' => [
                ['qty' => '1', 'rate' => '100', 'discount_pct' => '0', 'gst_rate' => '18', 'price_includes_tax' => false],
                ['qty' => '1', 'rate' => '100', 'discount_pct' => '0', 'gst_rate' => '18', 'price_includes_tax' => false],
                ['qty' => '1', 'rate' => '100', 'discount_pct' => '0', 'gst_rate' => '18', 'price_includes_tax' => false],
                ['qty' => '1', 'rate' => '0.01', 'discount_pct' => '0', 'gst_rate' => '18', 'price_includes_tax' => false],
            ], 'billDiscount' => '152', 'isTaxInvoice' => true, 'isInterstate' => false],
            ['lines' => [
                ['qty' => '1', 'rate' => '100', 'discount_pct' => '0', 'gst_rate' => '5', 'price_includes_tax' => true],
                ['qty' => '1', 'rate' => '100', 'discount_pct' => '0', 'gst_rate' => '5', 'price_includes_tax' => true],
                ['qty' => '1', 'rate' => '100', 'discount_pct' => '0', 'gst_rate' => '5', 'price_includes_tax' => true],
                ['qty' => '1', 'rate' => '0', 'discount_pct' => '0', 'gst_rate' => '5', 'price_includes_tax' => true],
            ], 'billDiscount' => '100', 'isTaxInvoice' => true, 'isInterstate' => false],
            ['lines' => [
                ['qty' => '1', 'rate' => '33.33', 'discount_pct' => '0', 'gst_rate' => '0', 'price_includes_tax' => true],
                ['qty' => '1', 'rate' => '33.33', 'discount_pct' => '0', 'gst_rate' => '0', 'price_includes_tax' => true],
                ['qty' => '1', 'rate' => '33.34', 'discount_pct' => '0', 'gst_rate' => '0', 'price_includes_tax' => true],
            ], 'billDiscount' => '100', 'isTaxInvoice' => false, 'isInterstate' => false],
            // Rates per pack (rate_per, LineAmount): a ₹50 strip of 15 sold whole, 5 loose (₹16.66, rounded
            // down), and a pack price with a line discount and a bill discount.
            ['lines' => [
                ['qty' => '15', 'rate' => '50', 'rate_per' => '15', 'discount_pct' => '0', 'gst_rate' => '5', 'price_includes_tax' => true],
                ['qty' => '5', 'rate' => '50', 'rate_per' => '15', 'discount_pct' => '0', 'gst_rate' => '5', 'price_includes_tax' => true],
                ['qty' => '7', 'rate' => '126.40', 'rate_per' => '10', 'discount_pct' => '10', 'gst_rate' => '12', 'price_includes_tax' => false],
                ['qty' => '2', 'rate' => '45', 'discount_pct' => '0', 'gst_rate' => '18', 'price_includes_tax' => true],
            ], 'billDiscount' => '3.50', 'isTaxInvoice' => true, 'isInterstate' => false],
        ];
        for ($i = 0; $i < 120; $i++) {
            $lines = [];
            for ($n = mt_rand(1, 6); $n > 0; $n--) {
                $lines[] = [
                    'qty' => mt_rand(0, 2) ? (string) mt_rand(1, 20) : $money(10, 3),
                    'rate' => $money(500),
                    'discount_pct' => mt_rand(0, 3) ? '0' : $money(30),
                    'gst_rate' => $rates[array_rand($rates)],
                    'price_includes_tax' => (bool) mt_rand(0, 3),
                ];
            }
            $case = ['lines' => $lines, 'billDiscount' => '0', 'isTaxInvoice' => (bool) mt_rand(0, 4), 'isInterstate' => ! mt_rand(0, 4)];
            if (mt_rand(0, 2) === 0) {
                $net = (new SaleCalculator)->calculate($lines, '0', false, false)['totals']['taxable_amount'];
                $case['billDiscount'] = number_format(mt_rand(0, (int) ((float) $net * 100 * 0.3)) / 100, 2, '.', '');
            }
            $sales[] = $case;
        }

        $purchases = [
            ['lines' => [['qty' => '50', 'free_qty' => '0', 'rate' => '316.4729', 'discount_pct' => '0', 'gst_rate' => '5']], 'pricesIncludeTax' => true, 'isInterstate' => false, 'otherCharges' => '0', 'claimsInputTax' => true],
            ['lines' => [['qty' => '1', 'free_qty' => '0', 'rate' => '1.005', 'discount_pct' => '0', 'gst_rate' => '0']], 'pricesIncludeTax' => false, 'isInterstate' => false, 'otherCharges' => '0', 'claimsInputTax' => true],
            // 10 strips of 15 and 1 free strip at ₹36.50 a strip, kept as 150 + 15 tablets; 4 loose tablets.
            ['lines' => [
                ['qty' => '150', 'free_qty' => '15', 'rate' => '36.50', 'rate_per' => '15', 'discount_pct' => '2', 'gst_rate' => '5'],
                ['qty' => '4', 'free_qty' => '0', 'rate' => '36.50', 'rate_per' => '15', 'discount_pct' => '0', 'gst_rate' => '5'],
            ], 'pricesIncludeTax' => false, 'isInterstate' => false, 'otherCharges' => '0', 'claimsInputTax' => true],
            // A negative charge (deduction) must not give a line a landed cost below zero.
            ['lines' => [
                ['qty' => '1', 'free_qty' => '0', 'rate' => '100', 'discount_pct' => '0', 'gst_rate' => '0'],
                ['qty' => '1', 'free_qty' => '0', 'rate' => '100', 'discount_pct' => '0', 'gst_rate' => '0'],
                ['qty' => '1', 'free_qty' => '0', 'rate' => '0.01', 'discount_pct' => '0', 'gst_rate' => '0'],
            ], 'pricesIncludeTax' => false, 'isInterstate' => false, 'otherCharges' => '-200.01', 'claimsInputTax' => true],
        ];
        for ($i = 0; $i < 120; $i++) {
            $lines = [];
            for ($n = mt_rand(1, 6); $n > 0; $n--) {
                $lines[] = [
                    'qty' => mt_rand(0, 2) ? (string) mt_rand(1, 100) : $money(50, 3),
                    'free_qty' => mt_rand(0, 4) ? '0' : (string) mt_rand(1, 5),
                    'rate' => $money(800, 4),
                    'discount_pct' => mt_rand(0, 3) ? '0' : $money(20),
                    'gst_rate' => $rates[array_rand($rates)],
                ];
            }
            $purchases[] = [
                'lines' => $lines, 'pricesIncludeTax' => (bool) mt_rand(0, 1), 'isInterstate' => ! mt_rand(0, 3),
                'otherCharges' => mt_rand(0, 2) ? '0' : $money(300), 'claimsInputTax' => (bool) mt_rand(0, 3),
            ];
        }

        return [
            'sales' => array_map(fn ($input) => ['input' => $input, 'expected' => $this->sale($input)], $sales),
            'purchases' => array_map(fn ($input) => ['input' => $input, 'expected' => $this->purchase($input)], $purchases),
        ];
    }
}
