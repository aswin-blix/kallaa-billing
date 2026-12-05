<?php

namespace App\Support\Purchases;

use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchasePayment;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\Supplier;
use App\Support\Cash\ClosedDays;
use App\Support\Catalogue\PriceHistory;
use App\Support\Numbering\DocumentNumber;
use App\Support\Stock\Batches;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Draft → Posted → Cancelled lifecycle of a supplier purchase.
 *
 * Posting gives the purchase its number, adds stock at landed unit cost (updating
 * the weighted average), updates catalogue prices and records any payment made now.
 * Cancelling reverses the stock at the same cost; payments stay on record as supplier credit.
 */
class PurchaseService
{
    public const DOC_TYPE = 'purchase';

    public function __construct(
        private readonly TenantContext $context,
        private readonly PurchaseCalculator $calculator,
        private readonly StockLedger $ledger,
        private readonly DocumentNumber $numbers,
        private readonly PriceHistory $history,
        private readonly ClosedDays $closedDays,
    ) {}

    /**
     * Create or replace a draft from validated form data.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveDraft(?Purchase $purchase, array $data, ?int $userId): Purchase
    {
        if ($purchase) {
            $this->guardStore($purchase);
        }
        if ($purchase && ! $purchase->isDraft()) {
            throw ValidationException::withMessages(['purchase' => __('Only draft purchases can be edited.')]);
        }

        return DB::transaction(function () use ($purchase, $data, $userId): Purchase {
            $store = Store::query()->findOrFail($this->context->requireCurrentStoreId());
            /** @var Supplier $supplier */
            $supplier = Supplier::query()->findOrFail((string) $data['supplier_id']);

