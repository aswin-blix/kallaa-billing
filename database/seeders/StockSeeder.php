<?php

namespace Database\Seeders;

use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Purchases\PurchaseService;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Demo stock for SK Supermarket: opening stock a week ago, one posted purchase
 * (part paid) and one draft, so the stock and purchase screens have data.
 */
class StockSeeder extends Seeder
{
    public function run(TenantContext $context, StockLedger $ledger, PurchaseService $purchases): void
    {
        $store = Store::query()->where('login_code', 'SKS1')->firstOrFail();
        $manager = User::query()->where('account_id', $store->account_id)->where('username', 'ravi')->firstOrFail();

        $context->runAs($store->account_id, [$store->id], $store->id, function () use ($ledger, $purchases, $manager) {
            $products = Product::query()->get()->keyBy('code');

            DB::transaction(function () use ($ledger, $products, $manager) {
                $opening = ['P-0001' => 4.5, 'P-0002' => 24, 'P-0003' => 6, 'P-0004' => 18, 'P-0005' => 12, 'P-0006' => 3, 'P-0007' => 75];
                foreach ($opening as $code => $qty) {
                    $product = $products[$code];
                    $ledger->move($product, [
                        'type' => 'opening',
                        'qty' => (string) $qty,
                        'unit_cost' => $product->purchase_price,
                        'source_type' => 'opening',
                        'note' => 'Opening stock',
                        'created_by' => $manager->id,
                        'moved_at' => now()->subDays(7)->startOfDay(),
                    ]);
                }
            });

            $supplier = Supplier::query()->where('name', 'Sri Murugan Traders')->firstOrFail();
            $cash = PaymentMethod::query()->where('kind', 'cash')->value('id');

            $posted = $purchases->saveDraft(null, [
                'supplier_id' => $supplier->id,
                'supplier_invoice_no' => 'SMT/2627/0412',
                'supplier_invoice_date' => now()->subDays(2)->toDateString(),
                'purchase_date' => now()->subDays(2)->toDateString(),
                'prices_include_tax' => false,
                'other_charges' => 120,
                'items' => [
                    ['product_id' => $products['P-0004']->id, 'qty' => 24, 'free_qty' => 1, 'rate' => 176, 'discount_pct' => 2, 'gst_rate' => '5', 'batch_no' => 'SL2611', 'expiry_date' => now()->addMonths(9)->toDateString()],
                    ['product_id' => $products['P-0007']->id, 'qty' => 50, 'rate' => 54, 'gst_rate' => '0'],
                    ['product_id' => $products['P-0002']->id, 'qty' => 48, 'rate' => 34, 'gst_rate' => '5', 'mrp' => 45],
                ],
            ], $manager->id);
            $purchases->post($posted, $manager->id, ['amount' => 5000, 'payment_method_id' => $cash]);

            $purchases->saveDraft(null, [
                'supplier_id' => Supplier::query()->where('name', 'Arokya Distributors')->value('id'),
                'supplier_invoice_no' => 'AD-7781',
                'purchase_date' => now()->toDateString(),
                'prices_include_tax' => true,
                'items' => [
                    ['product_id' => $products['P-0003']->id, 'qty' => 40, 'rate' => 22.5, 'gst_rate' => '0'],
                ],
            ], $manager->id);
        });
    }
}
