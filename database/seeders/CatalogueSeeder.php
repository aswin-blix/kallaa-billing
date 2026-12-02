<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Store;
use App\Models\StoreProduct;
use App\Models\Supplier;
use App\Models\Unit;
use App\Support\Catalogue\AccountDefaults;
use Illuminate\Database\Seeder;

/**
 * Demo masters: default units / payment methods / expense categories for every
 * account, plus a small grocery catalogue for SK Group (the five products seen
 * in HSBill, and a few more). Run inside DatabaseSeeder's system context.
 */
class CatalogueSeeder extends Seeder
{
    public function run(AccountDefaults $defaults): void
    {
        foreach (Account::query()->get() as $account) {
            $defaults->apply($account->id);
        }

        $sk = Account::query()->where('name', 'SK Group')->firstOrFail();
        $this->skCatalogue($sk);
        $this->parties($sk);

        $murugan = Account::query()->where('name', 'Murugan Stores')->firstOrFail();
        $this->muruganCatalogue($murugan);
    }

    private function skCatalogue(Account $account): void
    {
        $id = $account->id;
        $staples = Category::query()->create(['account_id' => $id, 'name' => 'Staples & Grains', 'name_ta' => 'மளிகை & தானியங்கள்', 'sort' => 1]);
        $pulses = Category::query()->create(['account_id' => $id, 'parent_id' => $staples->id, 'name' => 'Pulses', 'name_ta' => 'பருப்பு வகைகள்', 'sort' => 2]);
        $spices = Category::query()->create(['account_id' => $id, 'name' => 'Masala & Spices', 'name_ta' => 'மசாலா', 'sort' => 3]);
        $dairy = Category::query()->create(['account_id' => $id, 'name' => 'Dairy', 'name_ta' => 'பால் பொருட்கள்', 'sort' => 4]);
        $oils = Category::query()->create(['account_id' => $id, 'name' => 'Oils', 'name_ta' => 'எண்ணெய்', 'sort' => 5]);

        $arokya = Brand::query()->create(['account_id' => $id, 'name' => 'Arokya']);
        $aachi = Brand::query()->create(['account_id' => $id, 'name' => 'Aachi']);
        $sunland = Brand::query()->create(['account_id' => $id, 'name' => 'Sunland']);

        $unit = fn (string $code) => Unit::query()->where('account_id', $id)->where('code', $code)->value('id');

        $products = [
            ['P-0001', 'TURMERIC POWDER', 'மஞ்சள் தூள்', $spices, null, 'KG', 300, 350, null, 5, '09103030', null, true],
            ['P-0002', 'MUTTON MASALA 100G', 'மட்டன் மசாலா 100 கி', $spices, $aachi, 'PKT', 35, 40, 45, 5, '09109100', '8901234500021', true],
            ['P-0003', 'AROKYA MILK 500ML', 'ஆரோக்யா பால் 500 மி.லி', $dairy, $arokya, 'PKT', 23, 24, 24, 0, '04012000', '8901234500038', true],
            ['P-0004', 'SUNLAND REFINED OIL 1L', 'சன்லேண்ட் எண்ணெய் 1 லி', $oils, $sunland, 'PCS', 180, 195, 210, 5, '15121910', '8901234500045', true],
            ['P-0005', 'URUTTU ULUNTHU', 'உருட்டு உளுந்து', $pulses, null, 'KG', 180, 200, null, 0, '07133100', null, false],
            ['P-0006', 'TOOR DAL', 'துவரம் பருப்பு', $pulses, null, 'KG', 140, 160, null, 0, '07136000', null, false],
            ['P-0007', 'PONNI RICE', 'பொன்னி அரிசி', $staples, null, 'KG', 52, 60, null, 0, '10063020', null, true],
            ['P-0008', 'CURD 500G', 'தயிர் 500 கி', $dairy, $arokya, 'PKT', 28, 32, 32, 0, '04039010', '8901234500052', false],
        ];

        foreach ($products as [$code, $name, $nameTa, $category, $brand, $unitCode, $buy, $sell, $mrp, $gst, $hsn, $barcode, $highlight]) {
            Product::query()->create([
                'account_id' => $id,
                'code' => $code,
                'name' => $name,
                'name_ta' => $nameTa,
                'category_id' => $category->id,
                'brand_id' => $brand?->id,
                'unit_id' => $unit($unitCode),
                'purchase_price' => $buy,
                'selling_price' => $sell,
                'mrp' => $mrp,
                'gst_rate' => $gst,
                'hsn' => $hsn,
                'barcode' => $barcode,
                // Loose items get a weighing-scale code: P-0001 → 00001.
                'scale_code' => $unitCode === 'KG' ? str_pad(substr($code, 2), 5, '0', STR_PAD_LEFT) : null,
                'min_stock' => $unitCode === 'KG' ? 5 : 10,
                'is_highlighted' => $highlight,
            ]);
        }

        // SK Fresh sells the oil a little dearer than the main store.
        $fresh = Store::query()->where('login_code', 'SKF2')->firstOrFail();
        StoreProduct::query()->create([
            'account_id' => $id,
            'store_id' => $fresh->id,
            'product_id' => Product::query()->where('account_id', $id)->where('code', 'P-0004')->value('id'),
            'selling_price' => 199,
        ]);
    }

    private function parties(Account $account): void
    {
        Customer::query()->create(['account_id' => $account->id, 'name' => 'Walk-in Customer', 'code' => 'C-0000']);
        Customer::query()->create(['account_id' => $account->id, 'name' => 'Lakshmi Mess', 'phone' => '9841123456', 'address' => '8 Usman Road, T. Nagar', 'city' => 'Chennai', 'pincode' => '600017', 'gstin' => '33AAGCB7383J1ZF', 'state_code' => '33', 'credit_limit' => 5000, 'opening_balance' => 1200]);
        Customer::query()->create(['account_id' => $account->id, 'name' => 'Ramesh Kumar', 'phone' => '9940012345', 'city' => 'Chennai']);
        Supplier::query()->create(['account_id' => $account->id, 'name' => 'Sri Murugan Traders', 'phone' => '9884012345', 'city' => 'Chennai', 'gstin' => '33AAAFS1234K1ZI', 'state_code' => '33', 'opening_balance' => 8500]);
        Supplier::query()->create(['account_id' => $account->id, 'name' => 'Arokya Distributors', 'phone' => '9790012345', 'city' => 'Chennai', 'state_code' => '33']);
    }

    private function muruganCatalogue(Account $account): void
    {
        $id = $account->id;
        $grocery = Category::query()->create(['account_id' => $id, 'name' => 'Grocery', 'name_ta' => 'மளிகை']);
        $kg = Unit::query()->where('account_id', $id)->where('code', 'KG')->value('id');

        Product::query()->create(['account_id' => $id, 'name' => 'SUGAR', 'name_ta' => 'சர்க்கரை', 'category_id' => $grocery->id, 'unit_id' => $kg, 'purchase_price' => 42, 'selling_price' => 46, 'is_highlighted' => true]);
        Product::query()->create(['account_id' => $id, 'name' => 'TOOR DAL', 'name_ta' => 'துவரம் பருப்பு', 'category_id' => $grocery->id, 'unit_id' => $kg, 'purchase_price' => 138, 'selling_price' => 155]);
        Customer::query()->create(['account_id' => $id, 'name' => 'Walk-in Customer', 'code' => 'C-0000']);
    }
}
