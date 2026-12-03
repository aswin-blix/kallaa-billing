<?php

namespace App\Support\Stock;

use App\Models\Product;
use App\Models\StockBatch;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Support\Numbering\DocumentNumber;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock sent from one store of the account to another. Numbered by the sending store: SK10/2627/T0001.
 *
 *  1. send    (sending store):   stock goes out at its average cost ("transfer_out"); status in_transit.
 *  2. receive (receiving store): the same quantities come in at the same unit cost ("transfer_in").
 *     or
 *  2. cancel  (sending store, only while in transit): the stock comes back at the same unit cost.
 *
 * Each step runs in the context of the store whose stock moves, so row-level security lets each
 * store write only its own stock. Anything short on arrival is fixed with a stock count.
 *
 * Batch-tracked products (Phase 12E) leave first expiry first; stock_transfer_batches records which
 * batches went, and they arrive (or come back) as the same batch numbers, expiry dates and MRPs.
 */
class StockTransferService
{
    public const DOC_TYPE = 'stock_transfer';

    public const MARK = 'T';

    public function __construct(
        private readonly TenantContext $context,
        private readonly StockLedger $ledger,
        private readonly DocumentNumber $numbers,
    ) {}

    /** @param list<array{product_id: string, qty: string|int|float}> $lines */
    public function send(string $toStoreId, string $date, array $lines, ?string $notes, ?int $userId): StockTransfer
    {
        $storeId = $this->context->requireCurrentStoreId();
        $sentOn = Carbon::parse($date);
        $movedAt = $sentOn->isToday() ? now() : $sentOn->copy()->endOfDay();

        return DB::transaction(function () use ($storeId, $toStoreId, $sentOn, $movedAt, $lines, $notes, $userId): StockTransfer {
            $products = Product::query()->whereIn('id', array_column($lines, 'product_id'))->get()->keyBy('id');
            $this->ledger->lock($products->filter(fn (Product $p) => $p->track_stock)->keys());

            $transfer = StockTransfer::query()->create([
                'store_id' => $storeId,
                'to_store_id' => $toStoreId,
                'number' => $this->numbers->next(self::DOC_TYPE, '0', $sentOn, self::MARK),
                'status' => StockTransfer::IN_TRANSIT,
                'sent_on' => $sentOn->toDateString(),
                'notes' => $notes,
                'sent_by' => $userId,
            ]);

            $total = '0';
            foreach ($lines as $index => $line) {
                /** @var Product|null $product */
                $product = $products[$line['product_id']] ?? null;
                if ($product === null || ! $product->track_stock) {
                    throw ValidationException::withMessages(["lines.{$index}.product_id" => __('This product does not track stock.')]);
                }
                $qty = StockLedger::dec($line['qty'], 3);

                try {
                    $movements = $this->ledger->moveAll($product, [
                        'type' => 'transfer_out',
                        'qty' => bcmul($qty, '-1', 3),
                        'source_type' => 'stock_transfer',
                        'source_id' => $transfer->id,
                        'reference' => $transfer->number,
                        'created_by' => $userId,
                        'moved_at' => $movedAt,
                    ]);
                } catch (InsufficientStock $e) {
                    throw ValidationException::withMessages(["lines.{$index}.qty" => $e->getMessage()]);
                }
                $movement = $movements[count($movements) - 1];

                $value = bcround(bcmul($qty, $movement->unit_cost, 6), 2);
                $total = bcadd($total, $value, 2);

                /** @var StockTransferItem $item */
                $item = $transfer->items()->create([
                    'store_id' => $storeId,
                    'to_store_id' => $toStoreId,
                    'product_id' => $product->id,
                    'line_no' => $index + 1,
                    'qty' => $qty,
                    'unit_cost' => $movement->unit_cost,
                    'value' => $value,
                ]);

                foreach ($movements as $m) {
                    if ($m->batch_id === null) {
                        continue;
                    }
                    $item->batches()->create([
                        'store_id' => $storeId,
                        'to_store_id' => $toStoreId,
                        'batch_no' => $m->batch_no,
                        'expiry_date' => $m->expiry_date?->toDateString(),
                        'mrp' => StockBatch::query()->whereKey($m->batch_id)->value('mrp'),
                        'qty' => bcmul($m->qty, '-1', 3),
                    ]);
                }
            }

            $transfer->update(['item_count' => count($lines), 'value' => $total]);

            return $transfer;
        });
    }

    public function receive(StockTransfer $transfer, ?int $userId): void
    {
        if ($transfer->to_store_id !== $this->context->requireCurrentStoreId()) {
            throw ValidationException::withMessages(['transfer' => __('Only the receiving store can receive this transfer.')]);
        }

        DB::transaction(function () use ($transfer, $userId): void {
            $this->lockInTransit($transfer);
            $this->bringIn($transfer, $userId, null);
            $transfer->update(['status' => StockTransfer::RECEIVED, 'received_by' => $userId, 'received_at' => now()]);
        });
    }

    public function cancel(StockTransfer $transfer, ?int $userId): void
    {
        if ($transfer->store_id !== $this->context->requireCurrentStoreId()) {
            throw ValidationException::withMessages(['transfer' => __('Only the sending store can cancel this transfer.')]);
        }

        DB::transaction(function () use ($transfer, $userId): void {
            $this->lockInTransit($transfer);
            $this->bringIn($transfer, $userId, __('Transfer :number cancelled', ['number' => $transfer->number]));
            $transfer->update(['status' => StockTransfer::CANCELLED, 'cancelled_by' => $userId, 'cancelled_at' => now()]);
        });
    }

    /** Lock the transfer row so it can be received or cancelled only once. */
    private function lockInTransit(StockTransfer $transfer): void
    {
        $status = DB::selectOne('SELECT status FROM stock_transfers WHERE id = ? FOR UPDATE', [$transfer->id])?->status;
        if ($status !== StockTransfer::IN_TRANSIT) {
            throw ValidationException::withMessages(['transfer' => __('This transfer is no longer in transit.')]);
        }
    }

    /** Stock comes into the current store at the unit cost it left with. */
    private function bringIn(StockTransfer $transfer, ?int $userId, mixed $note): void
    {
        $transfer->load(['items.product', 'items.batches']);
        $this->ledger->lock($transfer->items->pluck('product_id'));

        foreach ($transfer->items as $item) {
            /** @var StockTransferItem $item */
            if ($item->product === null) {
                continue;
            }
            $movement = [
                'type' => 'transfer_in',
                'qty' => $item->qty,
                'unit_cost' => $item->unit_cost,
                'source_type' => 'stock_transfer',
                'source_id' => $transfer->id,
                'source_line_id' => $item->id,
                'reference' => $transfer->number,
                'note' => is_string($note) ? $note : null,
                'created_by' => $userId,
            ];
            if ($item->batches->isEmpty()) {
                $this->ledger->move($item->product, $movement);

                continue;
            }
            foreach ($item->batches as $batch) {
                $this->ledger->move($item->product, [...$movement, 'qty' => $batch->qty, 'batch' => [
                    'batch_no' => $batch->batch_no,
                    'expiry_date' => $batch->expiry_date?->toDateString(),
                    'mrp' => $batch->mrp,
                ]]);
            }
        }
    }
}
