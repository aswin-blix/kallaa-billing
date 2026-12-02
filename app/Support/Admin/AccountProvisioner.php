<?php

namespace App\Support\Admin;

use App\Models\Account;
use App\Models\Licence;
use App\Models\Store;
use App\Models\User;
use App\Support\Business\BusinessType;
use App\Support\Catalogue\AccountDefaults;
use Illuminate\Support\Facades\DB;

/**
 * Sets up a new customer: account, first store with its licence, the owner login and the
 * default units / payment methods / expense categories. Runs inside the admin area (system context).
 */
class AccountProvisioner
{
    public function __construct(
        private readonly AccountDefaults $defaults,
        private readonly Audit $audit,
    ) {}

    /**
     * @param  array{name: string, contact_name?: string|null, contact_email?: string|null, contact_phone?: string|null}  $account
     * @param  array<string, mixed>  $store  store fields (see Store fillable) incl. login_code and invoice_prefix
     * @param  array{name: string, email: string, phone?: string|null, password: string}  $owner
     * @param  array{plan: string, months: int, max_devices: int}  $licence
     */
    public function create(array $account, array $store, array $owner, array $licence): Account
    {
        return DB::transaction(function () use ($account, $store, $owner, $licence): Account {
            $model = Account::query()->create([...$account, 'status' => 'active']);
            $this->defaults->apply($model->id);
            if ($model->business_type !== null) {
                BusinessType::apply($model, $model->business_type, $this->defaults);
            }

            $firstStore = $this->addStore($model, $store, $licence, audit: false);

            User::query()->create([
                'account_id' => $model->id,
                'name' => $owner['name'],
                'role' => User::ROLE_OWNER,
                'email' => mb_strtolower($owner['email']),
                'phone' => $owner['phone'] ?? null,
                'password' => $owner['password'],
                'is_active' => true,
            ]);

            $this->audit->record('account.created', "Account {$model->name} created with store {$firstStore->name}", $model->id, $firstStore->id, [
                'owner_email' => mb_strtolower($owner['email']),
                'licence_months' => $licence['months'],
                'max_devices' => $licence['max_devices'],
            ]);

            return $model;
        });
    }

    /**
     * @param  array<string, mixed>  $store
     * @param  array{plan: string, months: int, max_devices: int}  $licence
     */
    public function addStore(Account $account, array $store, array $licence, bool $audit = true): Store
    {
        return DB::transaction(function () use ($account, $store, $licence, $audit): Store {
            $model = Store::query()->create([
                ...$store,
                'account_id' => $account->id,
                'login_code' => strtoupper((string) $store['login_code']),
                'invoice_prefix' => strtoupper((string) $store['invoice_prefix']),
            ]);

            Licence::query()->create([
                'account_id' => $account->id,
                'store_id' => $model->id,
                'plan' => $licence['plan'],
                'starts_on' => now()->toDateString(),
                'expires_on' => now()->addMonthsNoOverflow($licence['months'])->toDateString(),
                'max_devices' => $licence['max_devices'],
                'status' => 'active',
            ]);

            if ($audit) {
                $this->audit->record('store.created', "Store {$model->name} added to {$account->name}", $account->id, $model->id, [
                    'licence_months' => $licence['months'],
                    'max_devices' => $licence['max_devices'],
                ]);
            }

            return $model;
        });
    }
}
