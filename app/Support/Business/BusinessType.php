<?php

namespace App\Support\Business;

use App\Models\Account;
use App\Models\SystemUnit;
use App\Models\Unit;
use App\Support\Catalogue\AccountDefaults;

/**
 * "What kind of business is this?" One answer per account switches on what that trade needs and keeps
 * the rest out of sight, so a grocery shop sees what it always saw and a salon doesn't see wastage.
 *
 * Features only decide what is shown (menus, form fields); they never block a page or change a bill.
 *  - stock:      stock pages (balance, movements, counts, reorder, wastage, transfers)
 *  - scale:      weighing-scale labels (bill settings, scale code on products)
 *  - processing: processing / yield (cleaning, cutting, repacking)
 *  - documents:  office invoices, quotations, sales orders and delivery challans (Phase 12C)
 *  - batches:    batch and expiry on products, purchases and stock (Phase 12E); new products track
 *                batches by default. Batches kept on a product are kept whatever the type.
 *  - drugs:      medicine rules (Phase 12G): drug licence numbers on the store, customers and suppliers.
 *
 * An account that hasn't answered works as a grocery shop: that is what Kallaa was built for.
 */
final class BusinessType
{
    public const DEFAULT = 'grocery';

    /**
     * @var array<string, array{label: string, hint: string, item_type: string, features: list<string>, units: list<string>}>
     */
    public const TYPES = [
        'grocery' => [
            'label' => 'Grocery / supermarket',
            'hint' => 'Groceries, vegetables, fruit, loose items sold by weight.',
            'item_type' => 'goods',
            'features' => ['stock', 'scale', 'processing'],
            'units' => ['PCS', 'KG', 'G', 'LTR', 'ML', 'PKT'],
        ],
        'retail' => [
            'label' => 'Other shop',
            'hint' => 'Garments, electronics, hardware, stationery, footwear and other shops.',
            'item_type' => 'goods',
            'features' => ['stock', 'documents'],
            'units' => ['PCS', 'NOS', 'BOX', 'PKT', 'MTR'],
        ],
        'wholesale' => [
            'label' => 'Wholesale / distributor',
            'hint' => 'Selling in bulk to shops and businesses.',
            'item_type' => 'goods',
            'features' => ['stock', 'processing', 'documents'],
            'units' => ['PCS', 'BOX', 'BAG', 'KG', 'PKT', 'DZ'],
        ],
        'medical' => [
            'label' => 'Medical store',
            'hint' => 'Medicines, strips, bottles and health products.',
            'item_type' => 'goods',
            'features' => ['stock', 'batches', 'drugs'],
            'units' => ['PCS', 'STRIP', 'BTL', 'BOX'],
        ],
        'medical_wholesale' => [
            'label' => 'Medicine wholesale / distributor',
            'hint' => 'Selling medicines in bulk to medical stores, hospitals and doctors.',
            'item_type' => 'goods',
            'features' => ['stock', 'documents', 'batches', 'drugs'],
            'units' => ['PCS', 'STRIP', 'BTL', 'BOX'],
        ],
        'services' => [
            'label' => 'Services',
            'hint' => 'Salon, repairs, clinic, tuition, consultant: you sell work, not goods.',
            'item_type' => 'service',
            'features' => ['documents'],
            'units' => ['NOS', 'HRS', 'VISIT', 'JOB', 'SESSION'],
        ],
        'mixed' => [
            'label' => 'Goods and services',
            'hint' => 'Both, like a repair shop that also sells parts.',
            'item_type' => 'goods',
            'features' => ['stock', 'documents'],
            'units' => ['PCS', 'NOS', 'HRS', 'JOB'],
        ],
    ];

    public static function of(?Account $account): string
    {
        $type = $account?->business_type;

        return $type !== null && isset(self::TYPES[$type]) ? $type : self::DEFAULT;
    }

    public static function has(?Account $account, string $feature): bool
    {
        return in_array($feature, self::TYPES[self::of($account)]['features'], true);
    }

    /** "goods" or "service": what a new product starts as. */
    public static function defaultItemType(?Account $account): string
    {
        return self::TYPES[self::of($account)]['item_type'];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::TYPES);
    }

    /**
     * For the frontend: the account's type, whether it was chosen, and its features.
     *
     * @return array{type: string, chosen: bool, features: list<string>, itemType: string}
     */
    public static function present(?Account $account): array
    {
        $type = self::of($account);

        return [
            'type' => $type,
            'chosen' => $account?->business_type !== null,
            'features' => self::TYPES[$type]['features'],
            'itemType' => self::TYPES[$type]['item_type'],
        ];
    }

    /**
     * Choices for a form, labels translated.
     *
     * @return list<array{value: string, label: string, hint: string}>
     */
    public static function options(): array
    {
        $out = [];
        foreach (self::TYPES as $key => $type) {
            $out[] = ['value' => $key, 'label' => __($type['label']), 'hint' => __($type['hint'])];
        }

        return $out;
    }

    /**
     * Save the answer and switch on the units that trade uses. Units are only ever added, never
     * taken away, so changing your mind loses nothing. A unit code the shop already made itself
     * is left alone.
     */
    public static function apply(Account $account, string $type, AccountDefaults $defaults): void
    {
        $account->forceFill(['business_type' => $type])->save();

        $systems = SystemUnit::query()->whereIn('code', self::TYPES[$type]['units'])->orderBy('sort')->get();
        foreach ($systems as $system) {
            $taken = Unit::query()->where('account_id', $account->id)
                ->where(fn ($q) => $q->where('system_unit_id', $system->id)->orWhere('code', $system->code))
                ->first();
            if ($taken === null) {
                $defaults->enableSystemUnit($account->id, $system);
            } elseif ($taken->system_unit_id === $system->id && ! $taken->is_active) {
                $taken->forceFill(['is_active' => true])->save();
            }
        }
    }
}
