<?php

namespace App\Support\Stock;

use App\Models\Processing;
use App\Models\Product;
use App\Support\Money\Price;
use App\Support\Numbering\DocumentNumber;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Processing turns raw items into finished ones, e.g. 10 kg whole chicken → 7 kg curry cut + 2 kg
 * liver, or a 50 kg rice bag → 50 × 1 kg packs. Numbered SK10/2627/Y0001.
 *
 *  - Inputs go out at their average cost ("processing_out"); their total is the cost to carry.
 *  - Outputs come in ("processing_in") sharing that cost by sales value (qty × selling price),
 *    so a cut that sells for more carries more of the cost. Without prices, by quantity.
 *  - Yield % = output qty ÷ input qty; the gap is the loss in processing.
 */
class ProcessingService
{
    public const DOC_TYPE = 'processing';

    public const MARK = 'Y';

    public function __construct(
        private readonly TenantContext $context,
        private readonly StockLedger $ledger,
        private readonly DocumentNumber $numbers,
    ) {}

    /**
     * @param  list<array{product_id: string, qty: string|int|float}>  $inputs
     * @param  list<array{product_id: string, qty: string|int|float}>  $outputs
     */
    public function record(string $date, array $inputs, array $outputs, ?string $notes, ?int $userId): Processing
    {
        $storeId = $this->context->requireCurrentStoreId();
        $processedOn = Carbon::parse($date);
        $movedAt = $processedOn->isToday() ? now() : $processedOn->copy()->endOfDay();

        return DB::transaction(function () use ($storeId, $processedOn, $movedAt, $inputs, $outputs, $notes, $userId): Processing {
            $ids = [...array_column($inputs, 'product_id'), ...array_column($outputs, 'product_id')];
            $products = Product::query()->whereIn('id', $ids)->get()->keyBy('id');
            $this->ledger->lock($products->filter(fn (Product $p) => $p->track_stock)->keys());

            $processing = Processing::query()->create([
                'number' => $this->numbers->next(self::DOC_TYPE, '0', $processedOn, self::MARK),
                'processed_on' => $processedOn->toDateString(),
                'notes' => $notes,
                'created_by' => $userId,
            ]);

            $common = [
                'source_type' => 'processing',
                'source_id' => $processing->id,
                'reference' => $processing->number,
                'created_by' => $userId,
                'moved_at' => $movedAt,
            ];
            $lineNo = 0;

            // 1. Raw items out at average cost.
            $inputQty = '0';
            $inputValue = '0';
            foreach ($inputs as $index => $line) {
                $product = $this->product($products, $line['product_id'], "inputs.{$index}.product_id");
                $qty = StockLedger::dec($line['qty'], 3);

                try {
                    $movement = $this->ledger->move($product, ['type' => 'processing_out', 'qty' => bcmul($qty, '-1', 3), ...$common]);
                } catch (InsufficientStock $e) {
                    throw ValidationException::withMessages(["inputs.{$index}.qty" => $e->getMessage()]);
                }

                $value = bcround(bcmul($qty, $movement->unit_cost, 6), 2);
                $inputQty = bcadd($inputQty, $qty, 3);
                $inputValue = bcadd($inputValue, $value, 2);

                $processing->items()->create([
                    'store_id' => $storeId, 'direction' => 'in', 'product_id' => $product->id, 'line_no' => ++$lineNo,
                    'qty' => $qty, 'unit_cost' => $movement->unit_cost, 'value' => $value,
                ]);
            }

            // 2. Share the cost over the outputs by sales value (or quantity when nothing has a price).
            $lines = [];
            foreach ($outputs as $index => $line) {
                $product = $this->product($products, $line['product_id'], "outputs.{$index}.product_id");
                $qty = StockLedger::dec($line['qty'], 3);
                $lines[] = ['product' => $product, 'qty' => $qty, 'weight' => bcmul($qty, Price::of($product->selling_price), 6)];
            }
            $totalWeight = array_reduce($lines, fn (string $sum, array $l) => bcadd($sum, $l['weight'], 6), '0');
            if (bccomp($totalWeight, '0', 6) === 0) {
                foreach ($lines as $i => $l) {
                    $lines[$i]['weight'] = $l['qty'];
                }
                $totalWeight = array_reduce($lines, fn (string $sum, array $l) => bcadd($sum, $l['weight'], 6), '0');
            }

            // 3. Finished items in; the last line takes the rounding so values add up to the input cost.
            $outputQty = '0';
            $allocated = '0';
            $last = count($lines) - 1;
            foreach ($lines as $i => $l) {
                $share = bcdiv($l['weight'], $totalWeight, 8);
                $value = $i === $last ? bcsub($inputValue, $allocated, 2) : bcround(bcmul($inputValue, $share, 8), 2);
                $allocated = bcadd($allocated, $value, 2);
                $unitCost = bcround(bcdiv($value, $l['qty'], 8), 4);

                $this->ledger->move($l['product'], ['type' => 'processing_in', 'qty' => $l['qty'], 'unit_cost' => $unitCost, ...$common]);
                $outputQty = bcadd($outputQty, $l['qty'], 3);

                $processing->items()->create([
                    'store_id' => $storeId, 'direction' => 'out', 'product_id' => $l['product']->id, 'line_no' => ++$lineNo,
                    'qty' => $l['qty'], 'unit_cost' => $unitCost, 'value' => $value,
                    'cost_share_pct' => bcround(bcmul($share, '100', 6), 2),
                ]);
            }

            $yield = bccomp($inputQty, '0', 3) > 0 ? bcround(bcmul(bcdiv($outputQty, $inputQty, 8), '100', 6), 2) : '0';

            $processing->update([
                'input_qty' => $inputQty,
                'output_qty' => $outputQty,
                'input_value' => $inputValue,
                'yield_pct' => bccomp($yield, '9999.99', 2) > 0 ? '9999.99' : $yield,
            ]);

            return $processing;
        });
    }

    /** @param Collection<string, Product> $products */
    private function product($products, string $id, string $field): Product
    {
        $product = $products->get($id);
        if ($product === null || ! $product->track_stock) {
            throw ValidationException::withMessages([$field => __('This product does not track stock.')]);
        }

        return $product;
    }
}
