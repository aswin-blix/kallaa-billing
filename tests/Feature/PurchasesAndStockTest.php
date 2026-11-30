<?php

namespace Tests\Feature;

use App\Models\Licence;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Catalogue\AccountDefaults;
use App\Support\Purchases\PurchaseCalculator;
use App\Support\Stock\InsufficientStock;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class PurchasesAndStockTest extends TestCase
{
    use BuildsStores, RefreshDatabase;

    private function manager(?Store $store = null): User
    {
        $store ??= $this->storeWithLicence(['state_code' => '33', 'gstin' => '33ABCDE1234F1Z5']);
        $this->asSystem(fn () => app(AccountDefaults::class)->apply($store->account_id));

        return $this->staffMember($store, User::ROLE_MANAGER);
    }

    private function storeOf(User $user): Store
    {
        return $this->asSystem(fn () => $user->stores()->firstOrFail());
    }

    private function supplier(string $accountId, ?string $stateCode = '33'): Supplier
    {
        return $this->asSystem(fn () => Supplier::query()->create([
            'account_id' => $accountId, 'code' => '', 'name' => 'Sri Balaji Traders', 'state_code' => $stateCode, 'is_active' => true,
        ]));
    }

    /** Run as the user's store, as the middleware would. */
    private function inStore(User $user, callable $callback): mixed
    {
        $store = $this->storeOf($user);

        return app(TenantContext::class)->runAs($store->account_id, [$store->id], $store->id, $callback);
    }

    /** @param array<string, mixed> $overrides */
    private function purchasePayload(Supplier $supplier, Product $product, array $overrides = []): array
    {
        return [
            'supplier_id' => $supplier->id,
            'supplier_invoice_no' => 'SB-101',
            'purchase_date' => now()->toDateString(),
            'prices_include_tax' => false,
            'other_charges' => 0,
            'items' => [[
                'product_id' => $product->id, 'qty' => 10, 'free_qty' => 0, 'rate' => 100, 'discount_pct' => 0, 'gst_rate' => '5',
            ]],
            ...$overrides,
        ];
    }

    public function test_calculator_handles_discount_gst_free_qty_and_charges(): void
    {
        $result = app(PurchaseCalculator::class)->calculate([
            ['qty' => 10, 'free_qty' => 2, 'rate' => 100, 'discount_pct' => 10, 'gst_rate' => 5],
            ['qty' => 3, 'rate' => '33.33', 'gst_rate' => 18],
        ], false, false, 50, true);

        $this->assertSame('900.00', $result['lines'][0]['taxable_amount']);
        $this->assertSame('45.00', $result['lines'][0]['tax_amount']);
        $this->assertSame('99.99', $result['lines'][1]['taxable_amount']);
        $this->assertSame('18.00', $result['lines'][1]['tax_amount']);
        $this->assertSame('31.50', $result['totals']['cgst_amount']);
        $this->assertSame('31.50', $result['totals']['sgst_amount']);
        // 999.99 + 63.00 + 50 = 1112.99 -> 1113
        $this->assertSame('1113.00', $result['totals']['grand_total']);
        $this->assertSame('0.01', $result['totals']['round_off']);
        // (900 + 45.00 share of freight) / 12 units
        $this->assertSame('78.7500', $result['lines'][0]['unit_cost']);
    }

    public function test_tax_inclusive_rates_and_unregistered_store_cost(): void
    {
        $result = app(PurchaseCalculator::class)->calculate([
            ['qty' => 1, 'rate' => 118, 'gst_rate' => 18],
        ], true, true, 0, false);

        $this->assertSame('100.00', $result['lines'][0]['taxable_amount']);
        $this->assertSame('18.00', $result['totals']['igst_amount']);
        $this->assertSame('0.00', $result['totals']['cgst_amount']);
        // No GSTIN: GST can't be claimed back, so it is part of the cost.
        $this->assertSame('118.0000', $result['lines'][0]['unit_cost']);
    }

    public function test_weighted_average_cost_and_negative_stock_guard(): void
    {
        $user = $this->manager();
        $product = Product::factory()->create(['account_id' => $user->account_id]);

        $this->inStore($user, function () use ($product) {
            $ledger = app(StockLedger::class);
            DB::transaction(function () use ($ledger, $product) {
                $ledger->move($product, ['type' => 'opening', 'qty' => '10', 'unit_cost' => '40']);
                $ledger->move($product, ['type' => 'purchase', 'qty' => '30', 'unit_cost' => '48']);
            });

            $stock = ProductStock::query()->findOrFail($product->id);
            $this->assertSame('40.000', $stock->qty);
            $this->assertSame('46.0000', $stock->avg_cost); // (10x40 + 30x48) / 40

            $this->expectException(InsufficientStock::class);
            DB::transaction(fn () => $ledger->move($product, ['type' => 'wastage', 'qty' => '-41']));
        });
    }

    public function test_stock_movements_are_append_only_for_the_app(): void
    {
        $user = $this->manager();
        $product = Product::factory()->create(['account_id' => $user->account_id]);

        $this->inStore($user, function () use ($product) {
            DB::transaction(fn () => app(StockLedger::class)->move($product, ['type' => 'opening', 'qty' => '5', 'unit_cost' => '10']));

            $this->expectException(QueryException::class);
            DB::table('stock_movements')->update(['qty' => 500]);
        });
    }

    public function test_manager_posts_a_purchase_with_part_payment(): void
    {
        $user = $this->manager();
        $supplier = $this->supplier($user->account_id);
        $product = Product::factory()->create(['account_id' => $user->account_id, 'purchase_price' => 90]);
        $cash = $this->asSystem(fn () => PaymentMethod::query()->where('account_id', $user->account_id)->where('kind', 'cash')->value('id'));

        $this->actingAs($user)
            ->post(route('purchases.store'), $this->purchasePayload($supplier, $product, [
                'post_now' => true, 'paid_now' => 500, 'payment_method_id' => $cash,
            ]))
            ->assertRedirect();

        $purchase = $this->asSystem(fn () => Purchase::query()->firstOrFail());
        $this->assertSame(Purchase::POSTED, $purchase->status);
        $this->assertMatchesRegularExpression('#^[A-Z0-9]{1,3}0/\d{4}/0001$#', (string) $purchase->number);
        $this->assertSame('1050.00', $purchase->grand_total);
        $this->assertSame('500.00', $purchase->paid_amount);
        $this->assertSame('550.00', $purchase->balance_due);

        $stock = $this->asSystem(fn () => ProductStock::query()->where('product_id', $product->id)->firstOrFail());
        $this->assertSame('10.000', $stock->qty);
        $this->assertSame('100.0000', $stock->avg_cost, 'Registered store: cost excludes GST');
        $this->assertSame('100.00', $this->asSystem(fn () => $product->fresh()?->purchase_price));

        // The database itself refuses to delete a posted purchase, its lines, payments or stock movements,
        // even in a system context (audit L18): documents are cancelled, never deleted.
        $this->asSystem(function () use ($purchase) {
            $this->assertSame(0, DB::table('purchases')->where('id', $purchase->id)->delete());
            $this->assertSame(0, DB::table('purchase_items')->where('purchase_id', $purchase->id)->delete());
            foreach (['purchase_payments', 'stock_movements', 'sales', 'receipts'] as $table) {
                try {
                    DB::transaction(fn () => DB::table($table)->delete());
                    $this->fail("The app role could delete from {$table}.");
                } catch (QueryException $e) {
                    $this->assertStringContainsString('permission denied', $e->getMessage());
                }
            }
            try {
                DB::transaction(fn () => DB::table('migrations')->delete());
                $this->fail('The app role could write to migrations.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('permission denied', $e->getMessage());
            }
        });
        $this->assertNotNull($this->asSystem(fn () => $purchase->fresh()));

        // Pay the rest, then no more than the balance is allowed.
        $this->actingAs($user)->post(route('purchases.payments.store', $purchase), ['amount' => 550, 'paid_on' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('purchases.payments.store', $purchase), ['amount' => 1, 'paid_on' => now()->toDateString()])->assertSessionHasErrors('amount');
        $this->assertSame('0.00', $this->asSystem(fn () => $purchase->fresh()?->balance_due));
    }

    public function test_drafts_do_not_touch_stock_and_can_be_edited_or_deleted(): void
    {
        $user = $this->manager();
        $supplier = $this->supplier($user->account_id);
        $product = Product::factory()->create(['account_id' => $user->account_id]);

        $this->actingAs($user)->post(route('purchases.store'), $this->purchasePayload($supplier, $product))->assertRedirect();
        $draft = $this->asSystem(fn () => Purchase::query()->firstOrFail());
        $this->assertTrue($draft->isDraft());
        $this->assertNull($draft->number);
        $this->assertSame(0, $this->asSystem(fn () => StockMovement::query()->count()));

        $this->actingAs($user)->put(route('purchases.update', $draft), $this->purchasePayload($supplier, $product, [
            'items' => [['product_id' => $product->id, 'qty' => 4, 'rate' => 50, 'gst_rate' => '0']],
        ]))->assertRedirect(route('purchases.edit', $draft));
        $this->assertSame('200.00', $this->asSystem(fn () => $draft->fresh()?->grand_total));

        $this->actingAs($user)->delete(route('purchases.destroy', $draft))->assertRedirect(route('purchases.index'));
        $this->assertSame(0, $this->asSystem(fn () => Purchase::query()->count()));
    }

    public function test_stock_cost_through_negative_stock_and_cancelling_into_it(): void
    {
        $user = $this->manager();
        $supplier = $this->supplier($user->account_id);
        $loose = Product::factory()->create(['account_id' => $user->account_id, 'allow_negative_stock' => true]);
        $boxed = Product::factory()->create(['account_id' => $user->account_id, 'allow_negative_stock' => false]);
        $ledger = app(StockLedger::class);
        $stock = fn (Product $p) => $this->asSystem(fn () => ProductStock::query()->where('product_id', $p->id)->firstOrFail());

        // 5 @ ₹40, then 8 sold: -3 at the old cost. Stock arriving into a shortfall takes the new cost.
        $this->inStore($user, fn () => DB::transaction(function () use ($ledger, $loose) {
            $ledger->move($loose, ['type' => 'opening', 'qty' => '5', 'unit_cost' => '40']);
            $ledger->move($loose, ['type' => 'sale', 'qty' => '-8']);
        }));
        $this->assertSame(['-3.000', '40.0000'], [$stock($loose)->qty, $stock($loose)->avg_cost]);

        $this->actingAs($user)->post(route('purchases.store'), $this->purchasePayload($supplier, $loose, ['post_now' => true]))->assertSessionHasNoErrors();
        $this->assertSame(['7.000', '100.0000'], [$stock($loose)->qty, $stock($loose)->avg_cost]);

        // Cancelling that purchase after more was sold follows the product's own setting:
        // a loose item may go negative again, a boxed item can't be cancelled.
        $purchase = $this->asSystem(fn () => Purchase::query()->sole());
        $this->inStore($user, fn () => DB::transaction(fn () => $ledger->move($loose, ['type' => 'sale', 'qty' => '-6'])));
        $this->actingAs($user)->post(route('purchases.cancel', $purchase))->assertSessionHasNoErrors();
        $this->assertSame('-9.000', $stock($loose)->qty);

        $this->actingAs($user)->post(route('purchases.store'), $this->purchasePayload($supplier, $boxed, ['post_now' => true, 'supplier_invoice_no' => 'SB-102']))->assertSessionHasNoErrors();
        $boxedPurchase = $this->asSystem(fn () => Purchase::query()->where('supplier_invoice_no', 'SB-102')->sole());
        $this->inStore($user, fn () => DB::transaction(fn () => $ledger->move($boxed, ['type' => 'sale', 'qty' => '-6'])));
        $this->actingAs($user)->post(route('purchases.cancel', $boxedPurchase))->assertSessionHasErrors();
        $this->assertSame('4.000', $stock($boxed)->qty);
    }

    public function test_cancelling_reverses_stock_and_average_cost(): void
    {
        $user = $this->manager();
        $supplier = $this->supplier($user->account_id);
        $product = Product::factory()->create(['account_id' => $user->account_id]);

        $this->inStore($user, fn () => DB::transaction(fn () => app(StockLedger::class)->move($product, ['type' => 'opening', 'qty' => '10', 'unit_cost' => '40'])));

        $this->actingAs($user)->post(route('purchases.store'), $this->purchasePayload($supplier, $product, ['post_now' => true]));
        $purchase = $this->asSystem(fn () => Purchase::query()->firstOrFail());
        $this->assertSame('70.0000', $this->asSystem(fn () => ProductStock::query()->where('product_id', $product->id)->value('avg_cost')));

        $this->actingAs($user)->post(route('purchases.cancel', $purchase))->assertSessionHasNoErrors();

        $stock = $this->asSystem(fn () => ProductStock::query()->where('product_id', $product->id)->firstOrFail());
        $this->assertSame('10.000', $stock->qty);
        $this->assertSame('40.0000', $stock->avg_cost);
        $this->assertSame(Purchase::CANCELLED, $this->asSystem(fn () => $purchase->fresh()?->status));
        $this->assertSame(3, $this->asSystem(fn () => StockMovement::query()->count()), 'Cancel adds a reversing movement, nothing is deleted');
    }

    public function test_cannot_cancel_when_the_stock_is_already_used(): void
    {
        $user = $this->manager();
        $supplier = $this->supplier($user->account_id);
        $product = Product::factory()->create(['account_id' => $user->account_id]);

        $this->actingAs($user)->post(route('purchases.store'), $this->purchasePayload($supplier, $product, ['post_now' => true]));
        $purchase = $this->asSystem(fn () => Purchase::query()->firstOrFail());
        $this->inStore($user, fn () => DB::transaction(fn () => app(StockLedger::class)->move($product, ['type' => 'wastage', 'qty' => '-3'])));

        $this->actingAs($user)->post(route('purchases.cancel', $purchase))->assertSessionHasErrors('purchase');
        $this->assertSame(Purchase::POSTED, $this->asSystem(fn () => $purchase->fresh()?->status));
    }

    public function test_interstate_supplier_gets_igst(): void
    {
        $user = $this->manager();
        $supplier = $this->supplier($user->account_id, '29');
        $product = Product::factory()->create(['account_id' => $user->account_id]);

        $this->actingAs($user)->post(route('purchases.store'), $this->purchasePayload($supplier, $product, ['post_now' => true]));
        $purchase = $this->asSystem(fn () => Purchase::query()->firstOrFail());

        $this->assertTrue($purchase->is_interstate);
        $this->assertSame('50.00', $purchase->igst_amount);
        $this->assertSame('0.00', $purchase->cgst_amount);
    }

    public function test_opening_stock_only_for_products_that_never_moved(): void
    {
        $user = $this->manager();
        $fresh = Product::factory()->create(['account_id' => $user->account_id, 'purchase_price' => 25]);
        $moved = Product::factory()->create(['account_id' => $user->account_id]);
        $this->inStore($user, fn () => DB::transaction(fn () => app(StockLedger::class)->move($moved, ['type' => 'opening', 'qty' => '1', 'unit_cost' => '1'])));

        $this->actingAs($user)->get(route('stock.opening'))
            ->assertInertia(fn ($page) => $page->component('stock/Opening')->has('rows', 1)->where('rows.0.id', $fresh->id));

        $this->actingAs($user)->post(route('stock.opening.store'), [
            'as_of' => now()->toDateString(),
            'rows' => [
                ['product_id' => $fresh->id, 'qty' => 12, 'unit_cost' => null],
                ['product_id' => $moved->id, 'qty' => 99, 'unit_cost' => 1],
            ],
        ])->assertRedirect(route('stock.index'));

        $this->assertSame('12.000', $this->asSystem(fn () => ProductStock::query()->where('product_id', $fresh->id)->value('qty')));
        $this->assertSame('25.0000', $this->asSystem(fn () => ProductStock::query()->where('product_id', $fresh->id)->value('avg_cost')));
        $this->assertSame('1.000', $this->asSystem(fn () => ProductStock::query()->where('product_id', $moved->id)->value('qty')));
    }

    public function test_stock_balance_page_shows_value_and_low_stock(): void
    {
        $user = $this->manager();
        $low = Product::factory()->create(['account_id' => $user->account_id, 'min_stock' => 5, 'name' => 'LOW ITEM']);
        $fine = Product::factory()->create(['account_id' => $user->account_id, 'name' => 'FINE ITEM']);
        $this->inStore($user, fn () => DB::transaction(function () use ($low, $fine) {
            app(StockLedger::class)->move($low, ['type' => 'opening', 'qty' => '2', 'unit_cost' => '10']);
            app(StockLedger::class)->move($fine, ['type' => 'opening', 'qty' => '50', 'unit_cost' => '3']);
        }));

        $this->actingAs($user)->get(route('stock.index'))
            ->assertInertia(fn ($page) => $page->component('stock/Index')
                ->where('summary.stockValue', 170)
                ->where('summary.lowCount', 1));

        $this->actingAs($user)->get(route('stock.index', ['level' => 'low']))
            ->assertInertia(fn ($page) => $page->has('rows.data', 1)->where('rows.data.0.id', $low->id));

        $this->actingAs($user)->get(route('stock.movements', ['product' => $low->id]))
            ->assertInertia(fn ($page) => $page->component('stock/Movements')->has('rows.data', 1));
    }

    public function test_stock_and_purchases_are_isolated_between_stores_of_one_account(): void
    {
        $owner = User::factory()->create();
        $first = $this->asSystem(fn () => Store::query()->where('account_id', $owner->account_id)->firstOrFail());
        Licence::factory()->create(['store_id' => $first->id, 'expires_on' => now()->addMonth()->toDateString()]);
        $second = $this->storeWithLicence(['account_id' => $owner->account_id, 'state_code' => '33']);
        $this->asSystem(fn () => app(AccountDefaults::class)->apply($owner->account_id));
        $secondManager = $this->staffMember($second, User::ROLE_MANAGER);
        $supplier = $this->supplier($owner->account_id);
        $product = Product::factory()->create(['account_id' => $owner->account_id]);

        // Purchase at the first store.
        app(TenantContext::class)->runAs($owner->account_id, [$first->id], $first->id, fn () => DB::transaction(
            fn () => app(StockLedger::class)->move($product, ['type' => 'opening', 'qty' => '7', 'unit_cost' => '5'])
        ));
        $this->actingAs($owner)->post(route('stores.switch', $first))->assertRedirect();
        $this->actingAs($owner)->post(route('purchases.store'), $this->purchasePayload($supplier, $product, ['post_now' => true]))->assertRedirect();
        $purchase = $this->asSystem(fn () => Purchase::query()->firstOrFail());
        $this->assertSame($first->id, $purchase->store_id);

        // Even the owner can't open it while working in the other store.
        $this->actingAs($owner)->post(route('stores.switch', $second))->assertRedirect();
        $this->actingAs($owner)->get(route('purchases.show', $purchase))->assertNotFound();

        // The second store's manager sees none of it.
        app(TenantContext::class)->runAs($owner->account_id, [$second->id], $second->id, function () use ($product) {
            $this->assertSame(0, StockMovement::query()->count());
            $this->assertSame(0, DB::table('product_stocks')->count());
            $this->assertSame(0, DB::table('purchases')->count());
            $this->assertSame(0, DB::table('purchase_items')->count());
            $this->assertNull(ProductStock::query()->find($product->id));
        });
        $this->actingAs($secondManager)->get(route('purchases.show', $purchase))->assertNotFound();
        $this->actingAs($secondManager)->post(route('purchases.cancel', $purchase))->assertNotFound();
        $this->actingAs($secondManager)->get(route('stock.index'))
            ->assertInertia(fn ($page) => $page->where('summary.stockValue', 0));
    }

    public function test_cashiers_cannot_open_purchases_or_stock(): void
    {
        $store = $this->storeWithLicence();
        $cashier = $this->staffMember($store, User::ROLE_CASHIER);

        $this->actingAs($cashier)->get(route('purchases.index'))->assertForbidden();
        $this->actingAs($cashier)->get(route('stock.index'))->assertForbidden();
        $this->actingAs($cashier)->get(route('products.lookup'))->assertForbidden();
    }

    public function test_expired_licence_blocks_purchases(): void
    {
        $store = $this->storeWithLicence(daysLeft: -1);
        $manager = $this->staffMember($store, User::ROLE_MANAGER);

        $this->actingAs($manager)->get(route('purchases.index'))->assertRedirect(route('licence.inactive'));
    }

    public function test_product_lookup_returns_store_stock(): void
    {
        $user = $this->manager();
        $product = Product::factory()->create(['account_id' => $user->account_id, 'name' => 'SUNLAND OIL', 'barcode' => '8901234567890']);
        $this->inStore($user, fn () => DB::transaction(fn () => app(StockLedger::class)->move($product, ['type' => 'opening', 'qty' => '6', 'unit_cost' => '150'])));

        $this->actingAs($user)->getJson(route('products.lookup', ['q' => '8901234567890']))
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.stock', '6.000');
    }
}
