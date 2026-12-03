<?php

namespace App\Support\Sales;

use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleDocumentItem;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Cash\ClosedDays;
use App\Support\Einvoice\EinvoiceService;
use App\Support\Gst\Gstr1Builder;
use App\Support\Numbering\DocumentNumber;
use App\Support\Returns\LineShare;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Items of a completed bill brought back (Phase 12D). Each return is a credit note in the store's
 * credit note series. Each returned line takes its share of the bill line (LineShare), with the line
 * and bill discounts and tax in the same proportion; the credit note's total is rounded to the rupee,
 * and the return that brings the whole bill back takes exactly what is left of the bill's total.
 *
 * The money first comes off what is still owed on the bill (and so the customer's due); whatever is
 * left is paid back to the customer, by a payment method chosen at the time.
 * Goods can go back on the shelf at the cost they were sold at; services never do.
 */
class SaleReturnService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StockLedger $ledger,
        private readonly DocumentNumber $numbers,
        private readonly CustomerDues $dues,
        private readonly ClosedDays $closedDays,
        private readonly EinvoiceService $einvoices,
    ) {}

    /**
     * What earlier returns took of each line of the bill, by sale item id.
     *
     * @return array<string, array{qty: numeric-string, line_total: numeric-string, taxable: numeric-string, discount: numeric-string, bill_discount: numeric-string}>
     */
    public static function returnedByLine(string $saleId): array
    {
        $out = [];
        $rows = DB::table('sale_return_items as ri')
            ->join('sale_returns as r', 'r.id', '=', 'ri.sale_return_id')
            ->where('r.sale_id', $saleId)
            ->groupBy('ri.sale_item_id')
            ->selectRaw('ri.sale_item_id, sum(ri.qty) as qty, sum(ri.line_total) as line_total, sum(ri.taxable_amount) as taxable')
            ->selectRaw('sum(ri.discount_amount) as discount, sum(ri.bill_discount_share) as bill_discount')
            ->get();
        foreach ($rows as $row) {
            $out[(string) $row->sale_item_id] = [
                'qty' => StockLedger::dec((string) $row->qty, 3),
                'line_total' => StockLedger::dec((string) $row->line_total, 2),
                'taxable' => StockLedger::dec((string) $row->taxable, 2),
                'discount' => StockLedger::dec((string) $row->discount, 2),
                'bill_discount' => StockLedger::dec((string) $row->bill_discount, 2),
            ];
        }

        return $out;
    }

    /**
     * @param  array{items: list<array{sale_item_id: string, qty: mixed, restock?: bool}>, refund_method_id?: string|null, refund_reference?: string|null, reason?: string|null}  $data
     */
    public function create(Sale $sale, array $data, User $user): SaleReturn
    {
        return DB::transaction(function () use ($sale, $data, $user): SaleReturn {
            // Same lock order as billing, Receive and cancel: customer, then the bill, then stock.
            $customer = $sale->customer_id ? Customer::query()->whereKey($sale->customer_id)->lockForUpdate()->first() : null;

            /** @var Sale $locked */
            $locked = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($locked->store_id !== $this->context->requireCurrentStoreId()) {
                throw ValidationException::withMessages(['sale' => __('Switch to the store this bill belongs to first.')]);
            }
            if (! $locked->isCompleted()) {
                throw ValidationException::withMessages(['sale' => __('This bill is cancelled, so nothing can be returned.')]);
            }

            /** @var Collection<string, SaleItem> $items */
            $items = $locked->items()->with('product.unit')->get()->keyBy('id');
            $returned = self::returnedByLine($locked->id);

            $lines = [];
            foreach ($data['items'] as $i => $input) {
                $qty = StockLedger::dec($input['qty'] ?? 0, 3);
                if (bccomp($qty, '0', 3) <= 0) {
                    continue;
                }
                $item = $items->get((string) $input['sale_item_id']);
                if ($item === null) {
                    throw ValidationException::withMessages(["items.{$i}.qty" => __('That item is not on this bill.')]);
                }
                $before = $returned[$item->id] ?? ['qty' => '0.000', 'line_total' => '0.00', 'taxable' => '0.00', 'discount' => '0.00', 'bill_discount' => '0.00'];
                $left = bcsub($item->qty, $before['qty'], 3);
                if (bccomp($qty, $left, 3) > 0) {
                    throw ValidationException::withMessages(["items.{$i}.qty" => __('Only :qty of :item can still be returned.', ['qty' => self::plain($left), 'item' => $item->name])]);
                }
                $decimals = (int) ($item->product->unit->decimals ?? 0);
                if (bccomp($qty, bcround($qty, $decimals), 3) !== 0) {
                    throw ValidationException::withMessages(["items.{$i}.qty" => __(':item is sold in whole numbers.', ['item' => $item->name])]);
                }

                $after = bcadd($before['qty'], $qty, 3);
                $lineTotal = LineShare::of($item->line_total, $before['line_total'], $after, $item->qty);
                $taxable = LineShare::of($item->taxable_amount, $before['taxable'], $after, $item->qty);
                if (bccomp($taxable, $lineTotal, 2) > 0) {
                    $taxable = $lineTotal;
                }
                $lines[] = [
                    'item' => $item,
                    'qty' => $qty,
                    'line_total' => $lineTotal,
                    'taxable_amount' => $taxable,
                    'tax_amount' => bcsub($lineTotal, $taxable, 2),
                    'discount_amount' => LineShare::of($item->discount_amount, $before['discount'], $after, $item->qty),
                    'bill_discount_share' => LineShare::of($item->bill_discount_share, $before['bill_discount'], $after, $item->qty),
                    'restock' => ! $item->is_service && ($item->product->track_stock ?? false) && (bool) ($input['restock'] ?? true),
                    'whole' => bccomp($after, $item->qty, 3) === 0,
                ];
            }
            if ($lines === []) {
                throw ValidationException::withMessages(['items' => __('Enter how many of an item came back.')]);
            }

            $sum = ['taxable' => '0.00', 'tax' => '0.00', 'total' => '0.00', 'qty' => '0.000', 'cost' => '0.00'];
            foreach ($lines as $line) {
                $sum['taxable'] = bcadd($sum['taxable'], $line['taxable_amount'], 2);
                $sum['tax'] = bcadd($sum['tax'], $line['tax_amount'], 2);
                $sum['total'] = bcadd($sum['total'], $line['line_total'], 2);
                $sum['qty'] = bcadd($sum['qty'], $line['qty'], 3);
                if ($line['restock']) {
                    $sum['cost'] = bcadd($sum['cost'], bcround(bcmul($line['qty'], $line['item']->unit_cost, 8), 2), 2);
                }
            }

            // The return that brings back everything still on the bill takes exactly what is left of its total.
            $everything = $items->every(function (SaleItem $item) use ($returned, $lines): bool {
                $line = collect($lines)->first(fn (array $l) => $l['item']->id === $item->id);

                return $line !== null ? $line['whole'] : bccomp($returned[$item->id]['qty'] ?? '0', $item->qty, 3) === 0;
            });
            $left = bcsub($locked->grand_total, $locked->returned_amount, 2);
            $grand = $everything ? $left : bcround($sum['total'], 0);
            if (bccomp($grand, $left, 2) > 0) {
                $grand = $left;
            }
            if (bccomp($grand, '0', 2) < 0) {
                $grand = '0.00';
            }

            // Off what is still owed first; the rest goes back to the customer.
            $balance = $locked->balance_due;
            $dueReduced = bccomp($grand, $balance, 2) <= 0 ? $grand : $balance;
            $refund = bcsub($grand, $dueReduced, 2);
            $today = BusinessTime::local(now());

            $method = null;
            if (bccomp($refund, '0', 2) > 0) {
                $methodId = (string) ($data['refund_method_id'] ?? '');
                $method = $methodId === '' ? null : PaymentMethod::query()->whereKey($methodId)->where('is_active', true)->first();
                if ($method === null) {
                    throw ValidationException::withMessages(['refund_method_id' => __('Choose how the money is paid back.')]);
                }
                if ($method->kind === 'cash') {
                    $this->closedDays->guard($today, 'refund_method_id');
                }
            }

            $number = $this->numbers->next('credit_note', '0', $today, 'C');
            if (strlen($number) > DocumentNumber::MAX_LENGTH) {
                // GST Rule 53: a credit note number has at most 16 characters.
                throw ValidationException::withMessages(['sale' => __('This store has used every credit note number for this financial year. Contact support.')]);
            }

            $split = Gstr1Builder::split($sum['tax'], $locked->is_interstate);
            /** @var SaleReturn $return */
            $return = SaleReturn::query()->create([
                'store_id' => $locked->store_id,
                'sale_id' => $locked->id,
                'number' => $number,
                'return_date' => $today->format('Y-m-d'),
                'customer_id' => $locked->customer_id,
                'customer_name' => $locked->customer_name,
                'customer_gstin' => $locked->customer_gstin,
                'is_tax_invoice' => $locked->is_tax_invoice,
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

            $restock = collect($lines)->filter(fn (array $l) => $l['restock']);
            $this->ledger->lock($restock->map(fn (array $l) => $l['item']->product_id));
            foreach ($lines as $n => $line) {
                /** @var SaleItem $item */
                $item = $line['item'];
                $return->items()->create([
                    'store_id' => $return->store_id,
                    'sale_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'line_no' => $n + 1,
                    'name' => $item->name,
                    'name_ta' => $item->name_ta,
                    'hsn' => $item->hsn,
                    'is_service' => $item->is_service,
                    'qty' => $line['qty'],
                    'rate' => $item->rate,
                    'price_includes_tax' => $item->price_includes_tax,
                    'discount_amount' => $line['discount_amount'],
                    'bill_discount_share' => $line['bill_discount_share'],
                    'gst_rate' => $item->gst_rate,
                    'taxable_amount' => $line['taxable_amount'],
                    'tax_amount' => $line['tax_amount'],
                    'line_total' => $line['line_total'],
                    'unit_cost' => $item->unit_cost,
                    'restock' => $line['restock'],
                ]);
                if ($line['restock']) {
                    /** @var Product $product */
                    $product = $item->product;
                    $movement = [
                        'type' => 'sale_return',
                        'unit_cost' => $item->unit_cost,
                        'source_type' => 'sale_return',
                        'source_id' => $return->id,
                        'source_line_id' => $item->id,
                        'reference' => $number,
                        'note' => __('Returned from bill :number', ['number' => $locked->number]),
                        'created_by' => $user->id,
                    ];
                    // Back into the batches the line was sold from; anything more to the "no batch" row.
                    $left = $line['qty'];
                    foreach ($product->track_batches ? $this->soldBatches($locked, $item) : [] as $batchId => $open) {
                        if (bccomp($left, '0', 3) <= 0) {
                            break;
                        }
                        $qty = bccomp($open, $left, 3) < 0 ? $open : $left;
                        $this->ledger->move($product, [...$movement, 'qty' => $qty, 'batch_id' => $batchId]);
                        $left = bcsub($left, $qty, 3);
                    }
                    if (bccomp($left, '0', 3) > 0) {
                        $this->ledger->move($product, [...$movement, 'qty' => $left]);
                    }
                }
            }

            $locked->forceFill([
                'returned_amount' => bcadd($locked->returned_amount, $grand, 2),
                'paid_amount' => bcsub($locked->paid_amount, $refund, 2),
            ])->save();

            if ($customer !== null && bccomp($dueReduced, '0', 2) > 0) {
                $this->dues->adjust($customer, bcsub('0', $dueReduced, 2), "return {$number} on bill {$locked->number}");
            }

            $this->einvoices->onReturn(Store::query()->findOrFail($locked->store_id), $locked, $return);

            return $return->refresh();
        });
    }

    /**
     * The batches a bill line's goods came from, with how much of each has not come back yet, in the
     * order they were sold. A bill made from a delivery challan took its goods with the challan line.
     *
     * @return array<string, numeric-string> batch id => quantity
     */
    private function soldBatches(Sale $sale, SaleItem $item): array
    {
        $soldLine = $item->id;
        if ($sale->source_document_id !== null) {
            $challanLine = SaleDocumentItem::query()
                ->where('sale_document_id', $sale->source_document_id)
                ->where('line_no', $item->line_no)
                ->value('id');
            $soldLine = is_string($challanLine) ? $challanLine : $soldLine;
        }

        $open = [];
        $sold = StockMovement::query()
            ->where('source_line_id', $soldLine)
            ->whereIn('type', ['sale', 'challan'])
            ->whereNotNull('batch_id')
            ->orderBy('moved_at')->orderBy('id')
            ->get(['batch_id', 'qty']);
        foreach ($sold as $m) {
            $open[(string) $m->batch_id] = bcsub($open[(string) $m->batch_id] ?? '0', $m->qty, 3);
        }
        $back = StockMovement::query()
            ->where('source_line_id', $item->id)
            ->where('type', 'sale_return')
            ->whereNotNull('batch_id')
            ->get(['batch_id', 'qty']);
        foreach ($back as $m) {
            if (isset($open[(string) $m->batch_id])) {
                $open[(string) $m->batch_id] = bcsub($open[(string) $m->batch_id], $m->qty, 3);
            }
        }

        return array_filter($open, fn (string $q) => bccomp($q, '0', 3) > 0);
    }

    /** A quantity without trailing zeros, for messages. */
    private static function plain(string $qty): string
    {
        return str_contains($qty, '.') ? (rtrim(rtrim($qty, '0'), '.') ?: '0') : $qty;
    }
}
