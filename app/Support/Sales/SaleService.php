<?php

namespace App\Support\Sales;

use App\Models\Customer;
use App\Models\Device;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use App\Support\Numbering\DocumentNumber;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Saves bills made at a counter and cancels them.
 *
 * Saving a bill: number from the counter's series, stock out at average cost,
 * payments (cash change worked out here), and any unpaid balance added to the
 * customer's due. The bill id comes from the browser: sending the same bill twice
 * returns the first one instead of making a second bill.
 */
class SaleService
{
    public const DOC_TYPE = 'sale';

    public function __construct(
        private readonly TenantContext $context,
        private readonly SaleCalculator $calculator,
        private readonly StockLedger $ledger,
        private readonly DocumentNumber $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated: id, mode, customer_id, customer_name, customer_phone, bill_discount, notes, items[], payments[]
     */
    public function create(array $data, User $user, Device $counter): Sale
    {
        $id = (string) $data['id'];

        if ($existing = $this->existing($id)) {
            return $existing;
        }

        try {
            return DB::transaction(fn (): Sale => $this->store($id, $data, $user, $counter));
        } catch (UniqueConstraintViolationException $e) {
            // Two submits of the same bill raced; the first one won.
            return $this->existing($id) ?? throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function store(string $id, array $data, User $user, Device $counter): Sale
    {
        $store = Store::query()->findOrFail($this->context->requireCurrentStoreId());
        if ($counter->store_id !== $store->id || $counter->status !== 'approved' || ! $counter->counter_code) {
            throw ValidationException::withMessages(['sale' => __('This browser is not an approved counter of this store.')]);
        }

        $isTaxInvoice = $store->gstin !== null && $store->gstin !== '';
        $canChangePrice = $user->can('billing.change-price');

        /** @var list<array<string, mixed>> $input */
        $input = array_values((array) $data['items']);
        $products = $this->products(array_map(fn (array $l) => (string) $l['product_id'], $input));

        $lines = [];
        foreach ($input as $i => $line) {
            $product = $products->get((string) $line['product_id']);
            if (! $product) {
                throw ValidationException::withMessages(["items.{$i}.product_id" => __('This item is not sold in this store.')]);
            }

            $storePrice = StockLedger::dec((string) $product->getAttribute('store_price'), 2);
            $rate = isset($line['rate']) && $line['rate'] !== '' ? StockLedger::dec((string) $line['rate'], 2) : $storePrice;
            $pct = StockLedger::dec((string) ($line['discount_pct'] ?? 0), 2);
            $qty = StockLedger::dec((string) $line['qty'], 3);

            if (! $canChangePrice && (bccomp($rate, $storePrice, 2) !== 0 || bccomp($pct, '0', 2) !== 0)) {
                throw ValidationException::withMessages(["items.{$i}.rate" => __('Only a manager can change prices or give discounts.')]);
            }

            $decimals = (int) ($product->unit->decimals ?? 0);
            if (bccomp($qty, bcround($qty, $decimals), 3) !== 0) {
                throw ValidationException::withMessages(["items.{$i}.qty" => __(':product is sold in whole numbers.', ['product' => $product->name])]);
            }

            $lines[] = [
                'product' => $product,
                'qty' => $qty,
                'rate' => $rate,
                'discount_pct' => $pct,
                'gst_rate' => $product->gst_rate,
                'price_includes_tax' => $product->price_includes_tax,
            ];
        }

        if (! $canChangePrice && bccomp(StockLedger::dec((string) ($data['bill_discount'] ?? 0), 2), '0', 2) !== 0) {
            throw ValidationException::withMessages(['bill_discount' => __('Only a manager can change prices or give discounts.')]);
        }

        $customer = null;
        if (! empty($data['customer_id'])) {
            /** @var Customer $customer */
            $customer = Customer::query()->whereKey((string) $data['customer_id'])->lockForUpdate()->firstOrFail();
        }
        $isInterstate = $customer !== null && $store->state_code !== null && $customer->state_code !== null
            && $customer->state_code !== $store->state_code;

        try {
            $result = $this->calculator->calculate($lines, $data['bill_discount'] ?? 0, $isTaxInvoice, $isInterstate);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['bill_discount' => __('The bill discount can\'t be more than the bill.')]);
        }
        $totals = $result['totals'];
        /** @var numeric-string $grand */
        $grand = $totals['grand_total'];

        [$payments, $tendered, $change] = $this->payments((array) ($data['payments'] ?? []), $grand);
        $paid = bccomp($tendered, $grand, 2) > 0 ? $grand : $tendered;
        $balance = bcsub($grand, $paid, 2);

        if (bccomp($balance, '0', 2) > 0) {
            if (! $customer) {
                throw ValidationException::withMessages(['customer_id' => __('Choose a customer to give credit (:amount unpaid).', ['amount' => $balance])]);
            }
            $limit = StockLedger::dec((string) $customer->credit_limit, 2);
            if (bccomp($limit, '0', 2) > 0 && bccomp(bcadd($customer->due_amount, $balance, 2), $limit, 2) > 0) {
                throw ValidationException::withMessages(['customer_id' => __(':name has a credit limit of :limit and already owes :due.', [
                    'name' => $customer->name, 'limit' => $limit, 'due' => $customer->due_amount,
                ])]);
            }
        }

        $now = now();
        $number = $this->numbers->next(self::DOC_TYPE, $counter->counter_code, $now);

        $sale = new Sale([
            'id' => $id,
            'number' => $number,
            'status' => Sale::COMPLETED,
            'sale_date' => $now->toDateString(),
            'sold_at' => $now,
            'counter_code' => $counter->counter_code,
            'device_id' => $counter->id,
            'mode' => in_array($data['mode'] ?? null, Sale::MODES, true) ? $data['mode'] : 'quick',
            'customer_id' => $customer?->id,
            'customer_name' => $customer->name ?? (($data['customer_name'] ?? null) ?: null),
            'customer_phone' => (($data['customer_phone'] ?? null) ?: null) ?? $customer?->phone,
            'customer_gstin' => $customer?->gstin,
            'is_tax_invoice' => $isTaxInvoice,
            'is_interstate' => $isInterstate,
            ...$totals,
            'paid_amount' => $paid,
            'tendered_amount' => $tendered,
            'change_returned' => $change,
            'notes' => ($data['notes'] ?? null) ?: null,
            'created_by' => $user->id,
        ]);
        $sale->save();

        $cost = '0';
        foreach ($result['lines'] as $i => $calculated) {
            /** @var Product $product */
            $product = $lines[$i]['product'];
            $unitCost = '0';

            if ($product->track_stock) {
                $movement = $this->ledger->move($product, [
                    'type' => 'sale',
                    'qty' => bcmul($calculated['qty'], '-1', 3),
                    'source_type' => 'sale',
                    'source_id' => $sale->id,
                    'reference' => $number,
                    'created_by' => $user->id,
                    'moved_at' => $now,
                ]);
                $unitCost = $movement->unit_cost;
            } else {
                $unitCost = StockLedger::dec((string) $product->purchase_price, 4);
            }
            $cost = bcadd($cost, bcmul($calculated['qty'], $unitCost, 6), 6);

            $sale->items()->create([
                'store_id' => $sale->store_id,
                'product_id' => $product->id,
                'line_no' => $i + 1,
                'name' => $product->name,
                'name_ta' => $product->name_ta,
                'hsn' => $product->hsn,
                'mrp' => $product->getAttribute('store_mrp'),
                'unit_cost' => $unitCost,
                ...array_diff_key($calculated, ['gross_amount' => true]),
            ]);
        }

        foreach ($payments as $payment) {
            $sale->payments()->create([
                ...$payment,
                'store_id' => $sale->store_id,
                'paid_on' => $sale->sale_date->toDateString(),
                'created_by' => $user->id,
            ]);
        }

        $sale->forceFill(['cost_amount' => bcround($cost, 2)])->save();

        if ($customer && bccomp($balance, '0', 2) > 0) {
            $customer->forceFill(['due_amount' => bcadd($customer->due_amount, $balance, 2)])->save();
        }

        return $sale->refresh();
    }

    /**
     * Split tendered money into payment rows. Change can only come out of cash.
     *
     * @param  array<int, mixed>  $input  [{payment_method_id, amount, reference}]
     * @param  numeric-string  $grand
     * @return array{0: list<array<string, mixed>>, 1: numeric-string, 2: numeric-string}
     */
    private function payments(array $input, string $grand): array
    {
        $methods = PaymentMethod::query()->get()->keyBy('id');
        $rows = [];
        $tendered = '0.00';
        $cash = '0.00';

        foreach ($input as $i => $payment) {
            $payment = (array) $payment;
            $amount = StockLedger::dec((string) ($payment['amount'] ?? 0), 2);
            if (bccomp($amount, '0', 2) <= 0) {
                continue;
            }
            /** @var PaymentMethod|null $method */
            $method = $methods->get((string) ($payment['payment_method_id'] ?? ''));
            if (! $method) {
                throw ValidationException::withMessages(["payments.{$i}.payment_method_id" => __('Choose how this was paid.')]);
            }

            $rows[] = [
                'payment_method_id' => $method->id,
                'kind' => $method->kind,
                'amount' => $amount,
                'reference' => (($payment['reference'] ?? null) ?: null),
            ];
            $tendered = bcadd($tendered, $amount, 2);
            if ($method->kind === 'cash') {
                $cash = bcadd($cash, $amount, 2);
            }
        }

        $change = bccomp($tendered, $grand, 2) > 0 ? bcsub($tendered, $grand, 2) : '0.00';
        if (bccomp($change, $cash, 2) > 0) {
            throw ValidationException::withMessages(['payments' => __('Only cash can be more than the bill. Lower the UPI / card amount.')]);
        }

        // Take the change back out of the cash rows (last first), dropping rows that reach zero.
        $left = $change;
        for ($i = count($rows) - 1; $i >= 0 && bccomp($left, '0', 2) > 0; $i--) {
            if ($rows[$i]['kind'] !== 'cash') {
                continue;
            }
            $take = bccomp($rows[$i]['amount'], $left, 2) >= 0 ? $left : $rows[$i]['amount'];
            $rows[$i]['amount'] = bcsub($rows[$i]['amount'], $take, 2);
            $left = bcsub($left, $take, 2);
        }
        $rows = array_values(array_filter($rows, fn (array $r) => bccomp($r['amount'], '0', 2) > 0));

        return [$rows, $tendered, $change];
    }

    public function cancel(Sale $sale, User $user, ?string $reason): Sale
    {
        return DB::transaction(function () use ($sale, $user, $reason): Sale {
            /** @var Sale $locked */
            $locked = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($locked->store_id !== $this->context->requireCurrentStoreId()) {
                throw ValidationException::withMessages(['sale' => __('Switch to the store this bill belongs to first.')]);
            }
            if (! $locked->isCompleted()) {
                throw ValidationException::withMessages(['sale' => __('This bill is already cancelled.')]);
            }

            $movements = StockMovement::query()
                ->where('source_type', 'sale')
                ->where('source_id', $locked->id)
                ->where('type', 'sale')
                ->with('product')
                ->get();

            foreach ($movements as $movement) {
                /** @var Product $product */
                $product = $movement->product;
                $this->ledger->move($product, [
                    'type' => 'sale_cancel',
                    'qty' => bcmul($movement->qty, '-1', 3),
                    'unit_cost' => $movement->unit_cost,
                    'source_type' => 'sale',
                    'source_id' => $locked->id,
                    'reference' => $locked->number,
                    'note' => __('Bill cancelled'),
                    'created_by' => $user->id,
                ]);
            }

            $balance = $locked->balance_due;
            if ($locked->customer_id && bccomp($balance, '0', 2) > 0) {
                /** @var Customer $customer */
                $customer = Customer::query()->whereKey($locked->customer_id)->lockForUpdate()->firstOrFail();
                $due = bcsub($customer->due_amount, $balance, 2);
                $customer->forceFill(['due_amount' => bccomp($due, '0', 2) < 0 ? '0.00' : $due])->save();
            }

            $locked->forceFill([
                'status' => Sale::CANCELLED,
                'refunded_amount' => $locked->paid_amount,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'cancel_reason' => $reason ?: null,
            ])->save();

            return $locked->refresh();
        });
    }

    /**
     * Active products with this store's price, MRP and on-hand stock.
     *
     * @param  list<string>  $ids
     * @return Collection<string, Product>
     */
    public function products(array $ids): Collection
    {
        return self::sellable($this->context->requireCurrentStoreId())
            ->whereIn('products.id', array_values(array_unique($ids)))
            ->get()
            ->keyBy('id');
    }

    /**
     * Products that can be sold in a store, with store_price / store_mrp / stock_qty columns.
     *
     * @return Builder<Product>
     */
    public static function sellable(string $storeId): Builder
    {
        return Product::query()
            ->with('unit:id,short_name,decimals')
            ->leftJoin('store_products as sp', fn ($j) => $j->on('sp.product_id', '=', 'products.id')->where('sp.store_id', '=', $storeId))
            ->leftJoin('product_stocks as ps', fn ($j) => $j->on('ps.product_id', '=', 'products.id')->where('ps.store_id', '=', $storeId))
            ->where('products.is_active', true)
            ->where(fn ($q) => $q->whereNull('sp.is_active')->orWhere('sp.is_active', true))
            ->select('products.*')
            ->selectRaw('coalesce(sp.selling_price, products.selling_price) as store_price')
            ->selectRaw('coalesce(sp.mrp, products.mrp) as store_mrp')
            ->selectRaw('coalesce(ps.qty, 0) as stock_qty');
    }

    private function existing(string $id): ?Sale
    {
        return Sale::query()->where('store_id', $this->context->requireCurrentStoreId())->whereKey($id)->first();
    }
}
