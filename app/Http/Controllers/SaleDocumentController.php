<?php

namespace App\Http\Controllers;

use App\Models\PaymentMethod;
use App\Models\SaleDocument;
use App\Models\SaleDocumentItem;
use App\Models\Store;
use App\Models\User;
use App\Support\Einvoice\EinvoiceService;
use App\Support\Sales\SaleDocumentService;
use App\Support\Sales\SaleService;
use App\Support\Sales\SoldBatches;
use App\Support\Stock\Batches;
use App\Support\Stock\InsufficientStock;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Office invoices, quotations, sales orders and delivery challans (Phase 12C): made at a desk, not a
 * counter. One form for all four; "Make order / challan / bill" opens it filled from the earlier document.
 */
class SaleDocumentController extends Controller
{
    public const MAX_LINES = 300;

    public function __construct(
        private readonly TenantContext $context,
        private readonly SaleDocumentService $documents,
        private readonly SaleService $sales,
    ) {}

    public function index(Request $request): Response
    {
        $kind = in_array($request->query('kind'), SaleDocument::KINDS, true) ? (string) $request->query('kind') : SaleDocument::QUOTATION;
        $filters = [
            'kind' => $kind,
            'search' => trim((string) $request->query('search', '')),
            'status' => in_array($request->query('status'), [SaleDocument::OPEN, SaleDocument::DONE, SaleDocument::CANCELLED], true) ? (string) $request->query('status') : 'all',
        ];

        $query = SaleDocument::query()
            ->where('store_id', $this->context->requireCurrentStoreId())
            ->where('kind', $kind)
            ->latest('created_at');
        if ($filters['search'] !== '') {
            $like = '%'.mb_strtolower(str_replace(['%', '_'], ['\%', '\_'], $filters['search'])).'%';
            $query->whereRaw("(lower(number) like ? or lower(coalesce(customer_name, '')) like ? or coalesce(customer_phone, '') like ?)", [$like, $like, $like]);
        }
        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }

        $counts = SaleDocument::query()
            ->where('store_id', $this->context->requireCurrentStoreId())
            ->where('status', SaleDocument::OPEN)
            ->selectRaw('kind, count(*) as n')
            ->groupBy('kind')
            ->pluck('n', 'kind');

