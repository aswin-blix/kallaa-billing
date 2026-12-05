<?php

namespace App\Support\Stock;

use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\StockBatch;
use App\Support\Numbering\DocumentNumber;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock counts and wastage. Both are numbered SK10/2627/A0001 and cannot be edited or cancelled:
 * a mistake is corrected by a new count, so the ledger always tells the true story.
 *
 *  - count:   each line says what was counted; stock moves by (counted − current) as an "adjustment".
 *             Extra stock found comes in at the current average cost (or the purchase price when
 *             there is no average yet); missing stock goes out at the average cost.
 *  - wastage: each line removes a quantity with a reason, at the average cost, as "wastage".
 *
 * Batch-tracked products (Phase 12E): a line may name one batch. A count then sets that batch, and a
 * write-off takes from it even if it has expired (that is how expired goods leave the shelf). A line
 * with no batch counts the product as a whole: extra stock goes to the "no batch" row, missing stock
 * comes off first expiry first.
 */
class StockAdjustmentService
{
    public const DOC_TYPE = 'stock_adjustment';

    public const MARK = 'A';

    public function __construct(
        private readonly TenantContext $context,
        private readonly StockLedger $ledger,
        private readonly DocumentNumber $numbers,
    ) {}

    /**
     * @param  'count'|'wastage'  $kind
     * @param  list<array{product_id: string, batch_id?: string|null, counted_qty?: string|int|float|null, qty?: string|int|float|null, reason?: string|null}>  $lines
     */
    public function record(string $kind, string $date, array $lines, ?string $notes, ?int $userId): StockAdjustment
    {
        $storeId = $this->context->requireCurrentStoreId();
        $adjustedOn = Carbon::parse($date);
        $movedAt = $adjustedOn->isToday() ? now() : $adjustedOn->copy()->endOfDay();

        return DB::transaction(function () use ($kind, $adjustedOn, $movedAt, $lines, $notes, $userId, $storeId): StockAdjustment {
            $products = Product::query()->whereIn('id', array_column($lines, 'product_id'))->get()->keyBy('id');
            // Locked (and created if new) before reading "before" quantities, so two counts can't both start from 0.
            $this->ledger->lock($products->filter(fn (Product $p) => $p->track_stock)->keys());

            $adjustment = StockAdjustment::query()->create([
                'number' => $this->numbers->next(self::DOC_TYPE, '0', $adjustedOn, self::MARK),
                'kind' => $kind,
                'adjusted_on' => $adjustedOn->toDateString(),
                'item_count' => 0,
                'value' => '0',
                'notes' => $notes,
                'created_by' => $userId,
            ]);

            $total = '0';
            $lineNo = 0;

            foreach ($lines as $index => $line) {
                /** @var Product|null $product */
                $product = $products[$line['product_id']] ?? null;
                if ($product === null || ! $product->track_stock) {
                    throw ValidationException::withMessages(["lines.{$index}.product_id" => __('This product does not track stock.')]);
                }

                [$before, $avg] = $this->lockStock($storeId, $product->id);
                $batch = null;
                if (! empty($line['batch_id'])) {
                    $batch = $product->track_batches
                        ? StockBatch::query()->whereKey($line['batch_id'])->where('product_id', $product->id)->first()
                        : null;
                    if ($batch === null) {
                        throw ValidationException::withMessages(["lines.{$index}.batch_id" => __('Choose a batch of this product.')]);
                    }
                    $before = StockLedger::dec($batch->qty, 3);
                }

                if ($kind === 'count') {
                    $counted = StockLedger::dec($line['counted_qty'] ?? null, 3);
                    $qty = bcsub($counted, $before, 3);
                    $cost = bccomp($qty, '0', 3) > 0 && bccomp($avg, '0', 4) <= 0
                        ? $product->perStockUnit($product->purchase_price)
                        : $avg;
                } else {
                    $counted = null;
                    $qty = bcmul(StockLedger::dec($line['qty'] ?? null, 3), '-1', 3);
                    $cost = $avg;
                }

                if (bccomp($qty, '0', 3) !== 0) {
                    try {
                        $movement = $this->ledger->move($product, [
                            'type' => $kind === 'count' ? 'adjustment' : 'wastage',
                            'qty' => $qty,
                            'unit_cost' => $cost,
                            'batch_id' => $batch?->id,
                            // A count sets stock to what is on the shelf, so it is never refused.
                            'allow_negative' => $kind === 'count' || $product->allow_negative_stock,
                            'source_type' => 'stock_adjustment',
                            'source_id' => $adjustment->id,
                            'reference' => $adjustment->number,
                            'note' => $kind === 'wastage' ? $this->reasonLabel($line['reason'] ?? null) : null,
                            'created_by' => $userId,
                            'moved_at' => $movedAt,
                        ]);
                    } catch (InsufficientStock $e) {
                        throw ValidationException::withMessages(["lines.{$index}.qty" => $e->getMessage()]);
                    }
                    $cost = $movement->unit_cost;
                }

                $value = bcround(bcmul($qty, $cost, 6), 2);
                $total = bcadd($total, $value, 2);

                $adjustment->items()->create([
                    'store_id' => $storeId,
                    'product_id' => $product->id,
                    'batch_id' => $batch?->id,
                    'line_no' => ++$lineNo,
                    'qty_before' => $before,
                    'counted_qty' => $counted,
                    'qty' => $qty,
                    'unit_cost' => $cost,
                    'value' => $value,
                    'reason' => $kind === 'wastage' ? ($line['reason'] ?? 'other') : null,
                ]);
            }

            $adjustment->update(['item_count' => $lineNo, 'value' => $total]);

            return $adjustment;
        });
    }

    /**
     * Current quantity and average cost, with the row locked until the transaction ends.
     *
     * @return array{0: numeric-string, 1: numeric-string}
     */
    private function lockStock(string $storeId, string $productId): array
    {
        $row = DB::selectOne('SELECT qty, avg_cost FROM product_stocks WHERE store_id = ? AND product_id = ? FOR UPDATE', [$storeId, $productId]);

        return [StockLedger::dec($row->qty ?? null, 3), StockLedger::dec($row->avg_cost ?? null, 4)];
    }

    private function reasonLabel(?string $reason): string
    {
        $label = StockAdjustment::REASON_LABELS[$reason ?? 'other'] ?? 'Other';
        $translated = __($label);

        return is_string($translated) ? $translated : $label;
    }
}
