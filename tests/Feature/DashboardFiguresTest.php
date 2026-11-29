<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class DashboardFiguresTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000e444';

    private User $manager;

    private Product $rice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeShop(['name' => 'A Shop']);
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->manager = $this->shopUser();
        $this->rice = $this->stockedProduct(['name' => 'Rice', 'selling_price' => '50', 'gst_rate' => '0', 'min_stock' => '25'], '30', '30');
        $this->stockedProduct(['name' => 'Salt', 'min_stock' => '5'], '0');
    }

    private function sell(int $qty, array $payments, array $extra = []): void
    {
        $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => (string) Str::uuid7(),
            'mode' => 'quick',
            'items' => [['product_id' => $this->rice->id, 'qty' => $qty]],
            'payments' => array_map(fn ($p) => ['payment_method_id' => $this->methodId($p[0]), 'amount' => $p[1]], $payments),
            ...$extra,
        ])->assertSessionHasNoErrors();
    }

    public function test_managers_see_todays_figures_trend_and_what_needs_attention(): void
    {
        $customer = $this->shopCustomer(['state_code' => '33']);
        $this->sell(2, [['cash', 100]]);                                   // ₹100, profit 40
        $this->sell(3, [['upi', 150]]);                                    // ₹150, profit 60
        $this->sell(1, [], ['customer_id' => $customer->id]);              // ₹50 on credit

        $this->actingAs($this->manager)->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('stats.today.sales', '300.00')
            ->where('stats.today.bills', 3)
            ->where('stats.today.average', '100.00')
            ->where('stats.today.profit', '120.00')
            ->where('stats.yesterday.sales', '0.00')
            ->where('stats.month.sales', '300.00')
            ->has('stats.trend', 14)
            ->where('stats.trend.13.sales', '300.00')
            ->where('stats.topItems.0.name', 'Rice')
            ->where('stats.topItems.0.qty', '6.000')
            ->where('stats.paymentMix.cash', '100.00')
            ->where('stats.paymentMix.upi', '150.00')
            ->where('stats.paymentMix.credit', '50.00')
            ->where('stats.attention.outOfStock', 1)                     // salt
            ->where('stats.attention.lowStock', 1)                       // rice: 24 left, min 25
            ->where('stats.attention.customerDue', '50.00')
            ->where('stats.attention.expectedCash', '100.00')
            ->where('stats.stores', []));
    }

    public function test_cashiers_see_no_figures_and_owners_see_every_store(): void
    {
        $this->sell(2, [['cash', 100]]);

        $this->actingAs($this->shopUser(User::ROLE_CASHIER))->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('stats', null));

        $this->storeWithLicence(['account_id' => $this->shop->account_id, 'name' => 'B Shop', 'invoice_prefix' => 'BR']);
        $owner = $this->staffMember($this->shop, User::ROLE_OWNER);
        $this->actingAs($owner)->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->has('stats.stores', 2)
            ->where('stats.stores.0.name', 'A Shop')
            ->where('stats.stores.0.today', '100.00')
            ->where('stats.stores.0.bills', 1)
            ->where('stats.stores.1.today', '0.00'));
    }
}
