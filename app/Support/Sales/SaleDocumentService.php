<?php

namespace App\Support\Sales;

use App\Models\Customer;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\SaleDocument;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use App\Support\Numbering\DocumentNumber;
use App\Support\Stock\Batches;
use App\Support\Stock\BatchMrpCap;
use App\Support\Stock\PackQty;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Quotations, sales orders and delivery challans (Phase 12C).
 *
 * Amounts come from SaleCalculator with the same GST and price-list rules as a bill, so "Make bill"
 * gives the same total. Nothing here touches sales, GST returns or customer dues. A delivery challan
 * takes stock out when it is saved (the goods leave with it) and puts it back if it is cancelled.
 *
 * Lock order, as everywhere: customer → document → stock.
 */
class SaleDocumentService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly SaleCalculator $calculator,
        private readonly StockLedger $ledger,
        private readonly DocumentNumber $numbers,
    ) {}

    /**
     * A new document, made from scratch or from an earlier one ($data['from']).
     *
     * @param  array<string, mixed>  $data  validated: kind, customer_id, customer_name, customer_phone, valid_until, bill_discount, notes, items[], from
     */
    public function create(array $data, User $user): SaleDocument
    {
        $kind = (string) $data['kind'];
        if (! in_array($kind, SaleDocument::KINDS, true)) {
            throw new InvalidArgumentException('Unknown document kind.');
        }

        return DB::transaction(function () use ($data, $user, $kind): SaleDocument {
            $store = $this->store();
            $customer = $this->customer($data);
            $source = $this->lockSource($data['from'] ?? null, $kind);
            [$lines, $result, $priceList] = $this->lines($data, $store, $customer, $user);

            $numbering = SaleDocument::NUMBERING[$kind];
            $now = now();
            $number = $this->numbers->next($numbering['doc_type'], '0', $now, $numbering['mark']);

            $doc = new SaleDocument([
                'kind' => $kind,
                'number' => $number,
                'status' => SaleDocument::OPEN,
                'doc_date' => $now->toDateString(),
                'created_by' => $user->id,
                'source_document_id' => $source?->id,
                ...$this->header($data, $kind, $store, $customer, $priceList),
                ...$result['totals'],
            ]);
            $doc->save();

            $this->saveLines($doc, $lines, $result['lines'], $kind === SaleDocument::CHALLAN);
            $source?->forceFill(['status' => SaleDocument::DONE, 'next_document_id' => $doc->id])->save();

            return $doc->refresh();
        });
    }

    /**
     * Save changes to an open quotation or order: header and lines are replaced, number and date stay.
     *
     * @param  array<string, mixed>  $data  as create(), without kind and from
     */
    public function update(SaleDocument $doc, array $data, User $user): SaleDocument
    {
        return DB::transaction(function () use ($doc, $data, $user): SaleDocument {
            $store = $this->store();
            $customer = $this->customer($data);
            /** @var SaleDocument $locked */
            $locked = SaleDocument::query()->whereKey($doc->id)->lockForUpdate()->firstOrFail();
            if ($locked->store_id !== $store->id) {
                throw ValidationException::withMessages(['document' => __('Switch to the store this document belongs to first.')]);
            }
            if (! $locked->isEditable()) {
                throw ValidationException::withMessages(['document' => __('Only an open quotation or order can be changed.')]);
            }
            [$lines, $result, $priceList] = $this->lines($data, $store, $customer, $user);

            $locked->forceFill([
                ...$this->header($data, $locked->kind, $store, $customer, $priceList),
                ...$result['totals'],
            ])->save();
            $locked->items()->delete();
            $this->saveLines($locked, $lines, $result['lines'], false);

            return $locked->refresh();
        });
    }

    /**
     * Cancel an open document. A challan's goods come back into stock. The document it was made from
     * is open again.
     */
    public function cancel(SaleDocument $doc, User $user, ?string $reason): SaleDocument
    {
        return DB::transaction(function () use ($doc, $user, $reason): SaleDocument {
            /** @var SaleDocument $locked */
            $locked = SaleDocument::query()->whereKey($doc->id)->lockForUpdate()->firstOrFail();
            if ($locked->store_id !== $this->context->requireCurrentStoreId()) {
                throw ValidationException::withMessages(['document' => __('Switch to the store this document belongs to first.')]);
            }
            if ($locked->status === SaleDocument::CANCELLED) {
                throw ValidationException::withMessages(['document' => __('This document is already cancelled.')]);
            }
            if ($locked->status === SaleDocument::DONE) {
                throw ValidationException::withMessages(['document' => __('Something was already made from this document. Cancel that first.')]);
            }

            if ($locked->isChallan()) {
                $movements = StockMovement::query()
                    ->where('source_type', 'sale_document')
                    ->where('source_id', $locked->id)
                    ->where('type', 'challan')
                    ->with('product')
                    ->get();
                $this->ledger->lock($movements->pluck('product_id'));
                foreach ($movements as $movement) {
                    /** @var Product $product */
                    $product = $movement->product;
                    $this->ledger->move($product, [
                        'type' => 'challan_cancel',
                        'qty' => bcmul($movement->qty, '-1', 3),
                        'unit_cost' => $movement->unit_cost,
                        'batch_id' => $movement->batch_id,
                        'source_line_id' => $movement->source_line_id,
                        'source_type' => 'sale_document',
                        'source_id' => $locked->id,
                        'reference' => $locked->number,
                        'note' => __('Delivery challan cancelled'),
                        'created_by' => $user->id,
                    ]);
                }
            }

            if ($locked->source_document_id !== null) {
                SaleDocument::query()->whereKey($locked->source_document_id)->where('next_document_id', $locked->id)->lockForUpdate()->first()
                    ?->forceFill(['status' => SaleDocument::OPEN, 'next_document_id' => null])->save();
            }

            $locked->forceFill([
                'status' => SaleDocument::CANCELLED,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'cancel_reason' => $reason ?: null,
            ])->save();

            return $locked->refresh();
        });
    }

    /**
     * The document a new one is made from: open, in this store, and allowed to turn into $kind.
     */
    private function lockSource(mixed $id, string $kind): ?SaleDocument
    {
        if (! is_string($id) || $id === '') {
            return null;
        }
        /** @var SaleDocument|null $source */
        $source = SaleDocument::query()->where('store_id', $this->context->requireCurrentStoreId())->whereKey($id)->lockForUpdate()->first();
        if ($source === null) {
            throw ValidationException::withMessages(['from' => __('That document was not found in this store.')]);
        }
        if (! $source->isOpen()) {
            throw ValidationException::withMessages(['from' => __(':number is already done or cancelled.', ['number' => $source->number])]);
        }
        if (! in_array($kind, SaleDocument::NEXT[$source->kind], true)) {
            throw ValidationException::withMessages(['from' => __('A :from can\'t be turned into a :to.', [
                'from' => mb_strtolower((string) __(SaleDocument::LABELS[$source->kind])),
                'to' => mb_strtolower((string) __(SaleDocument::LABELS[$kind])),
            ])]);
        }

        return $source;
    }

    /** @param  array<string, mixed>  $data */
    private function customer(array $data): ?Customer
    {
        if (empty($data['customer_id'])) {
            if (trim((string) ($data['customer_name'] ?? '')) === '') {
                throw ValidationException::withMessages(['customer_id' => __('Choose a customer or type a name.')]);
            }

            return null;
        }

        /** @var Customer */
        return Customer::query()->whereKey((string) $data['customer_id'])->firstOrFail();
    }

    /**
     * The lines priced as on a bill: the customer's list rate unless someone allowed to change prices
     * typed another.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: list<array<string, mixed>>, 1: array{lines: list<array<string, mixed>>, totals: array<string, mixed>}, 2: PriceList|null}
     */
    private function lines(array $data, Store $store, ?Customer $customer, User $user): array
    {
        /** @var list<array<string, mixed>> $input */
        $input = array_values((array) $data['items']);
        $ids = array_values(array_unique(array_map(fn (array $l) => (string) $l['product_id'], $input)));
        $products = SaleService::sellable($store->id)->whereIn('products.id', $ids)->get()->keyBy('id');
        $priceList = PriceLists::of($customer);
        $fixed = $priceList ? PriceLists::fixedPrices($priceList, $ids) : [];
        $canChangePrice = $user->can('billing.change-price');
        $mrpCap = new BatchMrpCap($store->id, now()->toDateString());

        $lines = [];
        foreach ($input as $i => $line) {
            /** @var Product|null $product */
            $product = $products->get((string) $line['product_id']);
            // Typed in packs (2 strips): kept in stock units (30 tablets), decision #111.
            $line = PackQty::toStock($line, $product, $i, '99999');
            if (! $product) {
                throw ValidationException::withMessages(["items.{$i}.product_id" => __('This item is not sold in this store.')]);
            }
            $storePrice = StockLedger::dec((string) $product->getAttribute('store_price'), 2);
            $expected = $priceList ? PriceLists::price($storePrice, (string) $priceList->discount_pct, $fixed[$product->id] ?? null) : $storePrice;
            $qty = StockLedger::dec((string) $line['qty'], 3);
            $expected = $mrpCap->apply($product, $expected, $qty);
            $rate = isset($line['rate']) && $line['rate'] !== '' ? StockLedger::dec((string) $line['rate'], 2) : $expected;
            $pct = StockLedger::dec((string) ($line['discount_pct'] ?? 0), 2);

            if (! $canChangePrice && (bccomp($rate, $expected, 2) !== 0 || bccomp($pct, '0', 2) !== 0)) {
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
                // The rate is for one of the product's price units (a strip of 15), decision #108.
                'rate_per' => $product->pricePer(),
                'unit_factor' => $line['unit_factor'],
                'discount_pct' => $pct,
                'gst_rate' => $product->gst_rate,
                'price_includes_tax' => $product->price_includes_tax,
            ];
        }

        if (! $canChangePrice && bccomp(StockLedger::dec((string) ($data['bill_discount'] ?? 0), 2), '0', 2) !== 0) {
            throw ValidationException::withMessages(['bill_discount' => __('Only a manager can change prices or give discounts.')]);
        }

        $isInterstate = SaleService::isInterstate($store->state_code, $customer?->gstin, $customer?->state_code);
        try {
            $result = $this->calculator->calculate($lines, $data['bill_discount'] ?? 0, $store->chargesGst(), $isInterstate);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['bill_discount' => __('The bill discount can\'t be more than the bill.')]);
        }

        return [$lines, $result, $priceList];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function header(array $data, string $kind, Store $store, ?Customer $customer, ?PriceList $priceList): array
    {
        return [
            'valid_until' => $kind === SaleDocument::QUOTATION && ! empty($data['valid_until']) ? $data['valid_until'] : null,
            'customer_id' => $customer?->id,
            'customer_name' => $customer->name ?? trim((string) ($data['customer_name'] ?? '')),
            'customer_phone' => (($data['customer_phone'] ?? null) ?: null) ?? $customer?->phone,
            'customer_gstin' => $customer?->gstin,
            'customer_drug_licence_no' => $customer?->drug_licence_no,
            'price_list_name' => $priceList?->name,
            'is_tax_invoice' => $store->chargesGst(),
            'is_interstate' => SaleService::isInterstate($store->state_code, $customer?->gstin, $customer?->state_code),
            'notes' => ($data['notes'] ?? null) ?: null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $calculated
     */
    private function saveLines(SaleDocument $doc, array $lines, array $calculated, bool $takeStock): void
    {
        if ($takeStock) {
            $this->ledger->lock(array_map(fn (array $l) => $l['product']->id, array_filter($lines, fn (array $l) => $l['product']->track_stock)));
        }

        foreach ($calculated as $i => $amounts) {
            /** @var Product $product */
            $product = $lines[$i]['product'];
            $unitCost = $product->perStockUnit($product->purchase_price);
            $lineId = (string) Str::uuid7();
            $mrp = $product->getAttribute('store_mrp');

            if ($takeStock && $product->track_stock) {
                $movements = $this->ledger->moveAll($product, [
                    'type' => 'challan',
                    'qty' => bcmul($amounts['qty'], '-1', 3),
                    'source_type' => 'sale_document',
                    'source_id' => $doc->id,
                    'source_line_id' => $lineId,
                    'reference' => $doc->number,
                    'created_by' => $doc->created_by,
                    'allow_negative' => $product->allow_negative_stock,
                ]);
                $unitCost = $movements[count($movements) - 1]->unit_cost;
                if (($lowest = Batches::lowestMrp($movements)) !== null) {
                    $mrp = $lowest['mrp'];
                    if (bccomp(StockLedger::dec((string) $amounts['rate'], 2), $lowest['mrp'], 2) > 0) {
                        throw ValidationException::withMessages(["items.{$i}.rate" => __(':product is priced above the MRP of batch :batch (:mrp).', [
                            'product' => $product->name, 'batch' => (string) $lowest['batch_no'], 'mrp' => $lowest['mrp'],
                        ])]);
                    }
                }
            }

            // The line id is chosen before the stock moves, so each batch movement can name its line.
            $doc->items()->make([
                'store_id' => $doc->store_id,
                'product_id' => $product->id,
                'line_no' => $i + 1,
                'name' => $product->name,
                'name_ta' => $product->name_ta,
                'hsn' => $product->hsn,
                'is_service' => $product->isService(),
                'mrp' => $mrp,
                'unit_cost' => $unitCost,
                'unit_factor' => $lines[$i]['unit_factor'],
                ...array_diff_key($amounts, ['gross_amount' => true, 'net' => true]),
            ])->forceFill(['id' => $lineId])->save();
        }
    }

    private function store(): Store
    {
        return Store::query()->findOrFail($this->context->requireCurrentStoreId());
    }
}
