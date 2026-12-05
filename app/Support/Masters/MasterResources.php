<?php

namespace App\Support\Masters;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\PriceList;
use App\Models\Supplier;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * Definitions for the simple master lists that share one screen:
 * fields (for the form), columns (for the list) and validation rules.
 *
 * Field types: text, textarea, number, money, checkbox, select (options: list of [value, label]).
 * A field with a 'feature' is shown only to kinds of business that have it (BusinessType).
 */
class MasterResources
{
    public function __construct(private readonly TenantContext $context) {}

    /** @return list<string> */
    public static function keys(): array
    {
        return ['categories', 'brands', 'units', 'customers', 'suppliers', 'payment-methods', 'expense-categories'];
    }

    /**
     * @return array{
     *     model: class-string<Model>, title: string, singular: string, description: string,
     *     searchable: array<int, string>, order: array<int, string>, codeKind: string|null,
     *     columns: array<int, array<string, string>>,
     *     fields: array<int, array<string, mixed>>
     * }
     */
    public function get(string $key): array
    {
        return match ($key) {
            'categories' => [
                'model' => Category::class,
                'title' => 'Categories',
                'singular' => 'Category',
                'description' => 'Group products so they are easy to find and report on.',
                'searchable' => ['name', 'name_ta', 'code'],
                'order' => ['sort', 'name'],
                'codeKind' => 'category',
                'columns' => [
                    ['key' => 'name', 'label' => 'Name', 'type' => 'name'],
                    ['key' => 'code', 'label' => 'Code'],
                    ['key' => 'parent_name', 'label' => 'Inside'],
                    ['key' => 'is_active', 'label' => 'Active', 'type' => 'boolean'],
                ],
                'fields' => [
                    ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
                    ['key' => 'name_ta', 'label' => 'Name in Tamil', 'type' => 'text', 'lang' => 'ta'],
                    ['key' => 'parent_id', 'label' => 'Inside category', 'type' => 'select', 'options' => $this->categoryOptions(), 'placeholder' => 'None (top level)'],
                    ['key' => 'code', 'label' => 'Code', 'type' => 'text', 'hint' => 'Leave empty to number it automatically.'],
                    ['key' => 'description', 'label' => 'Description', 'type' => 'textarea'],
                    ['key' => 'sort', 'label' => 'Sort order', 'type' => 'number', 'default' => 0],
                    ['key' => 'is_active', 'label' => 'Active', 'type' => 'checkbox', 'default' => true],
                ],
            ],
            'brands' => [
                'model' => Brand::class,
                'title' => 'Brands',
                'singular' => 'Brand',
                'description' => 'Brands make product search and reports clearer.',
                'searchable' => ['name', 'code'],
                'order' => ['sort', 'name'],
                'codeKind' => 'brand',
                'columns' => [
                    ['key' => 'name', 'label' => 'Name', 'type' => 'name'],
                    ['key' => 'code', 'label' => 'Code'],
                    ['key' => 'is_active', 'label' => 'Active', 'type' => 'boolean'],
                ],
                'fields' => [
                    ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
                    ['key' => 'code', 'label' => 'Code', 'type' => 'text', 'hint' => 'Leave empty to number it automatically.'],
                    ['key' => 'sort', 'label' => 'Sort order', 'type' => 'number', 'default' => 0],
                    ['key' => 'is_active', 'label' => 'Active', 'type' => 'checkbox', 'default' => true],
                ],
            ],
            'units' => [
                'model' => Unit::class,
                'title' => 'Units',
                'singular' => 'Unit',
                'description' => 'Units this shop sells in. Switch on ready-made ones or add your own.',
                'searchable' => ['name', 'short_name', 'code'],
                'order' => ['name'],
                'codeKind' => null,
                'columns' => [
                    ['key' => 'name', 'label' => 'Name', 'type' => 'name'],
                    ['key' => 'short_name', 'label' => 'Short name'],
                    ['key' => 'decimals', 'label' => 'Decimals'],
                    ['key' => 'scope', 'label' => 'Type'],
                    ['key' => 'is_active', 'label' => 'Active', 'type' => 'boolean'],
                ],
                'fields' => [
                    ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'placeholder' => 'Kilogram'],
                    ['key' => 'name_ta', 'label' => 'Name in Tamil', 'type' => 'text', 'lang' => 'ta'],
                    ['key' => 'short_name', 'label' => 'Short name', 'type' => 'text', 'required' => true, 'placeholder' => 'kg'],
                    ['key' => 'code', 'label' => 'Code', 'type' => 'text', 'required' => true, 'placeholder' => 'KG'],
                    ['key' => 'decimals', 'label' => 'Decimal places', 'type' => 'select', 'default' => '0', 'options' => [['0', '0 (whole numbers, e.g. pieces)'], ['1', '1'], ['2', '2'], ['3', '3 (e.g. 1.250 kg)']]],
                    ['key' => 'is_active', 'label' => 'Active', 'type' => 'checkbox', 'default' => true],
                ],
            ],
            'customers' => $this->party(Customer::class, 'Customers', 'Customer', 'customer', 'People and businesses you sell to, including credit customers.'),
            'suppliers' => $this->party(Supplier::class, 'Suppliers', 'Supplier', 'supplier', 'Businesses you buy stock from.'),
            'payment-methods' => [
                'model' => PaymentMethod::class,
                'title' => 'Payment methods',
                'singular' => 'Payment method',
                'description' => 'Ways customers pay you and you pay suppliers.',
                'searchable' => ['name'],
                'order' => ['sort', 'name'],
                'codeKind' => null,
                'columns' => [
                    ['key' => 'name', 'label' => 'Name', 'type' => 'name'],
                    ['key' => 'kind', 'label' => 'Type', 'type' => 'label'],
                    ['key' => 'is_active', 'label' => 'Active', 'type' => 'boolean'],
                ],
                'fields' => [
                    ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'placeholder' => 'Google Pay'],
                    ['key' => 'kind', 'label' => 'Type', 'type' => 'select', 'required' => true, 'default' => 'upi', 'options' => [['cash', 'Cash'], ['upi', 'UPI'], ['card', 'Card'], ['bank', 'Bank transfer'], ['wallet', 'Wallet'], ['other', 'Other']]],
                    ['key' => 'sort', 'label' => 'Sort order', 'type' => 'number', 'default' => 0],
                    ['key' => 'is_active', 'label' => 'Active', 'type' => 'checkbox', 'default' => true],
                ],
            ],
            'expense-categories' => [
                'model' => ExpenseCategory::class,
                'title' => 'Expense categories',
                'singular' => 'Expense category',
                'description' => 'Kinds of spending, like rent or electricity.',
                'searchable' => ['name'],
                'order' => ['name'],
                'codeKind' => null,
                'columns' => [
                    ['key' => 'name', 'label' => 'Name', 'type' => 'name'],
                    ['key' => 'is_active', 'label' => 'Active', 'type' => 'boolean'],
                ],
                'fields' => [
                    ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
                    ['key' => 'is_active', 'label' => 'Active', 'type' => 'checkbox', 'default' => true],
                ],
            ],
            default => abort(404),
        };
    }

    /**
     * Validation rules for one resource.
     *
     * @return array<string, mixed>
     */
    public function rules(string $key, ?Model $existing = null): array
    {
        $accountId = $this->context->requireAccountId();
        $table = (new ($this->get($key)['model']))->getTable();
        $unique = fn (string $column) => Rule::unique($table, $column)
            ->where('account_id', $accountId)
            ->ignore($existing?->getKey(), $existing?->getKeyName() ?? 'id');

        return match ($key) {
            'categories' => [
                'name' => ['required', 'string', 'max:80'],
                'name_ta' => ['nullable', 'string', 'max:80'],
                'parent_id' => ['nullable', 'uuid', Rule::exists('categories', 'id')->where('account_id', $accountId),
                    Rule::notIn(array_filter([$existing?->getKey()]))],
                'code' => ['nullable', 'string', 'max:20', $unique('code')],
                'description' => ['nullable', 'string', 'max:255'],
                'sort' => ['nullable', 'integer', 'min:0', 'max:9999'],
                'is_active' => ['boolean'],
            ],
            'brands' => [
                'name' => ['required', 'string', 'max:80'],
                'code' => ['nullable', 'string', 'max:20', $unique('code')],
                'sort' => ['nullable', 'integer', 'min:0', 'max:9999'],
                'is_active' => ['boolean'],
            ],
            'units' => [
                'name' => ['required', 'string', 'max:40'],
                'name_ta' => ['nullable', 'string', 'max:40'],
                'short_name' => ['required', 'string', 'max:12'],
                'code' => ['required', 'string', 'max:12', 'regex:/^[A-Za-z0-9_-]+$/', $unique('code')],
                'decimals' => ['required', 'integer', 'between:0,3'],
                'is_active' => ['boolean'],
            ],
            'customers', 'suppliers' => [
                'name' => ['required', 'string', 'max:120'],
                'code' => ['nullable', 'string', 'max:20', $unique('code')],
                'phone' => ['nullable', 'string', 'regex:/^[0-9+\- ]{6,15}$/'],
                'email' => ['nullable', 'email', 'max:255'],
                'address' => ['nullable', 'string', 'max:255'],
                'city' => ['nullable', 'string', 'max:60'],
                'state' => ['nullable', 'string', 'max:60'],
                'pincode' => ['nullable', 'digits:6'],
                'gstin' => ['nullable', 'string', 'size:15', 'regex:/^[0-9]{2}[A-Z0-9]{13}$/i'],
                'drug_licence_no' => ['nullable', 'string', 'max:120'],
                'credit_limit' => [$key === 'customers' ? 'nullable' : 'prohibited', 'numeric', 'min:0', 'max:99999999'],
                'price_list_id' => [$key === 'customers' ? 'nullable' : 'prohibited', 'uuid', Rule::exists('price_lists', 'id')->where('account_id', $accountId)],
                'opening_balance' => ['nullable', 'numeric', 'between:-99999999,99999999'],
                'notes' => ['nullable', 'string', 'max:500'],
                'is_active' => ['boolean'],
            ],
            'payment-methods' => [
                'name' => ['required', 'string', 'max:40', $unique('name')],
                'kind' => ['required', Rule::in(PaymentMethod::KINDS)],
                'sort' => ['nullable', 'integer', 'min:0', 'max:9999'],
                'is_active' => ['boolean'],
            ],
            'expense-categories' => [
                'name' => ['required', 'string', 'max:60', $unique('name')],
                'is_active' => ['boolean'],
            ],
            default => abort(404),
        };
    }

    /**
     * @param  class-string<Model>  $model
     * @return array{
     *     model: class-string<Model>, title: string, singular: string, description: string,
     *     searchable: array<int, string>, order: array<int, string>, codeKind: string|null,
     *     columns: array<int, array<string, string>>,
     *     fields: array<int, array<string, mixed>>
     * }
     */
    private function party(string $model, string $title, string $singular, string $codeKind, string $description): array
    {
        $isCustomer = $codeKind === 'customer';

        return [
            'model' => $model,
            'title' => $title,
            'singular' => $singular,
            'description' => $description,
            'searchable' => ['name', 'code', 'phone', 'city', 'gstin'],
            'order' => ['name'],
            'codeKind' => $codeKind,
            'columns' => array_values(array_filter([
                ['key' => 'name', 'label' => 'Name', 'type' => 'name'],
                ['key' => 'code', 'label' => 'Code'],
                ['key' => 'phone', 'label' => 'Phone'],
                ['key' => 'city', 'label' => 'City'],
                $isCustomer ? ['key' => 'credit_limit', 'label' => 'Credit limit', 'type' => 'money'] : null,
                $isCustomer ? ['key' => 'price_list_name', 'label' => 'Price list'] : null,
                ['key' => 'opening_balance', 'label' => $isCustomer ? 'Opening due' : 'Opening payable', 'type' => 'money'],
                ['key' => 'is_active', 'label' => 'Active', 'type' => 'boolean'],
            ])),
            'fields' => array_values(array_filter([
                ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'wide' => true],
                ['key' => 'phone', 'label' => 'Mobile', 'type' => 'text', 'inputmode' => 'tel'],
                ['key' => 'code', 'label' => 'Code', 'type' => 'text', 'hint' => 'Leave empty to number it automatically.'],
                ['key' => 'email', 'label' => 'Email', 'type' => 'text', 'inputmode' => 'email'],
                ['key' => 'gstin', 'label' => 'GSTIN', 'type' => 'text', 'placeholder' => '33ABCDE1234F1Z5', 'upper' => true],
                ['key' => 'drug_licence_no', 'label' => 'Drug licence no.', 'type' => 'text', 'feature' => 'drugs', 'hint' => $isCustomer ? 'For medical stores, hospitals and doctors you sell to. Printed on their bills.' : 'Kept with your purchase records.'],
                ['key' => 'address', 'label' => 'Address', 'type' => 'text', 'wide' => true],
                ['key' => 'city', 'label' => 'City', 'type' => 'text'],
                ['key' => 'pincode', 'label' => 'PIN code', 'type' => 'text', 'inputmode' => 'numeric'],
                ['key' => 'state', 'label' => 'State', 'type' => 'text', 'default' => 'Tamil Nadu'],
                $isCustomer ? ['key' => 'credit_limit', 'label' => 'Credit limit', 'type' => 'money', 'default' => '0', 'hint' => '0 means this customer must pay in full.'] : null,
                $isCustomer ? ['key' => 'price_list_id', 'label' => 'Price list', 'type' => 'select', 'options' => $this->priceListOptions(), 'placeholder' => 'Normal prices', 'hint' => 'Wholesale or dealer rates. Bills for this customer use them by themselves.'] : null,
                ['key' => 'opening_balance', 'label' => $isCustomer ? 'Opening due (they owe you)' : 'Opening payable (you owe them)', 'type' => 'money', 'default' => '0'],
                ['key' => 'notes', 'label' => 'Notes', 'type' => 'textarea', 'wide' => true],
                ['key' => 'is_active', 'label' => 'Active', 'type' => 'checkbox', 'default' => true],
            ])),
        ];
    }

    /** @return array<int, array{0: string, 1: string}> */
    private function priceListOptions(): array
    {
        return PriceList::query()->orderByDesc('is_active')->orderBy('name')->get(['id', 'name', 'is_active'])
            ->map(fn (PriceList $l) => [$l->id, $l->is_active ? $l->name : $l->name.' ('.__('switched off').')'])->values()->all();
    }

    /** @return array<int, array{0: string, 1: string}> */
    private function categoryOptions(): array
    {
        return Category::query()->orderBy('sort')->orderBy('name')->get(['id', 'name'])
            ->map(fn (Category $c) => [$c->id, $c->name])->values()->all();
    }
}
