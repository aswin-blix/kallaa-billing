<?php

namespace Tests\Feature;

use App\Http\Controllers\OfflineBillingController;
use App\Http\Controllers\SyncReviewController;
use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Device;
use App\Models\ExpenseCategory;
use App\Models\Licence;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SyncFailure;
use App\Models\User;
use App\Support\Numbering\DocumentNumber;
use App\Support\Numbering\FiscalYear;
use App\Support\Sales\SaleService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use RuntimeException;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class OfflineBillingTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000f555';

    private Device $counter;

    private User $cashier;

    private User $manager;

    private Product $rice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeShop();
        $this->counter = $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->cashier = $this->shopUser(User::ROLE_CASHIER);
        $this->manager = $this->shopUser();
        $this->rice = $this->stockedProduct(['name' => 'Rice', 'selling_price' => '50', 'gst_rate' => '0'], '10', '30');
    }

    private function number(int $n): string
    {
        return 'SK1A/'.FiscalYear::code(now()).'/'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    /** @param array<string, mixed> $overrides */
    private function offlineBill(int $number, array $overrides = []): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'number' => $this->number($number),
            'sold_at' => now()->subHours(2)->toIso8601String(),
            'mode' => 'quick',
            'items' => [['product_id' => $this->rice->id, 'qty' => 2, 'rate' => '50']],
            'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 100]],
            'grand_total' => '100.00',
            ...$overrides,
        ];
    }

    /** @param list<array<string, mixed>> $bills */
    private function sync(array $bills, ?User $user = null): TestResponse
    {
        // JSON test requests only send cookies with credentials (browsers send them on same-origin fetches).
        return $this->actingAs($user ?? $this->cashier)->withCredentials()->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->postJson(route('billing.sync'), ['sales' => $bills]);
    }

    private function sellOnline(): TestResponse
    {
        return $this->sellOnlineWithId((string) Str::uuid7());
    }

    private function sellOnlineWithId(string $id): TestResponse
    {
        return $this->actingAs($this->cashier)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => $id, 'mode' => 'quick',
            'items' => [['product_id' => $this->rice->id, 'qty' => 1]],
            'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 50]],
        ]);
    }

    public function test_a_switched_off_payment_method_is_refused_except_on_bills_already_made_offline(): void
    {
        $upi = $this->methodId('upi');
        $this->asSystem(fn () => PaymentMethod::query()->whereKey($upi)->update(['is_active' => false]));
        $customer = $this->shopCustomer(['credit_limit' => '5000']);
        $manager = $this->shopUser();
        $today = now()->toDateString();

        // The counter took UPI while offline, before the method was switched off: the bill stands.
        $this->sync([$this->offlineBill(1, ['payments' => [['payment_method_id' => $upi, 'amount' => 100]]])])
            ->assertJsonPath('results.0.status', 'synced');

        // Anything new is refused.
        $this->actingAs($this->cashier)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => (string) Str::uuid7(), 'mode' => 'quick', 'items' => [['product_id' => $this->rice->id, 'qty' => 2]],
            'payments' => [['payment_method_id' => $upi, 'amount' => 100]],
        ])->assertSessionHasErrors('payments.0.payment_method_id');
        $this->actingAs($manager)->post(route('receipts.store'), [
            'customer_id' => $customer->id, 'payment_method_id' => $upi, 'amount' => '10', 'received_on' => $today,
        ])->assertSessionHasErrors('payment_method_id');
        $this->actingAs($manager)->post(route('expenses.store'), [
            'expense_category_id' => $this->asSystem(fn () => ExpenseCategory::query()->value('id')), 'payment_method_id' => $upi,
            'amount' => '10', 'spent_on' => $today,
        ])->assertSessionHasErrors('payment_method_id');
    }

    public function test_a_batch_bigger_than_the_limit_is_refused_whole(): void
    {
        $bills = array_map(fn (int $n) => $this->offlineBill($n), range(1, OfflineBillingController::MAX_BATCH + 1));
        $this->sync($bills)->assertStatus(422);
        $this->assertSame(0, $this->asSystem(fn () => Sale::query()->count()));
    }

    public function test_another_accounts_product_is_held_without_naming_it(): void
    {
        $elsewhere = $this->storeWithLicence();
        $secret = Product::factory()->create(['account_id' => $elsewhere->account_id, 'name' => 'SECRET RECIPE MASALA']);

        $response = $this->sync([$this->offlineBill(1, ['items' => [['product_id' => $secret->id, 'qty' => 1, 'rate' => '50']]])])
            ->assertJsonPath('results.0.status', 'held');
        $this->assertStringNotContainsString('SECRET', (string) $response->getContent());
        $this->assertStringNotContainsString('SECRET', (string) $this->asSystem(fn () => SyncFailure::query()->sole()->error));
    }

    public function test_two_bills_printed_with_the_same_number_both_count_and_the_second_is_renumbered(): void
    {
        $first = $this->offlineBill(1);
        $second = $this->offlineBill(1);

        $response = $this->sync([$first, $second])->assertOk()
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.0.number', $this->number(1))
            ->assertJsonPath('results.1.status', 'synced')
            ->assertJsonPath('results.1.printed_number', $this->number(1));
        $this->assertNotSame($this->number(1), $response->json('results.1.number'));
        $this->assertSame(2, $this->asSystem(fn () => Sale::query()->count()));
    }

    public function test_review_actions_only_reach_the_current_stores_bills(): void
    {
        $this->asSystem(fn () => Licence::query()->where('store_id', $this->shop->id)->update(['status' => 'suspended']));
        $this->sync([$this->offlineBill(1)])->assertJsonPath('results.0.status', 'held');
        $failure = $this->asSystem(fn () => SyncFailure::query()->sole());

        $other = $this->storeWithLicence(['account_id' => $this->shop->account_id]);
        $otherManager = $this->shopUser(User::ROLE_MANAGER, $other);
        $this->actingAs($otherManager)->post(route('billing.review.discard', $failure), ['note' => 'not mine'])->assertNotFound();
        $this->actingAs($otherManager)->post(route('billing.review.accept', $failure))->assertNotFound();
        $this->assertSame(SyncFailure::OPEN, $this->asSystem(fn () => $failure->fresh()?->status));
    }

    public function test_bills_either_side_of_midnight_on_31_march_go_into_their_own_year(): void
    {
        $this->asSystem(fn () => Licence::query()->where('store_id', $this->shop->id)->update(['expires_on' => '2028-03-31']));
        $this->travelTo(Carbon::parse('2027-04-01 00:30', 'Asia/Kolkata'));

        $this->sync([
            $this->offlineBill(1, ['number' => 'SK1A/2627/0001', 'sold_at' => '2027-03-31T23:50:00+05:30']),
            $this->offlineBill(1, ['number' => 'SK1A/2728/0001', 'sold_at' => '2027-03-31T18:40:00Z']), // 00:10 IST, 1 Apr
        ])->assertOk()
            ->assertJsonPath('results.0.number', 'SK1A/2627/0001')
            ->assertJsonPath('results.1.number', 'SK1A/2728/0001')
            ->assertJsonPath('results.1.printed_number', null);
    }

    public function test_the_catalogue_has_everything_to_bill_offline(): void
    {
        // A browser that isn't a counter gets no number series.
        $this->actingAs($this->manager)->getJson(route('billing.catalogue'))->assertOk()->assertJsonPath('numbering', null);

        $this->actingAs($this->cashier)->withCredentials()->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->getJson(route('billing.catalogue'))
            ->assertOk()
            ->assertJsonPath('numbering.series', 'A')
            ->assertJsonPath('numbering.prefix', 'SK1')
            ->assertJsonPath('numbering.next', 1)
            ->assertJsonPath('numbering.fiscal_year', FiscalYear::code(now()))
            ->assertJsonPath('products.0.name', 'Rice')
            ->assertJsonPath('products.0.price', '50.00')
            ->assertJsonPath('store.scale_prefix', $this->asSystem(fn () => $this->shop->fresh()?->scale_prefix));
    }

    public function test_an_unchanged_catalogue_is_not_sent_again(): void
    {
        $get = fn (array $headers = []) => $this->actingAs($this->cashier)->withCredentials()->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->withHeaders($headers)->getJson(route('billing.catalogue'));

        $first = $get()->assertOk()->assertHeader('ETag')->assertJsonPath('products.0.name', 'Rice')
            ->assertJsonPath('products.0.stock', '10.000')->assertJsonPath('products.0.decimals', 0);
        $etag = (string) $first->headers->get('ETag');
        $this->assertNotNull($first->json('version'));

        $this->travel(5)->minutes();
        $get(['If-None-Match' => $etag])->assertStatus(304);

        // A price change makes a new catalogue.
        $this->asSystem(fn () => $this->rice->update(['selling_price' => '55']));
        $changed = $get(['If-None-Match' => $etag])->assertOk()->assertJsonPath('products.0.price', '55.00');
        $this->assertNotSame($etag, $changed->headers->get('ETag'));
    }

    public function test_every_answer_says_which_bill_of_the_batch_it_is_for(): void
    {
        $this->sync([['id' => 42, 'number' => 'junk'], $this->offlineBill(1)])->assertOk()
            ->assertJsonPath('results.0.index', 0)
            ->assertJsonPath('results.0.status', 'invalid')
            ->assertJsonPath('results.0.id', null)
            ->assertJsonPath('results.1.index', 1)
            ->assertJsonPath('results.1.status', 'synced');
    }

    public function test_offline_bills_keep_their_time_and_number_and_sending_twice_is_harmless(): void
    {
        $bill = $this->offlineBill(1);
        $this->sync([$bill])->assertOk()
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.0.number', $this->number(1))
            ->assertJsonPath('results.0.issues', []);

        $sale = $this->asSystem(fn () => Sale::query()->findOrFail($bill['id']));
        $this->assertSame(Sale::OFFLINE, $sale->origin);
        $this->assertNotNull($sale->synced_at);
        $this->assertSame(now()->subHours(2)->format('Y-m-d H:i'), $sale->sold_at->timezone(config('app.timezone'))->format('Y-m-d H:i'));
        $this->assertSame($this->cashier->id, $sale->created_by);
        $this->assertSame('8.000', $this->stockQty($this->rice));

        $this->sync([$bill])->assertJsonPath('results.0.status', 'duplicate');
        $this->assertSame('8.000', $this->stockQty($this->rice));

        // Saved online but the reply was lost, so the counter printed its own number: the server notes it.
        $this->sellOnlineWithId($lost = (string) Str::uuid7());
        $this->sync([[...$this->offlineBill(3), 'id' => $lost]])->assertJsonPath('results.0.status', 'duplicate')
            ->assertJsonPath('results.0.printed_number', $this->number(3));
        $this->sync([$this->offlineBill(4)])->assertJsonPath('results.0.number', $this->number(4));

        // Back online, the series carries on.
        $this->sellOnline()->assertSessionHasNoErrors();
        $this->assertTrue($this->asSystem(fn () => Sale::query()->where('number', $this->number(5))->exists()));
    }

    public function test_numbers_already_used_are_replaced_and_gaps_are_flagged(): void
    {
        $this->sellOnline()->assertSessionHasNoErrors(); // takes 0001 while the counter still thought 0001 was next

        $this->sync([$clash = $this->offlineBill(1)])->assertJsonPath('results.0.number', $this->number(2))
            ->assertJsonPath('results.0.printed_number', $this->number(1))
            ->assertJsonPath('results.0.issues.0.code', 'renumbered');

        $this->sync([$this->offlineBill(5)])->assertJsonPath('results.0.number', $this->number(5))
            ->assertJsonPath('results.0.issues.0.code', 'number_gap');
        $this->sellOnline()->assertSessionHasNoErrors();
        $this->assertTrue($this->asSystem(fn () => Sale::query()->where('number', $this->number(6))->exists()));
        unset($clash);
    }

    public function test_a_number_far_ahead_of_the_series_is_not_honoured(): void
    {
        // A broken or tampered counter prints the last number of the year: honouring it would block the series.
        $this->sync([$this->offlineBill(999999)])->assertOk()
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.0.number', $this->number(1))
            ->assertJsonPath('results.0.printed_number', $this->number(999999))
            ->assertJsonPath('results.0.issues.0.code', 'renumbered');

        // Just past the allowed gap is renumbered too; within it the printed number is kept.
        $this->sync([$this->offlineBill(2 + DocumentNumber::MAX_GAP + 1)])->assertJsonPath('results.0.number', $this->number(2));
        $this->sync([$this->offlineBill(3 + DocumentNumber::MAX_GAP)])->assertJsonPath('results.0.number', $this->number(3 + DocumentNumber::MAX_GAP))
            ->assertJsonPath('results.0.issues.0.code', 'number_gap');

        // Online billing on that counter still works and carries on after the last number.
        $this->sellOnline()->assertSessionHasNoErrors();
        $this->assertTrue($this->asSystem(fn () => Sale::query()->where('number', $this->number(4 + DocumentNumber::MAX_GAP))->exists()));
    }

    public function test_a_used_up_series_is_a_clear_error_not_a_crash(): void
    {
        $this->asSystem(fn () => DB::table('document_sequences')->insert([
            'id' => (string) Str::uuid7(), 'account_id' => $this->shop->account_id, 'store_id' => $this->shop->id,
            'doc_type' => 'sale', 'series' => 'A', 'fiscal_year' => FiscalYear::code(now()), 'next_number' => DocumentNumber::MAX_NUMBER + 1,
            'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->sellOnline()->assertSessionHasErrors('number');
        $this->assertSame(0, $this->asSystem(fn () => Sale::query()->count()));
    }

    public function test_a_bill_id_used_by_another_account_is_held_under_a_new_id(): void
    {
        $elsewhere = $this->storeWithLicence(['invoice_prefix' => 'ZZ1']);
        $clash = $this->offlineBill(1);
        $this->asSystem(fn () => DB::table('sales')->insert([
            'id' => $clash['id'], 'account_id' => $elsewhere->account_id, 'store_id' => $elsewhere->id,
            'number' => 'ZZ1A/'.FiscalYear::code(now()).'/0001', 'sale_date' => now()->toDateString(), 'sold_at' => now(), 'counter_code' => 'A',
        ]));

        // The rest of the batch is saved; the clashing bill is held, not a 500 for everyone.
        $this->sync([$clash, $next = $this->offlineBill(2)])->assertOk()
            ->assertJsonPath('results.0.status', 'held')
            ->assertJsonPath('results.1.status', 'synced');
        $this->assertTrue($this->asSystem(fn () => Sale::query()->whereKey($next['id'])->exists()));

        $failure = $this->asSystem(fn () => SyncFailure::query()->where('store_id', $this->shop->id)->sole());
        $this->assertNotSame($clash['id'], $failure->id);
        $this->assertSame($clash['id'], $failure->payload['original_id']);

        // A manager accepts it: it is saved under the new id, and the other account's bill is untouched.
        $this->actingAs($this->manager)->post(route('billing.review.accept', $failure->id))->assertSessionHasNoErrors();
        $this->assertTrue($this->asSystem(fn () => Sale::query()->whereKey($failure->id)->where('store_id', $this->shop->id)->exists()));
        $this->assertSame($elsewhere->id, $this->asSystem(fn () => Sale::query()->whereKey($clash['id'])->value('store_id')));
    }

    public function test_an_unexpected_error_on_one_bill_does_not_stop_the_others(): void
    {
        $real = app(SaleService::class);
        $calls = 0;
        $broken = Mockery::mock(SaleService::class);
        $broken->shouldReceive('createOffline')->andReturnUsing(function (...$args) use ($real, &$calls) {
            if (++$calls === 1) {
                throw new RuntimeException('Something broke');
            }

            return $real->createOffline(...$args);
        });
        $this->instance(SaleService::class, $broken);

        $this->sync([$first = $this->offlineBill(1), $this->offlineBill(2)])->assertOk()
            ->assertJsonPath('results.0.status', 'held')
            ->assertJsonPath('results.1.status', 'synced');
        $this->assertSame(SyncFailure::OPEN, $this->asSystem(fn () => SyncFailure::query()->findOrFail($first['id'])->status));
    }

    public function test_what_already_happened_is_accepted_and_flagged(): void
    {
        $customer = $this->shopCustomer(['state_code' => '33', 'credit_limit' => '50']);
        $old = $this->stockedProduct(['name' => 'Old soap', 'selling_price' => '20', 'gst_rate' => '0'], '5', '10');
        $this->asSystem(fn () => $old->update(['is_active' => false]));

        $this->sync([
            $this->offlineBill(1, ['items' => [['product_id' => $this->rice->id, 'qty' => 12, 'rate' => '50']], 'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 600]]]),
            $this->offlineBill(2, ['customer_id' => $customer->id, 'payments' => []]),
            $this->offlineBill(3, ['items' => [['product_id' => $old->id, 'qty' => 1, 'rate' => '20']], 'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 20]]]),
            $this->offlineBill(4, ['sold_at' => now()->addDay()->toIso8601String()]),
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.0.issues.0.code', 'negative_stock')
            ->assertJsonPath('results.1.issues.0.code', 'over_credit_limit')
            ->assertJsonPath('results.2.issues.0.code', 'item_inactive')
            ->assertJsonPath('results.3.issues.0.code', 'clock_ahead');

        $this->assertSame('-6.000', $this->stockQty($this->rice)); // 10 − 12 − 2 − 2
        $this->assertSame('100.00', $this->asSystem(fn () => $customer->fresh()?->due_amount));
    }

    public function test_prices_a_cashier_was_not_allowed_to_give_are_held_for_a_manager(): void
    {
        // The price was ₹45 until recently: an offline counter may still have it.
        $this->asSystem(fn () => DB::table('price_changes')->insert([
            'id' => (string) Str::uuid7(), 'account_id' => $this->shop->account_id, 'product_id' => $this->rice->id,
            'field' => 'selling_price', 'old_value' => '45', 'new_value' => '50', 'source' => 'form', 'created_at' => now()->subDay(),
        ]));

        $this->sync([
            // The counter's catalogue is from before the change, so ₹45 was a real price for it.
            $this->offlineBill(1, ['catalogue_at' => now()->subDays(2)->toIso8601String(), 'items' => [['product_id' => $this->rice->id, 'qty' => 2, 'rate' => '45']], 'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 90]]]),
            $held = $this->offlineBill(2, ['items' => [['product_id' => $this->rice->id, 'qty' => 2, 'rate' => '5']], 'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 10]], 'grand_total' => '10.00']),
            $this->offlineBill(3, ['items' => [['product_id' => $this->rice->id, 'qty' => 1, 'rate' => '50', 'discount_pct' => 50]]]),
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.0.issues.0.code', 'price_changed')
            ->assertJsonPath('results.1.status', 'held')
            ->assertJsonPath('results.2.status', 'held');

        $failure = $this->asSystem(fn () => SyncFailure::query()->findOrFail($held['id']));
        $this->assertSame($this->number(2), $failure->number);
        $this->assertSame('10.00', $failure->grand_total);
        $this->assertSame(SyncFailure::OPEN, $failure->status);

        $this->sync([$held])->assertJsonPath('results.0.status', 'held');
        $this->assertSame(2, $this->asSystem(fn () => $failure->fresh()?->attempts));
        $this->assertSame('8.000', $this->stockQty($this->rice), 'Held bills do not move stock.');
    }

    public function test_an_old_price_counts_only_if_the_counters_catalogue_had_it(): void
    {
        $change = fn (?string $old, ?string $new, $at, ?string $store = null) => $this->asSystem(fn () => DB::table('price_changes')->insert([
            'id' => (string) Str::uuid7(), 'account_id' => $this->shop->account_id, 'store_id' => $store, 'product_id' => $this->rice->id,
            'field' => 'selling_price', 'old_value' => $old, 'new_value' => $new, 'source' => 'form', 'created_at' => $at,
        ]));
        $bill = fn (int $n, string $rate, array $extra = []) => $this->offlineBill($n, [
            'items' => [['product_id' => $this->rice->id, 'qty' => 1, 'rate' => $rate]],
            'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => $rate]], ...$extra,
        ]);

        // A typo (₹5) fixed a minute later, ten days ago.
        $change('50', '5', now()->subDays(10));
        $change('5', '50', now()->subDays(10)->addMinute());

        $this->sync([
            // A catalogue from yesterday never had ₹5.
            $bill(1, '5', ['catalogue_at' => now()->subDay()->toIso8601String()]),
            // Without a catalogue time only the price at the sale counts.
            $bill(2, '5'),
            // A catalogue made during that minute really had ₹5: accepted and flagged.
            $bill(3, '5', ['catalogue_at' => now()->subDays(10)->addSeconds(30)->toIso8601String(), 'sold_at' => now()->subDays(10)->addSeconds(40)->toIso8601String()]),
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'held')
            ->assertJsonPath('results.1.status', 'held')
            ->assertJsonPath('results.2.status', 'synced')
            ->assertJsonPath('results.2.issues.0.code', 'price_changed');

        // Another store's price is not this store's price.
        $other = $this->storeWithLicence(['account_id' => $this->shop->account_id]);
        $change(null, '42', now()->subDays(3), $other->id);
        $this->sync([$bill(4, '42', ['catalogue_at' => now()->subDays(5)->toIso8601String()])])->assertJsonPath('results.0.status', 'held');

        // This store's own override that ended yesterday is fine for a catalogue from before that.
        $change(null, '48', now()->subDays(3), $this->shop->id);
        $change('48', null, now()->subDay(), $this->shop->id);
        $this->sync([$bill(5, '48', ['catalogue_at' => now()->subDays(2)->toIso8601String()])])->assertJsonPath('results.0.status', 'synced');
    }

    public function test_a_removed_counter_or_a_bill_after_the_licence_ended_is_held(): void
    {
        $this->asSystem(fn () => Licence::query()->where('store_id', $this->shop->id)->update(['expires_on' => now()->subDays(3)->toDateString()]));
        $this->sync([
            $before = $this->offlineBill(1, ['sold_at' => now()->subDays(5)->toIso8601String()]),
            $this->offlineBill(2, ['sold_at' => now()->subHour()->toIso8601String()]),
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.1.status', 'held');
        unset($before);

        $this->asSystem(fn () => $this->counter->update(['status' => 'revoked']));
        $this->sync([$this->offlineBill(3, ['sold_at' => now()->subDays(4)->toIso8601String()])])->assertJsonPath('results.0.status', 'held');
    }

    public function test_the_licence_itself_is_checked_not_only_the_bill_date(): void
    {
        $licence = fn (array $values) => $this->asSystem(fn () => Licence::query()->where('store_id', $this->shop->id)->update($values));
        $recent = fn (int $n) => $this->offlineBill($n, ['sold_at' => now()->subHours(2)->toIso8601String()]);

        // Paused by the platform admin (expiry still ahead): bills wait for a manager.
        $licence(['status' => 'suspended']);
        $this->sync([$recent(1)])->assertJsonPath('results.0.status', 'held');

        // Ended 30 days ago: a bill dated before the end is still held (the date comes from the counter).
        $licence(['status' => 'active', 'expires_on' => now()->subDays(30)->toDateString()]);
        $this->sync([$this->offlineBill(2, ['sold_at' => now()->subDays(31)->toIso8601String()])])->assertJsonPath('results.0.status', 'held');

        // Within the grace days it is saved.
        $licence(['expires_on' => now()->subDays(OfflineBillingController::LICENCE_GRACE_DAYS)->toDateString()]);
        $this->sync([$this->offlineBill(3, ['sold_at' => now()->subDays(OfflineBillingController::LICENCE_GRACE_DAYS + 1)->toIso8601String()])])
            ->assertJsonPath('results.0.status', 'synced');

        // No licence at all.
        $this->asSystem(fn () => Licence::query()->where('store_id', $this->shop->id)->delete());
        $this->sync([$recent(4)])->assertJsonPath('results.0.status', 'held');

        $this->assertSame(3, $this->asSystem(fn () => SyncFailure::query()->count()));
    }

    public function test_the_review_page_lists_the_oldest_held_bills_and_says_how_many_there_are(): void
    {
        $rows = [];
        for ($i = 0; $i < SyncReviewController::LIST_LIMIT + 2; $i++) {
            $rows[] = [
                'id' => (string) Str::uuid7(), 'account_id' => $this->shop->account_id, 'store_id' => $this->shop->id,
                'payload' => '{}', 'error' => 'test', 'status' => SyncFailure::OPEN,
                'created_at' => now()->subMinutes(500 - $i), 'updated_at' => now(),
            ];
        }
        $this->asSystem(fn () => DB::table('sync_failures')->insert($rows));

        $this->actingAs($this->manager)->get(route('billing.review'))->assertInertia(fn ($page) => $page
            ->has('failures', SyncReviewController::LIST_LIMIT)
            ->where('failuresTotal', SyncReviewController::LIST_LIMIT + 2)
            ->where('failures.0.id', $rows[0]['id'])
            ->where('flaggedTotal', 0));
    }

    public function test_managers_accept_or_discard_held_bills_and_check_flagged_ones(): void
    {
        $this->sync([
            $held = $this->offlineBill(1, ['items' => [['product_id' => $this->rice->id, 'qty' => 2, 'rate' => '5']], 'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 10]]]),
            $junk = $this->offlineBill(2, ['items' => [['product_id' => $this->rice->id, 'qty' => 1, 'rate' => '1']], 'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 1]]]),
            $flagged = $this->offlineBill(3, ['items' => [['product_id' => $this->rice->id, 'qty' => 20, 'rate' => '50']], 'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 1000]]]),
        ])->assertOk();

        $this->actingAs($this->cashier)->get(route('billing.review'))->assertForbidden();
        $this->actingAs($this->manager)->get(route('billing.review'))->assertInertia(fn ($page) => $page
            ->component('billing/Review')->has('failures', 2)->has('flagged', 1)
            // Bills 1 and 2 were held, so bill 3 also shows the gap before it.
            ->where('flagged.0.issues.0.code', 'number_gap')->where('flagged.0.issues.1.code', 'negative_stock'));

        $this->actingAs($this->manager)->post(route('billing.review.accept', $held['id']))->assertSessionHasNoErrors();
        $sale = $this->asSystem(fn () => Sale::query()->findOrFail($held['id']));
        $this->assertSame($this->number(1), $sale->number);
        $this->assertSame($this->cashier->id, $sale->created_by, 'The bill stays the cashier\'s.');
        $this->assertNotNull($sale->reviewed_at);
        $this->assertSame('10.00', $sale->grand_total);
        $this->actingAs($this->manager)->post(route('billing.review.accept', $held['id']))->assertSessionHasErrors('failure');

        $this->actingAs($this->manager)->post(route('billing.review.discard', $junk['id']))->assertSessionHasErrors('note');
        $this->actingAs($this->manager)->post(route('billing.review.discard', $junk['id']), ['note' => 'Test bill'])->assertSessionHasNoErrors();
        $this->assertSame(SyncFailure::DISCARDED, $this->asSystem(fn () => SyncFailure::query()->find($junk['id'])?->status));

        $this->actingAs($this->manager)->post(route('billing.review.checked', $flagged['id']))->assertRedirect();
        // Accepted bills are reviewed by the act of accepting; the checked one is done too.
        $this->actingAs($this->manager)->get(route('billing.review'))->assertInertia(fn ($page) => $page->has('failures', 0)->has('flagged', 0));
    }

    public function test_a_bill_already_held_or_decided_is_never_saved_a_second_way(): void
    {
        $cheap = ['items' => [['product_id' => $this->rice->id, 'qty' => 1, 'rate' => '5']], 'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 5]]];
        $this->sync([$discarded = $this->offlineBill(1, $cheap), $accepted = $this->offlineBill(2, $cheap), $open = $this->offlineBill(3, $cheap)])
            ->assertJsonPath('results.0.status', 'held');

        $this->actingAs($this->manager)->post(route('billing.review.discard', $discarded['id']), ['note' => 'Test bill'])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('billing.review.accept', $accepted['id']))->assertSessionHasNoErrors();

        // The price is now ₹5, so a plain re-send would pass the price check.
        $this->asSystem(fn () => $this->rice->update(['selling_price' => '5']));
        $stock = $this->stockQty($this->rice);

        // Sent again (a second tab, or a reply that never arrived).
        $this->sync([$discarded, $accepted, $open])->assertOk()
            ->assertJsonPath('results.0.status', 'discarded')
            ->assertJsonPath('results.1.status', 'duplicate')
            ->assertJsonPath('results.1.number', $this->number(2))
            ->assertJsonPath('results.2.status', 'held');

        $this->assertFalse($this->asSystem(fn () => Sale::query()->whereKey($discarded['id'])->exists()));
        $this->assertFalse($this->asSystem(fn () => Sale::query()->whereKey($open['id'])->exists()), 'Still waiting for the manager.');
        $this->assertSame($stock, $this->stockQty($this->rice));
        $this->assertSame(SyncFailure::DISCARDED, $this->asSystem(fn () => SyncFailure::query()->findOrFail($discarded['id'])->status));
        $this->assertSame(2, $this->asSystem(fn () => SyncFailure::query()->findOrFail($open['id'])->attempts));
    }

    public function test_a_bill_keeps_the_person_who_made_it_whoever_sends_it(): void
    {
        // Cashier made it offline and logged out; the manager's login sends it later.
        $this->sync([$bill = $this->offlineBill(1, ['user_id' => $this->cashier->id])], $this->manager)
            ->assertJsonPath('results.0.status', 'synced')->assertJsonPath('results.0.issues', []);
        $sale = $this->asSystem(fn () => Sale::query()->findOrFail($bill['id']));
        $this->assertSame($this->cashier->id, $sale->created_by);
        $this->assertSame($this->manager->id, $sale->synced_by);

        // The cashier's permissions apply: a price they couldn't give is held, even though the manager could.
        $this->sync([$cheap = $this->offlineBill(2, ['user_id' => $this->cashier->id, 'items' => [['product_id' => $this->rice->id, 'qty' => 1, 'rate' => '1']], 'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 1]]])], $this->manager)
            ->assertJsonPath('results.0.status', 'held');
        $this->assertSame($this->cashier->id, $this->asSystem(fn () => SyncFailure::query()->findOrFail($cheap['id'])->user_id));

        // A user of another store (or account) is not believed: saved under the sender, flagged.
        $stranger = $this->shopUser(User::ROLE_CASHIER, $this->storeWithLicence(['account_id' => $this->shop->account_id]));
        $this->sync([$odd = $this->offlineBill(3, ['user_id' => $stranger->id])], $this->manager)
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.0.issues.0.code', 'unknown_cashier');
        $this->assertSame($this->manager->id, $this->asSystem(fn () => Sale::query()->findOrFail($odd['id'])->created_by));
    }

    public function test_an_offline_bill_for_a_closed_day_is_flagged(): void
    {
        $yesterday = now()->subDay();
        $this->actingAs($this->manager)->post(route('day-closing.store'), ['closing_date' => $yesterday->toDateString(), 'counted_cash' => '0'])->assertSessionHasNoErrors();

        $this->sync([$this->offlineBill(1, ['sold_at' => $yesterday->setTime(15, 0)->toIso8601String()])])
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.0.issues.0.code', 'closed_day');
        $this->sync([$this->offlineBill(2)])->assertJsonPath('results.0.issues', []);
    }

    public function test_other_stores_never_see_held_bills(): void
    {
        $this->sync([$held = $this->offlineBill(1, ['items' => [['product_id' => $this->rice->id, 'qty' => 1, 'rate' => '1']]])])->assertOk();

        $other = $this->storeWithLicence(['account_id' => $this->shop->account_id]);
        $this->actingAs($this->shopUser(User::ROLE_MANAGER, $other))->post(route('billing.review.accept', $held['id']))->assertNotFound();
        $this->inShop($other, fn () => $this->assertSame(0, DB::table('sync_failures')->count()));
    }
}