        return Inertia::render('documents/Index', [
            'documents' => $query->paginate(40)->withQueryString()->through(fn (SaleDocument $d) => [
                'id' => $d->id,
                'number' => $d->number,
                'status' => $d->status,
                'doc_date' => $d->doc_date->toDateString(),
                'valid_until' => $d->valid_until?->toDateString(),
                'customer' => $d->customer_name,
                'items' => $d->item_count,
                'grand_total' => $d->grand_total,
            ]),
            'filters' => $filters,
            'openCounts' => collect(SaleDocument::KINDS)->mapWithKeys(fn (string $k) => [$k => (int) ($counts[$k] ?? 0)]),
        ]);
    }

    /** New quotation / order / challan, optionally from an earlier document (?from=). */
    public function create(Request $request): Response
    {
        $kind = $request->query('kind');
        abort_unless(in_array($kind, SaleDocument::KINDS, true), 404);

        return $this->form((string) $kind, null, $this->source($request, (string) $kind));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, withKind: true);
        /** @var User $user */
        $user = $request->user();

        try {
            $doc = $this->documents->create($data, $user);
        } catch (InsufficientStock $e) {
            throw ValidationException::withMessages(['document' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':document :number saved.', ['document' => __(SaleDocument::LABELS[$doc->kind]), 'number' => $doc->number])]);

        return redirect()->route('documents.show', $doc);
    }

    public function show(SaleDocument $document): Response
    {
        $document->load(['items.product.unit', 'items.product.secondaryUnit', 'createdBy:id,name', 'source:id,kind,number', 'nextDocument:id,kind,number,status', 'sale:id,number,status']);
        $batches = SoldBatches::forDocument($document);

        return Inertia::render('documents/Show', [
            'document' => [
                ...$document->only([
                    'id', 'kind', 'number', 'status', 'customer_id', 'customer_name', 'customer_phone', 'customer_gstin', 'customer_drug_licence_no', 'price_list_name',
                    'is_tax_invoice', 'is_interstate', 'item_count', 'gross_amount', 'line_discount', 'bill_discount', 'taxable_amount',
                    'cgst_amount', 'sgst_amount', 'igst_amount', 'round_off', 'grand_total', 'notes', 'cancel_reason',
                ]),
                'doc_date' => $document->doc_date->toDateString(),
                'valid_until' => $document->valid_until?->toDateString(),
                'created_at' => $document->created_at->toIso8601String(),
                'cancelled_at' => $document->cancelled_at?->toIso8601String(),
                'created_by' => $document->createdBy?->name,
                'source' => $document->source?->only(['id', 'kind', 'number']),
                'next_document' => $document->nextDocument?->only(['id', 'kind', 'number', 'status']),
                'sale' => $document->sale?->only(['id', 'number', 'status']),
                'editable' => $document->isEditable(),
                'next' => $document->isOpen() ? SaleDocument::NEXT[$document->kind] : [],
                'items' => $document->items->map(fn (SaleDocumentItem $i) => [
                    ...$i->only(['id', 'line_no', 'name', 'name_ta', 'hsn', 'qty', 'rate', 'discount_pct', 'discount_amount', 'gst_rate', 'taxable_amount', 'tax_amount', 'line_total']),
                    // Only a delivery challan takes goods out of stock.
                    'batches' => $batches[$i->id] ?? [],
                    'unit' => $i->product?->unit?->short_name,
                    'decimals' => (int) ($i->product->unit->decimals ?? 0),
                    // "2 strip + 6 pcs" and "per strip" (decisions #108, #111).
                    'qty_label' => $i->qtyLabel(),
                    'rate_unit' => $i->rateUnit(),
                ]),
                'print_url' => route('documents.print', $document),
            ],
        ]);
    }

    public function edit(SaleDocument $document): Response|RedirectResponse
    {
        if (! $document->isEditable()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('Only an open quotation or order can be changed.')]);

            return redirect()->route('documents.show', $document);
        }

        return $this->form($document->kind, $document, null);
    }

    public function update(Request $request, SaleDocument $document): RedirectResponse
    {
        $data = $this->validated($request, withKind: false);
        /** @var User $user */
        $user = $request->user();
        $saved = $this->documents->update($document, $data, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __(':document :number saved.', ['document' => __(SaleDocument::LABELS[$saved->kind]), 'number' => $saved->number])]);

        return redirect()->route('documents.show', $saved);
    }

    public function cancel(Request $request, SaleDocument $document): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        /** @var User $user */
        $user = $request->user();

        try {
            $cancelled = $this->documents->cancel($document, $user, $data['reason'] ?? null);
        } catch (InsufficientStock $e) {
            throw ValidationException::withMessages(['document' => $e->getMessage()]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $cancelled->isChallan()
            ? __(':number cancelled. Stock put back.', ['number' => $cancelled->number])
            : __(':number cancelled.', ['number' => $cancelled->number])]);

        return back();
    }

    /** A4 page to print or save as PDF. */
    public function print(Request $request, SaleDocument $document): View
    {
        $document->load(['items.product.unit', 'items.product.secondaryUnit', 'store', 'source:id,number']);
        abort_if($document->store === null, 404);

        return view('receipts.document', [
            'doc' => $document,
            'batches' => array_map(SoldBatches::text(...), SoldBatches::forDocument($document)),
            'store' => $document->store,
            'autoPrint' => $request->boolean('print', true),
        ]);
    }

    /** New office invoice, optionally from a quotation, order or challan (?from=). */
    public function createInvoice(Request $request): Response
    {
        return $this->form('invoice', null, $this->source($request, 'invoice'));
    }

    public function storeInvoice(Request $request, EinvoiceService $einvoices): RedirectResponse
    {
        $accountId = $this->context->requireAccountId();
        $data = $request->validate([
            ...$this->rules($accountId),
            'id' => ['required', 'uuid'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:+1 year'],
            'payments' => ['present', 'array', 'max:1'],
            'payments.*.payment_method_id' => ['required', 'uuid'],
            'payments.*.amount' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'payments.*.reference' => ['nullable', 'string', 'max:40'],
        ], $this->messages());
        /** @var User $user */
        $user = $request->user();

        try {
            $sale = $this->sales->createInOffice($data, $user);
        } catch (InsufficientStock $e) {
            throw ValidationException::withMessages(['document' => $e->getMessage()]);
        }
        $einvoices->sendFor($sale);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invoice :number saved.', ['number' => $sale->number])]);

        return redirect()->route('sales.show', $sale);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $withKind): array
    {
        $rules = $this->rules($this->context->requireAccountId());
        if ($withKind) {
            $rules['kind'] = ['required', Rule::in(SaleDocument::KINDS)];
        } else {
            unset($rules['from']);
        }

        return $request->validate($rules, $this->messages());
    }

    /** @return array<string, mixed> */
    private function rules(string $accountId): array
    {
        return [
            'customer_id' => ['nullable', 'uuid', Rule::exists('customers', 'id')->where('account_id', $accountId)],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'regex:/^[0-9+ ]{10,15}$/'],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'bill_discount' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'notes' => ['nullable', 'string', 'max:300'],
            'from' => ['nullable', 'uuid'],
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'items.*.product_id' => ['required', 'uuid'],
            'items.*.qty' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:99999'],
            // Typed in the product's pack (strips) or in stock units (decision #111).
            'items.*.unit' => ['nullable', Rule::in(['pack', 'base'])],
            'items.*.rate' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999'],
            'items.*.discount_pct' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'items.required' => __('Add at least one item.'),
            'items.min' => __('Add at least one item.'),
        ];
    }

    /** The open document a new one is made from, for filling the form. */
    private function source(Request $request, string $kind): ?SaleDocument
    {
        $id = $request->query('from');
        if (! is_string($id) || ! preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            return null;
        }
        $source = SaleDocument::query()->where('store_id', $this->context->requireCurrentStoreId())->whereKey($id)->first();
        abort_if($source === null, 404);
        if (! $source->isOpen() || ! in_array($kind, SaleDocument::NEXT[$source->kind], true)) {
            abort(409, __(':number is already done or cancelled.', ['number' => $source->number]));
        }

        return $source;
    }

    private function form(string $kind, ?SaleDocument $document, ?SaleDocument $source): Response
    {
        $store = Store::query()->findOrFail($this->context->requireCurrentStoreId());
        /** @var User $user */
        $user = request()->user();
        $filled = $document ?? $source;
        $filled?->load(['items.product', 'customer:id,code,name,phone,gstin,state_code,credit_limit,due_amount,price_list_id']);

        $products = $filled
            ? SaleService::priced($store->id)->whereIn('products.id', $filled->items->pluck('product_id'))->get()->keyBy('id')
            : collect();
        $batches = Batches::forProducts($store->id, Batches::trackedIds($products), now()->toDateString());
        // A bill from a challan: the goods left with the challan, so its batches set the MRP (Phase 12E).
        $challanBatches = $kind === 'invoice' && $source?->isChallan() === true ? SoldBatches::forDocument($source) : [];

        return Inertia::render('documents/Form', [
            'kind' => $kind,
            'document' => $document ? ['id' => $document->id, 'number' => $document->number] : null,
            'source' => $source ? ['id' => $source->id, 'kind' => $source->kind, 'number' => $source->number] : null,
            'filled' => $filled ? [
                'customer' => $filled->customer,
                'customer_name' => $filled->customer_name,
                'customer_phone' => $filled->customer_phone,
                'valid_until' => $filled->valid_until?->toDateString(),
                'bill_discount' => $filled->bill_discount,
                'notes' => $filled->notes,
                'items' => $filled->items->map(fn (SaleDocumentItem $i) => [
                    'item' => ($p = $products->get($i->product_id)) ? BillingController::present($p, $batches) : null,
                    'batches' => $challanBatches[$i->id] ?? null,
                    // Opened in the unit it was typed in (2 strips), decision #111.
                    'qty' => $i->inTypedUnit($i->qty),
                    'unit' => $i->typedUnit(),
                    'rate' => $i->rate,
                    'discount_pct' => $i->discount_pct,
                ])->filter(fn (array $l) => $l['item'] !== null)->values(),
            ] : null,
            // From a challan the goods have left: items and quantities can't change.
            'lockedLines' => $kind === 'invoice' && $source?->isChallan() === true,
            'store' => ['is_tax_invoice' => $store->chargesGst(), 'state_code' => $store->state_code],
            'paymentMethods' => $kind === 'invoice' ? PaymentMethod::query()->where('is_active', true)->orderBy('sort')->get(['id', 'name', 'kind']) : [],
            'canChangePrice' => $user->can('billing.change-price'),
            'maxLines' => self::MAX_LINES,
        ]);
    }
}
