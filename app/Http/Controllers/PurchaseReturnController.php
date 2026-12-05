<?php

namespace App\Http\Controllers;

use App\Models\PaymentMethod;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\User;
use App\Support\Purchases\PurchaseReturnService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** "Return items" on a purchase (Phase 12D): goods sent back to the supplier, as a debit note. */
class PurchaseReturnController extends Controller
{
    public function __construct(private readonly PurchaseReturnService $returns) {}

    public function create(Purchase $purchase): Response|RedirectResponse
    {
        if (! $purchase->isPosted()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('Only posted purchases can be returned.')]);

            return to_route('purchases.show', $purchase);
        }
        $purchase->load(['supplier:id,name', 'items.product.unit', 'items.product.secondaryUnit']);
        $returned = PurchaseReturnService::returnedByLine($purchase->id);

        $lines = $purchase->items->map(function (PurchaseItem $i) use ($returned): array {
            $before = $returned[$i->id] ?? null;

            return [
                'id' => $i->id,
                'name' => $i->product->name ?? '',
                'qty' => $i->qty,
                'free_qty' => $i->free_qty,
                'returned_qty' => $before['qty'] ?? '0.000',
                'line_total' => $i->line_total,
                'returned_total' => $before['line_total'] ?? '0.00',
                'unit' => $i->product?->unit?->short_name,
                'decimals' => (int) ($i->product->unit->decimals ?? 0),
                // Bought in strips: it can go back in strips of the same size (decision #111).
                ...$i->typedPack(),
                'free_label' => $i->labelOf($i->free_qty),
                'batch_no' => $i->batch_no,
            ];
        })->values();

        if ($purchase->items->every(fn (PurchaseItem $i) => bccomp($returned[$i->id]['qty'] ?? '0', bcadd($i->qty, $i->free_qty, 3), 3) >= 0)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('Every item of this purchase has already been sent back.')]);

            return to_route('purchases.show', $purchase);
        }

        return Inertia::render('purchases/Return', [
            'purchase' => [
                'id' => $purchase->id,
                'number' => $purchase->number,
                'purchase_date' => $purchase->purchase_date->toDateString(),
                'supplier' => $purchase->supplier->name ?? '',
                'supplier_invoice_no' => $purchase->supplier_invoice_no,
                'grand_total' => $purchase->grand_total,
                'returned_amount' => $purchase->returned_amount,
                'balance_due' => $purchase->balance_due,
            ],
            'lines' => $lines,
            'paymentMethods' => PaymentMethod::query()->where('is_active', true)->orderBy('sort')->get(['id', 'name', 'kind']),
        ]);
    }

    public function store(Request $request, Purchase $purchase): RedirectResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.purchase_item_id' => ['required', 'uuid'],
            'items.*.qty' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            // Typed in the line's pack (strips) or in stock units (decision #111).
            'items.*.unit' => ['nullable', Rule::in(['pack', 'base'])],
            'refund_method_id' => ['nullable', 'uuid'],
            'refund_reference' => ['nullable', 'string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);
        /** @var User $user */
        $user = $request->user();

        /** @var array{items: list<array{purchase_item_id: string, qty: mixed, unit?: string|null}>, refund_method_id?: string|null, refund_reference?: string|null, reason?: string|null} $data */
        $return = $this->returns->create($purchase, $data, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => bccomp($return->refund_amount, '0', 2) > 0
            ? __('Debit note :number saved. The supplier pays back :amount.', ['number' => $return->number, 'amount' => '₹'.number_format((float) $return->refund_amount, 2)])
            : __('Debit note :number saved.', ['number' => $return->number])]);

        return to_route('purchases.show', $purchase);
    }

    /** Printable debit note (A4) to send with the goods. */
    public function print(Request $request, PurchaseReturn $purchaseReturn): View
    {
        $purchaseReturn->load(['items.product.unit', 'purchase', 'supplier', 'refundMethod', 'store']);
        abort_if($purchaseReturn->store === null || $purchaseReturn->purchase === null, 404);
        $purchase = $purchaseReturn->purchase;
        $supplier = $purchaseReturn->supplier;
        $invoice = $purchase->supplier_invoice_no
            ? 'Against your invoice '.$purchase->supplier_invoice_no.($purchase->supplier_invoice_date ? ' dated '.$purchase->supplier_invoice_date->format('d-m-Y') : '')
            : 'Against purchase '.$purchase->number;

        return view('receipts.return', [
            'store' => $purchaseReturn->store,
            'title' => 'DEBIT NOTE',
            'number' => $purchaseReturn->number,
            'date' => $purchaseReturn->return_date,
            'reference' => $invoice,
            'partyLabel' => 'Supplier',
            'party' => ['name' => $supplier?->name, 'phone' => $supplier?->phone, 'gstin' => $supplier?->gstin, 'drug_licence_no' => $supplier?->drug_licence_no],
            'isTax' => $purchaseReturn->store->chargesGst(),
            'interstate' => $purchaseReturn->is_interstate,
            'lines' => $purchaseReturn->items->map(fn (PurchaseReturnItem $i) => [
                'no' => $i->line_no, 'name' => $i->product->name ?? '', 'hsn' => $i->product?->hsn, 'qty' => $i->qty, 'unit' => $i->product?->unit?->short_name,
                'rate' => null, 'gst_rate' => $i->gst_rate, 'taxable' => $i->taxable_amount, 'tax' => $i->tax_amount, 'amount' => $i->line_total,
            ])->all(),
            'doc' => $purchaseReturn,
            'moneyRows' => array_filter([
                bccomp($purchaseReturn->due_reduced, '0', 2) > 0 ? ['Taken off what we owe you', $purchaseReturn->due_reduced] : null,
                bccomp($purchaseReturn->refund_amount, '0', 2) > 0 ? ['To be paid back to us', $purchaseReturn->refund_amount] : null,
            ]),
            'reason' => $purchaseReturn->reason,
            'einvoice' => null,
            'einvoiceQr' => null,
            'autoPrint' => $request->boolean('print', true),
        ]);
    }

    /**
     * The returns of a purchase, for its page.
     *
     * @return list<array<string, mixed>>
     */
    public static function listFor(Purchase $purchase): array
    {
        return array_values($purchase->returns()->with('refundMethod:id,name')->get()->map(fn (PurchaseReturn $r) => [
            'id' => $r->id,
            'number' => $r->number,
            'return_date' => $r->return_date->toDateString(),
            'item_count' => $r->item_count,
            'grand_total' => $r->grand_total,
            'due_reduced' => $r->due_reduced,
            'refund_amount' => $r->refund_amount,
            'refund_method' => $r->refundMethod->name ?? ($r->refund_kind ? ucfirst($r->refund_kind) : null),
            'reason' => $r->reason,
            'print_url' => route('purchase-returns.print', $r),
        ])->all());
    }
}
