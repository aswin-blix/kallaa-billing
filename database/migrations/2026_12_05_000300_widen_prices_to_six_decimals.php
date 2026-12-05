<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 12G step 5 (a): prices are kept to 6 decimals (App\Support\Money\Price).
 *
 * A medical store buys a strip of 15 tablets for ₹50 and sells single tablets. Stock is kept in tablets,
 * so every price is per tablet: 50 / 15 = 3.333333. At 2 decimals that became 3.33 and 15 loose tablets
 * came to ₹49.95; rounded up to 3.34 they came to ₹50.10, above the printed MRP (an offence under the
 * Legal Metrology rules). At 6 decimals 15 × 3.333333 = 49.999995, which the bill rounds to ₹50.00.
 *
 * Only prices change: a rate, an MRP, a selling or purchase price, a price-list rate and the price
 * history. Amounts (line totals, tax, bill totals) stay at 2 decimals; costs stay at 4.
 * numeric(16,6) keeps the same largest value as the old (12,2).
 */
return new class extends Migration
{
    /** @var array<string, list<string>> */
    private const COLUMNS = [
        'products' => ['purchase_price', 'selling_price', 'mrp'],
        'store_products' => ['selling_price', 'mrp'],
        'price_list_items' => ['price'],
        'price_changes' => ['old_value', 'new_value'],
        'purchase_items' => ['rate', 'mrp', 'selling_price'],
        'sale_items' => ['rate', 'mrp'],
        'sale_document_items' => ['rate', 'mrp'],
        'sale_return_items' => ['rate'],
        'stock_batches' => ['mrp'],
        'stock_transfer_batches' => ['mrp'],
    ];

    public function up(): void
    {
        $this->retype('numeric(16,6)');
    }

    public function down(): void
    {
        $this->retype('numeric(12,2)');
        DB::statement('ALTER TABLE purchase_items ALTER COLUMN rate TYPE numeric(14,4)');
    }

    private function retype(string $type): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $changes = implode(', ', array_map(fn ($c) => "ALTER COLUMN {$c} TYPE {$type}", $columns));
            DB::statement("ALTER TABLE {$table} {$changes}");
        }
    }
};
