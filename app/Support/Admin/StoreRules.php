<?php

namespace App\Support\Admin;

use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Validation for store and licence fields in the admin area. */
class StoreRules
{
    public const PLANS = ['standard', 'basic', 'premium'];

    public const MONTHS = [1, 3, 6, 12, 24];

    /**
     * @return array<string, mixed>
     */
    public static function store(string $prefix, ?string $accountId, ?Store $existing = null): array
    {
        return [
            "{$prefix}name" => ['required', 'string', 'max:120'],
            "{$prefix}name_ta" => ['nullable', 'string', 'max:120'],
            "{$prefix}login_code" => [
                'required', 'string', 'regex:/^[A-Za-z0-9]{3,12}$/',
                Rule::unique('stores', 'login_code')->ignore($existing?->id),
            ],
            "{$prefix}invoice_prefix" => $accountId
                ? ['required', 'string', 'regex:/^[A-Za-z0-9]{1,3}$/', Rule::unique('stores', 'invoice_prefix')->where('account_id', $accountId)->ignore($existing?->id)]
                : ['required', 'string', 'regex:/^[A-Za-z0-9]{1,3}$/'],
            "{$prefix}gstin" => ['nullable', 'string', 'regex:/^[0-9]{2}[A-Za-z0-9]{13}$/'],
            "{$prefix}address" => ['nullable', 'string', 'max:255'],
            "{$prefix}city" => ['nullable', 'string', 'max:80'],
            "{$prefix}state" => ['nullable', 'string', 'max:60'],
            "{$prefix}state_code" => ['nullable', 'string', 'regex:/^[0-9]{2}$/'],
            "{$prefix}pincode" => ['nullable', 'string', 'regex:/^[0-9]{6}$/'],
            "{$prefix}phone" => ['nullable', 'string', 'max:20'],
        ];
    }

    /** @return array<string, mixed> */
    public static function licence(string $prefix = 'licence.'): array
    {
        return [
            "{$prefix}plan" => ['required', Rule::in(self::PLANS)],
            "{$prefix}months" => ['required', 'integer', Rule::in(self::MONTHS)],
            "{$prefix}max_devices" => ['required', 'integer', 'min:1', 'max:50'],
        ];
    }

    /**
     * Messages that read well in the forms.
     *
     * @return array<string, string>
     */
    public static function messages(string $prefix): array
    {
        return [
            "{$prefix}login_code.regex" => __('Use 3 to 12 letters or digits.'),
            "{$prefix}login_code.unique" => __('Another store already uses this login code.'),
            "{$prefix}invoice_prefix.regex" => __('Use 1 to 3 letters or digits.'),
            "{$prefix}invoice_prefix.unique" => __('Another store of this account already uses this prefix.'),
            "{$prefix}gstin.regex" => __('A GSTIN has 15 characters and starts with the state code.'),
        ];
    }

    /** Once a store has numbered documents, its bill prefix can't change (numbers must stay consecutive). */
    public static function prefixLocked(Store $store): bool
    {
        return DB::table('document_sequences')->where('store_id', $store->id)->exists();
    }

    /**
     * Readable field names for messages ("The store name field is required.").
     *
     * @return array<string, string>
     */
    public static function attributes(string $prefix): array
    {
        $names = [
            'name' => 'store name', 'name_ta' => 'Tamil name', 'login_code' => 'store login code',
            'invoice_prefix' => 'bill number prefix', 'gstin' => 'GSTIN', 'address' => 'address', 'city' => 'city',
            'state' => 'state', 'state_code' => 'GST state code', 'pincode' => 'pincode', 'phone' => 'phone',
        ];
        $out = [];
        foreach ($names as $key => $label) {
            $out[$prefix.$key] = __($label);
        }

        return [
            ...$out,
            'licence.plan' => __('plan'),
            'licence.months' => __('licence length'),
            'licence.max_devices' => __('number of counters'),
            'account.name' => __('business name'),
            'account.contact_name' => __('contact person'),
            'account.contact_email' => __('contact email'),
            'account.contact_phone' => __('contact phone'),
            'owner.name' => __('owner name'),
            'owner.email' => __('owner email'),
            'owner.phone' => __('owner mobile'),
            'owner.password' => __('first password'),
        ];
    }
}
