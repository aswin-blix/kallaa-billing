<?php

namespace App\Support\Sales;

use App\Models\Customer;
use App\Models\Device;
use App\Models\Einvoice;
use App\Models\PaymentMethod;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\SaleDocumentItem;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Cash\ClosedDays;
use App\Support\Einvoice\EinvoiceService;
use App\Support\Numbering\DocumentNumber;
use App\Support\Stock\Batches;
use App\Support\Stock\BatchMrpCap;
use App\Support\Stock\PackQty;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Saves bills made at a counter or in the back office (office invoices) and cancels them.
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
        private readonly CustomerDues $dues,
        private readonly ClosedDays $closedDays,
        private readonly EinvoiceService $einvoices,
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
            // Retried if Postgres picks this bill as a deadlock victim.
            return DB::transaction(fn (): Sale => $this->store($id, $data, $user, $counter), 3);
        } catch (UniqueConstraintViolationException $e) {
            // Two submits of the same bill raced; the first one won.
            return $this->existing($id) ?? throw $e;
        }
    }

    /**
     * An invoice made in the back office (Phase 12C): no counter, numbered in the store's "0" series,
     * any part may be left unpaid (to a customer from the list) with a due date. Made from a quotation,
     * order or delivery challan, that document is marked done; from a challan the goods have already
     * left, so the invoice must carry the challan's items and quantities and takes no stock again.
     *
     * @param  array<string, mixed>  $data  validated: id, customer_id, customer_name, customer_phone, bill_discount, notes, due_date, items[], payments[], from
     */
    public function createInOffice(array $data, User $user): Sale
    {
        $id = (string) $data['id'];

        if ($existing = $this->existing($id)) {
            return $existing;
        }

        $office = [
            'due_date' => is_string($data['due_date'] ?? null) && $data['due_date'] !== '' ? $data['due_date'] : null,
            'from' => is_string($data['from'] ?? null) && $data['from'] !== '' ? $data['from'] : null,
        ];

        try {
            return DB::transaction(fn (): Sale => $this->store($id, $data, $user, null, office: $office), 3);
        } catch (UniqueConstraintViolationException $e) {
            return $this->existing($id) ?? throw $e;
        }
    }

    /**
     * Save a bill made while the counter was offline. The customer has already paid and left,
     * so what can't be undone is accepted and flagged for a manager (stock below zero, a price
     * that changed since, credit over the limit, a number already used). What needs a decision
     * (a price or discount the cashier wasn't allowed to give) throws and becomes a sync failure.
     *
     * @param  array<string, mixed>  $data  as create(), plus number (printed on paper) and sold_at
     * @param  User  $user  who made the bill (their permissions apply)
     * @param  bool  $trusted  a manager accepted it from the review page: skip the price checks
     * @param  int|null  $syncedBy  the login that sent it, when not the person who made it
     * @param  list<array{code: string, message: string}>  $issues  notes found before saving
     * @return array{sale: Sale, duplicate: bool}
     */
    public function createOffline(array $data, User $user, Device $counter, bool $trusted = false, ?int $createdBy = null, ?int $syncedBy = null, array $issues = []): array
    {
        $id = (string) $data['id'];

        if ($existing = $this->existing($id)) {
            // Saved online but the reply never reached the counter, which then printed its own number.
            $printed = (string) ($data['number'] ?? '');
            if ($printed !== '' && $printed !== $existing->number && $existing->printed_number === null) {
                $existing->forceFill([
                    'printed_number' => $printed,
                    'sync_issues' => [...($existing->sync_issues ?? []), self::issue('renumbered', 'Printed as :printed; saved as :number because that number was already used.', ['printed' => $printed, 'number' => $existing->number])],
                ])->save();
            }

            return ['sale' => $existing, 'duplicate' => true];
        }

        $offline = [
            'number' => (string) ($data['number'] ?? ''),
            'sold_at' => (string) ($data['sold_at'] ?? ''),
            'trusted' => $trusted,
            'created_by' => $createdBy,
            'synced_by' => $syncedBy,
            'issues' => $issues,
            'catalogue_at' => is_string($data['catalogue_at'] ?? null) ? $data['catalogue_at'] : null,
        ];

        // Two tries: a clash on the printed number (another request claimed it at the same moment)
        // is renumbered on the second try, because by then the number is visibly taken.
        for ($attempt = 1; ; $attempt++) {
            try {
                return ['sale' => DB::transaction(fn (): Sale => $this->store($id, $data, $user, $counter, $offline), 3), 'duplicate' => false];
            } catch (UniqueConstraintViolationException $e) {
                if ($existing = $this->existing($id)) {
                    return ['sale' => $existing, 'duplicate' => true];
                }
                if ($attempt >= 2) {
                    // The id belongs to a bill this store can't see (another store or account).
                    throw ValidationException::withMessages(['id' => __('This bill\'s id is already used by another bill. A manager can accept it to save it under a new id.')]);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{number: string, sold_at: string, trusted: bool, created_by: int|null, synced_by: int|null, issues: list<array{code: string, message: string}>, catalogue_at: string|null}|null  $offline
     * @param  array{due_date: string|null, from: string|null}|null  $office  an office invoice (then $counter is null)
     */
    private function store(string $id, array $data, User $user, ?Device $counter, ?array $offline = null, ?array $office = null): Sale
    {
        $issues = $offline['issues'] ?? [];
        $trusted = $offline['trusted'] ?? false;
        $store = Store::query()->findOrFail($this->context->requireCurrentStoreId());
        if ($counter === null) {
            if ($office === null) {
                throw new InvalidArgumentException('A bill needs a counter unless it is an office invoice.');
            }
        } elseif ($counter->store_id !== $store->id || (! $trusted && $counter->status !== 'approved') || ! $counter->counter_code) {
            // A manager accepting a held offline bill may do so after its counter was removed.
            throw ValidationException::withMessages(['sale' => __('This browser is not an approved counter of this store.')]);
        }

        $isTaxInvoice = $store->chargesGst();
        $canChangePrice = $user->can('billing.change-price');

        /** @var list<array<string, mixed>> $input */
        $input = array_values((array) $data['items']);
        $ids = array_map(fn (array $l) => (string) $l['product_id'], $input);
        $products = $this->products($ids);
        if ($offline !== null && $products->count() < count(array_unique($ids))) {
            // Switched off since the counter went offline: the item was still sold, so keep the bill.
            $missing = self::priced($store->id)->whereIn('products.id', array_diff($ids, $products->keys()->all()))->get()->keyBy('id');
            foreach ($missing as $product) {
                $issues[] = self::issue('item_inactive', ':product is no longer sold here.', ['product' => $product->name]);
            }
            $products = $products->union($missing); // union keeps the id keys (merge re-indexes)
        } elseif (($office['from'] ?? null) !== null && $products->count() < count(array_unique($ids))) {
            // Billing goods a challan already delivered: an item switched off since is still billed.
            $products = $products->union(self::priced($store->id)->whereIn('products.id', array_diff($ids, $products->keys()->all()))->get()->keyBy('id'));
        }

        // A line typed in packs (2 strips) is kept in stock units (30 tablets) from here on (decision #111).
        foreach ($input as $i => $line) {
            $input[$i] = PackQty::toStock($line, $products->get((string) $line['product_id']), $i, '99999');
        }

        // The customer first (locked: credit is checked below), so their price list sets the expected rates.
        // Nothing above takes a lock, so the order stays customer → document → stock.
        $customer = null;
        if (! empty($data['customer_id'])) {
            /** @var Customer $customer */
            $customer = Customer::query()->whereKey((string) $data['customer_id'])->lockForUpdate()->firstOrFail();
        }
        $priceList = PriceLists::of($customer);
        $fixedPrices = $priceList ? PriceLists::fixedPrices($priceList, array_values(array_unique($ids))) : [];

        // The document it is made from, locked (customer → document → stock) so it can't be used twice.
        $source = $office !== null && $office['from'] !== null ? $this->lockSource($office['from'], $customer, $input) : null;
        $fromChallan = $source !== null && $source->isChallan();
        /** @var list<SaleDocumentItem> $challanLines */
        $challanLines = $fromChallan ? $source->items()->get()->all() : [];
        // From a challan the goods left with the challan: its batches set the MRP (Phase 12E).
        $challanMoves = $fromChallan ? StockMovement::query()
            ->whereIn('source_line_id', array_map(fn (SaleDocumentItem $l) => $l->id, $challanLines))
            ->where('type', 'challan')->get()->groupBy('source_line_id') : null;
        $challanMrp = fn (int $i): ?array => $challanMoves === null || ! isset($challanLines[$i])
            ? null : Batches::lowestMrp($challanMoves->get($challanLines[$i]->id, []));

        $lines = [];
        $mrpCap = new BatchMrpCap($store->id, now()->toDateString());
        foreach ($input as $i => $line) {
            $product = $products->get((string) $line['product_id']);
            if (! $product) {
                throw ValidationException::withMessages(["items.{$i}.product_id" => __('This item is not sold in this store.')]);
            }

            $storePrice = StockLedger::dec((string) $product->getAttribute('store_price'), 2);
            // The customer's rate: their price list's, or the store's selling price.
            $expected = $priceList ? PriceLists::price($storePrice, (string) $priceList->discount_pct, $fixedPrices[$product->id] ?? null) : $storePrice;
            $qty = StockLedger::dec((string) $line['qty'], 3);
            if (! $fromChallan) {
                $expected = $mrpCap->apply($product, $expected, $qty);
            } elseif (($lowest = $challanMrp($i)) !== null && bccomp($expected, $lowest['mrp'], 2) > 0) {
                $expected = $lowest['mrp'];
            }
            $rate = isset($line['rate']) && $line['rate'] !== '' ? StockLedger::dec((string) $line['rate'], 2) : $expected;
            $pct = StockLedger::dec((string) ($line['discount_pct'] ?? 0), 2);

            if (! $canChangePrice && ! $trusted && bccomp($rate, $expected, 2) !== 0) {
                if ($offline !== null && $this->offlineRateWasRight($product, $store->id, $rate, $offline, $priceList, $fixedPrices[$product->id] ?? null)) {
                    $issues[] = self::issue('price_changed', ':product was billed at :old; the price is now :new.', ['product' => $product->name, 'old' => $rate, 'new' => $expected]);
                } else {
                    throw ValidationException::withMessages(["items.{$i}.rate" => __('Only a manager can change prices or give discounts.')]);
                }
            }
            if (! $canChangePrice && ! $trusted && bccomp($pct, '0', 2) !== 0) {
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
                // The rate is for one of the product's price units (a strip); from a challan, what the challan said.
                'rate_per' => $fromChallan && isset($challanLines[$i]) ? $challanLines[$i]->rate_per : $product->pricePer(),
                'unit_factor' => $fromChallan && isset($challanLines[$i]) ? $challanLines[$i]->unit_factor : $line['unit_factor'],
                'discount_pct' => $pct,
                'gst_rate' => $product->gst_rate,
                'price_includes_tax' => $product->price_includes_tax,
            ];
        }

        if (! $canChangePrice && ! $trusted && bccomp(StockLedger::dec((string) ($data['bill_discount'] ?? 0), 2), '0', 2) !== 0) {
            throw ValidationException::withMessages(['bill_discount' => __('Only a manager can change prices or give discounts.')]);
        }

        $isInterstate = self::isInterstate($store->state_code, $customer?->gstin, $customer?->state_code);

        try {
            $result = $this->calculator->calculate($lines, $data['bill_discount'] ?? 0, $isTaxInvoice, $isInterstate);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['bill_discount' => __('The bill discount can\'t be more than the bill.')]);
        }
        $totals = $result['totals'];
        /** @var numeric-string $grand */
        $grand = $totals['grand_total'];

        [$payments, $tendered, $change] = $this->payments((array) ($data['payments'] ?? []), $grand, online: $offline === null);
        if ($office !== null && bccomp($change, '0', 2) > 0) {
            throw ValidationException::withMessages(['payments' => __('The amount received can\'t be more than the invoice (:total).', ['total' => $grand])]);
        }
        $paid = bccomp($tendered, $grand, 2) > 0 ? $grand : $tendered;
        $balance = bcsub($grand, $paid, 2);

        if (bccomp($balance, '0', 2) > 0) {
            if (! $customer) {
                throw ValidationException::withMessages(['customer_id' => __('Choose a customer to give credit (:amount unpaid).', ['amount' => $balance])]);
            }
            $limit = StockLedger::dec((string) $customer->credit_limit, 2);
            if (bccomp($limit, '0', 2) > 0 && bccomp(bcadd($customer->due_amount, $balance, 2), $limit, 2) > 0) {
                $message = __(':name has a credit limit of :limit and already owes :due.', [
                    'name' => $customer->name, 'limit' => $limit, 'due' => $customer->due_amount,
                ]);
                if ($offline === null) {
                    throw ValidationException::withMessages(['customer_id' => $message]);
                }
                $issues[] = ['code' => 'over_credit_limit', 'message' => $message];
            }
        }

        $now = now();
        $printed = null;
        if ($counter === null) {
            $number = $this->numbers->next(self::DOC_TYPE, Sale::OFFICE_SERIES, $now);
        } elseif ($offline === null) {
            $number = $this->numbers->next(self::DOC_TYPE, $counter->counter_code, $now);
        } else {
            // The counter's clock: when the bill was really made (never in the future).
            $soldAt = $this->offlineTime($offline['sold_at'], $issues);
            $now = $soldAt;
            $claim = $this->numbers->claim(self::DOC_TYPE, $counter->counter_code, $soldAt, $offline['number'],
                fn (string $n) => Sale::query()->where('store_id', $store->id)->where('number', $n)->exists());
            $number = $claim['number'];
            if ($claim['renumbered']) {
                $printed = $offline['number'] !== '' ? $offline['number'] : null;
                $issues[] = $claim['too_far']
                    ? self::issue('renumbered', 'Printed as :printed; saved as :number because the printed number was too far ahead of this counter\'s series.', ['printed' => $printed ?? '—', 'number' => $number])
                    : self::issue('renumbered', 'Printed as :printed; saved as :number because that number was already used.', ['printed' => $printed ?? '—', 'number' => $number]);
            }
            if ($this->closedDays->isClosed($soldAt->copy()->setTimezone(BusinessTime::ZONE))) {
                $issues[] = self::issue('closed_day', 'Made on :date, a day that was already closed: its closing may need another look.', ['date' => $soldAt->copy()->setTimezone(BusinessTime::ZONE)->format('d M Y')]);
            }
            if ($claim['gap']) {
                $issues[] = self::issue('number_gap', 'Bill numbers before :number never reached the server.', ['number' => $number]);
            }
        }

        $sale = new Sale([
            'id' => $id,
            'number' => $number,
            'status' => Sale::COMPLETED,
            'sale_date' => $now->toDateString(),
            'sold_at' => $now,
            'counter_code' => $counter->counter_code ?? Sale::OFFICE_SERIES,
            'device_id' => $counter?->id,
            'mode' => $counter === null ? Sale::OFFICE : (in_array($data['mode'] ?? null, Sale::MODES, true) ? $data['mode'] : 'quick'),
            'due_date' => $office !== null && bccomp($balance, '0', 2) > 0 ? $office['due_date'] : null,
            'source_document_id' => $source?->id,
            'customer_id' => $customer?->id,
            'customer_name' => $customer->name ?? (($data['customer_name'] ?? null) ?: null),
            'customer_phone' => (($data['customer_phone'] ?? null) ?: null) ?? $customer?->phone,
            'customer_gstin' => $customer?->gstin,
            'customer_drug_licence_no' => $customer?->drug_licence_no,
            'price_list_name' => $priceList?->name,
            'is_tax_invoice' => $isTaxInvoice,
            'is_interstate' => $isInterstate,
            ...$totals,
            'paid_amount' => $paid,
            'tendered_amount' => $tendered,
            'change_returned' => $change,
            'notes' => ($data['notes'] ?? null) ?: null,
            'created_by' => $offline['created_by'] ?? $user->id,
            'origin' => $offline === null ? Sale::ONLINE : Sale::OFFLINE,
            'synced_at' => $offline === null ? null : now(),
            'synced_by' => $offline === null ? null : ($offline['synced_by'] ?? $user->id),
            'printed_number' => $printed,
        ]);
        $sale->save();

        // All stock rows of the bill at once, in a fixed order (see StockLedger::lock()). From a delivery
        // challan the goods have already left: no stock moves.
        if (! $fromChallan) {
            $this->ledger->lock(array_map(fn (array $l) => $l['product']->id, array_filter($lines, fn (array $l) => $l['product']->track_stock)));
        }

        $cost = '0';
        foreach ($result['lines'] as $i => $calculated) {
            /** @var Product $product */
            $product = $lines[$i]['product'];
            $unitCost = '0';
            $lineId = (string) Str::uuid7();
            $mrp = $product->getAttribute('store_mrp');

            if ($fromChallan) {
                $unitCost = StockLedger::dec((string) $challanLines[$i]->unit_cost, 4);
                $mrp = $challanLines[$i]->mrp ?? $mrp;
                if (($lowest = $challanMrp($i)) !== null) {
                    $mrp = $lowest['mrp'];
                    $this->checkBatchMrp($lowest, $calculated['rate'], $i, $product, $offline !== null, $issues);
                }
            } elseif ($product->track_stock) {
                $movements = $this->ledger->moveAll($product, [
                    'type' => 'sale',
                    'qty' => bcmul($calculated['qty'], '-1', 3),
                    'source_type' => 'sale',
                    'source_id' => $sale->id,
                    'source_line_id' => $lineId,
                    'reference' => $number,
                    'created_by' => $sale->created_by,
                    'moved_at' => $now,
                    // The goods already left the shop: an offline bill can take stock below zero.
                    'allow_negative' => $offline !== null || $product->allow_negative_stock,
                ]);
                $movement = $movements[count($movements) - 1];
                $unitCost = $movement->unit_cost;
                if (($lowest = Batches::lowestMrp($movements)) !== null) {
                    $mrp = $lowest['mrp'];
                    $this->checkBatchMrp($lowest, $calculated['rate'], $i, $product, $offline !== null, $issues);
                }
                if ($offline !== null && bccomp($movement->qty_after, '0', 3) < 0 && ! $product->allow_negative_stock) {
                    $issues[] = self::issue('negative_stock', ':product stock is now :qty.', ['product' => $product->name, 'qty' => rtrim(rtrim($movement->qty_after, '0'), '.')]);
                }
            } else {
                $unitCost = $product->perStockUnit($product->purchase_price);
            }
            $cost = bcadd($cost, bcmul($calculated['qty'], $unitCost, 6), 6);

            // The line id is chosen before the stock moves, so each batch movement can name its line.
            $sale->items()->make([
                'store_id' => $sale->store_id,
                'product_id' => $product->id,
                'line_no' => $i + 1,
                'name' => $product->name,
                'name_ta' => $product->name_ta,
                'hsn' => $product->hsn,
                'is_service' => $product->isService(),
                'mrp' => $mrp,
                'unit_cost' => $unitCost,
                'unit_factor' => $lines[$i]['unit_factor'],
                ...array_diff_key($calculated, ['gross_amount' => true]),
            ])->forceFill(['id' => $lineId])->save();
        }

        foreach ($payments as $payment) {
            $sale->payments()->create([
                ...$payment,
                'store_id' => $sale->store_id,
                'paid_on' => $sale->sale_date->toDateString(),
                'created_by' => $sale->created_by,
            ]);
        }

        $sale->forceFill([
            'cost_amount' => bcround($cost, 2),
            'sync_issues' => $issues === [] ? null : $issues,
        ])->save();

        $source?->forceFill(['status' => SaleDocument::DONE, 'sale_id' => $sale->id])->save();

        // A bill to a GST customer of a store with e-invoicing gets its "to register" row now; it is sent
        // once the bill is saved (EinvoiceService::sendFor).
        $this->einvoices->queue($store, $sale, Einvoice::INVOICE, $sale->number, $sale->sale_date->toDateString());

        if ($customer && bccomp($balance, '0', 2) > 0) {
            $customer->forceFill(['due_amount' => bcadd($customer->due_amount, $balance, 2)])->save();
        }

        return $sale->refresh();
    }

    /**
     * The open document an office invoice is made from, locked. From a delivery challan the invoice must
     * be for the same customer and carry the challan's items and quantities in the same order, because
     * those goods have already left; only rates and discounts may change.
     *
     * @param  list<array<string, mixed>>  $input
     */
    private function lockSource(string $id, ?Customer $customer, array $input): SaleDocument
    {
        /** @var SaleDocument|null $source */
        $source = SaleDocument::query()->where('store_id', $this->context->requireCurrentStoreId())->whereKey($id)->lockForUpdate()->first();
        if ($source === null) {
            throw ValidationException::withMessages(['from' => __('That document was not found in this store.')]);
        }
        if (! $source->isOpen()) {
            throw ValidationException::withMessages(['from' => __(':number is already done or cancelled.', ['number' => $source->number])]);
        }
        if (! $source->isChallan()) {
            return $source;
        }

        if ($source->customer_id !== null && $source->customer_id !== $customer?->id) {
            throw ValidationException::withMessages(['customer_id' => __('This invoice must be for the customer the goods went to (:name).', ['name' => $source->customer_name])]);
        }
        $lines = $source->items()->get(['product_id', 'qty'])->all();
        $same = count($lines) === count($input);
        foreach ($lines as $i => $line) {
            $same = $same && (string) $input[$i]['product_id'] === $line->product_id
                && bccomp(StockLedger::dec((string) $input[$i]['qty'], 3), StockLedger::dec((string) $line->qty, 3), 3) === 0;
        }
        if (! $same) {
            throw ValidationException::withMessages(['items' => __('An invoice from a delivery challan must have the challan\'s items and quantities. Only rates and discounts can change.')]);
        }

        return $source;
    }

    /**
     * Split tendered money into payment rows. Change can only come out of cash.
     *
     * @param  array<int, mixed>  $input  [{payment_method_id, amount, reference}]
     * @param  numeric-string  $grand
     * @return array{0: list<array<string, mixed>>, 1: numeric-string, 2: numeric-string}
     */
    private function payments(array $input, string $grand, bool $online = true): array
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
            // A bill made offline was paid with what the counter offered at the time, so it is kept even if
            // the method has been switched off since; a new bill can't use a switched-off method.
            if ($online && ! $method->is_active) {
                throw ValidationException::withMessages(["payments.{$i}.payment_method_id" => __('That payment method is switched off. Choose another.')]);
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
            // Same lock order as billing and Receive: customer, then the bill, then stock.
            $customer = $sale->customer_id ? Customer::query()->whereKey($sale->customer_id)->lockForUpdate()->first() : null;

            /** @var Sale $locked */
            $locked = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($locked->store_id !== $this->context->requireCurrentStoreId()) {
                throw ValidationException::withMessages(['sale' => __('Switch to the store this bill belongs to first.')]);
            }
            if (! $locked->isCompleted()) {
                throw ValidationException::withMessages(['sale' => __('This bill is already cancelled.')]);
            }
            if (bccomp($locked->returned_amount, '0', 2) > 0 || $locked->returns()->exists()) {
                throw ValidationException::withMessages(['sale' => __('Items of this bill were returned, so it can\'t be cancelled. Return the other items instead.')]);
            }

            $movements = StockMovement::query()
                ->where('source_type', 'sale')
                ->where('source_id', $locked->id)
                ->where('type', 'sale')
                ->with('product')
                ->get();
            $this->ledger->lock($movements->pluck('product_id'));

            foreach ($movements as $movement) {
                /** @var Product $product */
                $product = $movement->product;
                $this->ledger->move($product, [
                    'type' => 'sale_cancel',
                    'qty' => bcmul($movement->qty, '-1', 3),
                    'unit_cost' => $movement->unit_cost,
                    'batch_id' => $movement->batch_id,
                    'source_line_id' => $movement->source_line_id,
                    'source_type' => 'sale',
                    'source_id' => $locked->id,
                    'reference' => $locked->number,
                    'note' => __('Bill cancelled'),
                    'created_by' => $user->id,
                ]);
            }

            $balance = $locked->balance_due;
            if ($customer !== null && bccomp($balance, '0', 2) > 0) {
                $this->dues->adjust($customer, bcsub('0', $balance, 2), "bill {$locked->number} cancelled");
            }

            // The quotation, order or challan it was made from is open again (a challan's goods are still out).
            if ($locked->source_document_id !== null) {
                SaleDocument::query()->whereKey($locked->source_document_id)->where('sale_id', $locked->id)->lockForUpdate()->first()
                    ?->forceFill(['status' => SaleDocument::OPEN, 'sale_id' => null])->save();
            }

            $locked->forceFill([
                'status' => Sale::CANCELLED,
                'refunded_amount' => $locked->paid_amount,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'cancel_reason' => $reason ?: null,
                ...$this->creditNote($locked),
            ])->save();
            $this->einvoices->onCancel(Store::query()->findOrFail($locked->store_id), $locked);

            return $locked->refresh();
        });
    }

    /**
     * A bill cancelled in a later month than its date gets a credit note (CGST Act s.34): the month it
     * belongs to may already be in a filed GST return, so the bill stays there and the credit note is
     * reported in the month of cancellation. Cancelled in the same month, the bill simply drops out,
     * unless it has an e-invoice IRN that is too old to cancel on the portal.
     * Shops without a GSTIN file no returns and need none.
     *
     * @return array{credit_note_number?: string, credit_note_date?: string}
     */
    private function creditNote(Sale $sale): array
    {
        $store = Store::query()->findOrFail($sale->store_id);
        $today = BusinessTime::local(now());
        if ($store->gstStatus() === Store::GST_UNREGISTERED) {
            return [];
        }
        // Same month: the bill just drops out of the return, unless its e-invoice IRN can no longer be
        // cancelled on the portal (after the end of the next day) and so stands until a credit note undoes it.
        if ($sale->sale_date->format('Y-m') === $today->format('Y-m') && ! $this->einvoices->irnStands($sale)) {
            return [];
        }

        $number = $this->numbers->next('credit_note', '0', $today, 'C');
        if (strlen($number) > DocumentNumber::MAX_LENGTH) {
            // GST Rule 53: a credit note number has at most 16 characters.
            throw ValidationException::withMessages(['sale' => __('This store has used every credit note number for this financial year. Contact support.')]);
        }

        return ['credit_note_number' => $number, 'credit_note_date' => $today->format('Y-m-d')];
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
        return self::priced($storeId)
            ->where('products.is_active', true)
            ->where(fn ($q) => $q->whereNull('sp.is_active')->orWhere('sp.is_active', true));
    }

    /**
     * Every product of the account with this store's price, MRP and stock, active or not.
     *
     * @return Builder<Product>
     */
    public static function priced(string $storeId): Builder
    {
        return Product::query()
            ->with(['unit:id,short_name,decimals', 'secondaryUnit:id,short_name'])
            ->leftJoin('store_products as sp', fn ($j) => $j->on('sp.product_id', '=', 'products.id')->where('sp.store_id', '=', $storeId))
            ->leftJoin('product_stocks as ps', fn ($j) => $j->on('ps.product_id', '=', 'products.id')->where('ps.store_id', '=', $storeId))
            // Sizes (Phase 12F): the billing screen shows them together under the group's name.
            ->leftJoin('product_groups as g', 'g.id', '=', 'products.group_id')
            ->select('products.*')
            ->selectRaw('g.name as group_name, g.name_ta as group_name_ta')
            ->selectRaw('coalesce(sp.selling_price, products.selling_price) as store_price')
            ->selectRaw('coalesce(sp.mrp, products.mrp) as store_mrp')
            ->selectRaw('coalesce(ps.qty, 0) as stock_qty');
    }

    /**
     * IGST instead of CGST + SGST: only for a registered (GSTIN) customer of another state. A walk-in
     * customer buys at the counter, so the supply is in the store's state whatever address they give.
     * Mirrored by isInterstate in billing/Pos.vue.
     */
    public static function isInterstate(?string $storeState, ?string $customerGstin, ?string $customerState): bool
    {
        return $storeState !== null && $storeState !== ''
            && $customerGstin !== null && $customerGstin !== ''
            && $customerState !== null && $customerState !== ''
            && $customerState !== $storeState;
    }

    /**
     * The sellable catalogue of a store as plain rows (no models): what an offline counter
     * downloads. Kept light because a shop may have tens of thousands of products.
     */
    public static function sellableRows(string $storeId): QueryBuilder
    {
        return self::sellable($storeId)->toBase()
            ->leftJoin('units as u', 'u.id', '=', 'products.unit_id')
            ->leftJoin('units as pu', 'pu.id', '=', 'products.secondary_unit_id')
            ->select([
                'products.id', 'products.code', 'products.name', 'products.name_ta', 'products.barcode',
                'products.category_id', 'products.gst_rate', 'products.price_includes_tax', 'products.track_stock',
                'products.track_batches', 'products.allow_negative_stock', 'products.image_path', 'products.scale_code', 'products.is_highlighted',
                'products.group_id', 'products.option1_value', 'products.option2_value', 'g.name as group_name', 'g.name_ta as group_name_ta',
                'products.drug_schedule', 'products.composition', 'products.is_narcotic',
                'u.short_name as unit', 'u.decimals as decimals', 'products.price_per',
                'pu.short_name as pack_unit', 'products.secondary_unit_factor as pack_size',
            ])
            ->selectRaw('CASE WHEN products.prices_per_pack THEN pu.short_name END as price_unit')
            ->selectRaw('coalesce(sp.selling_price, products.selling_price) as store_price')
            ->selectRaw('coalesce(sp.mrp, products.mrp) as store_mrp')
            ->selectRaw('coalesce(ps.qty, 0) as stock_qty');
    }

    /** How far back an offline counter's catalogue may be trusted. */
    public const MAX_CATALOGUE_AGE_DAYS = 30;

    /**
     * Shops may not sell above the MRP on the pack: a bill line's rate must not pass the lowest MRP of
     * the batches its goods came from. Refused online; an offline bill (goods already gone) is kept
     * and marked for review.
     *
     * @param  array{mrp: numeric-string, batch_no: string|null}  $lowest  from Batches::lowestMrp()
     * @param  list<array{code: string, message: string}>  $issues
     */
    private function checkBatchMrp(array $lowest, string $rate, int $i, Product $product, bool $offline, array &$issues): void
    {
        if (bccomp(StockLedger::dec($rate, 2), $lowest['mrp'], 2) <= 0) {
            return;
        }
        $replace = ['product' => $product->name, 'batch' => (string) $lowest['batch_no'], 'mrp' => $lowest['mrp']];
        if (! $offline) {
            throw ValidationException::withMessages(["items.{$i}.rate" => __(':product is priced above the MRP of batch :batch (:mrp).', $replace)]);
        }
        $issues[] = self::issue('above_mrp', ':product is priced above the MRP of batch :batch (:mrp).', $replace);
    }

    /**
     * An offline bill's rate differs from today's: was it right on the counter when the bill was made?
     * Yes when it was that time's selling price (the counter may not have known of the customer's list
     * yet), or that time's selling price under the customer's list rule. A rate from a list that was
     * changed while the counter was offline can't be rebuilt, so that bill is held for a manager.
     *
     * @param  numeric-string  $rate
     * @param  array{number: string, sold_at: string, trusted: bool, created_by: int|null, synced_by: int|null, issues: list<array{code: string, message: string}>, catalogue_at: string|null}  $offline
     */
    private function offlineRateWasRight(Product $product, string $storeId, string $rate, array $offline, ?PriceList $list, ?string $fixed): bool
    {
        $ignored = [];
        $soldAt = $this->offlineTime($offline['sold_at'], $ignored);
        if ($this->wasPriceDuring($product, $storeId, $rate, $soldAt, $offline['catalogue_at'])) {
            return true;
        }

        return $list !== null && $fixed === null
            && $this->wasPriceDuring($product, $storeId, $rate, $soldAt, $offline['catalogue_at'], fn (string $p) => PriceLists::price($p, (string) $list->discount_pct, null));
    }

    /**
     * Was $rate this store's selling price at some moment between when the counter's catalogue was
     * made and when the bill was sold? Only then did the cashier bill at a real price. Without the
     * catalogue time only the price at the moment of sale counts.
     *
     * @param  numeric-string  $rate
     * @param  (callable(numeric-string): numeric-string)|null  $asBilled  turns that time's selling price into the rate the counter would bill
     */
    private function wasPriceDuring(Product $product, string $storeId, string $rate, CarbonInterface $soldAt, ?string $catalogueAt, ?callable $asBilled = null): bool
    {
        $from = $soldAt;
        if ($catalogueAt !== null) {
            try {
                $from = max(now()->parse($catalogueAt), $soldAt->copy()->subDays(self::MAX_CATALOGUE_AGE_DAYS));
            } catch (\Throwable) {
                $from = $soldAt;
            }
            $from = min($from, $soldAt);
        }

        /** @var list<object{store_id: string|null, old_value: string|null, new_value: string|null, created_at: string}> $changes */
        $changes = DB::table('price_changes')
            ->where('product_id', $product->id)
            ->where('field', 'selling_price')
            ->where(fn ($q) => $q->whereNull('store_id')->orWhere('store_id', $storeId))
            ->orderBy('created_at')->orderBy('id')
            ->get(['store_id', 'old_value', 'new_value', 'created_at'])->all();

        $override = DB::table('store_products')->where('store_id', $storeId)->where('product_id', $product->id)->value('selling_price');
        $current = ['store' => $override !== null ? (string) $override : null, 'account' => (string) $product->getRawOriginal('selling_price')];

        // The price at the start of the window, then after every change inside it.
        $moments = [$from];
        foreach ($changes as $change) {
            $at = now()->parse($change->created_at);
            if ($at->greaterThan($from) && $at->lessThanOrEqualTo($soldAt)) {
                $moments[] = $at;
            }
        }

        foreach ($moments as $moment) {
            $store = $this->priceAt($changes, $storeId, $moment, $current['store']);
            $price = $store ?? $this->priceAt($changes, null, $moment, $current['account']);
            if ($price !== null && bccomp($asBilled ? $asBilled(StockLedger::dec($price, 2)) : StockLedger::dec($price, 2), $rate, 2) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * One level's price (store override or account price) at a moment: the last change on or before
     * it, else the value before the first change after it, else today's value.
     *
     * @param  list<object{store_id: string|null, old_value: string|null, new_value: string|null, created_at: string}>  $changes
     */
    private function priceAt(array $changes, ?string $storeId, CarbonInterface $moment, ?string $current): ?string
    {
        $level = array_values(array_filter($changes, fn ($c) => $c->store_id === $storeId));
        $before = array_filter($level, fn ($c) => now()->parse($c->created_at)->lessThanOrEqualTo($moment));
        if ($before !== []) {
            return end($before)->new_value;
        }

        return $level !== [] ? $level[0]->old_value : $current;
    }

    /**
     * The time an offline bill was made, from the counter. A clock running ahead is pulled back to now.
     *
     * @param  list<array{code: string, message: string}>  $issues
     */
    private function offlineTime(string $value, array &$issues): CarbonInterface
    {
        try {
            $time = now()->parse($value)->setTimezone((string) config('app.timezone'));
        } catch (\Throwable) {
            $time = now();
        }

        if ($time->greaterThan(now()->addMinutes(10))) {
            $issues[] = self::issue('clock_ahead', 'The counter clock was ahead; the bill time was set to when it reached the server.');

            return now();
        }

        return $time;
    }

    private function existing(string $id): ?Sale
    {
        return Sale::query()->where('store_id', $this->context->requireCurrentStoreId())->whereKey($id)->first();
    }

    /**
     * A note on an offline bill for the review page.
     *
     * @param  array<string, string>  $replace
     * @return array{code: string, message: string}
     */
    private static function issue(string $code, string $key, array $replace = []): array
    {
        $message = __($key, $replace);

        return ['code' => $code, 'message' => is_string($message) ? $message : $key];
    }
}
