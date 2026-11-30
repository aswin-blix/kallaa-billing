<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Licence;
use App\Models\Product;
use App\Models\Receipt;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\User;
use App\Support\Numbering\FiscalYear;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/** Receive: opening dues, and cancelling a receipt entered by mistake. */
class ReceiptsTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000d333';

    private User $manager;

    private Product $rice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeShop();
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->manager = $this->shopUser();
        $this->rice = $this->stockedProduct(['name' => 'Rice', 'selling_price' => '50', 'gst_rate' => '0'], '100', '30');
    }

    private function creditBill(Customer $customer, int $qty = 2): Sale
    {
        $id = (string) Str::uuid7();
        $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => $id, 'mode' => 'quick', 'customer_id' => $customer->id,
            'items' => [['product_id' => $this->rice->id, 'qty' => $qty]], 'payments' => [],
        ])->assertSessionHasNoErrors();

        return $this->asSystem(fn () => Sale::query()->findOrFail($id));
    }

    private function receive(Customer $customer, string $amount, ?string $on = null): TestResponse
    {
        return $this->actingAs($this->manager)->post(route('receipts.store'), [
            'customer_id' => $customer->id, 'payment_method_id' => $this->methodId('cash'), 'amount' => $amount,
            'received_on' => $on ?? now()->toDateString(),
        ]);
    }

    private function fresh(Customer $customer): Customer
    {
        return $this->asSystem(fn () => $customer->fresh() ?? $customer);
    }

    public function test_the_opening_due_is_owed_and_paid_after_the_bills(): void
    {
        $this->actingAs($this->manager)->post(route('masters.store', 'customers'), [
            'name' => 'Old Customer', 'opening_balance' => '500', 'credit_limit' => '1000', 'is_active' => true,
        ])->assertSessionHasNoErrors();
        $customer = $this->asSystem(fn () => Customer::query()->where('name', 'Old Customer')->sole());
        $this->assertSame('500.00', $customer->opening_due);
        $this->assertSame('500.00', $customer->due_amount);

        // The credit limit sees the opening due: ₹500 owed + ₹600 bill is over ₹1000.
        $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => (string) Str::uuid7(), 'mode' => 'quick', 'customer_id' => $customer->id,
            'items' => [['product_id' => $this->rice->id, 'qty' => 12]], 'payments' => [],
        ])->assertSessionHasErrors('customer_id');

        $bill = $this->creditBill($customer); // ₹100
        $this->actingAs($this->manager)->get(route('receipts.index'))
            ->assertInertia(fn ($page) => $page->where('dues.0.due', '600.00')->where('dues.0.opening_due', '500.00'));

        // ₹300: the bill first (₹100), then ₹200 of the opening due.
        $this->receive($customer, '300')->assertSessionHasNoErrors();
        $this->assertSame('100.00', $this->asSystem(fn () => $bill->fresh()?->paid_amount));
        $customer = $this->fresh($customer);
        $this->assertSame('300.00', $customer->opening_due);
        $this->assertSame('300.00', $customer->due_amount);
        $this->assertSame('200.00', $this->asSystem(fn () => Receipt::query()->sole()->opening_paid));

        // More than is owed is refused.
        $this->receive($customer, '300.01')->assertSessionHasErrors('amount');

        // The opening balance can't go below what was already received against it.
        $this->actingAs($this->manager)->put(route('masters.update', ['customers', $customer->id]), [
            'name' => 'Old Customer', 'opening_balance' => '150', 'credit_limit' => '1000', 'is_active' => true,
        ])->assertSessionHasErrors('opening_balance');
        $this->actingAs($this->manager)->put(route('masters.update', ['customers', $customer->id]), [
            'name' => 'Old Customer', 'opening_balance' => '600', 'credit_limit' => '1000', 'is_active' => true,
        ])->assertSessionHasNoErrors();
        $customer = $this->fresh($customer);
        $this->assertSame('400.00', $customer->opening_due); // 600 − 200 already paid
        $this->assertSame('400.00', $customer->due_amount);
    }

    public function test_a_receipt_entered_by_mistake_can_be_cancelled(): void
    {
        $customer = $this->shopCustomer(['credit_limit' => '5000']);
        $first = $this->creditBill($customer);
        $second = $this->creditBill($customer);
        $this->receive($customer, '150')->assertSessionHasNoErrors();
        $receipt = $this->asSystem(fn () => Receipt::query()->sole());
        $this->assertSame('50.00', $this->fresh($customer)->due_amount);

        $this->actingAs($this->shopUser(User::ROLE_CASHIER))->post(route('receipts.cancel', $receipt))->assertForbidden();

        $this->actingAs($this->manager)->post(route('receipts.cancel', $receipt), ['reason' => 'Wrong customer'])->assertSessionHasNoErrors();
        $this->assertSame('0.00', $this->asSystem(fn () => $first->fresh()?->paid_amount));
        $this->assertSame('0.00', $this->asSystem(fn () => $second->fresh()?->paid_amount));
        $this->assertSame('200.00', $this->fresh($customer)->due_amount);
        $this->assertSame(0, $this->asSystem(fn () => SalePayment::query()->whereNotNull('receipt_id')->count()));
        $this->assertNotNull($this->asSystem(fn () => $receipt->fresh()?->cancelled_at));

        // Not twice; and the day's cash no longer counts it.
        $this->actingAs($this->manager)->post(route('receipts.cancel', $receipt))->assertSessionHasErrors('receipt');
        $this->actingAs($this->manager)->get(route('day-closing.index'))->assertInertia(fn ($page) => $page->where('preview.cash_received', '0.00'));
    }

    public function test_a_receipt_cannot_be_cancelled_on_a_closed_day_or_after_its_bill_was_cancelled(): void
    {
        $customer = $this->shopCustomer(['credit_limit' => '5000']);
        $bill = $this->creditBill($customer);
        $this->receive($customer, '40')->assertSessionHasNoErrors();
        $receipt = $this->asSystem(fn () => Receipt::query()->sole());

        $this->actingAs($this->manager)->post(route('sales.cancel', $bill))->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('receipts.cancel', $receipt))->assertSessionHasErrors('receipt');

        $other = $this->creditBill($customer);
        $this->receive($customer, '30')->assertSessionHasNoErrors();
        $late = $this->asSystem(fn () => Receipt::query()->where('id', '!=', $receipt->id)->sole());
        $this->actingAs($this->manager)->post(route('day-closing.store'), ['closing_date' => now()->toDateString(), 'counted_cash' => '0'])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('receipts.cancel', $late))->assertSessionHasErrors('receipt');
        $this->assertSame('30.00', $this->asSystem(fn () => $other->fresh()?->paid_amount));
    }

    public function test_the_100000th_receipt_of_a_year_still_gets_a_number(): void
    {
        $this->asSystem(fn () => $this->shop->update(['invoice_prefix' => 'SKM']));
        $customer = $this->shopCustomer(['credit_limit' => '5000']);
        $this->creditBill($customer);
        $this->asSystem(fn () => DB::table('document_sequences')->insert([
            'id' => (string) Str::uuid7(), 'account_id' => $this->shop->account_id, 'store_id' => $this->shop->id,
            'doc_type' => 'receipt', 'series' => '0', 'fiscal_year' => FiscalYear::code(now()), 'next_number' => 100000,
            'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->receive($customer, '40')->assertSessionHasNoErrors();

        $this->assertSame('SKM0/'.FiscalYear::code(now()).'/R100000', $this->asSystem(fn () => Receipt::query()->sole()->number));
    }

    public function test_a_receipt_or_expense_typed_in_after_31_march_keeps_last_years_number(): void
    {
        $this->asSystem(fn () => Licence::query()->where('store_id', $this->shop->id)->update(['expires_on' => '2028-03-31']));
        $this->travelTo(Carbon::parse('2027-03-31 18:00', 'Asia/Kolkata'));
        $customer = $this->shopCustomer(['credit_limit' => '5000']);
        $this->creditBill($customer);

        $this->travelTo(Carbon::parse('2027-04-01 10:00', 'Asia/Kolkata'));
        $this->receive($customer, '40', '2027-03-31')->assertSessionHasNoErrors();
        $this->receive($customer, '10', '2027-04-01')->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('expenses.store'), [
            'expense_category_id' => $this->asSystem(fn () => ExpenseCategory::query()->value('id')),
            'payment_method_id' => $this->methodId('cash'), 'amount' => '5', 'spent_on' => '2027-03-31',
        ])->assertSessionHasNoErrors();

        $numbers = $this->asSystem(fn () => Receipt::query()->orderBy('received_on')->pluck('number')->all());
        $this->assertSame(['SK10/2627/R0001', 'SK10/2728/R0001'], $numbers);
        $this->assertSame('SK10/2627/E0001', $this->asSystem(fn () => Expense::query()->sole()->number));
    }

    public function test_receipts_of_another_store_cannot_be_cancelled(): void
    {
        $customer = $this->shopCustomer(['credit_limit' => '5000']);
        $this->creditBill($customer);
        $this->receive($customer, '40')->assertSessionHasNoErrors();
        $receipt = $this->asSystem(fn () => Receipt::query()->sole());

        $other = $this->storeWithLicence(['account_id' => $this->shop->account_id]);
        $this->actingAs($this->shopUser(User::ROLE_MANAGER, $other))->post(route('receipts.cancel', $receipt))->assertNotFound();
    }
}
