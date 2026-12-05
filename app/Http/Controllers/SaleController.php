<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\Einvoice;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Einvoice\EinvoiceService;
use App\Support\Sales\SaleService;
use App\Support\Sales\SoldBatches;
use App\Support\Sales\UpiQr;
use App\Support\Stock\InsufficientStock;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Bills list, bill detail, printed receipt, cancel and the public share link. */
class SaleController extends Controller
{
    private const SEARCH_SQL = "lower(number) like ? or lower(coalesce(customer_name, '')) like ? or coalesce(customer_phone, '') like ?";

    public function __construct(
        private readonly TenantContext $context,
        private readonly SaleService $sales,
    ) {}

    public function index(Request $request): Response
    {
        $storeId = $this->context->requireCurrentStoreId();
        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'status' => (string) $request->query('status', 'all'),
            'from' => $this->date($request->query('from')),
            'to' => $this->date($request->query('to')),
            'due' => $request->boolean('due'),
        ];

        $query = Sale::query()->where('store_id', $storeId)->latest('sold_at');

        if ($filters['search'] !== '') {
            $like = '%'.mb_strtolower(str_replace(['%', '_'], ['\%', '\_'], $filters['search'])).'%';
            $query->whereRaw('('.self::SEARCH_SQL.')', [$like, $like, $like]);
        }
        if (in_array($filters['status'], [Sale::COMPLETED, Sale::CANCELLED], true)) {
            $query->where('status', $filters['status']);
        }
        if ($filters['from']) {
            $query->where('sale_date', '>=', $filters['from']);
        }
        if ($filters['to']) {
            $query->where('sale_date', '<=', $filters['to']);
        }
        if ($filters['due']) {
            $query->where('status', Sale::COMPLETED)->whereColumn('paid_amount', '<', 'grand_total')->whereRaw('grand_total - paid_amount - returned_amount > 0');
        }

        $summary = Sale::query()
            ->where('store_id', $storeId)
            ->where('status', Sale::COMPLETED)
            ->selectRaw('coalesce(sum(grand_total) filter (where sale_date = current_date), 0) as today_total')
            ->selectRaw('count(*) filter (where sale_date = current_date) as today_count')
            ->selectRaw('coalesce(sum(grand_total - paid_amount - returned_amount), 0) as due')
            ->first();

