<?php

namespace App\Http\Controllers;

use App\Models\Einvoice;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\User;
use App\Support\Einvoice\EinvoiceService;
use App\Support\Sales\SaleReturnService;
use App\Support\Sales\UpiQr;
use App\Support\Stock\StockLedger;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** "Return items" on a bill (Phase 12D): pick what came back, see the money, save a credit note. */
class SaleReturnController extends Controller
{
    public function __construct(private readonly SaleReturnService $returns) {}

    public function create(Sale $sale): Response|RedirectResponse
    {
        if (! $sale->isCompleted()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('This bill is cancelled, so nothing can be returned.')]);

            return to_route('sales.show', $sale);
        }
        $sale->load(['items.product.unit', 'items.product.secondaryUnit']);
        $returned = SaleReturnService::returnedByLine($sale->id);

        $lines = $sale->items->map(function (SaleItem $i) use ($returned): array {
            $before = $returned[$i->id] ?? null;

            return [
                'id' => $i->id,
                'name' => $i->name,
                'name_ta' => $i->name_ta,
                'qty' => $i->qty,
                'returned_qty' => $before['qty'] ?? '0.000',
                'rate' => $i->rate,
                'line_total' => $i->line_total,
                'returned_total' => $before['line_total'] ?? '0.00',
                'unit' => $i->product?->unit?->short_name,
                'decimals' => (int) ($i->product->unit->decimals ?? 0),
                // Sold in strips: it can come back in strips of the same size (decision #111).
                ...$i->typedPack(),
                'rate_unit' => $i->rateUnit(),
                'can_restock' => ! $i->is_service && (bool) ($i->product->track_stock ?? false),
            ];
        })->values();

        if ($sale->items->every(fn (SaleItem $i) => bccomp($returned[$i->id]['qty'] ?? '0', $i->qty, 3) >= 0)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('Every item of this bill has already been returned.')]);

            return to_route('sales.show', $sale);
        }

        return Inertia::render('sales/Return', [
            'sale' => [
                'id' => $sale->id,
                'number' => $sale->number,
                'sold_at' => $sale->sold_at->toIso8601String(),
                'customer_name' => $sale->customer_name,
                'grand_total' => $sale->grand_total,
                'paid_amount' => $sale->paid_amount,
                'returned_amount' => $sale->returned_amount,
                'balance_due' => $sale->balance_due,
            ],
            'lines' => $lines,
            'paymentMethods' => PaymentMethod::query()->where('is_active', true)->orderBy('sort')->get(['id', 'name', 'kind']),
        ]);
    }

    public function store(Request $request, Sale $sale, EinvoiceService $einvoices): RedirectResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.sale_item_id' => ['required', 'uuid'],
            'items.*.qty' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            // Typed in the line's pack (strips) or in stock units (decision #111).
            'items.*.unit' => ['nullable', Rule::in(['pack', 'base'])],
            'items.*.restock' => ['boolean'],
            'refund_method_id' => ['nullable', 'uuid'],
            'refund_reference' => ['nullable', 'string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);
        /** @var User $user */
        $user = $request->user();

        /** @var array{items: list<array{sale_item_id: string, qty: mixed, unit?: string|null, restock?: bool}>, refund_method_id?: string|null, refund_reference?: string|null, reason?: string|null} $data */
        $return = $this->returns->create($sale, $data, $user);
        $einvoices->sendFor($sale);

        Inertia::flash('toast', ['type' => 'success', 'message' => bccomp($return->refund_amount, '0', 2) > 0
            ? __('Credit note :number saved. Pay back :amount.', ['number' => $return->number, 'amount' => '₹'.number_format((float) $return->refund_amount, 2)])
            : __('Credit note :number saved.', ['number' => $return->number])]);

        return to_route('sales.show', $sale);
    }

    /** Printable credit note (A4). */
    public function print(Request $request, SaleReturn $saleReturn): View
    {
        $saleReturn->load(['items.product.unit', 'sale', 'refundMethod', 'store']);
        abort_if($saleReturn->store === null || $saleReturn->sale === null, 404);
        $sale = $saleReturn->sale;

        $einvoice = Einvoice::query()->where('sale_return_id', $saleReturn->id)
            ->whereIn('status', [Einvoice::GENERATED, Einvoice::CANCELLED])->whereNotNull('irn')->first();

        return view('receipts.return', [
            'store' => $saleReturn->store,
            'title' => $saleReturn->is_tax_invoice ? 'CREDIT NOTE' : 'CREDIT NOTE (BILL OF SUPPLY)',
            'number' => $saleReturn->number,
            'date' => $saleReturn->return_date,
            'reference' => 'Against bill '.$sale->number.' dated '.$sale->sale_date->format('d-m-Y'),
            'partyLabel' => 'Customer',
            'party' => ['name' => $saleReturn->customer_name, 'phone' => $sale->customer_phone, 'gstin' => $saleReturn->customer_gstin, 'drug_licence_no' => $sale->customer_drug_licence_no],
            'isTax' => $saleReturn->is_tax_invoice,
            'interstate' => $saleReturn->is_interstate,
            'lines' => $saleReturn->items->map(fn (SaleReturnItem $i) => [
                'no' => $i->line_no, 'name' => $i->name, 'hsn' => $i->hsn, 'qty' => $i->qty, 'unit' => $i->product?->unit?->short_name,
                'rate' => $i->rate, 'gst_rate' => $i->gst_rate, 'taxable' => $i->taxable_amount, 'tax' => $i->tax_amount, 'amount' => $i->line_total,
            ])->all(),
            'doc' => $saleReturn,
            'moneyRows' => array_filter([
                bccomp($saleReturn->due_reduced, '0', 2) > 0 ? ['Taken off the amount due', $saleReturn->due_reduced] : null,
                bccomp($saleReturn->refund_amount, '0', 2) > 0 ? ['Paid back ('.($saleReturn->refundMethod->name ?? ucfirst((string) $saleReturn->refund_kind)).')', $saleReturn->refund_amount] : null,
            ]),
            'reason' => $saleReturn->reason,
            'einvoice' => $einvoice,
            'einvoiceQr' => $einvoice?->signed_qr ? UpiQr::svg($einvoice->signed_qr, 160) : null,
            'autoPrint' => $request->boolean('print', true),
        ]);
    }

    /**
     * The returns of a bill, for its page.
     *
     * @return list<array<string, mixed>>
     */
    public static function listFor(Sale $sale): array
    {
        return array_values($sale->returns()->with('refundMethod:id,name')->get()->map(fn (SaleReturn $r) => [
            'id' => $r->id,
            'number' => $r->number,
            'return_date' => $r->return_date->toDateString(),
            'item_count' => $r->item_count,
            'grand_total' => $r->grand_total,
            'due_reduced' => $r->due_reduced,
            'refund_amount' => $r->refund_amount,
            'refund_method' => $r->refundMethod->name ?? ($r->refund_kind ? ucfirst($r->refund_kind) : null),
            'reason' => $r->reason,
            'print_url' => route('sale-returns.print', $r),
        ])->all());
    }

    /**
     * Quantity returned of each line of a bill.
     *
     * @return array<string, numeric-string>
     */
    public static function returnedQty(Sale $sale): array
    {
        return array_map(fn (array $r) => StockLedger::dec($r['qty'], 3), SaleReturnService::returnedByLine($sale->id));
    }
}
