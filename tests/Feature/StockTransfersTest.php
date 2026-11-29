<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class StockTransfersTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private Store $branch;

    private User $sender;

    private User $receiver;

    private Product $rice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeShop();
        $this->branch = $this->storeWithLicence(['account_id' => $this->shop->account_id, 'name' => 'Branch', 'invoice_prefix' => 'BR']);
        $this->sender = $this->shopUser();
        $this->receiver = $this->shopUser(User::ROLE_MANAGER, $this->branch);
        $this->rice = $this->stockedProduct(['name' => 'Rice'], '20', '40');
    }

    private function send(string $qty = '5'): StockTransfer
    {
        $this->actingAs($this->sender)->post(route('transfers.store'), [
            'to_store_id' => $this->branch->id,
            'sent_on' => now()->toDateString(),
            'lines' => [['product_id' => $this->rice->id, 'qty' => $qty]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $this->asSystem(fn () => StockTransfer::query()->latest()->firstOrFail());
    }

    public function test_stock_moves_out_on_send_and_in_on_receive_at_the_same_cost(): void
    {
        $transfer = $this->send();
        $this->assertMatchesRegularExpression('#^SK10/\d{4}/T0001$#', $transfer->number);
        $this->assertSame(StockTransfer::IN_TRANSIT, $transfer->status);
        $this->assertSame('200.00', $transfer->value);
        $this->assertSame('15.000', $this->stockQty($this->rice));
        $this->assertSame('0.000', $this->stockQty($this->rice, $this->branch));

        // The branch sees it waiting and can open it; the sender cannot receive it.
        $this->actingAs($this->receiver)->get(route('transfers.index'))
            ->assertInertia(fn ($page) => $page->component('transfers/Index')->where('waiting', 1)->where('transfers.data.0.direction', 'in'));
        $this->actingAs($this->receiver)->get(route('transfers.show', $transfer))
            ->assertInertia(fn ($page) => $page->where('can.receive', true)->where('can.cancel', false));
        $this->actingAs($this->sender)->post(route('transfers.receive', $transfer))->assertSessionHasErrors('transfer');
        $this->actingAs($this->receiver)->post(route('transfers.cancel', $transfer))->assertSessionHasErrors('transfer');

        $this->actingAs($this->receiver)->post(route('transfers.receive', $transfer))->assertSessionHasNoErrors();
        $this->assertSame('5.000', $this->stockQty($this->rice, $this->branch));
        $avg = $this->asSystem(fn () => DB::table('product_stocks')->where('store_id', $this->branch->id)->where('product_id', $this->rice->id)->value('avg_cost'));
        $this->assertSame('40.0000', $avg);
        $this->assertSame(StockTransfer::RECEIVED, $this->asSystem(fn () => $transfer->fresh()?->status));

        // Only once.
        $this->actingAs($this->receiver)->post(route('transfers.receive', $transfer))->assertSessionHasErrors('transfer');
        $this->assertSame('5.000', $this->stockQty($this->rice, $this->branch));
        $this->actingAs($this->sender)->post(route('transfers.cancel', $transfer))->assertSessionHasErrors('transfer');
        $this->assertSame('15.000', $this->stockQty($this->rice));
    }

    public function test_the_sender_can_cancel_while_in_transit(): void
    {
        $transfer = $this->send();

        $this->actingAs($this->sender)->post(route('transfers.cancel', $transfer))->assertSessionHasNoErrors();
        $this->assertSame('20.000', $this->stockQty($this->rice));
        $this->assertSame(StockTransfer::CANCELLED, $this->asSystem(fn () => $transfer->fresh()?->status));
        $this->actingAs($this->receiver)->post(route('transfers.receive', $transfer))->assertSessionHasErrors('transfer');
        $this->assertSame('0.000', $this->stockQty($this->rice, $this->branch));
    }

    public function test_it_refuses_bad_transfers(): void
    {
        $this->actingAs($this->sender)->post(route('transfers.store'), [
            'to_store_id' => $this->branch->id,
            'sent_on' => now()->toDateString(),
            'lines' => [['product_id' => $this->rice->id, 'qty' => '21']],
        ])->assertSessionHasErrors('lines.0.qty');
        $this->assertSame('20.000', $this->stockQty($this->rice));

        // Not to itself, and not to another business's store.
        $stranger = $this->storeWithLicence();
        foreach ([$this->shop->id, $stranger->id] as $to) {
            $this->actingAs($this->sender)->post(route('transfers.store'), [
                'to_store_id' => $to,
                'sent_on' => now()->toDateString(),
                'lines' => [['product_id' => $this->rice->id, 'qty' => '1']],
            ])->assertSessionHasErrors('to_store_id');
        }
        $this->assertSame(0, $this->asSystem(fn () => StockTransfer::query()->count()));
    }

    public function test_only_the_two_stores_can_see_a_transfer(): void
    {
        $transfer = $this->send();
        $third = $this->storeWithLicence(['account_id' => $this->shop->account_id]);

        $this->actingAs($this->shopUser(User::ROLE_MANAGER, $third))->get(route('transfers.show', $transfer))->assertNotFound();
        $this->actingAs($this->shopUser(User::ROLE_CASHIER))->get(route('transfers.index'))->assertForbidden();

        // Row-level security, with raw queries.
        foreach ([[$this->shop, 1], [$this->branch, 1], [$third, 0]] as [$store, $expected]) {
            $this->inShop($store, function () use ($expected): void {
                $this->assertSame($expected, DB::table('stock_transfers')->count());
                $this->assertSame($expected, DB::table('stock_transfer_items')->count());
            });
        }

        // The receiving store cannot pretend to be the sender of a new transfer.
        $this->inShop($this->branch, function (): void {
            $this->expectException(QueryException::class);
            DB::table('stock_transfers')->insert([
                'id' => (string) Str::uuid7(),
                'account_id' => $this->shop->account_id,
                'store_id' => $this->shop->id,
                'to_store_id' => $this->branch->id,
                'number' => 'FAKE',
                'sent_on' => now()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }
}
