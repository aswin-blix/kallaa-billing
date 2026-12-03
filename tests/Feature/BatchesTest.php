<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\StockAdjustment;
use App\Models\StockBatch;
use App\Models\StockBatchChange;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Stock\BatchCorrection;
use App\Support\Stock\InsufficientStock;
use App\Support\Stock\StockLedger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/** Phase 12E: batch and expiry (medical stores). */
class BatchesTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000e12e';

    private User $manager;

    private User $cashier;

    private Supplier $supplier;

    private Product $dolo;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->makeShop();
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->manager = $this->shopUser();
        $this->cashier = $this->shopUser(User::ROLE_CASHIER);
        $this->supplier = $this->asSystem(fn () => Supplier::query()->create(['account_id' => $this->shop->account_id, 'code' => '', 'name' => 'Sri Pharma', 'state_code' => '33', 'is_active' => true]));
        $this->dolo = $this->asSystem(fn () => Product::factory()->create([
            'account_id' => $this->shop->account_id, 'name' => 'DOLO 650', 'selling_price' => 30, 'mrp' => 30, 'purchase_price' => 20,
            'gst_rate' => 12, 'track_batches' => true,
        ]));
    }

    /**
     * The batches-add-up check runs at commit, and a test never commits: run it now, so every test
     * also proves the batches still add up to the stock.
     */
    protected function tearDown(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        parent::tearDown();
    }

    private function purchase(string $batch, ?string $expiry, int|string $qty, string $mrp = '30', ?Product $product = null): TestResponse
    {
        return $this->actingAs($this->manager)->post(route('purchases.store'), [
            'supplier_id' => $this->supplier->id, 'purchase_date' => now()->toDateString(), 'prices_include_tax' => false, 'post_now' => true,
            'items' => [['product_id' => ($product ?? $this->dolo)->id, 'qty' => $qty, 'rate' => 20, 'gst_rate' => '12', 'batch_no' => $batch, 'expiry_date' => $expiry, 'mrp' => $mrp]],
        ]);
    }

    /** @param list<array<string, mixed>> $items */
    private function bill(array $items, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->cashier)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => (string) Str::uuid7(),
            'mode' => 'quick',
            'items' => $items,
            'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 100000]],
        ]);
    }

    private function lastSale(): Sale
    {
        return $this->asSystem(fn () => Sale::query()->with('items')->latest('created_at')->latest('id')->firstOrFail());
    }

    /** @return array<string, string> batch number ('' for "no batch") => quantity */
    private function batches(?Product $product = null, ?Store $store = null): array
    {
        $rows = $this->asSystem(fn () => StockBatch::query()
            ->where('store_id', ($store ?? $this->shop)->id)->where('product_id', ($product ?? $this->dolo)->id)
            ->orderBy('batch_no')->get());

        $out = $rows->mapWithKeys(fn (StockBatch $b) => [(string) $b->batch_no => $b->qty])->all();
        ksort($out, SORT_STRING);

        return $out;
    }

    /** Three batches: B1 expired last month, B2 expiring soon (MRP 28), B3 later. */
    private function threeBatches(): void
    {
        $this->purchase('b1', '2026-11-30', 5)->assertSessionHasNoErrors();
        $this->purchase('B2', '2027-01-31', 4, '28')->assertSessionHasNoErrors();
        $this->purchase('B3', '2027-12-31', 10)->assertSessionHasNoErrors();
    }

    public function test_purchases_keep_stock_per_batch_and_need_batch_and_expiry(): void
    {
        // The message also lands on the line's own field, where the purchase form shows it.
        $this->purchase('', null, 5)->assertSessionHasErrors(['items', 'items.0.batch_no']);
        $this->purchase('B1', null, 5)->assertSessionHasErrors(['items', 'items.0.expiry_date']);
        $this->assertSame('0.000', $this->stockQty($this->dolo));

        $this->threeBatches();
        $this->assertSame(['B1' => '5.000', 'B2' => '4.000', 'B3' => '10.000'], $this->batches(), 'Batch numbers are kept in capitals.');
        $this->assertSame('19.000', $this->stockQty($this->dolo));

        // The same batch again adds to it; the same batch with another expiry is a typing mistake.
        $this->purchase(' b3 ', '2027-12-31', 2)->assertSessionHasNoErrors();
        $this->assertSame('12.000', $this->batches()['B3']);
        $this->purchase('B3', '2028-06-30', 1)->assertSessionHasErrors('items');
        $this->assertSame('21.000', $this->stockQty($this->dolo));

        $b2 = $this->asSystem(fn () => StockBatch::query()->where('batch_no', 'B2')->firstOrFail());
        $this->assertSame(['2027-01-31', '28.00'], [$b2->expiry_date?->toDateString(), $b2->mrp]);

        // The purchase form's item search says which products need a batch.
        $this->actingAs($this->manager)->getJson(route('products.lookup', ['q' => $this->dolo->name]))
            ->assertOk()->assertJsonPath('data.0.track_batches', true);
    }

    public function test_a_bill_takes_the_nearest_expiry_first_and_never_expired_stock(): void
    {
        $this->threeBatches();

        $this->bill([['product_id' => $this->dolo->id, 'qty' => 6]])->assertSessionHasNoErrors();
        $sale = $this->lastSale();
        $this->assertSame(['B1' => '5.000', 'B2' => '0.000', 'B3' => '8.000'], $this->batches(), 'B1 has expired: B2 first, then B3.');

        $moves = $this->asSystem(fn () => StockMovement::query()->where('source_id', $sale->id)->orderBy('id')->get());
        $this->assertSame([['B2', '-4.000', '2027-01-31'], ['B3', '-2.000', '2027-12-31']], $moves->map(fn (StockMovement $m) => [$m->batch_no, $m->qty, $m->expiry_date?->toDateString()])->all());
        $this->assertSame([$sale->items[0]->id], $moves->pluck('source_line_id')->unique()->values()->all(), 'Each movement names its bill line.');
        $this->assertSame('28.00', $sale->items[0]->mrp, 'The line shows the lowest MRP of its batches.');
        $this->assertSame('28.00', $sale->items[0]->rate, 'Never above the MRP of the batch sold.');

        // 8 good, 5 expired: asking for 9 is refused and says why.
        $this->bill([['product_id' => $this->dolo->id, 'qty' => 9]])->assertSessionHasErrors();
        $this->assertSame('13.000', $this->stockQty($this->dolo));
        try {
            $this->inShop($this->shop, fn () => DB::transaction(fn () => app(StockLedger::class)->move($this->dolo, ['type' => 'sale', 'qty' => '-9'])));
            $this->fail('Expired stock was sold.');
        } catch (InsufficientStock $e) {
            $this->assertSame(['8.000', '5.000'], [$e->available, $e->expired]);
            $this->assertStringContainsString('5 more has expired', $e->getMessage());
        }
    }

    public function test_stock_from_before_batches_goes_first(): void
    {
        $paracip = $this->stockedProduct(['name' => 'PARACIP', 'mrp' => 30, 'selling_price' => 30], '3', '20');
        $this->actingAs($this->manager)->post(route('products.update', $paracip), [
            ...collect($paracip->toArray())->only(['code', 'name', 'unit_id', 'selling_price', 'mrp', 'purchase_price', 'gst_rate', 'hsn'])->all(),
            'gst_rate' => '5', 'item_type' => 'goods', 'track_stock' => 1, 'track_batches' => 1, 'is_active' => 1, 'price_includes_tax' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame(['' => '3.000'], $this->batches($paracip), 'Stock on hand becomes "no batch" stock.');

        $this->purchase('P1', '2027-06-30', 10, '30', $paracip)->assertSessionHasNoErrors();
        $this->bill([['product_id' => $paracip->id, 'qty' => 5]])->assertSessionHasNoErrors();
        $this->assertSame(['' => '0.000', 'P1' => '8.000'], $this->batches($paracip));

        // Switching batches off while a batch still has stock would lose its expiry.
        $this->actingAs($this->manager)->post(route('products.update', $paracip), [
            ...collect($this->asSystem(fn () => $paracip->refresh())->toArray())->only(['code', 'name', 'unit_id', 'selling_price', 'mrp', 'purchase_price', 'gst_rate', 'hsn'])->all(),
            'gst_rate' => '5', 'item_type' => 'goods', 'track_stock' => 1, 'track_batches' => 0, 'is_active' => 1, 'price_includes_tax' => 1,
        ])->assertSessionHasErrors('track_batches');
        $this->assertTrue($this->asSystem(fn () => $paracip->refresh()->track_batches));
    }

    public function test_the_rate_follows_the_mrp_of_the_batch_being_sold(): void
    {
        $this->threeBatches();

        // A cashier billing at the product price (30) is refused: the next 4 come from B2 (MRP 28).
        $this->bill([['product_id' => $this->dolo->id, 'qty' => 2, 'rate' => 30]])->assertSessionHasErrors('items.0.rate');
        // A manager can't go above the batch MRP either.
        $this->bill([['product_id' => $this->dolo->id, 'qty' => 2, 'rate' => 30]], $this->manager)->assertSessionHasErrors('items.0.rate');
        $this->bill([['product_id' => $this->dolo->id, 'qty' => 2, 'rate' => 28]])->assertSessionHasNoErrors();

        // Two lines of the same medicine: the second starts where the first stopped. B2 has 2 left,
        // so line 2 (3) takes 1 from B2 and 2 from B3: still capped at 28.
        $this->bill([['product_id' => $this->dolo->id, 'qty' => 1], ['product_id' => $this->dolo->id, 'qty' => 3, 'rate' => 30]])->assertSessionHasErrors('items.1.rate');
        $this->bill([['product_id' => $this->dolo->id, 'qty' => 1], ['product_id' => $this->dolo->id, 'qty' => 3]])->assertSessionHasNoErrors();
        $sale = $this->lastSale();
        $this->assertSame([['28.00', '28.00'], ['28.00', '28.00']], $sale->items->map(fn ($i) => [$i->rate, $i->mrp])->all());

        // B2 is gone: B3 sells at its own MRP.
        $this->bill([['product_id' => $this->dolo->id, 'qty' => 2, 'rate' => 30]])->assertSessionHasNoErrors();
        $this->assertSame(['30.00', '30.00'], [$this->lastSale()->items[0]->rate, $this->lastSale()->items[0]->mrp]);
    }

    public function test_cancel_and_return_put_goods_back_into_the_batch_they_came_from(): void
    {
        $this->threeBatches();
        $this->bill([['product_id' => $this->dolo->id, 'qty' => 6]])->assertSessionHasNoErrors();
        $sale = $this->lastSale();

        // Return 5 of the 6: B2 gave 4, B3 gave 2. Returned in the order sold.
        $this->actingAs($this->manager)->post(route('sales.return.store', $sale->id), [
            'items' => [['sale_item_id' => $sale->items[0]->id, 'qty' => 3, 'restock' => true]],
            'refund_method_id' => $this->methodId('cash'),
        ])->assertSessionHasNoErrors();
        $this->assertSame(['B1' => '5.000', 'B2' => '3.000', 'B3' => '8.000'], $this->batches());
        $this->actingAs($this->manager)->post(route('sales.return.store', $sale->id), [
            'items' => [['sale_item_id' => $sale->items[0]->id, 'qty' => 3, 'restock' => true]],
            'refund_method_id' => $this->methodId('cash'),
        ])->assertSessionHasNoErrors();
        $this->assertSame(['B1' => '5.000', 'B2' => '4.000', 'B3' => '10.000'], $this->batches());

        // A cancelled bill gives each batch back what it took.
        $this->bill([['product_id' => $this->dolo->id, 'qty' => 6]])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('sales.cancel', $this->lastSale()->id))->assertSessionHasNoErrors();
        $this->assertSame(['B1' => '5.000', 'B2' => '4.000', 'B3' => '10.000'], $this->batches());
    }

    public function test_bills_and_challans_show_and_print_the_batches_sold(): void
    {
        $this->threeBatches();
        $this->bill([['product_id' => $this->dolo->id, 'qty' => 6]])->assertSessionHasNoErrors();
        $sale = $this->lastSale();

        $this->actingAs($this->manager)->get(route('sales.show', $sale))->assertOk()
            ->assertInertia(fn ($page) => $page->where('sale.items.0.batches', [
                ['batch_no' => 'B2', 'expiry_date' => '2027-01-31', 'mrp' => '28.00', 'qty' => '4.000'],
                ['batch_no' => 'B3', 'expiry_date' => '2027-12-31', 'mrp' => '30.00', 'qty' => '2.000'],
            ]));
        $this->actingAs($this->manager)->get(route('sales.print', $sale))->assertOk()->assertSee('Batch B2 Exp 01/27 ×4, B3 Exp 12/27 ×2');

        // A delivery challan takes the goods; the bill made from it shows the challan's batches.
        $customer = $this->shopCustomer();
        $this->actingAs($this->manager)->post(route('documents.store'), [
            'kind' => 'challan', 'customer_id' => $customer->id, 'items' => [['product_id' => $this->dolo->id, 'qty' => 2]],
        ])->assertSessionHasNoErrors();
        $challan = $this->asSystem(fn () => SaleDocument::query()->latest('created_at')->latest('id')->firstOrFail());
        $this->actingAs($this->manager)->get(route('documents.show', $challan))->assertOk()
            ->assertInertia(fn ($page) => $page->where('document.items.0.batches.0.batch_no', 'B3'));
        $this->actingAs($this->manager)->get(route('documents.print', $challan))->assertOk()->assertSee('Batch B3 Exp 12/27');

        // The bill made from it: its form gets the challan's batches, and its rate can't pass their MRP,
        // whatever batches the shelf holds now.
        $this->actingAs($this->manager)->get(route('invoices.create', ['from' => $challan->id]))->assertOk()
            ->assertInertia(fn ($page) => $page->where('filled.items.0.batches', [['batch_no' => 'B3', 'expiry_date' => '2027-12-31', 'mrp' => '30.00', 'qty' => '2.000']]));
        $b3 = $this->asSystem(fn () => StockBatch::query()->where('batch_no', 'B3')->firstOrFail());
        $this->inShop($this->shop, fn () => app(BatchCorrection::class)->correct($b3, '2027-12-31', '25', $this->manager->id));
        $invoice = fn (array $line) => $this->actingAs($this->manager)->post(route('invoices.store'), [
            'id' => (string) Str::uuid7(), 'customer_id' => $customer->id, 'from' => $challan->id,
            'items' => [['product_id' => $this->dolo->id, 'qty' => 2, ...$line]], 'payments' => [],
        ]);
        $invoice(['rate' => '26'])->assertSessionHasErrors(['items.0.rate' => 'DOLO 650 is priced above the MRP of batch B3 (25.00).']);
        $invoice([])->assertSessionHasNoErrors();
        $fromChallan = $this->lastSale();
        $this->assertSame(['25.00', '25.00'], [$fromChallan->items[0]->rate, $fromChallan->items[0]->mrp], 'No rate given: the challan batch\'s MRP.');
        $this->assertSame($challan->id, $fromChallan->source_document_id);
        $this->actingAs($this->manager)->get(route('sales.print', $fromChallan))->assertOk()->assertSee('Batch B3 Exp 12/27');
    }

    public function test_a_purchase_goes_back_from_its_own_batch(): void
    {
        $this->threeBatches();
        $purchase = $this->asSystem(fn () => Purchase::query()->with('items')->whereHas('items', fn ($q) => $q->where('batch_no', 'B3'))->firstOrFail());

        $this->actingAs($this->manager)->post(route('purchases.return.store', $purchase->id), [
            'items' => [['purchase_item_id' => $purchase->items[0]->id, 'qty' => 3]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(['B1' => '5.000', 'B2' => '4.000', 'B3' => '7.000'], $this->batches());

        // B2 sold out: its purchase can no longer be cancelled.
        $this->bill([['product_id' => $this->dolo->id, 'qty' => 4]])->assertSessionHasNoErrors();
        $b2 = $this->asSystem(fn () => Purchase::query()->whereHas('items', fn ($q) => $q->where('batch_no', 'B2'))->firstOrFail());
        $this->actingAs($this->manager)->post(route('purchases.cancel', $b2->id))->assertSessionHasErrors();
        $this->assertSame('0.000', $this->batches()['B2']);
    }

    public function test_a_transfer_carries_the_batches_to_the_other_store(): void
    {
        $branch = $this->storeWithLicence(['account_id' => $this->shop->account_id, 'name' => 'Branch', 'invoice_prefix' => 'BR']);
        $receiver = $this->shopUser(User::ROLE_MANAGER, $branch);
        $this->threeBatches();

        $this->actingAs($this->manager)->post(route('transfers.store'), [
            'to_store_id' => $branch->id, 'sent_on' => now()->toDateString(),
            'lines' => [['product_id' => $this->dolo->id, 'qty' => 6]],
        ])->assertSessionHasNoErrors();
        $transfer = $this->asSystem(fn () => StockTransfer::query()->latest('created_at')->latest('id')->firstOrFail());
        $this->assertSame(['B1' => '5.000', 'B2' => '0.000', 'B3' => '8.000'], $this->batches());

        $this->actingAs($receiver)->post(route('transfers.receive', $transfer))->assertSessionHasNoErrors();
        $this->assertSame(['B2' => '4.000', 'B3' => '2.000'], $this->batches(null, $branch));
        $b2 = $this->asSystem(fn () => StockBatch::query()->where('store_id', $branch->id)->where('batch_no', 'B2')->firstOrFail());
        $this->assertSame(['2027-01-31', '28.00'], [$b2->expiry_date?->toDateString(), $b2->mrp], 'Same expiry and MRP in the other store.');
        $this->actingAs($receiver)->get(route('transfers.show', $transfer))->assertOk()
            ->assertInertia(fn ($page) => $page->where('transfer.items.0.batches', [
                ['batch_no' => 'B2', 'expiry_date' => '2027-01-31', 'qty' => '4.000'],
                ['batch_no' => 'B3', 'expiry_date' => '2027-12-31', 'qty' => '2.000'],
            ]));

        // Sent and cancelled: back into the same batches.
        $this->actingAs($this->manager)->post(route('transfers.store'), [
            'to_store_id' => $branch->id, 'sent_on' => now()->toDateString(),
            'lines' => [['product_id' => $this->dolo->id, 'qty' => 3]],
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('transfers.cancel', $this->asSystem(fn () => StockTransfer::query()->latest('created_at')->latest('id')->firstOrFail())))->assertSessionHasNoErrors();
        $this->assertSame(['B1' => '5.000', 'B2' => '0.000', 'B3' => '8.000'], $this->batches());
    }

    public function test_expired_goods_are_written_off_by_batch_and_counts_can_be_by_batch(): void
    {
        $this->threeBatches();
        $b1 = $this->asSystem(fn () => StockBatch::query()->where('batch_no', 'B1')->firstOrFail());
        $b3 = $this->asSystem(fn () => StockBatch::query()->where('batch_no', 'B3')->firstOrFail());

        // "Write off" on the Expiry page opens the form with the product and every batch it holds, expired too.
        $this->actingAs($this->manager)->get(route('stock.adjustments.create', ['kind' => 'wastage', 'product' => $this->dolo->id]))->assertOk()
            ->assertInertia(fn ($page) => $page->has('preload', 1)
                ->where('preload.0.batches', [
                    ['id' => $b1->id, 'batch_no' => 'B1', 'expiry_date' => '2026-11-30', 'mrp' => '30.00', 'qty' => '5.000'],
                    ['id' => $this->asSystem(fn () => StockBatch::query()->where('batch_no', 'B2')->value('id')), 'batch_no' => 'B2', 'expiry_date' => '2027-01-31', 'mrp' => '28.00', 'qty' => '4.000'],
                    ['id' => $b3->id, 'batch_no' => 'B3', 'expiry_date' => '2027-12-31', 'mrp' => '30.00', 'qty' => '10.000'],
                ]));
        $this->actingAs($this->manager)->getJson(route('products.lookup', ['q' => 'dolo', 'batches' => 1]))
            ->assertJsonPath('data.0.batches.0.batch_no', 'B1')->assertJsonCount(3, 'data.0.batches');
        $this->actingAs($this->manager)->getJson(route('products.lookup', ['q' => 'dolo']))->assertJsonMissingPath('data.0.batches');

        $this->actingAs($this->manager)->post(route('stock.adjustments.store'), [
            'kind' => 'wastage', 'adjusted_on' => now()->toDateString(),
            'lines' => [['product_id' => $this->dolo->id, 'batch_id' => $b1->id, 'qty' => 5, 'reason' => 'expired']],
        ])->assertSessionHasNoErrors();
        $this->assertSame('0.000', $this->batches()['B1']);
        $writeOff = $this->asSystem(fn () => StockAdjustment::query()->latest('created_at')->latest('id')->firstOrFail());
        $this->actingAs($this->manager)->get(route('stock.adjustments.show', $writeOff))
            ->assertInertia(fn ($page) => $page->where('adjustment.items.0.batch', ['batch_no' => 'B1', 'expiry_date' => '2026-11-30']));

        // A count of one batch sets that batch; the same product twice by the same batch is refused.
        $this->actingAs($this->manager)->post(route('stock.adjustments.store'), [
            'kind' => 'count', 'adjusted_on' => now()->toDateString(),
            'lines' => [['product_id' => $this->dolo->id, 'batch_id' => $b3->id, 'counted_qty' => 9], ['product_id' => $this->dolo->id, 'batch_id' => $b3->id, 'counted_qty' => 9]],
        ])->assertSessionHasErrors('lines.1.product_id');
        $this->actingAs($this->manager)->post(route('stock.adjustments.store'), [
            'kind' => 'count', 'adjusted_on' => now()->toDateString(),
            'lines' => [['product_id' => $this->dolo->id, 'batch_id' => $b3->id, 'counted_qty' => 9]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(['B1' => '0.000', 'B2' => '4.000', 'B3' => '9.000'], $this->batches());
        $this->assertSame('13.000', $this->stockQty($this->dolo));
    }

    public function test_opening_stock_can_be_entered_batch_by_batch(): void
    {
        $this->actingAs($this->manager)->get(route('stock.opening'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('rows.0.track_batches', true)->where('rows.0.mrp', '30.00'));

        $this->actingAs($this->manager)->post(route('stock.opening.store'), [
            'as_of' => now()->toDateString(),
            'rows' => [['product_id' => $this->dolo->id, 'qty' => 3, 'unit_cost' => 20, 'batch_no' => 'X1', 'expiry_date' => null]],
        ])->assertSessionHasErrors('rows.0.expiry_date');

        $this->actingAs($this->manager)->post(route('stock.opening.store'), [
            'as_of' => now()->toDateString(),
            'rows' => [
                ['product_id' => $this->dolo->id, 'qty' => 3, 'unit_cost' => 20, 'batch_no' => 'x1', 'expiry_date' => '2027-03-31', 'mrp' => 29],
                ['product_id' => $this->dolo->id, 'qty' => 7, 'unit_cost' => 21, 'batch_no' => 'X2', 'expiry_date' => '2027-09-30', 'mrp' => null],
                ['product_id' => $this->dolo->id, 'qty' => 2, 'unit_cost' => 20, 'batch_no' => null, 'expiry_date' => null, 'mrp' => null],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['' => '2.000', 'X1' => '3.000', 'X2' => '7.000'], $this->batches(), 'Stock of unknown age goes to "no batch".');
        $this->assertSame('12.000', $this->stockQty($this->dolo));
        $x2 = $this->asSystem(fn () => StockBatch::query()->where('batch_no', 'X2')->firstOrFail());
        $this->assertSame('30.00', $x2->mrp, 'No MRP typed: the product\'s MRP.');
    }

    public function test_an_offline_bill_is_kept_even_without_enough_good_stock(): void
    {
        $this->purchase('B2', '2027-01-31', 2, '28')->assertSessionHasNoErrors();
        $this->inShop($this->shop, fn () => DB::transaction(fn () => app(StockLedger::class)->move($this->dolo, ['type' => 'sale', 'qty' => '-5', 'allow_negative' => true])));
        $this->assertSame(['' => '-3.000', 'B2' => '0.000'], $this->batches(), 'Only the "no batch" row goes below zero.');
    }

    public function test_the_expiry_page_lists_batches_and_a_wrong_expiry_or_mrp_can_be_corrected(): void
    {
        $this->threeBatches(); // today 2026-12-03: B1 expired, B2 in 59 days, B3 in 393 days

        $this->actingAs($this->manager)->get(route('stock.expiry'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('stock/Expiry')
                ->where('rows.data.0.batch_no', 'B1')->where('rows.data.0.days_left', -3)->where('rows.data.0.value', '100.00')
                ->where('rows.data.1.batch_no', 'B2')->where('rows.data.1.days_left', 59)
                ->where('rows.data.2.batch_no', 'B3')
                ->where('summary.expired', ['count' => 1, 'value' => '100.00'])
                ->where('summary.within30.count', 0)
                ->where('summary.within90', ['count' => 1, 'value' => '80.00']));
        $this->actingAs($this->manager)->get(route('stock.expiry', ['show' => 'expired']))->assertInertia(fn ($page) => $page->has('rows.data', 1)->where('rows.data.0.batch_no', 'B1'));
        $this->actingAs($this->manager)->get(route('stock.expiry', ['show' => '60']))->assertInertia(fn ($page) => $page->has('rows.data', 1)->where('rows.data.0.batch_no', 'B2'));
        $this->actingAs($this->manager)->get(route('stock.expiry', ['search' => 'b3']))->assertInertia(fn ($page) => $page->has('rows.data', 1)->where('rows.data.0.batch_no', 'B3'));
        $this->actingAs($this->manager)->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('stats.attention.expiredBatches', 1)->where('stats.attention.expiringBatches', 0));
        $this->actingAs($this->cashier)->get(route('stock.expiry'))->assertForbidden();

        // B1's expiry was typed wrong: once corrected, its goods can be sold again, first.
        $b1 = $this->asSystem(fn () => StockBatch::query()->where('batch_no', 'B1')->firstOrFail());
        $this->actingAs($this->cashier)->put(route('stock.batches.update', $b1), ['expiry_date' => '2026-12-31', 'mrp' => '27'])->assertForbidden();
        $this->actingAs($this->manager)->put(route('stock.batches.update', $b1), ['expiry_date' => '2026-12-31', 'mrp' => '27'])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->put(route('stock.batches.update', $b1), ['expiry_date' => '2026-12-31', 'mrp' => '27'])->assertSessionHasNoErrors();
        $changes = $this->asSystem(fn () => StockBatchChange::query()->orderBy('field')->get());
        $this->assertSame([['expiry_date', '2026-11-30', '2026-12-31', $this->manager->id], ['mrp', '30.00', '27.00', $this->manager->id]],
            $changes->map(fn (StockBatchChange $c) => [$c->field, $c->old_value, $c->new_value, $c->changed_by])->all(), 'Each change is kept once, with who made it.');
        $this->actingAs($this->manager)->put(route('stock.batches.update', $b1), ['expiry_date' => '31/12/2026'])->assertSessionHasErrors('expiry_date');

        $this->bill([['product_id' => $this->dolo->id, 'qty' => 1]])->assertSessionHasNoErrors();
        $this->assertSame('4.000', $this->batches()['B1']);
        $this->assertSame('27.00', $this->lastSale()->items[0]->rate);

        // The history can't be rewritten, and another store sees none of it.
        try {
            $this->inShop($this->shop, fn () => DB::transaction(fn () => DB::update("UPDATE stock_batch_changes SET new_value = '2030-01-01'")));
            $this->fail('A batch correction was rewritten.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        $branch = $this->storeWithLicence(['account_id' => $this->shop->account_id, 'name' => 'Branch', 'invoice_prefix' => 'BR']);
        $this->assertSame(2, $this->inShop($this->shop, fn () => DB::table('stock_batch_changes')->count()));
        $this->assertSame(0, $this->inShop($branch, fn () => DB::table('stock_batch_changes')->count()));
        $this->assertSame(0, $this->inShop($this->storeWithLicence(), fn () => DB::table('stock_batch_changes')->count()));
    }

    public function test_the_database_keeps_batches_and_stock_in_step(): void
    {
        $this->purchase('B2', '2027-01-31', 4, '28')->assertSessionHasNoErrors();
        $batch = $this->asSystem(fn () => StockBatch::query()->firstOrFail());

        $fails = function (callable $write, string $why): void {
            try {
                $this->inShop($this->shop, fn () => DB::transaction($write));
                $this->fail($why);
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        };

        $fails(fn () => StockMovement::query()->create([
            'store_id' => $this->shop->id, 'product_id' => $this->dolo->id, 'type' => 'adjustment', 'qty' => 1, 'unit_cost' => 0, 'value' => 0, 'qty_after' => 5, 'avg_cost_after' => 0, 'moved_at' => now(),
        ]), 'A movement of a batch-tracked product must name its batch.');
        $fails(function () use ($batch) {
            DB::update('UPDATE stock_batches SET qty = qty + 1 WHERE id = ?', [$batch->id]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE'); // what commit would do
        }, 'Batches must add up to the stock.');
        $fails(fn () => DB::update('UPDATE stock_batches SET qty = -1 WHERE id = ?', [$batch->id]), 'A named batch never goes below zero.');
        $fails(fn () => DB::delete('DELETE FROM stock_batches WHERE id = ?', [$batch->id]), 'Batches are never deleted.');

        $other = $this->asSystem(fn () => Product::factory()->create(['account_id' => $this->shop->account_id]));
        $fails(fn () => StockMovement::query()->create([
            'store_id' => $this->shop->id, 'product_id' => $other->id, 'batch_id' => $batch->id, 'type' => 'adjustment', 'qty' => 1, 'unit_cost' => 0, 'value' => 0, 'qty_after' => 1, 'avg_cost_after' => 0, 'moved_at' => now(),
        ]), 'A movement can\'t name another product\'s batch.');

        $this->assertSame(['B2' => '4.000'], $this->batches());
    }

    public function test_batches_are_seen_only_by_their_store(): void
    {
        $branch = $this->storeWithLicence(['account_id' => $this->shop->account_id, 'name' => 'Branch', 'invoice_prefix' => 'BR']);
        $this->purchase('B2', '2027-01-31', 4, '28')->assertSessionHasNoErrors();

        $this->assertSame(1, $this->inShop($this->shop, fn () => StockBatch::query()->count()));
        $this->assertSame(0, $this->inShop($branch, fn () => StockBatch::query()->count()));
        $this->assertSame(0, $this->inShop($branch, fn () => DB::table('stock_batches')->count()), 'Row-level security, not only the model scope.');

        $intruder = $this->storeWithLicence();
        $this->assertSame(0, $this->inShop($intruder, fn () => DB::table('stock_batches')->count()));
        $this->assertSame(0, $this->inShop($intruder, fn () => DB::table('stock_transfer_batches')->count()));
    }
}
