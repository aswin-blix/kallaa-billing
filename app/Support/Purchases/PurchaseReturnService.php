<?php

namespace App\Support\Purchases;

use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Cash\ClosedDays;
use App\Support\Gst\Gstr1Builder;
use App\Support\Numbering\DocumentNumber;
use App\Support\Returns\LineShare;
use App\Support\Stock\InsufficientStock;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Goods of a posted purchase sent back to the supplier (Phase 12D): a debit note (SK10/2627/P0001).
 *
 * Each line is valued as its share of the purchase line. The paid quantity carries the value and goes
 * back first; free goods sent back after it carry none. Other charges (freight) are not given back.
 * Stock leaves at the line's landed cost, taking that cost out of the average (like cancelling).
 *
 * The value first comes off what the store still owes on the purchase; the rest the supplier pays back,
 * by a payment method chosen at the time.
 */
class PurchaseReturnService
{
    public const DOC_TYPE = 'purchase_return';

    public const MARK = 'P';

    public function __construct(
        private readonly TenantContext $context,
        private readonly StockLedger $ledger,
        private readonly DocumentNumber $numbers,
        private readonly ClosedDays $closedDays,
    ) {}

    /**
     * What earlier returns took of each purchase line, by purchase item id.
     *
     * @return array<string, array{qty: numeric-string, line_total: numeric-string, taxable: numeric-string}>
     */
    public static function returnedByLine(string $purchaseId): array
    {
        $out = [];
        $rows = DB::table('purchase_return_items as ri')
            ->join('purchase_returns as r', 'r.id', '=', 'ri.purchase_return_id')
            ->where('r.purchase_id', $purchaseId)
            ->groupBy('ri.purchase_item_id')
            ->selectRaw('ri.purchase_item_id, sum(ri.qty) as qty, sum(ri.line_total) as line_total, sum(ri.taxable_amount) as taxable')
            ->get();
        foreach ($rows as $row) {
            $out[(string) $row->purchase_item_id] = [
                'qty' => StockLedger::dec((string) $row->qty, 3),
                'line_total' => StockLedger::dec((string) $row->line_total, 2),
                'taxable' => StockLedger::dec((string) $row->taxable, 2),
            ];
        }

        return $out;
    }

