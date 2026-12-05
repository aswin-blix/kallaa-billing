<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Business\BusinessType;
use App\Support\Catalogue\AccountDefaults;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/** Phase 12G step 1: drug licence numbers on the store, customers, suppliers and printed documents. */
class DrugLicencesTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private User $owner;

    private User $manager;

    private Product $tablet;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-10 10:00:00');
        $this->makeShop();
        $this->owner = $this->shopUser(User::ROLE_OWNER);
        $this->manager = $this->shopUser();
        $this->tablet = $this->stockedProduct(['name' => 'Paracetamol 500', 'selling_price' => '20', 'mrp' => '22', 'gst_rate' => '5'], '100', '12');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function setType(string $type): void
    {
        $this->asSystem(fn () => BusinessType::apply(Account::query()->findOrFail($this->shop->account_id), $type, app(AccountDefaults::class)));
    }

    private function shop(): Store
    {
        return $this->asSystem(fn () => Store::query()->findOrFail($this->shop->id));
    }

    /** @return list<string> */
    private function customerFieldKeys(): array
    {
        $keys = [];
        $this->actingAs($this->manager)->get(route('masters.index', 'customers'))
            ->assertInertia(function (AssertableInertia $page) use (&$keys) {
                $keys = array_column($page->toArray()['props']['definition']['fields'], 'key');

                return $page;
            });

        return $keys;
    }

    public function test_medicine_wholesale_is_a_business_type_with_documents_batches_and_drug_rules(): void
    {
        $this->actingAs($this->owner)->put(route('business-type.update'), ['business_type' => 'medical_wholesale'])->assertSessionHasNoErrors();

        $account = $this->asSystem(fn () => Account::query()->findOrFail($this->shop->account_id));
        $this->assertSame('medical_wholesale', $account->business_type);
        $this->assertSame(['stock', 'documents', 'batches', 'drugs'], BusinessType::present($account)['features']);
        $this->assertTrue(BusinessType::has($account, 'drugs'));

        $this->setType('medical');
        $this->assertSame(['stock', 'batches', 'drugs'], BusinessType::present($this->asSystem(fn () => Account::query()->findOrFail($this->shop->account_id)))['features']);
    }

    public function test_the_store_keeps_its_drug_licence_and_pharmacist(): void
    {
        $this->setType('medical');
        $base = ['receipt_width' => 80, 'scale_prefix' => '21', 'scale_item_digits' => 5, 'scale_value' => 'weight'];

        $this->actingAs($this->owner)->put(route('bill-settings.update'), [
            ...$base,
            'drug_licence_no' => 'TN-05-20-00123, TN-05-21-00123', 'drug_licence_valid_until' => '2027-03-31',
            'pharmacist_name' => 'R. Kavitha', 'pharmacist_reg_no' => 'TN-45678',
        ])->assertSessionHasNoErrors();

        $shop = $this->shop();
        $this->assertSame('TN-05-20-00123, TN-05-21-00123', $shop->drug_licence_no);
        $this->assertSame('2027-03-31', $shop->drug_licence_valid_until?->toDateString());
        $this->assertSame('R. Kavitha', $shop->pharmacist_name);

        $this->actingAs($this->owner)->get(route('bill-settings.edit'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('settings.drug_licence_no', 'TN-05-20-00123, TN-05-21-00123')
            ->where('settings.drug_licence_valid_until', '2027-03-31')
            ->where('settings.pharmacist_reg_no', 'TN-45678'));

        // A form that doesn't send the licence fields (a grocery shop's) leaves them alone.
        $this->actingAs($this->owner)->put(route('bill-settings.update'), $base)->assertSessionHasNoErrors();
        $this->assertSame('TN-05-20-00123, TN-05-21-00123', $this->shop()->drug_licence_no);

        $this->actingAs($this->owner)->put(route('bill-settings.update'), [...$base, 'drug_licence_valid_until' => 'soon'])
            ->assertSessionHasErrors('drug_licence_valid_until');
    }

    public function test_the_dashboard_reminds_from_60_days_before_the_licence_runs_out(): void
    {
        $until = fn (?string $date) => $this->asSystem(fn () => Store::query()->whereKey($this->shop->id)->update(['drug_licence_valid_until' => $date]));
        $licence = function (): mixed {
            $value = 'unset';
            $this->actingAs($this->owner)->get(route('dashboard'))->assertInertia(function (AssertableInertia $page) use (&$value) {
                $value = $page->toArray()['props']['stats']['attention']['drugLicence'];

                return $page;
            });

            return $value;
        };

        $this->assertNull($licence(), 'no date, no reminder');

        $until('2027-01-10'); // 61 days away
        $this->assertNull($licence());

        $until('2027-01-09'); // 60 days away
        $this->assertSame(['until' => '2027-01-09', 'expired' => false], $licence());

        $until('2026-11-10'); // good through today
        $this->assertSame(['until' => '2026-11-10', 'expired' => false], $licence());

        $until('2026-11-09');
        $this->assertSame(['until' => '2026-11-09', 'expired' => true], $licence());
    }

    public function test_customers_and_suppliers_keep_a_drug_licence_number_shown_only_to_medicine_businesses(): void
    {
        $this->assertNotContains('drug_licence_no', $this->customerFieldKeys(), 'a grocery shop sees nothing new');

        $this->setType('medical');
        $this->assertContains('drug_licence_no', $this->customerFieldKeys());

        $this->actingAs($this->manager)->post(route('masters.store', 'customers'), ['name' => 'City Clinic', 'drug_licence_no' => ' TN-09-20B-0042 ', 'is_active' => true])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('masters.store', 'suppliers'), ['name' => 'Sri Pharma', 'drug_licence_no' => 'TN-01-20B-0007, TN-01-21B-0007', 'is_active' => true])->assertSessionHasNoErrors();

        $this->assertSame('TN-09-20B-0042', $this->asSystem(fn () => Customer::query()->where('name', 'City Clinic')->value('drug_licence_no')));
        $this->assertSame('TN-01-20B-0007, TN-01-21B-0007', $this->asSystem(fn () => Supplier::query()->where('name', 'Sri Pharma')->value('drug_licence_no')));
    }

    public function test_bills_and_documents_print_the_shops_licence_and_keep_the_buyers_as_it_was(): void
    {
        $this->setType('medical_wholesale');
        $this->asSystem(fn () => Store::query()->whereKey($this->shop->id)->update(['drug_licence_no' => 'TN-05-20B-00123']));
        $clinic = $this->shopCustomer(['name' => 'City Clinic', 'credit_limit' => '5000', 'drug_licence_no' => 'TN-09-20-0042']);

        $id = (string) Str::uuid7();
        $this->actingAs($this->manager)->post(route('invoices.store'), [
            'id' => $id, 'customer_id' => $clinic->id, 'items' => [['product_id' => $this->tablet->id, 'qty' => 10]], 'payments' => [], 'due_date' => '2026-11-25',
        ])->assertSessionHasNoErrors();
        $sale = $this->asSystem(fn () => Sale::query()->withoutGlobalScopes()->findOrFail($id));
        $this->assertSame('TN-09-20-0042', $sale->customer_drug_licence_no);

        $this->actingAs($this->manager)->post(route('documents.store'), [
            'kind' => 'challan', 'customer_id' => $clinic->id, 'items' => [['product_id' => $this->tablet->id, 'qty' => 5]],
        ])->assertSessionHasNoErrors();
        $challan = $this->asSystem(fn () => SaleDocument::query()->latest('created_at')->latest('id')->firstOrFail());
        $this->assertSame('TN-09-20-0042', $challan->customer_drug_licence_no);

        // The customer's licence changes later: documents already made keep the old number.
        $this->asSystem(fn () => $clinic->forceFill(['drug_licence_no' => 'TN-09-20-9999'])->save());

        foreach (['a4', '80'] as $paper) {
            $this->actingAs($this->manager)->get(route('sales.print', $id)."?print=0&paper={$paper}")->assertOk()
                ->assertSee('D.L. No: TN-05-20B-00123')->assertSee('D.L. No: TN-09-20-0042')->assertDontSee('TN-09-20-9999');
        }
        $this->actingAs($this->manager)->get(route('documents.print', $challan->id).'?print=0')->assertOk()
            ->assertSee('D.L. No: TN-05-20B-00123')->assertSee('D.L. No: TN-09-20-0042');

        $this->actingAs($this->manager)->get(route('sales.show', $id))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('sale.customer_drug_licence_no', 'TN-09-20-0042'));
    }

    public function test_a_shop_without_a_licence_prints_no_licence_line(): void
    {
        $id = (string) Str::uuid7();
        $customer = $this->shopCustomer(['credit_limit' => '5000']);
        $this->actingAs($this->manager)->post(route('invoices.store'), [
            'id' => $id, 'customer_id' => $customer->id, 'items' => [['product_id' => $this->tablet->id, 'qty' => 1]], 'payments' => [], 'due_date' => '2026-11-25',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->manager)->get(route('sales.print', $id).'?print=0&paper=a4')->assertOk()->assertDontSee('D.L. No');
    }
}
