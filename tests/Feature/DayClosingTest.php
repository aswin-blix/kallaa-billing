<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\DayClosing;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class DayClosingTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000c222';

    private User $manager;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeShop();
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->manager = $this->shopUser();
        $this->product = $this->stockedProduct(['name' => 'Rice', 'selling_price' => '50', 'gst_rate' => '0'], '100', '30');
    }

    /** @param list<array{0: string, 1: int}> $payments [kind, amount] */
    private function sell(array $payments, array $extra = []): TestResponse
    {
        return $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => (string) Str::uuid7(),
            'mode' => 'quick',
            'items' => [['product_id' => $this->product->id, 'qty' => 2]], // ₹100
            'payments' => array_map(fn ($p) => ['payment_method_id' => $this->methodId($p[0]), 'amount' => $p[1]], $payments),
            ...$extra,
        ]);
    }

    private function close(string $date, string $counted, string $handed = '0'): TestResponse
    {
        return $this->actingAs($this->manager)->post(route('day-closing.store'), [
            'closing_date' => $date, 'counted_cash' => $counted, 'handed_over' => $handed,
        ]);
    }

    public function test_expected_cash_follows_every_cash_movement_of_the_day(): void
    {
        $today = now()->toDateString();
        $customer = $this->shopCustomer(['state_code' => '33', 'credit_limit' => '1000']);

        // Yesterday closed with ₹500 left in the drawer: today's opening float.
        $this->close(now()->subDay()->toDateString(), '500')->assertSessionHasNoErrors();

        $this->sell([['cash', 200]])->assertSessionHasNoErrors();              // +100 cash (₹100 change given)
        $this->sell([['upi', 100]])->assertSessionHasNoErrors();               // UPI: not in the drawer
        $this->sell([], ['customer_id' => $customer->id])->assertSessionHasNoErrors(); // ₹100 on credit
        $this->sell([['cash', 100]])->assertSessionHasNoErrors();              // +100 cash, then cancelled
        $cancelled = $this->asSystem(fn () => Sale::query()->orderByDesc('number')->firstOrFail());
        $this->actingAs($this->manager)->post(route('sales.cancel', $cancelled))->assertSessionHasNoErrors(); // −100

        $this->actingAs($this->manager)->post(route('receipts.store'), [
            'customer_id' => $customer->id, 'payment_method_id' => $this->methodId('cash'), 'amount' => 40, 'received_on' => $today,
        ])->assertSessionHasNoErrors();                                          // +40

        foreach ([['cash', 30], ['upi', 10]] as [$kind, $amount]) {
            $this->actingAs($this->manager)->post(route('expenses.store'), [
                'expense_category_id' => $this->expenseCategoryId(), 'payment_method_id' => $this->methodId($kind), 'amount' => $amount, 'spent_on' => $today,
            ])->assertSessionHasNoErrors();                                      // −30 (UPI not counted)
        }

        $supplier = $this->asSystem(fn () => Supplier::query()->create(['account_id' => $this->shop->account_id, 'code' => '', 'name' => 'Balaji', 'state_code' => '33', 'is_active' => true]));
        $this->actingAs($this->manager)->post(route('purchases.store'), [
            'supplier_id' => $supplier->id, 'purchase_date' => $today, 'prices_include_tax' => false, 'post_now' => true,
            'paid_now' => 25, 'payment_method_id' => $this->methodId('cash'),
            'items' => [['product_id' => $this->product->id, 'qty' => 1, 'rate' => 30, 'gst_rate' => '0']],
        ])->assertSessionHasNoErrors();                                          // −25

        // 500 + 200 + 40 − 100 − 30 − 25 = 585
        $this->actingAs($this->manager)->get(route('day-closing.index'))
            ->assertInertia(fn ($page) => $page->component('day-closing/Index')
                ->where('preview.opening_cash', '500.00')
                ->where('preview.cash_sales', '200.00')
                ->where('preview.cash_received', '40.00')
                ->where('preview.cash_refunds', '100.00')
                ->where('preview.cash_expenses', '30.00')
                ->where('preview.cash_supplier_payments', '25.00')
                ->where('preview.expected_cash', '585.00')
                ->where('preview.summary.bills', 3)
                ->where('preview.summary.cancelled_bills', 1)
                ->where('preview.summary.sales', '300.00')
                ->where('preview.summary.credit_given', '100.00')
                ->where('preview.summary.sales_by_kind.cash', '100.00')
                ->where('preview.summary.sales_by_kind.upi', '100.00'));

        // Counted ₹5 short; ₹400 taken to the bank.
        $this->close($today, '580', '400')->assertSessionHasNoErrors();
        $closing = $this->asSystem(fn () => DayClosing::query()->whereDate('closing_date', $today)->firstOrFail());
        $this->assertSame('-5.00', $closing->difference);
        $this->assertSame('180.00', $closing->closing_float);

        // Closed: no second closing, no earlier day, and expenses are locked.
        $this->close($today, '580')->assertSessionHasErrors('closing_date');
        $this->close(now()->subDays(2)->toDateString(), '0')->assertSessionHasErrors('closing_date');
        $this->actingAs($this->manager)->post(route('expenses.store'), [
            'expense_category_id' => $this->expenseCategoryId(), 'payment_method_id' => $this->methodId('cash'), 'amount' => 5, 'spent_on' => $today,
        ])->assertSessionHasErrors('spent_on');

        // A receipt dated on the closed day is refused, like expenses.
        $this->actingAs($this->manager)->post(route('receipts.store'), [
            'customer_id' => $customer->id, 'payment_method_id' => $this->methodId('cash'), 'amount' => 10, 'received_on' => $today,
        ])->assertSessionHasErrors('received_on');

        // A cash bill cancelled after closing gives cash back today: the day shows as changed.
        $cashBill = $this->asSystem(fn () => Sale::query()->where('status', Sale::COMPLETED)->orderBy('number')->firstOrFail());
        $this->actingAs($this->manager)->post(route('sales.cancel', $cashBill))->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->get(route('day-closing.index'))
            ->assertInertia(fn ($page) => $page->where('closings.data.0.changed', true)->where('closings.data.1.changed', false)->where('preview', null));
        $this->actingAs($this->manager)->get(route('day-closing.show', $closing))
            ->assertInertia(fn ($page) => $page->component('day-closing/Show')->where('live.expected_cash', '485.00')->where('canReopen', true));

        // Only the latest day can be reopened; then it can be closed again.
        $yesterday = $this->asSystem(fn () => DayClosing::query()->whereDate('closing_date', now()->subDay()->toDateString())->firstOrFail());
        $this->actingAs($this->manager)->delete(route('day-closing.destroy', $yesterday))->assertSessionHasErrors('closing');
        $this->actingAs($this->manager)->delete(route('day-closing.destroy', $closing))->assertRedirect();
        $this->close($today, '485', '400')->assertSessionHasNoErrors();
        $this->assertSame('0.00', $this->asSystem(fn () => DayClosing::query()->whereDate('closing_date', $today)->value('difference')));
    }

    public function test_cash_of_days_nobody_closed_is_carried_into_the_next_closing(): void
    {
        $monday = now()->subDays(2)->startOfDay()->addHours(12);
        $tuesday = $monday->addDay();
        $wednesday = $tuesday->addDay();

        $this->travelTo($monday);
        $this->close($monday->toDateString(), '500')->assertSessionHasNoErrors();

        // Tuesday: ₹200 cash taken and nobody closes the day.
        $this->travelTo($tuesday);
        $this->sell([['cash', 100]])->assertSessionHasNoErrors();
        $this->sell([['cash', 100]])->assertSessionHasNoErrors();

        // Wednesday: ₹100 cash. Expected = 500 float + 200 from Tuesday + 100.
        $this->travelTo($wednesday);
        $this->sell([['cash', 100]])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->get(route('day-closing.index'))
            ->assertInertia(fn ($page) => $page
                ->where('preview.opening_cash', '700.00')
                ->where('preview.cash_sales', '100.00')
                ->where('preview.expected_cash', '800.00')
                ->where('preview.summary.carried.from', $tuesday->toDateString())
                ->where('preview.summary.carried.to', $tuesday->toDateString())
                ->where('preview.summary.carried.cash', '200.00')
                ->where('preview.summary.carried.float', '500.00'));

        $this->close($wednesday->toDateString(), '800')->assertSessionHasNoErrors();
        $closing = $this->asSystem(fn () => DayClosing::query()->whereDate('closing_date', $wednesday->toDateString())->firstOrFail());
        $this->assertSame('0.00', $closing->difference);
        $this->assertSame('700.00', $closing->opening_cash);

        // Consecutive days carry nothing extra.
        $this->travelTo($wednesday->addDay());
        $this->actingAs($this->manager)->get(route('day-closing.index'))
            ->assertInertia(fn ($page) => $page->where('preview.opening_cash', '800.00')->where('preview.summary.carried', null));
    }

    public function test_supplier_payments_cannot_go_into_a_closed_day(): void
    {
        $today = now()->toDateString();
        $supplier = $this->asSystem(fn () => Supplier::query()->create(['account_id' => $this->shop->account_id, 'code' => '', 'name' => 'Balaji', 'state_code' => '33', 'is_active' => true]));
        $this->actingAs($this->manager)->post(route('purchases.store'), [
            'supplier_id' => $supplier->id, 'purchase_date' => $today, 'prices_include_tax' => false, 'post_now' => true,
            'items' => [['product_id' => $this->product->id, 'qty' => 1, 'rate' => 30, 'gst_rate' => '0']],
        ])->assertSessionHasNoErrors();
        $purchase = $this->asSystem(fn () => Purchase::query()->sole());

        $this->close($today, '0')->assertSessionHasNoErrors();

        $this->actingAs($this->manager)->post(route('purchases.payments.store', $purchase), [
            'amount' => 10, 'payment_method_id' => $this->methodId('cash'), 'paid_on' => $today,
        ])->assertSessionHasErrors('paid_on');

        // Posting a purchase dated on the closed day with money paid is refused too.
        $this->actingAs($this->manager)->post(route('purchases.store'), [
            'supplier_id' => $supplier->id, 'purchase_date' => $today, 'prices_include_tax' => false, 'post_now' => true,
            'paid_now' => 30, 'payment_method_id' => $this->methodId('cash'),
            'items' => [['product_id' => $this->product->id, 'qty' => 1, 'rate' => 30, 'gst_rate' => '0']],
        ])->assertSessionHasErrors('paid_now');
        $this->assertSame(0, $this->asSystem(fn () => DB::table('purchase_payments')->count()));
    }

    public function test_cannot_take_out_more_than_counted_or_close_a_future_day(): void
    {
        $this->close(now()->toDateString(), '100', '150')->assertSessionHasErrors('handed_over');
        $this->close(now()->addDay()->toDateString(), '100')->assertSessionHasErrors('closing_date');
        $this->assertSame(0, $this->asSystem(fn () => DayClosing::query()->count()));
    }

    public function test_cashiers_cannot_and_other_stores_cannot_see(): void
    {
        $this->actingAs($this->shopUser(User::ROLE_CASHIER))->get(route('day-closing.index'))->assertForbidden();

        $this->close(now()->toDateString(), '0')->assertSessionHasNoErrors();
        $closing = $this->asSystem(fn () => DayClosing::query()->firstOrFail());

        $other = $this->storeWithLicence(['account_id' => $this->shop->account_id]);
        $otherManager = $this->shopUser(User::ROLE_MANAGER, $other);
        $this->actingAs($otherManager)->get(route('day-closing.show', $closing))->assertNotFound();
        $this->actingAs($otherManager)->get(route('day-closing.index'))->assertInertia(fn ($page) => $page->has('closings.data', 0));
        $this->inShop($other, fn () => $this->assertSame(0, DB::table('day_closings')->count()));
    }
}
