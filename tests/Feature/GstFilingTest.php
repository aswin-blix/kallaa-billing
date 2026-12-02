<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Gstr2bEntry;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Gst\Gstin;
use App\Support\Gst\GstPeriod;
use App\Support\Gst\Gstr1Builder;
use App\Support\Gst\Gstr2bImporter;
use App\Support\Gst\Gstr3bBuilder;
use App\Support\Gst\GstScope;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

/** Phase 10A: GST setup, credit notes, GSTR-1 / GSTR-3B figures, GSTR-2B matching and the downloads. */
class GstFilingTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private const GSTIN = '33AAPFU0939F1Z2'; // a GSTIN with a correct check character

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000d444';

    private User $manager;

    private User $owner;

    private Product $rice;

    private Product $oil;

    private Product $milk;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-10 10:00:00');
        $this->makeShop(['name' => 'A Shop', 'gstin' => self::GSTIN]);
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->manager = $this->shopUser();
        $this->owner = $this->shopUser(User::ROLE_OWNER);
        // Rice ₹52.50 incl. 5%, oil ₹118 incl. 18%, milk ₹30 at 0%.
        $this->rice = $this->stockedProduct(['name' => 'Rice', 'selling_price' => '52.50', 'gst_rate' => '5', 'hsn' => '1006'], '500', '30');
        $this->oil = $this->stockedProduct(['name' => 'Oil', 'selling_price' => '118', 'gst_rate' => '18', 'hsn' => '1512'], '500', '80');
        $this->milk = $this->stockedProduct(['name' => 'Milk', 'selling_price' => '30', 'gst_rate' => '0', 'hsn' => '0401'], '500', '20');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param list<array{0: Product, 1: int}> $items */
    private function sell(array $items, array $extra = []): Sale
    {
        $id = (string) Str::uuid7();
        $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => $id,
            'mode' => 'quick',
            'items' => array_map(fn ($i) => ['product_id' => $i[0]->id, 'qty' => $i[1]], $items),
            'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 100000]],
            ...$extra,
        ])->assertSessionHasNoErrors();

        return $this->asSystem(fn () => Sale::query()->withoutGlobalScopes()->findOrFail($id));
    }

    private function cancel(Sale $sale): TestResponse
    {
        return $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->post(route('sales.cancel', $sale->id), ['reason' => 'Returned']);
    }

    /** @return array<string, mixed> */
    private function gstr1(string $month): array
    {
        return app(TenantContext::class)->runAs($this->shop->account_id, [$this->shop->id], $this->shop->id, function () use ($month) {
            $scope = GstScope::current(app(TenantContext::class));

            return app(Gstr1Builder::class)->build($scope, GstPeriod::for($scope->store, $month));
        });
    }

    private function purchase(Supplier $supplier, string $invoice, array $extra = []): Purchase
    {
        $this->actingAs($this->manager)->post(route('purchases.store'), [
            'supplier_id' => $supplier->id,
            'supplier_invoice_no' => $invoice,
            'supplier_invoice_date' => now()->toDateString(),
            'purchase_date' => now()->toDateString(),
            'prices_include_tax' => false,
            'other_charges' => 0,
            'post_now' => true,
            'items' => [['product_id' => $this->oil->id, 'qty' => 10, 'free_qty' => 0, 'rate' => 100, 'discount_pct' => 0, 'gst_rate' => '18']],
            ...$extra,
        ])->assertSessionHasNoErrors();

        return $this->asSystem(fn () => Purchase::query()->withoutGlobalScopes()->where('supplier_invoice_no', $invoice)->firstOrFail());
    }

    private function supplier(?string $gstin = '33AAGCB7383J1ZF'): Supplier
    {
        return $this->asSystem(fn () => Supplier::query()->create([
            'account_id' => $this->shop->account_id, 'code' => '', 'name' => 'Sri Balaji Traders', 'state_code' => '33', 'gstin' => $gstin, 'is_active' => true,
        ]));
    }

    /** @param list<array<string, mixed>> $invoices */
    private function gstr2b(string $supplierGstin, array $invoices, string $period = '112026', ?string $gstin = null): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('gstr2b.json', (string) json_encode(['chksum' => 'x', 'data' => [
            'gstin' => $gstin ?? self::GSTIN,
            'rtnprd' => $period,
            'docdata' => ['b2b' => [['ctin' => $supplierGstin, 'trdnm' => 'SRI BALAJI TRADERS', 'inv' => $invoices]]],
        ]]));
    }

    public function test_gstin_check_character(): void
    {
        $this->assertTrue(Gstin::isValid('27AAPFU0939F1ZV'));
        $this->assertTrue(Gstin::isValid('29aagcb7383j1z4'));
        $this->assertTrue(Gstin::isValid(self::GSTIN));
        $this->assertFalse(Gstin::isValid('27AAPFU0939F1ZX'));
        $this->assertFalse(Gstin::isValid('33ABCDE1234F1Z'));
        $this->assertFalse(Gstin::isValid(null));
    }

    public function test_periods_follow_the_filing_frequency(): void
    {
        $monthly = GstPeriod::for($this->shop, '2026-10');
        $this->assertSame(['2026-10-01', '2026-10-31', '102026'], [$monthly->from, $monthly->to, $monthly->portalCode()]);
        $this->assertSame('2026-10', GstPeriod::for($this->shop, null)->month, 'Defaults to last month.');
        $this->assertSame('2026-11', GstPeriod::for($this->shop, '2027-05')->month, 'Never a future month.');

        $this->shop->gst_filing = 'quarterly';
        $quarter = GstPeriod::for($this->shop, '2026-11');
        $this->assertSame(['2026-10-01', '2026-12-31', '122026', true], [$quarter->from, $quarter->to, $quarter->portalCode(), $quarter->quarterly]);
        $first = GstPeriod::for($this->shop, '2026-05');
        $this->assertSame(['2026-04-01', '2026-06-30', 'Apr–Jun 2026'], [$first->from, $first->to, $first->label()]);
    }

    public function test_gstr1_splits_b2b_b2c_exempt_hsn_and_documents(): void
    {
        $local = $this->shopCustomer(['name' => 'Local Hotel', 'gstin' => '33AAGCB7383J1ZF', 'state_code' => '33']);
        $other = $this->shopCustomer(['name' => 'Pune Stores', 'phone' => '9876500000', 'gstin' => '27AAPFU0939F1ZV', 'state_code' => '27']);

        $this->sell([[$this->rice, 2], [$this->milk, 1]]);                         // B2C: 100 + 5 tax, milk 30 exempt
        $this->sell([[$this->oil, 1]]);                                            // B2C: 100 + 18
        $this->sell([[$this->oil, 2], [$this->milk, 2]], ['customer_id' => $local->id]); // B2B intra: 200 + 36, milk 60
        $this->sell([[$this->rice, 4]], ['customer_id' => $other->id]);            // B2B inter: 200 + 10 IGST
        $gone = $this->sell([[$this->oil, 1]]);
        $this->cancel($gone)->assertSessionHasNoErrors();                          // same month: drops out

        $g1 = $this->gstr1('2026-11');

        $this->assertCount(2, $g1['b2b']);
        $intra = collect($g1['b2b'])->firstWhere('gstin', '33AAGCB7383J1ZF');
        $this->assertSame(['33', '60.00'], [$intra['pos'], $intra['exempt']]);
        $this->assertSame([['rate' => '18.00', 'taxable' => '200.00', 'igst' => '0.00', 'cgst' => '18.00', 'sgst' => '18.00']], $intra['rates']);
        $inter = collect($g1['b2b'])->firstWhere('gstin', '27AAPFU0939F1ZV');
        $this->assertSame('27', $inter['pos']);
        $this->assertSame([['rate' => '5.00', 'taxable' => '200.00', 'igst' => '10.00', 'cgst' => '0.00', 'sgst' => '0.00']], $inter['rates']);

        $this->assertSame([
            ['pos' => '33', 'rate' => '5.00', 'taxable' => '100.00', 'cgst' => '2.50', 'sgst' => '2.50'],
            ['pos' => '33', 'rate' => '18.00', 'taxable' => '100.00', 'cgst' => '9.00', 'sgst' => '9.00'],
        ], $g1['b2cs']);
        $this->assertSame(['b2b_intra' => '60.00', 'b2b_inter' => '0.00', 'b2c_intra' => '30.00'], $g1['exempt']);

        $this->assertSame(['0401', '1006', '1512'], array_column($g1['hsn_b2b'], 'hsn'));
        $rice = collect($g1['hsn_b2b'])->firstWhere('hsn', '1006');
        $this->assertSame(['4.000', '200.00', '10.00', '0.00'], [$rice['qty'], $rice['taxable'], $rice['igst'], $rice['cgst']]);
        $this->assertSame(['0401', '1006', '1512'], array_column($g1['hsn_b2c'], 'hsn'));

        $this->assertSame([['nature' => 'invoice', 'series' => 'SK1A/2627', 'from' => 'SK1A/2627/0001', 'to' => 'SK1A/2627/0005', 'total' => 5, 'cancelled' => 1, 'net' => 4]], $g1['docs']);
        $this->assertSame(['600.00', '10.00', '29.50', '29.50', '90.00', 4], [$g1['totals']['taxable'], $g1['totals']['igst'], $g1['totals']['cgst'], $g1['totals']['sgst'], $g1['totals']['exempt'], $g1['totals']['invoices']]);
    }

    public function test_a_bill_cancelled_in_a_later_month_gets_a_credit_note(): void
    {
        $customer = $this->shopCustomer(['gstin' => '33AAGCB7383J1ZF', 'state_code' => '33']);
        Carbon::setTestNow('2026-10-20 11:00:00');
        $b2b = $this->sell([[$this->oil, 1]], ['customer_id' => $customer->id]);
        $b2c = $this->sell([[$this->rice, 2]]);
        Carbon::setTestNow('2026-11-10 10:00:00');

        $this->cancel($b2b)->assertSessionHasNoErrors();
        $this->cancel($b2c)->assertSessionHasNoErrors();

        $b2b = $this->asSystem(fn () => $b2b->fresh());
        $this->assertSame(['cancelled', 'SK10/2627/C0001', '2026-11-10'], [$b2b->status, $b2b->credit_note_number, $b2b->credit_note_date?->toDateString()]);
        $this->actingAs($this->manager)->get(route('sales.credit-note', $b2b->id))->assertOk()->assertSee('CREDIT NOTE')->assertSee('SK10/2627/C0001');

        // October keeps both bills.
        $october = $this->gstr1('2026-10');
        $this->assertCount(1, $october['b2b']);
        $this->assertSame('100.00', $october['b2cs'][0]['taxable']);
        $this->assertSame(0, $october['docs'][0]['cancelled']);

        // November carries the credit notes: one to the GST customer, the other netted off B2C sales.
        $november = $this->gstr1('2026-11');
        $this->assertSame([], $november['b2b']);
        $this->assertSame(['SK10/2627/C0001', 'SK1A/2627/0001'], [$november['cdnr'][0]['number'], $november['cdnr'][0]['bill_number']]);
        $this->assertSame([['pos' => '33', 'rate' => '5.00', 'taxable' => '-100.00', 'cgst' => '-2.50', 'sgst' => '-2.50']], $november['b2cs']);
        $this->assertSame('-200.00', $november['totals']['taxable']);
        $this->assertSame(['credit_note', 'SK10/2627/C0001', 'SK10/2627/C0002', 2], [$november['docs'][0]['nature'], $november['docs'][0]['from'], $november['docs'][0]['to'], $november['docs'][0]['net']]);
    }

    public function test_a_shop_without_gstin_gets_no_credit_note(): void
    {
        $this->asSystem(fn () => Store::query()->whereKey($this->shop->id)->update(['gstin' => null]));
        Carbon::setTestNow('2026-10-20 11:00:00');
        $sale = $this->sell([[$this->oil, 1]]);
        Carbon::setTestNow('2026-11-10 10:00:00');

        $this->cancel($sale)->assertSessionHasNoErrors();
        $this->assertNull($this->asSystem(fn () => $sale->fresh())->credit_note_number);
    }

    public function test_a_composition_shop_issues_bills_of_supply_and_sees_cmp08(): void
    {
        $this->actingAs($this->manager)->put(route('gst.setup'), ['gst_scheme' => 'composition', 'gst_filing' => 'monthly', 'gst_turnover_above_5cr' => false])->assertForbidden();
        $this->actingAs($this->owner)->put(route('gst.setup'), ['gst_scheme' => 'composition', 'gst_filing' => 'quarterly', 'gst_turnover_above_5cr' => true])->assertSessionHasErrors(['gst_scheme', 'gst_filing']);
        $this->actingAs($this->owner)->put(route('gst.setup'), ['gst_scheme' => 'composition', 'gst_filing' => 'monthly', 'gst_turnover_above_5cr' => false])->assertSessionHasNoErrors();

        $sale = $this->sell([[$this->oil, 1], [$this->milk, 2]]);
        $this->assertFalse($sale->is_tax_invoice);
        $this->assertSame(['0.00', '178.00'], [$sale->cgst_amount, $sale->grand_total]);
        $this->actingAs($this->manager)->get(route('sales.print', $sale->id).'?print=0')
            ->assertSee('BILL OF SUPPLY')->assertSee('Composition taxable person, not eligible to collect tax on supplies');

        $this->actingAs($this->owner)->get(route('gst.index', ['month' => '2026-11']))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('gst/Index')
            ->where('gst.status', 'composition')
            ->where('period.quarterly', true)
            ->where('cmp08.turnover', '178.00')
            ->where('cmp08.taxable_turnover', '118.00')
            ->where('cmp08.exempt_turnover', '60.00')
            ->where('cmp08.cgst', '0.59')
            ->where('cmp08.tax', '1.18'));
        $this->actingAs($this->owner)->get(route('gst.gstr1'))->assertRedirect(route('gst.index'));
    }

    public function test_gst_pages_show_figures_issues_and_the_worksheet(): void
    {
        $noHsn = $this->stockedProduct(['name' => 'Loose Dal', 'selling_price' => '105', 'gst_rate' => '5', 'hsn' => null], '50', '60');
        $customer = $this->shopCustomer(['gstin' => '33ABCDE1234F1Z5', 'state_code' => '33']); // wrong check character
        $this->sell([[$this->oil, 1], [$noHsn, 1]], ['customer_id' => $customer->id]);
        $supplier = $this->supplier();
        $this->purchase($supplier, 'SB-1');

        $this->actingAs($this->manager)->get(route('gst.index', ['month' => '2026-11']))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('gst/Index')
            ->where('gst.status', 'regular')
            ->where('canEdit', false)
            ->where('period.month', '2026-11')
            ->where('totals.taxable', '200.00')
            ->where('gstr3b.outward.cgst', '11.50')
            ->where('gstr3b.credit.source', 'books')
            ->where('gstr3b.credit.cgst', '90.00')
            ->where('gstr3b.payable.total', '0.00')
            ->where('gstr3b.credit_left.total', '157.00')
            ->where('issues', fn ($issues) => collect($issues)->pluck('code')->sort()->values()->all() === ['customer_gstin', 'hsn_missing', 'period_open']));

        $this->actingAs($this->manager)->get(route('gst.gstr1', ['month' => '2026-11']))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('gst/Gstr1')
            ->has('sheets', 7)
            ->where('sheets.0.key', 'b2b')
            ->where('sheets.0.row_count', 2)
            ->where('sheets.0.totals.taxable', '200.00'));

        $cashier = $this->shopUser(User::ROLE_CASHIER);
        $this->actingAs($cashier)->get(route('gst.index'))->assertForbidden();
    }

    public function test_credit_is_used_in_the_order_the_law_sets(): void
    {
        $g1 = ['totals' => ['taxable' => '1000.00', 'exempt' => '250.00', 'igst' => '50.00', 'cgst' => '40.00', 'sgst' => '40.00']];
        $result = app(Gstr3bBuilder::class)->build($g1, ['source' => '2b', 'igst' => '70.00', 'cgst' => '10.00', 'sgst' => '60.00', 'total' => '140.00', 'not_claimed' => '0.00']);

        // IGST credit 70: 50 on IGST, 20 on CGST. CGST credit 10 on CGST (10 left to pay). SGST credit 60: 40 on SGST, 20 left over.
        $this->assertSame(['igst' => '0.00', 'cgst' => '10.00', 'sgst' => '0.00', 'total' => '10.00'], $result['payable']);
        $this->assertSame(['igst' => '0.00', 'cgst' => '0.00', 'sgst' => '20.00', 'total' => '20.00'], $result['credit_left']);
        $this->assertSame('20.0', $result['exempt_share']);
    }

    public function test_gstr1_json_follows_the_portal_layout(): void
    {
        $customer = $this->shopCustomer(['gstin' => '27AAPFU0939F1ZV', 'state_code' => '27']);
        $this->sell([[$this->rice, 4]], ['customer_id' => $customer->id]);
        $this->sell([[$this->oil, 1], [$this->milk, 1]]);

        $response = $this->actingAs($this->manager)->get(route('gst.gstr1-json', ['month' => '2026-11']))->assertOk();
        $this->assertStringContainsString('GSTR1_'.self::GSTIN.'_112026.json', (string) $response->headers->get('Content-Disposition'));

        $json = $response->json();
        $this->assertSame([self::GSTIN, '112026'], [$json['gstin'], $json['fp']]);
        $this->assertSame([
            'ctin' => '27AAPFU0939F1ZV',
            'inv' => [[
                'inum' => 'SK1A/2627/0001', 'idt' => '10-11-2026', 'val' => 210, 'pos' => '27', 'rchrg' => 'N', 'inv_typ' => 'R',
                'itms' => [['num' => 501, 'itm_det' => ['txval' => 200, 'rt' => 5, 'iamt' => 10, 'csamt' => 0]]],
            ]],
        ], $json['b2b'][0]);
        $this->assertSame([['sply_ty' => 'INTRA', 'rt' => 18, 'typ' => 'OE', 'pos' => '33', 'txval' => 100, 'camt' => 9, 'samt' => 9, 'csamt' => 0]], $json['b2cs']);
        $this->assertSame([['sply_ty' => 'INTRAB2C', 'expt_amt' => 30, 'nil_amt' => 0, 'ngsup_amt' => 0]], $json['nil']['inv']);
        $this->assertSame(['num' => 1, 'hsn_sc' => '1006', 'uqc' => 'PCS', 'qty' => 4, 'rt' => 5, 'txval' => 200, 'iamt' => 10, 'camt' => 0, 'samt' => 0, 'csamt' => 0], $json['hsn']['hsn_b2b'][0]);
        $this->assertCount(2, $json['hsn']['hsn_b2c']);
        $this->assertSame([['doc_num' => 1, 'docs' => [['num' => 1, 'from' => 'SK1A/2627/0001', 'to' => 'SK1A/2627/0002', 'totnum' => 2, 'cancel' => 0, 'net_issue' => 2]]]], $json['doc_issue']['doc_det']);
    }

    public function test_bill_numbers_match_whatever_the_punctuation_or_leading_zeros(): void
    {
        $key = Gstr2bImporter::key(...);
        $this->assertSame($key('SMT/2627/0412'), $key('smt-2627-412'));
        $this->assertSame($key('INV 0012'), $key('INV/12'));
        $this->assertSame($key('000123'), $key('123'));
        $this->assertNotSame($key('A/101'), $key('A/1010'));
        $this->assertSame('0', $key(''));
    }

    public function test_gstr2b_is_matched_with_purchases(): void
    {
        $supplier = $this->supplier();
        $matched = $this->purchase($supplier, 'SB/0101');            // tax 180
        $this->purchase($supplier, 'SB-102');                         // 2B says 150
        $this->purchase($supplier, 'SB-103');                         // not in 2B
        $this->purchase($this->supplier(null), 'CASH-1');             // supplier without GSTIN

        $file = $this->gstr2b('33AAGCB7383J1ZF', [
            ['inum' => 'sb-101', 'dt' => '10-11-2026', 'val' => 1180, 'itcavl' => 'Y', 'items' => [['txval' => 1000, 'cgst' => 90, 'sgst' => 90, 'igst' => 0]]],
            ['inum' => 'SB-102', 'dt' => '10-11-2026', 'val' => 1150, 'itcavl' => 'Y', 'txval' => 1000, 'cgst' => 75, 'sgst' => 75],
            ['inum' => 'SB-999', 'dt' => '09-11-2026', 'val' => 590, 'itcavl' => 'N', 'rsn' => 'POS and supplier state are same', 'txval' => 500, 'igst' => 90],
        ]);

        $this->actingAs($this->manager)->post(route('gst.gstr2b'), ['file' => $file])->assertForbidden();
        $this->actingAs($this->owner)->post(route('gst.gstr2b'), ['file' => $this->gstr2b('33AAGCB7383J1ZF', [], gstin: '27AAPFU0939F1ZV')])->assertSessionHasErrors('file');
        $this->actingAs($this->owner)->post(route('gst.gstr2b'), ['file' => UploadedFile::fake()->createWithContent('x.json', 'not json')])->assertSessionHasErrors('file');
        $this->actingAs($this->owner)->post(route('gst.gstr2b'), ['file' => $file])->assertRedirect(route('gst.itc', ['month' => '2026-11']));
        // Uploading again replaces the month.
        $this->actingAs($this->owner)->post(route('gst.gstr2b'), ['file' => $file])->assertSessionHasNoErrors();
        $this->assertSame(3, $this->asSystem(fn () => Gstr2bEntry::query()->withoutGlobalScopes()->count()));

        $assertItc = fn (string $cgst, string $notClaimed) => $this->actingAs($this->owner)->get(route('gst.itc', ['month' => '2026-11']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('gst/Itc')
                ->where('counts', ['matched' => 1, 'differs' => 1, 'only_2b' => 1, 'only_books' => 1, 'no_gstin' => 1, 'note' => 0])
                ->where('credit.source', '2b')
                ->where('credit.cgst', $cgst)
                ->where('credit.not_claimed', $notClaimed)
                ->where('missingPeriods', []));

        // Available credit as GSTR-2B says: 90 + 75 CGST; the line marked "N" is left out.
        $assertItc('165.00', '90.00');

        $this->actingAs($this->owner)->post(route('gst.purchase-credit', $matched->id), ['no_itc' => true])->assertSessionHasNoErrors();
        $assertItc('75.00', '270.00');
    }

    public function test_supplier_bills_unpaid_for_long_are_listed(): void
    {
        $supplier = $this->supplier();
        Carbon::setTestNow('2026-05-01 10:00:00');
        $this->purchase($supplier, 'OLD-1');
        Carbon::setTestNow('2026-11-10 10:00:00');
        $this->purchase($supplier, 'NEW-1');

        $this->actingAs($this->owner)->get(route('gst.itc', ['month' => '2026-11']))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('unpaid', 1)
            ->where('unpaid.0.invoice_no', 'OLD-1')
            ->where('unpaid.0.days', 193)
            ->where('unpaid.0.overdue', true)
            ->where('unpaid.0.credit_at_risk', '180.00'));
    }

    public function test_stores_sharing_a_gstin_file_one_return(): void
    {
        $second = $this->storeWithLicence(['account_id' => $this->shop->account_id, 'state_code' => '33', 'gstin' => self::GSTIN, 'invoice_prefix' => 'SK2']);
        $this->sell([[$this->oil, 1]]);
        $this->asSystem(fn () => $this->owner->stores()->attach($second->id, ['account_id' => $second->account_id]));

        $this->actingAs($this->owner)->get(route('gst.index', ['month' => '2026-11']))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('gst.stores', fn ($stores) => count($stores) === 2)
            ->where('gst.hidden_stores', 0));
        $this->actingAs($this->manager)->get(route('gst.index', ['month' => '2026-11']))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('gst.hidden_stores', 1)
            ->where('issues', fn ($issues) => collect($issues)->contains('code', 'hidden_stores')));

        $this->actingAs($this->owner)->put(route('gst.setup'), ['gst_scheme' => 'regular', 'gst_filing' => 'quarterly', 'gst_turnover_above_5cr' => false])->assertSessionHasNoErrors();
        $this->assertSame(['quarterly', 'quarterly'], $this->asSystem(fn () => Store::query()->withoutGlobalScopes()->where('gstin', self::GSTIN)->pluck('gst_filing')->all()));
    }

    public function test_gstr2b_lines_stay_inside_their_store(): void
    {
        $supplier = $this->supplier();
        $this->actingAs($this->owner)->post(route('gst.gstr2b'), ['file' => $this->gstr2b('33AAGCB7383J1ZF', [
            ['inum' => 'SB-1', 'dt' => '10-11-2026', 'val' => 118, 'txval' => 100, 'cgst' => 9, 'sgst' => 9],
        ])])->assertSessionHasNoErrors();

        $otherAccount = $this->storeWithLicence(['state_code' => '33', 'gstin' => '33AAGCB7383J1ZF']);
        $sameAccount = $this->storeWithLicence(['account_id' => $this->shop->account_id, 'state_code' => '27', 'gstin' => '27AAPFU0939F1ZV', 'invoice_prefix' => 'SK3']);
        $context = app(TenantContext::class);

        $this->assertSame(1, $context->runAs($this->shop->account_id, [$this->shop->id], $this->shop->id, fn () => DB::table('gstr2b_entries')->count()));
        $this->assertSame(0, $context->runAs($otherAccount->account_id, [$otherAccount->id], $otherAccount->id, fn () => DB::table('gstr2b_entries')->count()));
        $this->assertSame(0, $context->runAs($sameAccount->account_id, [$sameAccount->id], $sameAccount->id, fn () => DB::table('gstr2b_entries')->count()));
        $this->assertNotNull($supplier->id);
    }

    public function test_excel_workbook_and_accountant_pack_download(): void
    {
        $this->sell([[$this->oil, 1]]);
        $this->purchase($this->supplier(), 'SB-1');

        $excel = $this->actingAs($this->manager)->get(route('gst.excel', ['month' => '2026-11']))->assertOk();
        $this->assertStringContainsString('kallaa-gst-2026-11.xlsx', (string) $excel->headers->get('Content-Disposition'));

        $pack = $this->actingAs($this->manager)->get(route('gst.pack', ['month' => '2026-11']))->assertOk();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($pack->baseResponse->getFile()->getPathname()));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        sort($names);
        $this->assertSame(['GSTR1_'.self::GSTIN.'_112026.json', 'gst-figures-2026-11.xlsx', 'purchase-register-2026-11.xlsx', 'sales-register-2026-11.xlsx'], $names);
    }
}
