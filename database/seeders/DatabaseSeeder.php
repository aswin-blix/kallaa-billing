<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Licence;
use App\Models\Store;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Seeder;

/**
 * Local demo data. Logins are listed in docs/local-dev.md (local use only).
 *
 *  - SK Group: a chain with two stores (owner sees both, each manager sees one store)
 *  - Murugan Stores: an independent shop with one store
 */
class DatabaseSeeder extends Seeder
{
    public function run(TenantContext $context): void
    {
        $context->runAsSystem(function (): void {
            (new User)->forceFill([
                'name' => 'Platform Admin',
                'email' => 'admin@kallaa.test',
                'password' => 'password',
                'role' => User::ROLE_OWNER,
                'is_platform_admin' => true,
            ])->save();

            $this->chain();
            $this->independentShop();
            $this->call(CatalogueSeeder::class);
            $this->call(StockSeeder::class);
        });
    }

    private function chain(): void
    {
        $account = Account::query()->create([
            'name' => 'SK Group',
            'contact_name' => 'Sivakumar',
            'contact_phone' => '9840012345',
        ]);

        $main = $this->store($account, [
            'login_code' => 'SKS1',
            'invoice_prefix' => 'SK1',
            'name' => 'SK Supermarket',
            'name_ta' => 'எஸ்.கே. சூப்பர் மார்க்கெட்',
            'address' => '12 Gandhi Road, T. Nagar',
            'city' => 'Chennai',
            'pincode' => '600017',
            'gstin' => '33ABCDE1234F1Z7',
        ]);

        $fresh = $this->store($account, [
            'login_code' => 'SKF2',
            'invoice_prefix' => 'SK2',
            'name' => 'SK Fresh, Anna Nagar',
            'name_ta' => 'எஸ்.கே. ஃப்ரெஷ், அண்ணா நகர்',
            'address' => '4th Avenue, Anna Nagar',
            'city' => 'Chennai',
            'pincode' => '600040',
        ]);

        User::query()->create([
            'account_id' => $account->id,
            'name' => 'Sivakumar',
            'role' => User::ROLE_OWNER,
            'email' => 'owner@sk.test',
            'phone' => '9840012345',
            'password' => 'password',
        ]);

        $this->staff($account, $main, 'Ravi', 'ravi', User::ROLE_MANAGER, password: 'password');
        $this->staff($account, $main, 'Kumar', 'kumar', User::ROLE_CASHIER, passcode: 'K7P4');
        $this->staff($account, $fresh, 'Meena', 'meena', User::ROLE_MANAGER, password: 'password');
        $this->staff($account, $fresh, 'Selvi', 'selvi', User::ROLE_CASHIER, passcode: 'S3L5');
    }

    private function independentShop(): void
    {
        $account = Account::query()->create([
            'name' => 'Murugan Stores',
            'contact_name' => 'Murugan',
            'contact_phone' => '9443098765',
        ]);

        $store = $this->store($account, [
            'login_code' => 'MUR1',
            'invoice_prefix' => 'MS',
            'name' => 'Murugan Stores',
            'name_ta' => 'முருகன் ஸ்டோர்ஸ்',
            'address' => '22 Main Bazaar',
            'city' => 'Madurai',
            'pincode' => '625001',
        ]);

        User::query()->create([
            'account_id' => $account->id,
            'name' => 'Murugan',
            'role' => User::ROLE_OWNER,
            'email' => 'owner@murugan.test',
            'password' => 'password',
        ]);

        $this->staff($account, $store, 'Anbu', 'anbu', User::ROLE_CASHIER, passcode: 'A9B2');
    }

    /** @param array<string, string> $attributes */
    private function store(Account $account, array $attributes): Store
    {
        $store = Store::query()->create([
            'account_id' => $account->id,
            'state' => 'Tamil Nadu',
            'state_code' => '33',
            ...$attributes,
        ]);

        Licence::query()->create([
            'account_id' => $account->id,
            'store_id' => $store->id,
            'plan' => 'standard',
            'starts_on' => now()->toDateString(),
            'expires_on' => now()->addDays(30)->toDateString(),
            'max_devices' => 2,
        ]);

        return $store;
    }

    private function staff(Account $account, Store $store, string $name, string $username, string $role, ?string $password = null, ?string $passcode = null): User
    {
        $user = User::query()->create([
            'account_id' => $account->id,
            'name' => $name,
            'role' => $role,
            'username' => $username,
            'password' => $password,
            'passcode' => $passcode,
        ]);

        $user->stores()->attach($store->id, ['account_id' => $account->id]);

        return $user;
    }
}