    /**
     * @param  array{items: list<array{purchase_item_id: string, qty: mixed, unit?: string|null}>, refund_method_id?: string|null, refund_reference?: string|null, reason?: string|null}  $data
     */
    public function create(Purchase $purchase, array $data, User $user): PurchaseReturn
    {
        return DB::transaction(function () use ($purchase, $data, $user): PurchaseReturn {
            /** @var Purchase $locked */
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($locked->store_id !== $this->context->requireCurrentStoreId()) {
                throw ValidationException::withMessages(['purchase' => __('Switch to the store this purchase belongs to first.')]);
            }
            if (! $locked->isPosted()) {
                throw ValidationException::withMessages(['purchase' => __('Only posted purchases can be returned.')]);
            }

            /** @var Collection<string, PurchaseItem> $items */
            $items = $locked->items()->with(['product.unit', 'product.secondaryUnit'])->get()->keyBy('id');
            $returned = self::returnedByLine($locked->id);

            $lines = [];
            foreach ($data['items'] as $i => $input) {
                $qty = StockLedger::dec($input['qty'] ?? 0, 3);
                if (bccomp($qty, '0', 3) <= 0) {
                    continue;
                }
                $item = $items->get((string) $input['purchase_item_id']);
                if ($item === null) {
                    throw ValidationException::withMessages(["items.{$i}.qty" => __('That item is not on this purchase.')]);
                }
                /** @var Product $product */
                $product = $item->product;
                // Typed in strips: counted in the line's own pack size (decision #111).
                $qty = $item->fromTypedUnit($qty, $input['unit'] ?? null);
                $before = $returned[$item->id] ?? ['qty' => '0.000', 'line_total' => '0.00', 'taxable' => '0.00'];
                $received = bcadd($item->qty, $item->free_qty, 3);
                $left = bcsub($received, $before['qty'], 3);
                if (bccomp($qty, $left, 3) > 0) {
                    throw ValidationException::withMessages(["items.{$i}.qty" => __('Only :qty of :item can still be returned.', ['qty' => $item->labelOf($left), 'item' => $product->name])]);
                }
                $decimals = (int) ($product->unit->decimals ?? 0);
                if (bccomp($qty, bcround($qty, $decimals), 3) !== 0) {
                    throw ValidationException::withMessages(["items.{$i}.qty" => __(':item is counted in whole numbers.', ['item' => $product->name])]);
                }

                $after = bcadd($before['qty'], $qty, 3);
                $lineTotal = LineShare::of($item->line_total, $before['line_total'], $after, $item->qty);
                $taxable = LineShare::of($item->taxable_amount, $before['taxable'], $after, $item->qty);
                if (bccomp($taxable, $lineTotal, 2) > 0) {
                    $taxable = $lineTotal;
                }
                $lines[] = ['item' => $item, 'qty' => $qty, 'line_total' => $lineTotal, 'taxable_amount' => $taxable, 'tax_amount' => bcsub($lineTotal, $taxable, 2)];
            }
            if ($lines === []) {
                throw ValidationException::withMessages(['items' => __('Enter how many of an item go back.')]);
            }

            $sum = ['taxable' => '0.00', 'tax' => '0.00', 'total' => '0.00', 'qty' => '0.000', 'cost' => '0.00'];
            foreach ($lines as $line) {
                $sum['taxable'] = bcadd($sum['taxable'], $line['taxable_amount'], 2);
                $sum['tax'] = bcadd($sum['tax'], $line['tax_amount'], 2);
                $sum['total'] = bcadd($sum['total'], $line['line_total'], 2);
                $sum['qty'] = bcadd($sum['qty'], $line['qty'], 3);
                if ($line['item']->product?->track_stock) {
                    $sum['cost'] = bcadd($sum['cost'], bcround(bcmul($line['qty'], $line['item']->unit_cost, 8), 2), 2);
                }
            }

            // Never more than is left of the purchase's total (its other charges may have been a deduction).
            $leftTotal = bcsub($locked->grand_total, $locked->returned_amount, 2);
            $grand = bcround($sum['total'], 0);
            if (bccomp($grand, $leftTotal, 2) > 0) {
                $grand = $leftTotal;
            }

            $balance = $locked->balance_due;
            $dueReduced = bccomp($grand, $balance, 2) <= 0 ? $grand : $balance;
            $refund = bcsub($grand, $dueReduced, 2);
            $today = BusinessTime::local(now());

            $method = null;
            if (bccomp($refund, '0', 2) > 0) {
                $methodId = (string) ($data['refund_method_id'] ?? '');
                $method = $methodId === '' ? null : PaymentMethod::query()->whereKey($methodId)->where('is_active', true)->first();
                if ($method === null) {
                    throw ValidationException::withMessages(['refund_method_id' => __('Choose how the supplier pays the money back.')]);
                }
                if ($method->kind === 'cash') {
                    $this->closedDays->guard($today, 'refund_method_id');
                }
            }

            $number = $this->numbers->next(self::DOC_TYPE, '0', $today, self::MARK);
            if (strlen($number) > DocumentNumber::MAX_MARKED_LENGTH) {
                throw ValidationException::withMessages(['purchase' => __('This store has used every return number for this financial year. Contact support.')]);
            }

            $split = Gstr1Builder::split($sum['tax'], $locked->is_interstate);
            /** @var PurchaseReturn $return */
            $return = PurchaseReturn::query()->create([
                'store_id' => $locked->store_id,
                'purchase_id' => $locked->id,
                'supplier_id' => $locked->supplier_id,
                'number' => $number,
                'return_date' => $today->format('Y-m-d'),
                'is_interstate' => $locked->is_interstate,
                'item_count' => count($lines),
                'total_qty' => $sum['qty'],
                'taxable_amount' => $sum['taxable'],
                'cgst_amount' => $split['cgst'],
                'sgst_amount' => $split['sgst'],
                'igst_amount' => $split['igst'],
                'round_off' => bcsub($grand, $sum['total'], 2),
                'grand_total' => $grand,
                'due_reduced' => $dueReduced,
                'refund_amount' => $refund,
                'refund_method_id' => $method?->id,
                'refund_kind' => $method?->kind,
                'refund_reference' => $method ? (($data['refund_reference'] ?? null) ?: null) : null,
                'cost_amount' => $sum['cost'],
                'reason' => ($data['reason'] ?? null) ?: null,
                'created_by' => $user->id,
            ]);

            $tracked = collect($lines)->filter(fn (array $l) => (bool) $l['item']->product?->track_stock);
            $this->ledger->lock($tracked->map(fn (array $l) => $l['item']->product_id));
            foreach ($lines as $n => $line) {
                /** @var PurchaseItem $item */
                $item = $line['item'];
                $return->items()->create([
                    'store_id' => $return->store_id,
                    'purchase_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'line_no' => $n + 1,
                    'qty' => $line['qty'],
                    'gst_rate' => $item->gst_rate,
                    'taxable_amount' => $line['taxable_amount'],
                    'tax_amount' => $line['tax_amount'],
                    'line_total' => $line['line_total'],
                    'unit_cost' => $item->unit_cost,
                    'batch_no' => $item->batch_no,
                ]);
                /** @var Product $product */
                $product = $item->product;
                if (! $product->track_stock) {
                    continue;
                }
                try {
                    $this->ledger->move($product, [
                        'type' => 'purchase_return',
                        'qty' => bcmul($line['qty'], '-1', 3),
                        'unit_cost' => $item->unit_cost,
                        'reverses_cost' => true,
                        // Goods go back from the batch they came in with (first expiry first if none was recorded).
                        'batch' => ['batch_no' => $item->batch_no],
                        'batch_no' => $item->batch_no,
                        'source_type' => 'purchase_return',
                        'source_line_id' => $item->id,
                        'source_id' => $return->id,
                        'reference' => $number,
                        'note' => __('Sent back from purchase :number', ['number' => (string) $locked->number]),
                        'created_by' => $user->id,
                    ]);
                } catch (InsufficientStock $e) {
                    throw ValidationException::withMessages(['items' => $e->getMessage()]);
                }
            }

            $locked->forceFill([
                'returned_amount' => bcadd($locked->returned_amount, $grand, 2),
                'paid_amount' => bcsub($locked->paid_amount, $refund, 2),
            ])->save();

            return $return->refresh();
        });
    }
}
