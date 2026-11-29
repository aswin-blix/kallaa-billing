<?php

namespace Tests\Feature;

use App\Models\DayClosing;
use App\Models\Expense;
use App\Models\User;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class ExpensesTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeShop();
    }

    /** @param array<string, mixed> $overrides */
    private function payload(array $overrides = []): array
    {
        return [
            'expense_category_id' => $this->expenseCategoryId(),
            'payment_method_id' => $this->methodId('cash'),
            'amount' => 250,
            'spent_on' => now()->toDateString(),
            'paid_to' => 'Tea shop',
            ...$overrides,
        ];
    }

    public function test_manager_adds_and_cancels_an_expense(): void
    {
        $manager = $this->shopUser();

        $this->actingAs($manager)->post(route('expenses.store'), $this->payload())->assertSessionHasNoErrors();
        $expense = $this->asSystem(fn () => Expense::query()->firstOrFail());
        $this->assertMatchesRegularExpression('#^SK10/\d{4}/E0001$#', $expense->number);
        $this->assertSame('250.00', $expense->amount);

        $this->actingAs($manager)->get(route('expenses.index'))
            ->assertInertia(fn ($page) => $page->component('expenses/Index')->where('total', '250.00')->has('expenses.data', 1));

        $this->actingAs($manager)->post(route('expenses.cancel', $expense))->assertSessionHasNoErrors();
        $this->assertNotNull($this->asSystem(fn () => $expense->fresh()?->cancelled_at));
        $this->actingAs($manager)->get(route('expenses.index'))->assertInertia(fn ($page) => $page->where('total', '0'));
        $this->actingAs($manager)->post(route('expenses.cancel', $expense))->assertSessionHasErrors('expense');
    }

    public function test_closed_days_are_locked(): void
    {
        $manager = $this->shopUser();
        $yesterday = now()->subDay()->toDateString();
        $this->actingAs($manager)->post(route('expenses.store'), $this->payload(['spent_on' => $yesterday]))->assertSessionHasNoErrors();
        $this->inShop($this->shop, fn () => DayClosing::query()->create(['closing_date' => $yesterday]));

        $this->actingAs($manager)->post(route('expenses.store'), $this->payload(['spent_on' => $yesterday]))->assertSessionHasErrors('spent_on');
        $expense = $this->asSystem(fn () => Expense::query()->firstOrFail());
        $this->actingAs($manager)->post(route('expenses.cancel', $expense))->assertSessionHasErrors('expense');
        $this->actingAs($manager)->post(route('expenses.store'), $this->payload(['spent_on' => now()->addDay()->toDateString()]))->assertSessionHasErrors('spent_on');
    }

    public function test_cashiers_cannot_and_other_stores_cannot_see(): void
    {
        $cashier = $this->shopUser(User::ROLE_CASHIER);
        $this->actingAs($cashier)->get(route('expenses.index'))->assertForbidden();

        $manager = $this->shopUser();
        $this->actingAs($manager)->post(route('expenses.store'), $this->payload())->assertSessionHasNoErrors();
        $expense = $this->asSystem(fn () => Expense::query()->firstOrFail());

        $other = $this->storeWithLicence(['account_id' => $this->shop->account_id]);
        $otherManager = $this->shopUser(User::ROLE_MANAGER, $other);
        $this->actingAs($otherManager)->get(route('expenses.index'))->assertInertia(fn ($page) => $page->has('expenses.data', 0));
        $this->actingAs($otherManager)->post(route('expenses.cancel', $expense))->assertNotFound();
    }
}