        return Inertia::render('sales/Index', [
            'sales' => $query->paginate(40)->withQueryString()->through(fn (Sale $s) => [
                'id' => $s->id,
                'number' => $s->number,
                'status' => $s->status,
                'sold_at' => $s->sold_at->toIso8601String(),
                'customer' => $s->customer_name,
                'phone' => $s->customer_phone,
                'items' => $s->item_count,
                'grand_total' => $s->grand_total,
                'balance_due' => $s->balance_due,
                'counter' => $s->counter_code,
                'office' => $s->isOffice(),
                'due_date' => $s->due_date?->toDateString(),
            ]),
            'filters' => $filters,
            'summary' => [
                'todayTotal' => (string) ($summary?->getAttribute('today_total') ?? '0'),
                'todayCount' => (int) ($summary?->getAttribute('today_count') ?? 0),
                'due' => (string) ($summary?->getAttribute('due') ?? '0'),
            ],
        ]);
    }

    public function show(Request $request, Sale $sale): Response
    {
        $sale->load(['items.product.unit', 'items.product.secondaryUnit', 'payments.paymentMethod', 'createdBy:id,name', 'customer:id,code,name,phone,due_amount', 'sourceDocument:id,kind,number']);
        /** @var User $user */
        $user = $request->user();
        $returnedQty = SaleReturnController::returnedQty($sale);
        $batches = SoldBatches::forSale($sale);

        return Inertia::render('sales/Show', [
            'sale' => [
                ...$sale->only([
                    'id', 'number', 'status', 'counter_code', 'mode', 'customer_name', 'customer_phone', 'customer_gstin', 'customer_drug_licence_no',
                    'price_list_name', 'is_tax_invoice', 'is_interstate', 'item_count', 'gross_amount', 'line_discount', 'bill_discount',
                    'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'round_off', 'grand_total', 'paid_amount',
                    'tendered_amount', 'change_returned', 'refunded_amount', 'balance_due', 'notes', 'cancel_reason',
                    'returned_amount',
                ]),
                'sold_at' => $sale->sold_at->toIso8601String(),
                'office' => $sale->isOffice(),
                'due_date' => $sale->due_date?->toDateString(),
                'source_document' => $sale->sourceDocument?->only(['id', 'kind', 'number']),
                'cancelled_at' => $sale->cancelled_at?->toIso8601String(),
                'created_by' => $sale->createdBy?->name,
                'customer' => $sale->customer?->only(['id', 'code', 'name', 'phone', 'due_amount']),
                'items' => $sale->items->map(fn (SaleItem $i) => [
                    ...$i->only(['id', 'line_no', 'name', 'name_ta', 'qty', 'rate', 'mrp', 'discount_pct', 'discount_amount', 'bill_discount_share', 'gst_rate', 'taxable_amount', 'tax_amount', 'line_total']),
                    'product_id' => $i->product_id,
                    'returned_qty' => $returnedQty[$i->id] ?? '0.000',
                    'batches' => $batches[$i->id] ?? [],
                    'unit' => $i->product?->unit?->short_name,
                    'decimals' => (int) ($i->product->unit->decimals ?? 0),
                    // "2 strip + 6 pcs" and "per strip" (decisions #108, #111).
                    'qty_label' => $i->qtyLabel(),
                    'returned_label' => $i->labelOf($returnedQty[$i->id] ?? '0'),
                    'rate_unit' => $i->rateUnit(),
                ]),
                'payments' => $sale->payments->map(fn (SalePayment $p) => [
                    'id' => $p->id,
                    'amount' => $p->amount,
                    'paid_on' => $p->paid_on->toDateString(),
                    'method' => $p->paymentMethod->name ?? ucfirst($p->kind),
                    'reference' => $p->reference,
                    'via_receipt' => $p->receipt_id !== null,
                ]),
                'print_url' => route('sales.print', $sale),
                'credit_note_number' => $sale->credit_note_number,
                'einvoices' => Einvoice::query()->where('sale_id', $sale->id)->orderBy('created_at')->get()->map(fn (Einvoice $e) => [
                    'for_return' => $e->sale_return_id !== null,
                    'id' => $e->id,
                    'doc_type' => $e->doc_type,
                    'doc_number' => $e->doc_number,
                    'status' => $e->status,
                    'practice' => $e->provider === 'practice',
                    'irn' => $e->irn,
                    'ack_no' => $e->ack_no,
                    'ack_at' => $e->ack_at?->toIso8601String(),
                    'error' => $e->error,
                    'cancel_until' => $e->canCancelOnPortal() && $e->ack_at ? BusinessTime::local($e->ack_at)->modify('+1 day')->format('Y-m-d') : null,
                ])->values(),
                'credit_note_url' => $sale->credit_note_number ? route('sales.credit-note', $sale) : null,
                'returns' => SaleReturnController::listFor($sale),
                'share_url' => $sale->shareUrl(),
            ],
            'canCancel' => $user->can('billing.cancel'),
            'canSendEinvoice' => $user->can('billing.review'),
        ]);
    }

    /** Printable receipt (thermal 58/80 mm, or A4 with ?paper=a4). */
    public function print(Request $request, Sale $sale): View
    {
        return $this->receiptView($request, $sale, autoPrint: $request->boolean('print', true));
    }

    /** Printable credit note of a bill cancelled after its month. */
    public function creditNote(Request $request, Sale $sale): View
    {
        abort_if($sale->credit_note_number === null, 404);

        return $this->receiptView($request, $sale, autoPrint: $request->boolean('print', true), creditNote: true);
    }

    /** Signed public link sent to the customer on WhatsApp. No login needed. */
    public function public(Request $request, string $sale): View
    {
        // Links made before they expired were signed without a date; only dated links count now.
        abort_unless($request->has('expires'), 403);

        $found = $this->context->runAsSystem(fn () => Sale::query()->withoutGlobalScopes()->whereKey($sale)->first());
        abort_if($found === null, 404);

        return $this->context->runAs($found->account_id, [$found->store_id], $found->store_id,
            fn () => $this->receiptView($request, Sale::query()->findOrFail($found->id), autoPrint: false, public: true));
    }

    public function cancel(Request $request, Sale $sale, EinvoiceService $einvoices): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        /** @var User $user */
        $user = $request->user();

        try {
            $cancelled = $this->sales->cancel($sale, $user, $data['reason'] ?? null);
        } catch (InsufficientStock $e) {
            throw ValidationException::withMessages(['sale' => $e->getMessage()]);
        }
        $warning = $einvoices->afterCancel($cancelled);
        if ($warning !== null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $warning]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $cancelled->credit_note_number
            ? __('Bill :number cancelled with credit note :note. Stock put back.', ['number' => $sale->number, 'note' => $cancelled->credit_note_number])
            : __('Bill :number cancelled. Stock put back.', ['number' => $sale->number])]);

        return back();
    }

    private function receiptView(Request $request, Sale $sale, bool $autoPrint, bool $public = false, bool $creditNote = false): View
    {
        $sale->load(['items.product.unit', 'items.product.secondaryUnit', 'payments.paymentMethod', 'store', 'createdBy:id,name', 'sourceDocument:id,number']);
        $store = $sale->store;
        abort_if($store === null, 404);

        $paper = $request->query('paper') === 'a4' ? 'a4' : (string) $store->receipt_width;
        $counter = $sale->device_id ? Device::query()->find($sale->device_id) : null;

        $taxRows = $sale->items
            ->groupBy(fn (SaleItem $i) => $i->gst_rate)
            ->map(fn ($items, $rate) => [
                'rate' => ProductLookupController::rate((string) $rate),
                'taxable' => number_format((float) $items->sum(fn (SaleItem $i) => (float) $i->taxable_amount), 2, '.', ''),
                'tax' => number_format((float) $items->sum(fn (SaleItem $i) => (float) $i->tax_amount), 2, '.', ''),
            ])
            ->filter(fn (array $r) => (float) $r['tax'] > 0)
            ->sortKeys()
            ->values();

        $upi = bccomp($sale->balance_due, '0', 2) > 0 ? UpiQr::link($store, $sale->balance_due, $sale->number) : null;

        return view('receipts.bill', [
            'sale' => $sale,
            'batches' => array_map(SoldBatches::text(...), SoldBatches::forSale($sale)),
            'store' => $store,
            'paper' => $paper,
            'taxRows' => $taxRows,
            'counterName' => $counter?->name,
            'autoPrint' => $autoPrint,
            'public' => $public,
            'creditNote' => $creditNote,
            'einvoice' => $einvoice = Einvoice::query()->where('sale_id', $sale->id)
                ->where('doc_type', $creditNote ? Einvoice::CREDIT_NOTE : Einvoice::INVOICE)->whereNull('sale_return_id')
                ->whereIn('status', [Einvoice::GENERATED, Einvoice::CANCELLED])->whereNotNull('irn')->first(),
            'einvoiceQr' => $einvoice?->signed_qr ? UpiQr::svg($einvoice->signed_qr, 160) : null,
            'upiSvg' => $upi ? UpiQr::svg($upi, 140) : null,
        ]);
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }
}
