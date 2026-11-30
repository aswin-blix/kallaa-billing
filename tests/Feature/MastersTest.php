<?php

namespace Tests\Feature;

use App\Http\Controllers\ProductBulkController;
use App\Models\Category;
use App\Models\Customer;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\StoreProduct;
use App\Models\SystemUnit;
use App\Models\Unit;
use App\Models\User;
use App\Support\Catalogue\AccountDefaults;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class MastersTest extends TestCase
{
    use BuildsStores, RefreshDatabase;

    private function managerWithDefaults(): User
    {
        $store = $this->storeWithLicence();
        $this->asSystem(fn () => app(AccountDefaults::class)->apply($store->account_id));

        return $this->staffMember($store, User::ROLE_MANAGER);
    }

    private function unitId(string $accountId, string $code = 'PCS'): string
    {
        return $this->asSystem(fn () => Unit::query()->where('account_id', $accountId)->where('code', $code)->value('id'));
    }

    public function test_every_masters_table_is_isolated_between_accounts(): void
    {
        $mine = $this->managerWithDefaults();
        $theirs = $this->managerWithDefaults();
        Product::factory()->create(['account_id' => $theirs->account_id]);
        Product::factory()->create(['account_id' => $mine->account_id]);

        $context = app(TenantContext::class);
        $context->set($mine->account_id, [], null);

        foreach (['units', 'products', 'payment_methods', 'expense_categories', 'code_sequences'] as $table) {
            $accounts = DB::table($table)->distinct()->pluck('account_id')->all();
            $this->assertSame([$mine->account_id], $accounts, "{$table} leaks rows from another account");
        }
    }

    public function test_product_codes_are_numbered_per_account_and_skip_used_codes(): void
    {
        $a = $this->managerWithDefaults();
        $b = $this->managerWithDefaults();

        $first = Product::factory()->create(['account_id' => $a->account_id, 'code' => '']);
        Product::factory()->create(['account_id' => $a->account_id, 'code' => 'P-0002']);
        $third = Product::factory()->create(['account_id' => $a->account_id, 'code' => '']);
        $other = Product::factory()->create(['account_id' => $b->account_id, 'code' => '']);

        $this->assertSame('P-0001', $first->code);
        $this->assertSame('P-0003', $third->code, 'P-0002 was typed by hand, so it is skipped');
        $this->assertSame('P-0001', $other->code, 'Each account has its own numbering');
    }

    public function test_manager_adds_a_category_and_codes_can_repeat_across_accounts(): void
    {
        $manager = $this->managerWithDefaults();
        $other = $this->managerWithDefaults();
        $this->asSystem(fn () => Category::query()->create(['account_id' => $other->account_id, 'name' => 'Theirs', 'code' => 'CAT-777']));

        $this->actingAs($manager)->post(route('masters.store', 'categories'), ['name' => 'Dairy', 'code' => 'cat-777', 'is_active' => true])
            ->assertSessionHasNoErrors();
        $this->actingAs($manager)->post(route('masters.store', 'categories'), ['name' => 'Again', 'code' => 'CAT-777', 'is_active' => true])
            ->assertSessionHasErrors('code');

        $this->assertSame('CAT-777', $this->asSystem(fn () => Category::query()->where('account_id', $manager->account_id)->value('code')));
    }

    public function test_a_category_cannot_be_put_inside_its_own_child(): void
    {
        $manager = $this->managerWithDefaults();
        [$parent, $child] = $this->asSystem(function () use ($manager) {
            $parent = Category::query()->create(['account_id' => $manager->account_id, 'name' => 'Food']);
            $child = Category::query()->create(['account_id' => $manager->account_id, 'name' => 'Snacks', 'parent_id' => $parent->id]);

            return [$parent, $child];
        });

        $this->actingAs($manager)->put(route('masters.update', ['categories', $parent->id]), ['name' => 'Food', 'parent_id' => $child->id, 'is_active' => true])
            ->assertSessionHasErrors('parent_id');
    }

    public function test_a_unit_in_use_cannot_be_deleted(): void
    {
        $manager = $this->managerWithDefaults();
        $unitId = $this->unitId($manager->account_id);
        Product::factory()->create(['account_id' => $manager->account_id, 'unit_id' => $unitId]);

        $this->actingAs($manager)->delete(route('masters.destroy', ['units', $unitId]))->assertSessionHasErrors('delete');
        $this->assertNotNull($this->asSystem(fn () => Unit::query()->find($unitId)));
    }

    public function test_switching_on_a_ready_made_unit(): void
    {
        $manager = $this->managerWithDefaults();
        $box = SystemUnit::query()->where('code', 'BOX')->firstOrFail();

        $this->actingAs($manager)->post(route('masters.units.enable-system', $box->id))->assertSessionHasNoErrors();

        $this->assertTrue($this->asSystem(fn () => Unit::query()->where('account_id', $manager->account_id)->where('system_unit_id', $box->id)->exists()));
    }

    public function test_customer_gstin_is_uppercased_and_sets_the_state_code(): void
    {
        $manager = $this->managerWithDefaults();

        $this->actingAs($manager)->post(route('masters.store', 'customers'), [
            'name' => 'Lakshmi Mess', 'gstin' => '33abcde1234f1z5', 'credit_limit' => 5000, 'is_active' => true,
        ])->assertSessionHasNoErrors();

        $customer = $this->asSystem(fn () => Customer::query()->where('account_id', $manager->account_id)->firstOrFail());
        $this->assertSame('33ABCDE1234F1Z5', $customer->gstin);
        $this->assertSame('33', $customer->state_code);
        $this->assertSame('C-0001', $customer->code);
    }

    public function test_cashiers_cannot_manage_masters(): void
    {
        $store = $this->storeWithLicence();
        $cashier = $this->staffMember($store, User::ROLE_CASHIER, ['passcode' => 'K7P4']);

        $this->actingAs($cashier)->get(route('products.index'))->assertForbidden();
        $this->actingAs($cashier)->get(route('masters.index', 'customers'))->assertForbidden();
    }

    public function test_manager_creates_a_product_with_an_image(): void
    {
        Storage::fake('public');
        $manager = $this->managerWithDefaults();

        $this->actingAs($manager)->post(route('products.store'), [
            'name' => 'Ponni Rice',
            'unit_id' => $this->unitId($manager->account_id, 'KG'),
            'purchase_price' => 52,
            'selling_price' => 60,
            'mrp' => 62,
            'gst_rate' => '5',
            'hsn' => '10063020',
            'barcode' => '8901234567890',
            'is_active' => true,
            'image' => UploadedFile::fake()->image('rice.jpg', 600, 600),
        ])->assertSessionHasNoErrors();

        $product = $this->asSystem(fn () => Product::query()->where('account_id', $manager->account_id)->firstOrFail());
        $this->assertSame('P-0001', $product->code);
        $this->assertNotNull($product->image_path);
        Storage::disk('public')->assertExists($product->image_path);
    }

    public function test_mrp_below_selling_price_and_duplicate_barcodes_are_rejected(): void
    {
        $manager = $this->managerWithDefaults();
        Product::factory()->create(['account_id' => $manager->account_id, 'barcode' => '8901234567890']);
        $base = ['name' => 'X', 'unit_id' => $this->unitId($manager->account_id), 'purchase_price' => 1, 'gst_rate' => '0'];

        $this->actingAs($manager)->post(route('products.store'), [...$base, 'selling_price' => 50, 'mrp' => 45])->assertSessionHasErrors('mrp');
        $this->actingAs($manager)->post(route('products.store'), [...$base, 'selling_price' => 50, 'barcode' => '8901234567890'])->assertSessionHasErrors('barcode');

        // "0123" on a scale label is the same code as "123".
        Product::factory()->create(['account_id' => $manager->account_id, 'scale_code' => '1230']);
        Product::factory()->create(['account_id' => $manager->account_id, 'scale_code' => '0123']);
        $this->actingAs($manager)->post(route('products.store'), [...$base, 'selling_price' => 50, 'scale_code' => '00123'])->assertSessionHasErrors('scale_code');
        $this->actingAs($manager)->post(route('products.store'), [...$base, 'selling_price' => 50, 'scale_code' => '04560'])->assertSessionHasNoErrors();
    }

    public function test_price_changes_are_recorded(): void
    {
        $manager = $this->managerWithDefaults();
        $product = Product::factory()->create(['account_id' => $manager->account_id, 'selling_price' => 50, 'purchase_price' => 40]);

        $this->actingAs($manager)->post(route('products.update', $product->id), [
            'name' => $product->name, 'unit_id' => $product->unit_id, 'purchase_price' => 40, 'selling_price' => 55, 'gst_rate' => '5', 'is_active' => true,
        ])->assertSessionHasNoErrors();

        $change = $this->asSystem(fn () => PriceChange::query()->where('product_id', $product->id)->sole());
        $this->assertSame('selling_price', $change->field);
        $this->assertSame('50.00', $change->old_value);
        $this->assertSame('55.00', $change->new_value);
        $this->assertSame($manager->id, $change->changed_by);
    }

    public function test_a_store_can_have_its_own_selling_price(): void
    {
        $manager = $this->managerWithDefaults();
        $store = $this->asSystem(fn () => $manager->stores()->firstOrFail());
        $product = Product::factory()->create(['account_id' => $manager->account_id, 'selling_price' => 50, 'mrp' => 60]);

        $this->actingAs($manager)->put(route('products.store-settings', $product->id), ['selling_price' => 58, 'min_stock' => 3])
            ->assertSessionHasNoErrors();
        $this->actingAs($manager)->put(route('products.store-settings', $product->id), ['selling_price' => 65, 'min_stock' => null])
            ->assertSessionHasErrors('selling_price');

        $override = $this->asSystem(fn () => StoreProduct::query()->where('product_id', $product->id)->sole());
        $this->assertSame($store->id, $override->store_id);
        $this->assertSame('58.00', $override->selling_price);
        $this->assertSame('50.00', $this->asSystem(fn () => $product->fresh()->selling_price), 'The catalogue price is unchanged');
        $this->assertSame($store->id, $this->asSystem(fn () => PriceChange::query()->where('product_id', $product->id)->value('store_id')));
    }

    public function test_bulk_edit_saves_changed_rows_and_records_history(): void
    {
        $manager = $this->managerWithDefaults();
        $a = Product::factory()->create(['account_id' => $manager->account_id, 'selling_price' => 50]);
        $b = Product::factory()->create(['account_id' => $manager->account_id, 'selling_price' => 30]);
        $row = fn (Product $p, $price) => ['id' => $p->id, 'purchase_price' => $p->purchase_price, 'selling_price' => $price, 'mrp' => null, 'gst_rate' => '5', 'min_stock' => 0, 'is_highlighted' => false, 'is_active' => true];

        $this->actingAs($manager)->put(route('products.bulk-update'), ['rows' => [$row($a, 55), $row($b, 30)]])->assertSessionHasNoErrors();

        $this->assertSame('55.00', $this->asSystem(fn () => $a->fresh()->selling_price));
        $this->assertSame(1, $this->asSystem(fn () => PriceChange::query()->where('source', 'bulk_edit')->count()));
    }

    public function test_bulk_edit_cannot_touch_another_accounts_product(): void
    {
        $manager = $this->managerWithDefaults();
        $foreign = Product::factory()->create();

        $this->actingAs($manager)->put(route('products.bulk-update'), ['rows' => [[
            'id' => $foreign->id, 'purchase_price' => 1, 'selling_price' => 1, 'mrp' => null, 'gst_rate' => '0', 'min_stock' => 0, 'is_highlighted' => false, 'is_active' => true,
        ]]])->assertSessionHasErrors('rows.0.id');
    }

    public function test_import_previews_then_creates_and_updates_products(): void
    {
        $manager = $this->managerWithDefaults();
        $existing = Product::factory()->create(['account_id' => $manager->account_id, 'code' => 'P-0101', 'selling_price' => 300]);

        $csv = "\xEF\xBB\xBFcode,name,name_ta,category,unit,purchase_price,selling_price,mrp,gst_rate\n"
            .",TOOR DAL,துவரம் பருப்பு,Pulses,kg,140,160,,0\n"
            ."P-0101,GINGELLY OIL,,Oils,PCS,310,340,360,5\n"
            .",BAD ROW,,,litres,10,20,15,7\n";

        $response = $this->actingAs($manager)->post(route('products.import-preview'), [
            'file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ]);
        $response->assertSessionHasNoErrors()->assertRedirect();

        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->actingAs($manager)->get(route('products.import', ['token' => $query['token']]))
            ->assertInertia(fn ($page) => $page
                ->where('preview.summary.create', 1)
                ->where('preview.summary.update', 1)
                ->where('preview.summary.error', 1)
                ->missing('preview.rows')
                ->has('rows.data', 3));
        $this->actingAs($manager)->get(route('products.import', ['token' => $query['token'], 'show' => 'error']))
            ->assertInertia(fn ($page) => $page->has('rows.data', 1)->where('rows.data.0.data.name', 'BAD ROW'));

        $this->actingAs($manager)->post(route('products.import-commit', $query['token']))->assertRedirect(route('products.index'));

        $this->asSystem(function () use ($manager, $existing) {
            $dal = Product::query()->where('account_id', $manager->account_id)->where('name', 'TOOR DAL')->firstOrFail();
            $this->assertSame('துவரம் பருப்பு', $dal->name_ta);
            $this->assertSame('Pulses', $dal->category?->name);
            $this->assertSame('340.00', $existing->fresh()->selling_price);
            $this->assertFalse(Product::query()->where('name', 'BAD ROW')->exists());
            $this->assertSame(1, PriceChange::query()->where('source', 'import')->where('field', 'selling_price')->count());
        });
    }

    public function test_import_refuses_text_that_a_spreadsheet_would_run_as_a_formula(): void
    {
        $manager = $this->managerWithDefaults();
        $csv = "code,name,category,unit,selling_price,gst_rate\n"
            .",\"=HYPERLINK(\"\"http://evil.test\"\")\",Oils,PCS,10,5\n"
            .",@SUM(A1),Oils,PCS,10,5\n"
            .",GOOD OIL,-Oils,PCS,10,5\n"
            .",PLAIN OIL,Oils,PCS,10,5\n";
        $response = $this->actingAs($manager)->post(route('products.import-preview'), [
            'file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ]);
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->actingAs($manager)->get(route('products.import', ['token' => $query['token']]))
            ->assertInertia(fn ($page) => $page
                ->where('preview.summary.error', 3)
                ->where('preview.summary.create', 1)
                ->where('rows.data.0.errors.0', 'Name starts with =, which spreadsheets treat as a formula. Remove it.')
                ->where('rows.data.2.errors.0', 'Category starts with -, which spreadsheets treat as a formula. Remove it.'));
    }

    public function test_a_big_import_preview_is_sent_a_page_at_a_time(): void
    {
        $manager = $this->managerWithDefaults();
        $csv = "code,name,unit,selling_price,gst_rate\n";
        for ($i = 1; $i <= 450; $i++) {
            $csv .= sprintf("B-%04d,ITEM %d,%s,10,5\n", $i, $i, $i === 420 ? 'litres' : 'PCS');
        }
        $response = $this->actingAs($manager)->post(route('products.import-preview'), [
            'file' => UploadedFile::fake()->createWithContent('big.csv', $csv),
        ]);
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->actingAs($manager)->get(route('products.import', ['token' => $query['token']]))
            ->assertInertia(fn ($page) => $page
                ->where('preview.summary.create', 449)
                ->has('rows.data', ProductBulkController::PREVIEW_PAGE_ROWS)
                ->where('rows.total', 450)
                ->where('rows.last_page', 3));
        $this->actingAs($manager)->get(route('products.import', ['token' => $query['token'], 'page' => 3]))
            ->assertInertia(fn ($page) => $page->has('rows.data', 50)->where('rows.data.0.line', 402));
        $this->actingAs($manager)->get(route('products.import', ['token' => $query['token'], 'show' => 'error']))
            ->assertInertia(fn ($page) => $page->where('rows.total', 1)->where('rows.data.0.line', 421));
    }

    public function test_an_import_preview_belongs_to_the_person_who_uploaded_it(): void
    {
        $manager = $this->managerWithDefaults();
        $response = $this->actingAs($manager)->post(route('products.import-preview'), [
            'file' => UploadedFile::fake()->createWithContent('products.csv', "code,name,unit,selling_price,gst_rate\nX-1,SUGAR,PCS,48,5\n"),
        ]);
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        $stranger = $this->managerWithDefaults();
        $this->actingAs($stranger)->get(route('products.import', ['token' => $query['token']]))
            ->assertInertia(fn ($page) => $page->where('preview', null)->where('token', null));
        $this->actingAs($stranger)->post(route('products.import-commit', $query['token']))->assertSessionHasErrors('file');
        $this->assertFalse($this->asSystem(fn () => Product::query()->where('code', 'X-1')->exists()));
    }

    public function test_import_commit_copes_with_changes_made_after_the_preview(): void
    {
        $manager = $this->managerWithDefaults();
        $doomed = Product::factory()->create(['account_id' => $manager->account_id, 'code' => 'P-0201', 'selling_price' => 100]);

        $csv = "code,name,unit,selling_price,gst_rate\n"
            ."X-0001,SUGAR 1KG,PCS,48,5\n"
            ."P-0201,SALT 1KG,PCS,22,5\n"
            ."X-0002,TEA 250G,PCS,120,5\n";
        $response = $this->actingAs($manager)->post(route('products.import-preview'), [
            'file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ]);
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        // Meanwhile someone adds X-0001 by hand and deletes P-0201.
        $added = Product::factory()->create(['account_id' => $manager->account_id, 'code' => 'X-0001', 'name' => 'SUGAR', 'selling_price' => 45]);
        $this->asSystem(fn () => $doomed->delete());

        $this->actingAs($manager)->post(route('products.import-commit', $query['token']))
            ->assertRedirect(route('products.index'))
            ->assertInertiaFlash('toast.type', 'warning');

        $this->asSystem(function () use ($manager, $added) {
            $this->assertSame('48.00', $added->fresh()->selling_price);   // updated, not a duplicate-code crash
            $this->assertSame(1, Product::query()->where('account_id', $manager->account_id)->where('code', 'X-0001')->count());
            $this->assertTrue(Product::query()->where('code', 'X-0002')->exists());   // the rest saved
            $this->assertFalse(Product::query()->where('code', 'P-0201')->exists());  // deleted row skipped
        });
    }

    public function test_a_damaged_or_mislabelled_import_file_is_a_form_error_not_a_crash(): void
    {
        $manager = $this->managerWithDefaults();
        $upload = fn (UploadedFile $file) => $this->actingAs($manager)->post(route('products.import-preview'), ['file' => $file]);

        // A CSV someone renamed to .xlsx is read as the CSV it is.
        $upload(UploadedFile::fake()->createWithContent('products.xlsx', "code,name,unit,selling_price,gst_rate\n,SUGAR 1KG,PCS,48,5\n"))
            ->assertSessionHasNoErrors()->assertRedirect();

        // A broken .xlsx (a zip that isn't a workbook) gets a clear message.
        $upload(UploadedFile::fake()->createWithContent('products.xlsx', "PK\x03\x04".str_repeat("\0", 200)))
            ->assertSessionHasErrors('file');
    }
}
