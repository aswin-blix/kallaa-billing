<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Customer;
use App\Models\Einvoice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use App\Support\Einvoice\EinvoicePayload;
use App\Support\Einvoice\Irn;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/** Phase 10B: e-invoices (IRN + QR) for bills and credit notes to GST customers, in practice mode. */
class EinvoiceTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private const GSTIN = '33AAPFU0939F1Z2';

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000d555';

    private User $manager;

    private User $owner;

    private Product $oil;

    private Product $rice;

    private Customer $hotel;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-10 10:00:00');
        config(['einvoice.provider' => 'practice']);
        $this->makeShop([
            'name' => 'A Shop', 'gstin' => self::GSTIN, 'address' => '12 Car Street', 'city' => 'Chennai', 'pincode' => '600001',
            'gst_turnover_above_5cr' => true, 'einvoice_enabled' => true,
        ]);
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->manager = $this->shopUser();
        $this->owner = $this->shopUser(User::ROLE_OWNER);
        $this->oil = $this->stockedProduct(['name' => 'Oil', 'selling_price' => '118', 'gst_rate' => '18', 'hsn' => '151219'], '500', '80');
        $this->rice = $this->stockedProduct(['name' => 'Rice', 'selling_price' => '52.50', 'gst_rate' => '5', 'hsn' => '100630'], '500', '30');
        $this->hotel = $this->shopCustomer(['name' => 'Hotel Saravana', 'gstin' => '33AAGCB7383J1ZF', 'state_code' => '33', 'address' => '4 Mount Road', 'city' => 'Chennai', 'pincode' => '600002']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sell(array $items, ?Customer $customer = null, array $extra = []): Sale
    {
        $id = (string) Str::uuid7();
        $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => $id,
            'mode' => 'quick',
            'customer_id' => $customer?->id,
            'items' => array_map(fn ($i) => ['product_id' => $i[0]->id, 'qty' => $i[1]], $items),
            'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 100000]],
            ...$extra,
        ])->assertSessionHasNoErrors();

        return $this->asSystem(fn () => Sale::query()->withoutGlobalScopes()->findOrFail($id));
    }

    /** @return list<Einvoice> */
    private function einvoices(Sale $sale): array
    {
        return array_values($this->asSystem(fn () => Einvoice::query()->withoutGlobalScopes()->where('sale_id', $sale->id)->orderBy('created_at')->get())->all());
    }

    private function inShopContext(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->shop->account_id, [$this->shop->id], $this->shop->id, $callback);
    }

    public function test_irn_is_the_published_formula(): void
    {
        $this->assertSame(
            hash('sha256', '29AAGCB7383J1Z42026-27INVSK1A/2627/0001'),
            Irn::compute('29aagcb7383j1z4', CarbonImmutable::parse('2026-11-10'), 'INV', 'sk1a/2627/0001'),
        );
        $this->assertSame(64, strlen(Irn::compute(self::GSTIN, CarbonImmutable::parse('2027-02-01'), 'CRN', 'SK10/2627/C0001')));
    }

    public function test_a_bill_to_a_gst_customer_is_registered_and_printed_with_its_irn(): void
    {
        $sale = $this->sell([[$this->oil, 2], [$this->rice, 4]], $this->hotel);
        $walkIn = $this->sell([[$this->oil, 1]]);

        [$einvoice] = $this->einvoices($sale);
        $this->assertSame([Einvoice::INVOICE, Einvoice::GENERATED, 'practice', 1], [$einvoice->doc_type, $einvoice->status, $einvoice->provider, $einvoice->attempts]);
        $this->assertSame(Irn::compute(self::GSTIN, $sale->sale_date, 'INV', $sale->number), $einvoice->irn);
        $this->assertSame([], $this->einvoices($walkIn), 'Walk-in bills need no e-invoice.');

        $this->actingAs($this->manager)->get(route('sales.print', $sale->id).'?print=0')
            ->assertOk()->assertSee('IRN: '.$einvoice->irn)->assertSee('PRACTICE E-INVOICE')->assertSee('<svg', false);
        $this->actingAs($this->manager)->get(route('sales.show', $sale->id))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sale.einvoices.0.status', 'generated')
            ->where('sale.einvoices.0.practice', true)
            ->where('sale.einvoices.0.cancel_until', '2026-11-11'));
    }

    public function test_the_payload_follows_the_e_invoice_schema_and_adds_up(): void
    {
        $pune = $this->shopCustomer(['name' => 'Pune Traders', 'phone' => '9876500000', 'gstin' => '27AAPFU0939F1ZV', 'state_code' => '27', 'address' => '7 FC Road', 'city' => 'Pune', 'pincode' => '411004']);
        $sale = $this->sell([[$this->oil, 3], [$this->rice, 1]], $pune, ['bill_discount' => 10]);
        [$einvoice] = $this->einvoices($sale);

        $payload = $this->inShopContext(function () use ($einvoice) {
            $sale = Sale::query()->with('items.product.unit')->findOrFail($einvoice->sale_id);

            return app(EinvoicePayload::class)->build($einvoice, $sale, Store::query()->findOrFail($sale->store_id), Customer::query()->find($sale->customer_id));
        });

        $this->assertSame('1.1', $payload['Version']);
        $this->assertSame(['TaxSch' => 'GST', 'SupTyp' => 'B2B', 'RegRev' => 'N', 'EcmGstin' => null, 'IgstOnIntra' => 'N'], $payload['TranDtls']);
        $this->assertSame(['Typ' => 'INV', 'No' => $sale->number, 'Dt' => '10/11/2026'], $payload['DocDtls']);
        $this->assertSame(['Gstin' => self::GSTIN, 'LglNm' => 'A Shop', 'TrdNm' => 'A Shop', 'Addr1' => '12 Car Street', 'Loc' => 'Chennai', 'Pin' => 600001, 'Stcd' => '33'], array_diff_key($payload['SellerDtls'], ['Ph' => 1]));
        $this->assertSame(['27AAPFU0939F1ZV', '27', '27', 411004], [$payload['BuyerDtls']['Gstin'], $payload['BuyerDtls']['Pos'], $payload['BuyerDtls']['Stcd'], $payload['BuyerDtls']['Pin']]);
        $this->assertArrayNotHasKey('RefDtls', $payload);

        $items = $payload['ItemList'];
        $this->assertCount(2, $items);
        $this->assertSame(['1', '151219', 'N', 18.0], [$items[0]['SlNo'], $items[0]['HsnCd'], $items[0]['IsServc'], $items[0]['GstRt']]);
        $sum = fn (string $k) => round(array_sum(array_column($items, $k)), 2);
        $values = $payload['ValDtls'];
        $this->assertSame([$sum('AssAmt'), $sum('IgstAmt'), 0.0, 0.0], [round($values['AssVal'], 2), round($values['IgstVal'], 2), (float) $sum('CgstAmt'), (float) $sum('SgstAmt')]);
        $this->assertEqualsWithDelta((float) $sale->taxable_amount, $values['AssVal'], 0.001);
        $this->assertEqualsWithDelta((float) $sale->grand_total, $values['TotInvVal'], 0.001);
        $this->assertEqualsWithDelta($values['TotInvVal'], $values['AssVal'] + $values['IgstVal'] + $values['RndOffAmt'], 0.001);
        foreach ($items as $item) {
            $this->assertEqualsWithDelta($item['TotAmt'] - $item['Discount'], $item['AssAmt'], 0.001);
            $this->assertEqualsWithDelta($item['UnitPrice'] * $item['Qty'], $item['TotAmt'], 1.0);
            $this->assertGreaterThan(0, $item['Discount'], 'The bill discount is shown per line.');
        }
    }

    public function test_missing_details_are_explained_and_the_bill_can_be_sent_again(): void
    {
        $this->asSystem(fn () => Customer::query()->withoutGlobalScopes()->whereKey($this->hotel->id)->update(['pincode' => null]));
        $sale = $this->sell([[$this->oil, 1]], $this->hotel);

        [$einvoice] = $this->einvoices($sale);
        $this->assertSame(Einvoice::FAILED, $einvoice->status);
        $this->assertStringContainsString('Hotel Saravana needs a name, address, city and 6-digit PIN code', (string) $einvoice->error);
        $this->assertSame('completed', $sale->status, 'The bill itself is saved.');

        $this->actingAs($this->owner)->get(route('gst.index', ['month' => '2026-11']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('issues', fn ($issues) => collect($issues)->contains('code', 'einvoice_waiting')));
        $this->actingAs($this->manager)->get(route('einvoices.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('einvoices/Index')->where('counts.waiting', 1)->where('rows.0.doc_number', $sale->number));

        $cashier = $this->shopUser(User::ROLE_CASHIER);
        $this->actingAs($cashier)->post(route('einvoices.send', $einvoice->id))->assertForbidden();

        $this->asSystem(fn () => Customer::query()->withoutGlobalScopes()->whereKey($this->hotel->id)->update(['pincode' => '600002']));
        $this->actingAs($this->manager)->post(route('einvoices.send', $einvoice->id))->assertSessionHasNoErrors();
        $this->assertSame([Einvoice::GENERATED, 2], [$this->einvoices($sale)[0]->status, $this->einvoices($sale)[0]->attempts]);

        // A short HSN code is caught before sending too.
        $loose = $this->stockedProduct(['name' => 'Loose dal', 'selling_price' => '105', 'gst_rate' => '5', 'hsn' => '0713'], '50', '60');
        $other = $this->sell([[$loose, 1]], $this->hotel);
        $this->assertStringContainsString('HSN code of 6 to 8 digits: Loose dal', (string) $this->einvoices($other)[0]->error);
    }

    public function test_stores_without_e_invoicing_make_no_e_invoices(): void
    {
        $this->asSystem(fn () => Store::query()->withoutGlobalScopes()->whereKey($this->shop->id)->update(['einvoice_enabled' => false]));
        $this->assertSame([], $this->einvoices($this->sell([[$this->oil, 1]], $this->hotel)));
    }

    public function test_cancelling_the_same_day_cancels_the_irn(): void
    {
        $sale = $this->sell([[$this->oil, 1]], $this->hotel);
        Carbon::setTestNow('2026-11-11 22:00:00');
        $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->post(route('sales.cancel', $sale->id), ['reason' => 'Wrong items'])->assertSessionHasNoErrors();

        $einvoices = $this->einvoices($sale);
        $this->assertCount(1, $einvoices);
        $this->assertSame(Einvoice::CANCELLED, $einvoices[0]->status);
        $this->assertNull($this->asSystem(fn () => $sale->fresh())->credit_note_number);
    }

    public function test_after_the_cancel_window_a_credit_note_is_registered_instead(): void
    {
        $sale = $this->sell([[$this->oil, 1]], $this->hotel);
        Carbon::setTestNow('2026-11-13 10:00:00'); // same month, but past the end of the next day

        $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->post(route('sales.cancel', $sale->id), ['reason' => 'Returned'])->assertSessionHasNoErrors();

        $fresh = $this->asSystem(fn () => $sale->fresh());
        $this->assertSame('SK10/2627/C0001', $fresh->credit_note_number);
        [$invoice, $note] = $this->einvoices($sale);
        $this->assertSame(Einvoice::GENERATED, $invoice->status, 'The bill\'s IRN stands.');
        $this->assertSame([Einvoice::CREDIT_NOTE, 'SK10/2627/C0001', Einvoice::GENERATED], [$note->doc_type, $note->doc_number, $note->status]);
        $this->assertSame(Irn::compute(self::GSTIN, $fresh->credit_note_date, 'CRN', 'SK10/2627/C0001'), $note->irn);

        $payload = $this->inShopContext(fn () => app(EinvoicePayload::class)->build($note, Sale::query()->with('items.product.unit')->findOrFail($sale->id), Store::query()->findOrFail($this->shop->id), Customer::query()->find($this->hotel->id)));
        $this->assertSame(['Typ' => 'CRN', 'No' => 'SK10/2627/C0001', 'Dt' => '13/11/2026'], $payload['DocDtls']);
        $this->assertSame([['InvNo' => $sale->number, 'InvDt' => '10/11/2026']], $payload['RefDtls']['PrecDocDtls']);

        $this->actingAs($this->manager)->get(route('sales.credit-note', $sale->id).'?print=0')->assertSee('IRN: '.$note->irn);

        // GSTR-1 of November has the bill and the credit note.
        $this->actingAs($this->owner)->get(route('gst.index', ['month' => '2026-11']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('totals.invoices', 1)->where('totals.credit_notes', 1)->where('totals.taxable', '0.00'));
    }

    public function test_cancelling_a_bill_that_was_never_registered_closes_its_e_invoice(): void
    {
        $this->asSystem(fn () => Customer::query()->withoutGlobalScopes()->whereKey($this->hotel->id)->update(['address' => null]));
        $sale = $this->sell([[$this->oil, 1]], $this->hotel);
        $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->post(route('sales.cancel', $sale->id))->assertSessionHasNoErrors();

        $this->assertSame([Einvoice::CANCELLED], array_map(fn (Einvoice $e) => $e->status, $this->einvoices($sale)));
    }

    public function test_only_the_owner_turns_e_invoicing_on_and_only_above_5_crore(): void
    {
        $settings = ['gst_scheme' => 'regular', 'gst_filing' => 'monthly', 'gst_turnover_above_5cr' => false, 'einvoice_enabled' => true];
        $this->actingAs($this->manager)->put(route('gst.setup'), $settings)->assertForbidden();
        $this->actingAs($this->owner)->put(route('gst.setup'), $settings)->assertSessionHasErrors('einvoice_enabled');
        $this->actingAs($this->owner)->put(route('gst.setup'), [...$settings, 'gst_turnover_above_5cr' => true, 'gst_legal_name' => 'A Shop Private Limited'])->assertSessionHasNoErrors();

        $store = $this->asSystem(fn () => Store::query()->withoutGlobalScopes()->findOrFail($this->shop->id));
        $this->assertSame([true, 'A Shop Private Limited'], [$store->einvoice_enabled, $store->gst_legal_name]);
        $this->actingAs($this->owner)->put(route('gst.setup'), [...$settings, 'gst_turnover_above_5cr' => true, 'einvoice_enabled' => false])->assertSessionHasNoErrors();
        $this->assertFalse($this->asSystem(fn () => Store::query()->withoutGlobalScopes()->findOrFail($this->shop->id))->einvoice_enabled);
    }

    public function test_e_invoices_stay_in_their_store_and_cannot_be_deleted(): void
    {
        $this->sell([[$this->oil, 1]], $this->hotel);
        $other = $this->storeWithLicence(['account_id' => $this->shop->account_id, 'state_code' => '33', 'invoice_prefix' => 'SK3']);
        $context = app(TenantContext::class);

        $this->assertSame(1, $context->runAs($this->shop->account_id, [$this->shop->id], $this->shop->id, fn () => DB::table('einvoices')->count()));
        $this->assertSame(0, $context->runAs($other->account_id, [$other->id], $other->id, fn () => DB::table('einvoices')->count()));

        $this->expectException(QueryException::class);
        $context->runAs($this->shop->account_id, [$this->shop->id], $this->shop->id, fn () => DB::table('einvoices')->delete());
    }
}