            /** @var list<array<string, mixed>> $lines */
            $lines = array_values($data['items']);
            // Rates, MRP and selling price on a line are for one of the product's price units (a strip of 15
            // tablets when its prices are per pack, decision #108); the quantity is in stock units.
            $products = Product::query()->with('unit:id,short_name,decimals', 'secondaryUnit:id,short_name')
                ->whereIn('id', array_column($lines, 'product_id'))->get()->keyBy('id');
            foreach ($lines as $i => $line) {
                $product = $products->get((string) $line['product_id']);
                $lines[$i] = $this->inStockUnits($line, $product, $i);
                $lines[$i]['rate_per'] = $product?->pricePer() ?? '1';
            }
            try {
                $result = $this->calculator->calculate(
                    $lines,
                    (bool) $data['prices_include_tax'],
                    $this->isInterstate($store, $supplier),
                    $data['other_charges'] ?? 0,
                    $store->chargesGst(),
                );
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['other_charges' => __('A deduction can\'t be more than the value of the goods.')]);
            }

            $purchase ??= new Purchase(['status' => Purchase::DRAFT, 'created_by' => $userId]);
            $purchase->fill([
                'supplier_id' => $supplier->id,
                'supplier_invoice_no' => $data['supplier_invoice_no'] ?? null,
                'supplier_invoice_date' => $data['supplier_invoice_date'] ?? null,
                'purchase_date' => $data['purchase_date'],
                'is_interstate' => $this->isInterstate($store, $supplier),
                'prices_include_tax' => (bool) $data['prices_include_tax'],
                'notes' => $data['notes'] ?? null,
                ...$result['totals'],
            ]);
            $purchase->save();

            $purchase->items()->delete();
            foreach ($result['lines'] as $i => $calculated) {
                $input = $lines[$i];
                $purchase->items()->create([
                    'store_id' => $purchase->store_id,
                    'product_id' => $input['product_id'],
                    'line_no' => $i + 1,
                    'unit_factor' => $input['unit_factor'],
                    ...array_diff_key($calculated, ['gross_amount' => true, 'discount_amount' => true]),
                    'batch_no' => Batches::normalise($input['batch_no'] ?? null),
                    'expiry_date' => ($input['expiry_date'] ?? null) ?: null,
                    'mrp' => ($input['mrp'] ?? null) === '' ? null : ($input['mrp'] ?? null),
                    'selling_price' => ($input['selling_price'] ?? null) === '' ? null : ($input['selling_price'] ?? null),
                ]);
            }

            return $purchase->refresh();
        });
    }

    /**
     * A line typed in packs ("10 strips + 1 free"): quantities in stock units (150 + 15 tablets) and the
     * pack size kept as unit_factor, so the purchase shows again as strips. A line in stock units has 1.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function inStockUnits(array $line, ?Product $product, int $i): array
    {
        $factor = $product?->secondary_unit_factor;
        if (($line['unit'] ?? 'base') !== 'pack' || $product === null || $factor === null) {
            return [...$line, 'unit_factor' => '1'];
        }
        $factor = StockLedger::dec($factor, 4);
        $qty = bcmul(StockLedger::dec(self::scalar($line['qty'] ?? 0), 3), $factor, 7);
        $free = bcmul(StockLedger::dec(self::scalar($line['free_qty'] ?? 0), 3), $factor, 7);
        $decimals = (int) ($product->unit->decimals ?? 0);
        foreach (['qty' => $qty, 'free_qty' => $free] as $field => $value) {
            // The same ceiling as a quantity typed in stock units.
            if (bccomp($value, '9999999', 7) > 0) {
                throw ValidationException::withMessages(["items.{$i}.{$field}" => __('One line can hold at most 9999999 :unit.', ['unit' => $product->unit->short_name])]);
            }
            if (bccomp($value, bcround($value, min($decimals, 3)), 7) !== 0) {
                throw ValidationException::withMessages(["items.{$i}.{$field}" => __(':qty :pack of :product is :units :unit; :unit are counted whole. Type it in :unit instead.', [
                    'qty' => self::trimmed(StockLedger::dec(self::scalar($line[$field] ?? 0), 3)), 'pack' => $product->secondaryUnit->short_name,
                    'product' => $product->name, 'units' => self::trimmed($value), 'unit' => $product->unit->short_name,
                ])]);
            }
        }

        return [...$line, 'qty' => bcround($qty, 3), 'free_qty' => bcround($free, 3), 'unit_factor' => $factor];
    }

    /** "22.5000000" → "22.5", "150.000" → "150". */
    private static function trimmed(string $decimal): string
    {
        return str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal;
    }

    private static function scalar(mixed $value): string|int|float|null
    {
        return is_string($value) || is_int($value) || is_float($value) ? $value : null;
    }

    /**
     * @param  array{amount?: mixed, payment_method_id?: string|null, reference?: string|null}  $payment
     */
    public function post(Purchase $purchase, ?int $userId, array $payment = []): Purchase
    {
        return DB::transaction(function () use ($purchase, $userId, $payment): Purchase {
            /** @var Purchase $locked */
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $this->guardStore($locked);

            if (! $locked->isDraft()) {
                throw ValidationException::withMessages(['purchase' => __('This purchase is already posted.')]);
            }

            $items = $locked->items()->with('product')->get();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => __('Add at least one item.')]);
            }

            $number = $this->numbers->next(self::DOC_TYPE, '0', $locked->purchase_date);
            $movedAt = $locked->purchase_date->copy()->setTimeFrom(now());
            $this->ledger->lock($items->filter(fn (PurchaseItem $i): bool => $i->product !== null && $i->product->track_stock)->pluck('product_id'));

            foreach ($items as $item) {
                /** @var Product $product */
                $product = $item->product;

                // Saved while the product was priced another way (per unit, now per strip): its MRP and selling
                // price would be read wrongly. Saving the draft again takes the product's current prices.
                if (bccomp($item->rate_per, $product->pricePer(), 4) !== 0) {
                    throw ValidationException::withMessages(['items' => __(':product is now priced per :basis. Open this purchase, check its line and save it again.', [
                        'product' => $product->name, 'basis' => $product->prices_per_pack ? __('pack') : __('unit'),
                    ])]);
                }

                if ($product->track_batches && ($item->batch_no === null || $item->expiry_date === null)) {
                    $message = __('Enter the batch number and expiry date of :product.', ['product' => $product->name]);
                    // The form shows it on the line's own field too.
                    $field = 'items.'.($item->line_no - 1).'.'.($item->batch_no === null ? 'batch_no' : 'expiry_date');

                    throw ValidationException::withMessages(['items' => $message, $field => $message]);
                }

                if ($product->track_stock) {
                    $this->ledger->move($product, [
                        'type' => 'purchase',
                        'qty' => bcadd($item->qty, $item->free_qty, 3),
                        'unit_cost' => $item->unit_cost,
                        'batch' => ['batch_no' => $item->batch_no, 'expiry_date' => $item->expiry_date?->toDateString(), 'mrp' => $item->mrp ?? $product->mrp],
                        'batch_no' => $item->batch_no,
                        'expiry_date' => $item->expiry_date?->toDateString(),
                        'source_type' => 'purchase',
                        'source_id' => $locked->id,
                        'reference' => $number,
                        'created_by' => $userId,
                        'moved_at' => $movedAt,
                    ]);
                }

                $this->updateCatalogue($product, $item->unit_cost, $item->mrp, $item->selling_price, $userId);
            }

            $locked->forceFill([
                'number' => $number,
                'status' => Purchase::POSTED,
                'posted_by' => $userId,
                'posted_at' => now(),
            ])->save();

            $amount = StockLedger::dec($payment['amount'] ?? 0, 2);
            if (bccomp($amount, '0', 2) > 0) {
                // Paid on the purchase date: not into a day whose cash is already closed.
                $this->closedDays->guard($locked->purchase_date, 'paid_now');
                $this->addPayment($locked, [...$payment, 'amount' => $amount, 'paid_on' => $locked->purchase_date->toDateString()], $userId);
            }

            return $locked->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data  amount, paid_on, payment_method_id, reference
     */
    public function addPayment(Purchase $purchase, array $data, ?int $userId): PurchasePayment
    {
        return DB::transaction(function () use ($purchase, $data, $userId): PurchasePayment {
            /** @var Purchase $locked */
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $this->guardStore($locked);

            if (! $locked->isPosted()) {
                throw ValidationException::withMessages(['amount' => __('Payments can only be added to posted purchases.')]);
            }

            $paidOn = (string) ($data['paid_on'] ?? now()->toDateString());
            $this->closedDays->guard($paidOn, 'paid_on');

            $amount = StockLedger::dec($data['amount'], 2);
            if (bccomp($amount, $locked->balance_due, 2) > 0) {
                throw ValidationException::withMessages(['amount' => __('That is more than the balance due (:due).', ['due' => $locked->balance_due])]);
            }

            $payment = $locked->payments()->create([
                'store_id' => $locked->store_id,
                'supplier_id' => $locked->supplier_id,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'amount' => $amount,
                'paid_on' => $paidOn,
                'reference' => $data['reference'] ?? null,
                'created_by' => $userId,
            ]);

            $locked->forceFill(['paid_amount' => bcadd($locked->paid_amount, $amount, 2)])->save();

            return $payment;
        });
    }

    public function cancel(Purchase $purchase, ?int $userId): Purchase
    {
        return DB::transaction(function () use ($purchase, $userId): Purchase {
            /** @var Purchase $locked */
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $this->guardStore($locked);

            if (! $locked->isPosted()) {
                throw ValidationException::withMessages(['purchase' => __('Only posted purchases can be cancelled.')]);
            }
            if ($locked->returns()->exists()) {
                throw ValidationException::withMessages(['purchase' => __('Goods of this purchase were sent back, so it can\'t be cancelled. Send the other goods back instead.')]);
            }

            $movements = StockMovement::query()
                ->where('source_type', 'purchase')
                ->where('source_id', $locked->id)
                ->where('type', 'purchase')
                ->with('product')
                ->get();
            $this->ledger->lock($movements->pluck('product_id'));

            foreach ($movements as $movement) {
                /** @var Product $product */
                $product = $movement->product;
                $this->ledger->move($product, [
                    'type' => 'purchase_cancel',
                    'qty' => bcmul($movement->qty, '-1', 3),
                    'unit_cost' => $movement->unit_cost,
                    'reverses_cost' => true,
                    'batch_id' => $movement->batch_id,
                    'batch_no' => $movement->batch_no,
                    'source_type' => 'purchase',
                    'source_id' => $locked->id,
                    'reference' => $locked->number,
                    'note' => __('Purchase cancelled'),
                    'created_by' => $userId,
                ]);
            }

            $locked->forceFill([
                'status' => Purchase::CANCELLED,
                'cancelled_by' => $userId,
                'cancelled_at' => now(),
            ])->save();

            return $locked->refresh();
        });
    }

    /** Stock and numbers are written for the current store, so the purchase must belong to it. */
    private function guardStore(Purchase $purchase): void
    {
        if ($purchase->store_id !== $this->context->requireCurrentStoreId()) {
            throw ValidationException::withMessages(['purchase' => __('Switch to the store this purchase belongs to first.')]);
        }
    }

    public function isInterstate(Store $store, Supplier $supplier): bool
    {
        return $store->state_code !== null && $supplier->state_code !== null && $store->state_code !== $supplier->state_code;
    }

    /**
     * @param  numeric-string  $unitCost
     */
    private function updateCatalogue(Product $product, string $unitCost, ?string $mrp, ?string $sellingPrice, ?int $userId): void
    {
        $before = $product->only(PriceHistory::FIELDS);
        // The cost is per stock unit; the purchase price is for one of the product's price units (a strip).
        $changes = ['purchase_price' => bcround(bcmul($unitCost, $product->pricePer(), 8), 2)];
        if ($mrp !== null) {
            $changes['mrp'] = $mrp;
        }
        if ($sellingPrice !== null) {
            $changes['selling_price'] = $sellingPrice;
        }

        $product->fill($changes);
        if ($product->isDirty()) {
            $product->save();
            $this->history->record($product->id, $before, $changes, 'purchase', $userId);
        }
    }
}
