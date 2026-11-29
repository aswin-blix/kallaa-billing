<?php

namespace Tests\Concerns;

use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Catalogue\AccountDefaults;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * A GST-registered store with default masters, staff and stocked products.
 * Use together with BuildsStores and RefreshDatabase.
 */
trait BuildsShop
{
    protected Store $shop;

    protected function makeShop(array $attributes = []): Store
    {
        $this->shop = $this->storeWithLicence(['state_code' => '33', 'gstin' => '33ABCDE1234F1Z5', 'invoice_prefix' => 'SK1', ...$attributes]);
        $this->asSystem(fn () => app(AccountDefaults::class)->apply($this->shop->account_id));

        return $this->shop;
    }

    protected function shopUser(string $role = User::ROLE_MANAGER, ?Store $store = null): User
    {
        return $this->staffMember($store ?? $this->shop, $role);
    }

    /** @param array<string, mixed> $attributes */
    protected function stockedProduct(array $attributes = [], string $qty = '20', string $cost = '30', ?Store $store = null): Product
    {
        $store ??= $this->shop;
        $product = Product::factory()->create(['account_id' => $store->account_id, ...$attributes]);

        if (bccomp($qty, '0', 3) > 0) {
            $this->inShop($store, fn () => DB::transaction(
                fn () => app(StockLedger::class)->move($product, ['type' => 'opening', 'qty' => $qty, 'unit_cost' => $cost])
            ));
        }

        return $product;
    }

    protected function inShop(Store $store, callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($store->account_id, [$store->id], $store->id, $callback);
    }

    protected function methodId(string $kind): string
    {
        return (string) $this->asSystem(fn () => PaymentMethod::query()->where('account_id', $this->shop->account_id)->where('kind', $kind)->value('id'));
    }

    protected function expenseCategoryId(): string
    {
        return (string) $this->asSystem(fn () => ExpenseCategory::query()->where('account_id', $this->shop->account_id)->orderBy('name')->value('id'));
    }

    protected function stockQty(Product $product, ?Store $store = null): string
    {
        $store ??= $this->shop;

        return (string) ($this->asSystem(fn () => DB::table('product_stocks')->where('store_id', $store->id)->where('product_id', $product->id)->value('qty')) ?? '0.000');
    }

    /** @param array<string, mixed> $attributes */
    protected function shopCustomer(array $attributes = []): Customer
    {
        return $this->asSystem(fn () => Customer::query()->create([
            'account_id' => $this->shop->account_id, 'code' => '', 'name' => 'Meena Stores', 'phone' => '9876543210', 'is_active' => true, ...$attributes,
        ]));
    }
}
