<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Customer;
use App\Models\Device;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\Receipt;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use App\Support\Catalogue\AccountDefaults;
use App\Support\Numbering\FiscalYear;
use App\Support\Sales\SaleCalculator;
use App\Support\Sales\ScaleBarcode;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class BillingTest extends TestCase
{
    use BuildsStores, RefreshDatabase;

    private Store $store;

    private Device $device;

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000b111';

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->storeWithLicence(['state_code' => '33', 'gstin' => '33ABCDE1234F1Z5', 'invoice_prefix' => 'SK1']);
        $this->asSystem(fn () => app(AccountDefaults::class)->apply($this->store->account_id));
        $this->device = $this->counter($this->store, key: $this->deviceKey, code: 'A');
    }

    private function user(string $role = User::ROLE_MANAGER, ?Store $store = null): User
    {
        return $this->staffMember($store ?? $this->store, $role);
    }

    /** @param array<string, mixed> $attributes */
    private function product(array $attributes = [], string $stock = '20'): Product
    {
        $product = Product::factory()->create(['account_id' => $this->store->account_id, ...$attributes]);

        if (bccomp($stock, '0', 3) > 0) {
            $this->inStore($this->store, fn () => DB::transaction(
                fn () => app(StockLedger::class)->move($product, ['type' => 'opening', 'qty' => $stock, 'unit_cost' => '30'])
            ));
        }

        return $product;
    }

    private function inStore(Store $store, callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($store->account_id, [$store->id], $store->id, $callback);
    }

    private function method(string $kind): string
    {
        return (string) $this->asSystem(fn () => PaymentMethod::query()->where('account_id', $this->store->account_id)->where('kind', $kind)->value('id'));
    }

    /** @param array<string, mixed> $overrides */
    private function bill(Product $product, array $overrides = []): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'mode' => 'quick',
            'items' => [['product_id' => $product->id, 'qty' => 2]],
            'payments' => [['payment_method_id' => $this->method('cash'), 'amount' => 100]],
            ...$overrides,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function sell(User $user, array $payload): TestResponse
    {
        return $this->actingAs($user)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), $payload);
    }

    private function customer(array $attributes = []): Customer
    {
        return $this->asSystem(fn () => Customer::query()->create([
            'account_id' => $this->store->account_id, 'code' => '', 'name' => 'Meena Stores', 'phone' => '9876543210',
            'state_code' => '33', 'is_active' => true, ...$attributes,
        ]));
    }

    public function test_calculator_splits_bill_discount_and_tax(): void
    {
        $result = app(SaleCalculator::class)->calculate([
            ['qty' => 2, 'rate' => 105, 'gst_rate' => 5, 'price_includes_tax' => true],
            ['qty' => '0.5', 'rate' => 118, 'discount_pct' => 10, 'gst_rate' => 18, 'price_includes_tax' => false],
        ], 10, true, false);

        // Line 1: 210 net, Line 2: 59 − 5.90 = 53.10 net. Bill discount 10 spread 210:53.10.
        $this->assertSame('7.98', $result['lines'][0]['bill_discount_share']);
        $this->assertSame('2.02', $result['lines'][1]['bill_discount_share']);
        $this->assertSame('192.40', $result['lines'][0]['taxable_amount']); // 202.02 × 100/105
        $this->assertSame('9.62', $result['lines'][0]['tax_amount']);
        $this->assertSame('51.08', $result['lines'][1]['taxable_amount']);
        $this->assertSame('9.19', $result['lines'][1]['tax_amount']);
        // 202.02 + 60.27 = 262.29 → 262
        $this->assertSame('262.00', $result['totals']['grand_total']);
        $this->assertSame('-0.29', $result['totals']['round_off']);
        $this->assertSame('9.41', $result['totals']['cgst_amount']);
        $this->assertSame('9.40', $result['totals']['sgst_amount']);
    }

    public function test_bill_of_supply_has_no_tax(): void
    {
        $result = app(SaleCalculator::class)->calculate([
            ['qty' => 1, 'rate' => 100, 'gst_rate' => 18, 'price_includes_tax' => false],
        ], 0, false, false);

        $this->assertSame('0.00', $result['lines'][0]['tax_amount']);
        $this->assertSame('100.00', $result['totals']['grand_total']);
    }

    public function test_scale_barcode_reads_weight_and_checks_digit(): void
    {
        // prefix 2, item 00042, weight 01250 g + check digit
        $code = '200042001250';
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $code[$i] * ($i % 2 === 0 ? 1 : 3);
        }
        $ean = $code.((10 - $sum % 10) % 10);

        $store = $this->asSystem(fn () => $this->store->fresh()) ?? $this->store; // database defaults: prefix 2, 5 item digits

        $this->assertSame(['scale_code' => '42', 'value' => '1.250', 'kind' => 'weight'], ScaleBarcode::parse($ean, $store));
        $this->assertNull(ScaleBarcode::parse(substr($ean, 0, 12).(((int) $ean[12] + 1) % 10), $store), 'bad check digit');
        $this->assertNull(ScaleBarcode::parse('8901234567890', $store), 'not a scale label');

        $store->scale_value = 'price';
        $this->assertSame('12.50', ScaleBarcode::parse($ean, $store)['value'] ?? null, 'price labels carry paise');
    }

    public function test_cash_bill_takes_stock_out_and_gives_change(): void
    {
        $manager = $this->user();
        $product = $this->product(['selling_price' => 45]);

        $this->sell($manager, $this->bill($product))->assertSessionHasNoErrors()->assertRedirect(route('billing.create'));

        $sale = $this->asSystem(fn () => Sale::query()->with('payments')->firstOrFail());
        $this->assertSame('SK1A/'.FiscalYear::code(now()).'/0001', $sale->number);
        $this->assertSame('90.00', $sale->grand_total);
        $this->assertSame('90.00', $sale->paid_amount);
        $this->assertSame('100.00', $sale->tendered_amount);
        $this->assertSame('10.00', $sale->change_returned);
        $this->assertSame('60.00', $sale->cost_amount);
        $this->assertSame('90.00', $sale->payments->sole()->amount, 'cash payment is net of change');
        $this->assertTrue($sale->is_tax_invoice);

        $stock = $this->asSystem(fn () => ProductStock::query()->where('product_id', $product->id)->firstOrFail());
        $this->assertSame('18.000', $stock->qty);
    }

    public function test_resending_the_same_bill_does_not_make_a_second_one(): void
    {
        $manager = $this->user();
        $product = $this->product();
        $payload = $this->bill($product);

        $this->sell($manager, $payload)->assertSessionHasNoErrors();
        $this->sell($manager, $payload)->assertSessionHasNoErrors();

        $this->assertSame(1, $this->asSystem(fn () => Sale::query()->count()));
        $this->assertSame(1, $this->asSystem(fn () => StockMovement::query()->where('type', 'sale')->count()));
    }

    public function test_bills_need_an_approved_counter(): void
    {
        $manager = $this->user();
        $product = $this->product();

        $this->actingAs($manager)
            ->withCookie(EnsureDeviceKey::COOKIE, '0190f3a2-0000-7000-8000-00000000ffff')
            ->post(route('billing.store'), $this->bill($product))
            ->assertSessionHasErrors('sale');

        $this->actingAs($manager)->withCookie(EnsureDeviceKey::COOKIE, '0190f3a2-0000-7000-8000-00000000ffff')
            ->get(route('billing.create'))
            ->assertInertia(fn ($page) => $page->component('billing/Pos')->where('counter', null));

        $this->assertSame(0, $this->asSystem(fn () => Sale::query()->count()));
    }

    public function test_split_payment_with_upi_and_card_cannot_overpay(): void
    {
        $manager = $this->user();
        $product = $this->product(['selling_price' => 50]);

        $this->sell($manager, $this->bill($product, ['payments' => [
            ['payment_method_id' => $this->method('upi'), 'amount' => 120],
        ]]))->assertSessionHasErrors('payments');

        $this->sell($manager, $this->bill($product, ['payments' => [
            ['payment_method_id' => $this->method('upi'), 'amount' => 60, 'reference' => 'UTR123'],
            ['payment_method_id' => $this->method('cash'), 'amount' => 50],
        ]]))->assertSessionHasNoErrors();

        $sale = $this->asSystem(fn () => Sale::query()->firstOrFail());
        $this->assertSame('100.00', $sale->paid_amount);
        $this->assertSame('10.00', $sale->change_returned);
        $kinds = $this->asSystem(fn () => SalePayment::query()->orderBy('kind')->pluck('amount', 'kind')->all());
        $this->assertSame(['cash' => '40.00', 'upi' => '60.00'], $kinds);
    }

    public function test_credit_needs_a_customer_and_respects_the_limit(): void
    {
        $manager = $this->user();
        $product = $this->product(['selling_price' => 50]);
        $customer = $this->customer(['credit_limit' => 150]);
        $part = ['payments' => [['payment_method_id' => $this->method('cash'), 'amount' => 20]]];

        $this->sell($manager, $this->bill($product, $part))->assertSessionHasErrors('customer_id');

        $this->sell($manager, $this->bill($product, [...$part, 'customer_id' => $customer->id]))->assertSessionHasNoErrors();
        $this->assertSame('80.00', $this->asSystem(fn () => $customer->fresh()?->due_amount));

        // 80 + 80 would pass the 150 limit.
        $this->sell($manager, $this->bill($product, [...$part, 'customer_id' => $customer->id]))->assertSessionHasErrors('customer_id');
        $this->assertSame(1, $this->asSystem(fn () => Sale::query()->count()));
    }

    public function test_cashier_cannot_change_prices_or_give_discounts(): void
    {
        $cashier = $this->user(User::ROLE_CASHIER);
        $product = $this->product(['selling_price' => 50]);

        $this->sell($cashier, $this->bill($product, ['items' => [['product_id' => $product->id, 'qty' => 1, 'rate' => 40]]]))
            ->assertSessionHasErrors('items.0.rate');
        $this->sell($cashier, $this->bill($product, ['bill_discount' => 5]))->assertSessionHasErrors('bill_discount');
        $this->sell($cashier, $this->bill($product, ['items' => [['product_id' => $product->id, 'qty' => 1, 'rate' => 50]]]))
            ->assertSessionHasNoErrors();

        $manager = $this->user();
        $this->sell($manager, $this->bill($product, ['items' => [['product_id' => $product->id, 'qty' => 1, 'rate' => 40, 'discount_pct' => 10]]]))
            ->assertSessionHasNoErrors();
        $this->assertSame(['50.00', '36.00'], $this->asSystem(fn () => Sale::query()->orderBy('number')->pluck('grand_total')->all()));
    }

    public function test_store_price_override_is_used_and_whole_units_enforced(): void
    {
        $manager = $this->user();
        $product = $this->product(['selling_price' => 50]);
        $this->inStore($this->store, fn () => DB::table('store_products')->insert([
            'account_id' => $this->store->account_id, 'store_id' => $this->store->id, 'product_id' => $product->id,
            'selling_price' => 48, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->sell($manager, $this->bill($product, ['items' => [['product_id' => $product->id, 'qty' => '1.5']]]))
            ->assertSessionHasErrors('items.0.qty');
        $this->sell($manager, $this->bill($product, ['items' => [['product_id' => $product->id, 'qty' => 1]]]))
            ->assertSessionHasNoErrors();

        $this->assertSame('48.00', $this->asSystem(fn () => Sale::query()->value('grand_total')));
    }

    public function test_not_enough_stock_blocks_the_bill(): void
    {
        $manager = $this->user();
        $product = $this->product([], '1');

        $this->sell($manager, $this->bill($product))->assertSessionHasErrors('sale');
        $this->assertSame(0, $this->asSystem(fn () => Sale::query()->count()));
    }

    public function test_cancel_puts_stock_back_and_removes_credit(): void
    {
        $manager = $this->user();
        $product = $this->product(['selling_price' => 50]);
        $customer = $this->customer();
        $this->sell($manager, $this->bill($product, [
            'customer_id' => $customer->id,
            'payments' => [['payment_method_id' => $this->method('cash'), 'amount' => 30]],
        ]))->assertSessionHasNoErrors();
        $sale = $this->asSystem(fn () => Sale::query()->firstOrFail());

        $cashier = $this->user(User::ROLE_CASHIER);
        $this->actingAs($cashier)->post(route('sales.cancel', $sale))->assertForbidden();

        $this->actingAs($manager)->post(route('sales.cancel', $sale), ['reason' => 'Wrong item'])->assertSessionHasNoErrors();

        $sale = $this->asSystem(fn () => $sale->fresh());
        $this->assertSame(Sale::CANCELLED, $sale?->status);
        $this->assertSame('30.00', $sale?->refunded_amount);
        $this->assertSame('0.00', $this->asSystem(fn () => $customer->fresh()?->due_amount));
        $this->assertSame('20.000', $this->asSystem(fn () => ProductStock::query()->where('product_id', $product->id)->value('qty')));

        $this->actingAs($manager)->post(route('sales.cancel', $sale))->assertSessionHasErrors('sale');
    }

    public function test_receive_pays_oldest_credit_bills_first(): void
    {
        $manager = $this->user();
        $product = $this->product(['selling_price' => 50]);
        $customer = $this->customer();
        foreach ([1, 2] as $_) {
            $this->sell($manager, $this->bill($product, ['customer_id' => $customer->id, 'payments' => []]))->assertSessionHasNoErrors();
        }
        $this->assertSame('200.00', $this->asSystem(fn () => $customer->fresh()?->due_amount));

        $payload = ['customer_id' => $customer->id, 'payment_method_id' => $this->method('upi'), 'received_on' => now()->toDateString()];
        $this->actingAs($manager)->post(route('receipts.store'), [...$payload, 'amount' => 250])->assertSessionHasErrors('amount');
        $this->actingAs($manager)->post(route('receipts.store'), [...$payload, 'amount' => 130])->assertSessionHasNoErrors();

        $bills = $this->asSystem(fn () => Sale::query()->orderBy('number')->get());
        $this->assertSame('100.00', $bills[0]->paid_amount);
        $this->assertSame('30.00', $bills[1]->paid_amount);
        $this->assertSame('70.00', $this->asSystem(fn () => $customer->fresh()?->due_amount));
        $receipt = $this->asSystem(fn () => Receipt::query()->withCount('allocations')->firstOrFail());
        $this->assertSame(2, $receipt->allocations_count);
        $this->assertMatchesRegularExpression('#^SK10/\d{4}/R0001$#', $receipt->number);

        $this->actingAs($manager)->get(route('receipts.index'))
            ->assertInertia(fn ($page) => $page->component('receipts/Index')->where('dues.0.due', '70.00'));
    }

    public function test_lookup_finds_scale_labels_with_weight(): void
    {
        $manager = $this->user();
        $product = $this->product(['name' => 'TOMATO', 'scale_code' => '00042', 'selling_price' => 40]);

        $code = '200042001250';
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $code[$i] * ($i % 2 === 0 ? 1 : 3);
        }

        $this->actingAs($manager)->getJson(route('billing.lookup', ['q' => $code.((10 - $sum % 10) % 10)]))
            ->assertOk()
            ->assertJsonPath('exact', true)
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.scale_qty', '1.250')
            ->assertJsonPath('data.0.price', '40.00');
    }

    public function test_receipt_print_and_signed_public_link(): void
    {
        $manager = $this->user();
        $product = $this->product(['name' => 'SUNLAND OIL']);
        $this->sell($manager, $this->bill($product))->assertSessionHasNoErrors();
        $sale = $this->asSystem(fn () => Sale::query()->firstOrFail());

        $this->actingAs($manager)->get(route('sales.print', $sale))->assertOk()->assertSee('TAX INVOICE')->assertSee('SUNLAND OIL');
        $this->actingAs($manager)->get(route('sales.show', $sale))->assertInertia(fn ($page) => $page->component('sales/Show')->where('sale.number', $sale->number));

        $this->asSystem(fn () => $sale->update(['customer_name' => 'MEENA', 'customer_phone' => '9876543210']));
        $this->actingAs($manager)->get(route('sales.print', $sale))->assertSee('9876543210')->assertSee($manager->name);

        auth()->logout();
        // The customer's link hides the full phone number and who served them, and runs out after 90 days.
        $this->get($sale->shareUrl())->assertOk()->assertSee($sale->number)->assertSee('******3210')
            ->assertDontSee('9876543210')->assertDontSee($manager->name);
        $this->get(route('bills.public', ['sale' => $sale->id]))->assertForbidden();
        $this->get(URL::signedRoute('bills.public', ['sale' => $sale->id]))->assertForbidden();
        $link = $sale->shareUrl();
        $this->travel(Sale::SHARE_LINK_DAYS + 1)->days();
        $this->get($link)->assertForbidden();
        $this->get($sale->shareUrl())->assertOk(); // the shop can send a fresh one
    }

    public function test_the_public_link_of_a_cancelled_bill_says_so(): void
    {
        $manager = $this->user();
        $product = $this->product(['name' => 'SUNLAND OIL']);
        $this->sell($manager, $this->bill($product))->assertSessionHasNoErrors();
        $sale = $this->asSystem(fn () => Sale::query()->firstOrFail());
        $this->actingAs($manager)->post(route('sales.cancel', $sale))->assertSessionHasNoErrors();

        auth()->logout();
        $this->get($sale->shareUrl())->assertOk()->assertSee('CANCELLED');
    }

    public function test_bills_are_isolated_between_stores(): void
    {
        $manager = $this->user();
        $product = $this->product();
        $this->sell($manager, $this->bill($product))->assertSessionHasNoErrors();
        $sale = $this->asSystem(fn () => Sale::query()->firstOrFail());

        $other = $this->storeWithLicence(['account_id' => $this->store->account_id]);
        $otherManager = $this->user(User::ROLE_MANAGER, $other);

        $this->inStore($other, function () {
            foreach (['sales', 'sale_items', 'sale_payments', 'receipts'] as $table) {
                $this->assertSame(0, DB::table($table)->count(), $table);
            }
        });
        $this->actingAs($otherManager)->get(route('sales.show', $sale))->assertNotFound();
        $this->actingAs($otherManager)->get(route('sales.print', $sale))->assertNotFound();
        $this->actingAs($otherManager)->post(route('sales.cancel', $sale))->assertNotFound();
        $this->actingAs($otherManager)->get(route('sales.index'))->assertInertia(fn ($page) => $page->where('sales.data', []));
    }

    public function test_expired_licence_blocks_billing(): void
    {
        $store = $this->storeWithLicence(daysLeft: -1);
        $cashier = $this->staffMember($store, User::ROLE_CASHIER);

        $this->actingAs($cashier)->get(route('billing.create'))->assertRedirect(route('licence.inactive'));
    }

    public function test_owner_saves_bill_settings_and_manager_cannot(): void
    {
        $owner = $this->user(User::ROLE_OWNER);
        $manager = $this->user();
        $payload = ['upi_id' => 'sksuper@okaxis', 'receipt_width' => 58, 'receipt_footer' => 'Nandri!', 'scale_prefix' => '21', 'scale_item_digits' => 5, 'scale_value' => 'price'];

        $this->actingAs($manager)->put(route('bill-settings.update'), $payload)->assertForbidden();
        $this->actingAs($owner)->put(route('bill-settings.update'), $payload)->assertSessionHasNoErrors();
        $this->actingAs($owner)->put(route('bill-settings.update'), [...$payload, 'upi_id' => 'not a upi'])->assertSessionHasErrors('upi_id');

        $store = $this->asSystem(fn () => $this->store->fresh());
        $this->assertSame('sksuper@okaxis', $store?->upi_id);
        $this->assertSame(58, $store?->receipt_width);

        $this->actingAs($owner)->get(route('billing.upi-qr', ['amount' => 90]))->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
    }

    public function test_igst_only_for_a_registered_customer_of_another_state(): void
    {
        $walkIn = $this->customer(['name' => 'Walk-in from Karnataka', 'state_code' => '29', 'gstin' => null]);
        $business = $this->customer(['name' => 'Bengaluru trader', 'state_code' => '29', 'gstin' => '29ABCDE1234F1Z5']);
        $product = $this->product(['name' => 'Soap', 'selling_price' => '118', 'gst_rate' => '18', 'price_includes_tax' => true]);

        foreach ([[$walkIn, false], [$business, true]] as [$customer, $igst]) {
            $payload = $this->bill($product, ['customer_id' => $customer->id, 'items' => [['product_id' => $product->id, 'qty' => 1]], 'payments' => [['payment_method_id' => $this->method('cash'), 'amount' => 118]]]);
            $this->sell($this->user(), $payload)->assertSessionHasNoErrors();
            $sale = $this->asSystem(fn () => Sale::query()->findOrFail($payload['id']));
            $this->assertSame($igst, $sale->is_interstate, $customer->name);
            $this->assertSame($igst ? '18.00' : '0.00', $sale->igst_amount, $customer->name);
            $this->assertSame($igst ? '0.00' : '9.00', $sale->cgst_amount, $customer->name);
        }
    }
}
