<?php

namespace App\Http\Controllers;

use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchasePayment;
use App\Models\Store;
use App\Models\Supplier;
use App\Support\Purchases\PurchaseReturnService;
use App\Support\Purchases\PurchaseService;
use App\Support\Stock\InsufficientStock;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseController extends Controller
{
    public const MAX_LINES = 200;

    public function __construct(
        private readonly TenantContext $context,
        private readonly PurchaseService $purchases,
    ) {}

    public function index(Request $request): Response
    {
        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'status' => $request->query('status', 'all'),
            'supplier' => $request->query('supplier'),
            'due' => $request->boolean('due'),
        ];

        $query = Purchase::query()
            ->where('store_id', $this->context->requireCurrentStoreId())
            ->with('supplier:id,name,code')
            ->withCount('items')
            ->latest('purchase_date')
            ->latest('created_at');

        if ($filters['search'] !== '') {
            $like = '%'.mb_strtolower(str_replace(['%', '_'], ['\%', '\_'], $filters['search'])).'%';
            $query->where(fn ($q) => $q
                ->whereRaw("lower(coalesce(number, '')) like ?", [$like])
                ->orWhereRaw("lower(coalesce(supplier_invoice_no, '')) like ?", [$like]));
        }
        if (in_array($filters['status'], [Purchase::DRAFT, Purchase::POSTED, Purchase::CANCELLED], true)) {
            $query->where('status', $filters['status']);
        }
        if (is_string($filters['supplier']) && $filters['supplier'] !== '') {
            $query->where('supplier_id', $filters['supplier']);
        }
        if ($filters['due']) {
            $query->where('status', Purchase::POSTED)->whereColumn('paid_amount', '<', 'grand_total')->whereRaw('grand_total - paid_amount - returned_amount > 0');
        }

        $summary = Purchase::query()
            ->where('store_id', $this->context->requireCurrentStoreId())
            ->where('status', Purchase::POSTED)
            ->selectRaw("coalesce(sum(grand_total) filter (where purchase_date >= date_trunc('month', current_date)), 0) as this_month")
            ->selectRaw('coalesce(sum(grand_total - paid_amount - returned_amount), 0) as due')
            ->first();

        return Inertia::render('purchases/Index', [
            'purchases' => $query->paginate(30)->withQueryString()->through(fn (Purchase $p) => [
                'id' => $p->id,
                'number' => $p->number,
                'status' => $p->status,
                'purchase_date' => $p->purchase_date->toDateString(),
                'supplier' => $p->supplier?->name,
                'supplier_invoice_no' => $p->supplier_invoice_no,
                'items' => $p->items_count,
                'grand_total' => $p->grand_total,
                'paid_amount' => $p->paid_amount,
                'balance_due' => $p->balance_due,
            ]),
            'filters' => $filters,
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name']),
            'summary' => [
                'thisMonth' => (string) ($summary?->getAttribute('this_month') ?? '0'),
                'due' => (string) ($summary?->getAttribute('due') ?? '0'),
            ],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('purchases/Form', [...$this->formOptions(), 'purchase' => null]);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function show(Purchase $purchase): Response|RedirectResponse
    {
        if ($purchase->isDraft()) {
            return redirect()->route('purchases.edit', $purchase);
        }

        $purchase->load(['supplier', 'items.product.unit', 'payments.paymentMethod', 'createdBy:id,name']);
        $returned = PurchaseReturnService::returnedByLine($purchase->id);

        return Inertia::render('purchases/Show', [
            'purchase' => [
                ...$purchase->only([
                    'id', 'number', 'status', 'supplier_invoice_no', 'is_interstate', 'prices_include_tax',
                    'gross_amount', 'discount_amount', 'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount',
                    'other_charges', 'round_off', 'grand_total', 'paid_amount', 'balance_due', 'notes', 'returned_amount',
                ]),
                'returns' => PurchaseReturnController::listFor($purchase),
                'purchase_date' => $purchase->purchase_date->toDateString(),
                'supplier_invoice_date' => $purchase->supplier_invoice_date?->toDateString(),
                'posted_at' => $purchase->posted_at?->toIso8601String(),
                'cancelled_at' => $purchase->cancelled_at?->toIso8601String(),
                'created_by' => $purchase->createdBy?->name,
                'supplier' => $purchase->supplier?->only(['id', 'code', 'name', 'phone', 'gstin', 'city', 'drug_licence_no']),
                'items' => $purchase->items->map(fn (PurchaseItem $i) => [
                    ...$i->only(['id', 'line_no', 'qty', 'free_qty', 'rate', 'discount_pct', 'gst_rate', 'taxable_amount', 'tax_amount', 'line_total', 'unit_cost', 'batch_no', 'mrp', 'selling_price']),
                    'expiry_date' => $i->expiry_date?->toDateString(),
                    'returned_qty' => $returned[$i->id]['qty'] ?? '0.000',
                    'product' => $i->product?->only(['id', 'code', 'name']),
                    'unit' => $i->product?->unit?->short_name,
                ]),
                'payments' => $purchase->payments->map(fn (PurchasePayment $p) => [
                    'id' => $p->id,
                    'amount' => $p->amount,
                    'paid_on' => $p->paid_on->toDateString(),
                    'method' => $p->paymentMethod?->name,
                    'reference' => $p->reference,
                ]),
            ],
            'paymentMethods' => PaymentMethod::query()->where('is_active', true)->orderBy('sort')->get(['id', 'name']),
        ]);
    }

    public function edit(Purchase $purchase): Response|RedirectResponse
    {
        if (! $purchase->isDraft()) {
            return redirect()->route('purchases.show', $purchase);
        }

        $purchase->load('items.product.unit', 'items.product.secondaryUnit');

        return Inertia::render('purchases/Form', [
            ...$this->formOptions(),
            'purchase' => [
                ...$purchase->only(['id', 'supplier_id', 'supplier_invoice_no', 'prices_include_tax', 'other_charges', 'notes']),
                'purchase_date' => $purchase->purchase_date->toDateString(),
                'supplier_invoice_date' => $purchase->supplier_invoice_date?->toDateString(),
                'items' => $purchase->items->map(fn (PurchaseItem $i) => [
                    'product' => $i->product ? ProductLookupController::present($i->product) : null,
                    'product_id' => $i->product_id,
                    // Shown again in the unit it was typed in (strips), while the product's pack is still that size.
                    ...self::typedQty($i),
                    'rate' => $i->rate,
                    'discount_pct' => $i->discount_pct,
                    'gst_rate' => ProductLookupController::rate($i->gst_rate),
                    'batch_no' => $i->batch_no,
                    'expiry_date' => $i->expiry_date?->toDateString(),
                    'mrp' => $i->mrp,
                    'selling_price' => $i->selling_price,
                ]),
            ],
        ]);
    }

    /**
     * A draft line's quantities as typed: in packs when it was typed in packs of the product's current size.
     *
     * @return array{qty: string, free_qty: string, unit: string}
     */
    private static function typedQty(PurchaseItem $item): array
    {
        $factor = $item->unit_factor;
        $pack = $item->product?->secondary_unit_factor;
        if (bccomp($factor, '1', 4) === 0 || $pack === null || bccomp($factor, StockLedger::dec($pack, 4), 4) !== 0) {
            return ['qty' => $item->qty, 'free_qty' => $item->free_qty, 'unit' => 'base'];
        }

        return ['qty' => bcdiv($item->qty, $factor, 3), 'free_qty' => bcdiv($item->free_qty, $factor, 3), 'unit' => 'pack'];
    }

    public function update(Request $request, Purchase $purchase): RedirectResponse
    {
        return $this->save($request, $purchase);
    }

    public function destroy(Purchase $purchase): RedirectResponse
    {
        if (! $purchase->isDraft()) {
            return back()->withErrors(['purchase' => __('Posted purchases can\'t be deleted. Cancel it instead.')]);
        }

        $purchase->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Draft deleted.')]);

        return redirect()->route('purchases.index');
    }

    public function cancel(Request $request, Purchase $purchase): RedirectResponse
    {
        try {
            $this->purchases->cancel($purchase, $request->user()?->id);
        } catch (InsufficientStock $e) {
            return back()->withErrors(['purchase' => __('Can\'t cancel: :reason Some of this stock has already been sold or used.', ['reason' => $e->getMessage()])]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Purchase :number cancelled and its stock removed.', ['number' => $purchase->number])]);

        return back();
    }

    public function addPayment(Request $request, Purchase $purchase): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'payment_method_id' => ['nullable', 'uuid', Rule::exists('payment_methods', 'id')->where('account_id', $this->context->requireAccountId())->where('is_active', true)],
            'reference' => ['nullable', 'string', 'max:40'],
        ], ['payment_method_id.exists' => __('That payment method is switched off. Choose another.')]);

        $this->purchases->addPayment($purchase, $data, $request->user()?->id);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Payment recorded.')]);

        return back();
    }

    /** Save the draft and, when asked, post it — in one transaction so a failed post leaves nothing behind. */
    private function save(Request $request, ?Purchase $purchase): RedirectResponse
    {
        $data = $this->validated($request);
        $userId = $request->user()?->id;
        $post = $request->boolean('post_now');

        $purchase = DB::transaction(function () use ($purchase, $data, $userId, $post): Purchase {
            $saved = $this->purchases->saveDraft($purchase, $data, $userId);

            return $post
                ? $this->purchases->post($saved, $userId, [
                    'amount' => $data['paid_now'] ?? 0,
                    'payment_method_id' => $data['payment_method_id'] ?? null,
                    'reference' => $data['payment_reference'] ?? null,
                ])
                : $saved;
        });

        if (! $post) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Draft saved.')]);

            return redirect()->route('purchases.edit', $purchase);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Purchase :number saved. Stock updated.', ['number' => $purchase->number])]);

        return $request->boolean('add_another')
            ? redirect()->route('purchases.create')
            : redirect()->route('purchases.show', $purchase);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $accountId = $this->context->requireAccountId();

        $data = $request->validate([
            'supplier_id' => ['required', 'uuid', Rule::exists('suppliers', 'id')->where('account_id', $accountId)],
            'supplier_invoice_no' => ['nullable', 'string', 'max:30'],
            'supplier_invoice_date' => ['nullable', 'date', 'before_or_equal:today'],
            'purchase_date' => ['required', 'date', 'before_or_equal:today'],
            'prices_include_tax' => ['required', 'boolean'],
            'other_charges' => ['nullable', 'numeric', 'min:-99999', 'max:9999999'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'items.*.product_id' => ['required', 'uuid', Rule::exists('products', 'id')->where('account_id', $accountId)],
            'items.*.qty' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:9999999'],
            'items.*.free_qty' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:9999999'],
            // Quantities typed in the product's pack ("strip") or its stock unit (default); see PurchaseService.
            'items.*.unit' => ['nullable', Rule::in(['pack', 'base'])],
            'items.*.rate' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:9999999'],
            'items.*.discount_pct' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'items.*.gst_rate' => ['required', Rule::in(Product::GST_RATES)],
            'items.*.batch_no' => ['nullable', 'string', 'max:30'],
            'items.*.expiry_date' => ['nullable', 'date'],
            'items.*.mrp' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'items.*.selling_price' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'post_now' => ['sometimes', 'boolean'],
            'paid_now' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'payment_method_id' => ['nullable', 'uuid', Rule::exists('payment_methods', 'id')->where('account_id', $accountId)->where('is_active', true)],
            'payment_reference' => ['nullable', 'string', 'max:40'],
        ], [
            'payment_method_id.exists' => __('That payment method is switched off. Choose another.'),
            'items.required' => __('Add at least one item.'),
            'items.min' => __('Add at least one item.'),
        ]);

        $data['items'] = array_map(fn (array $item) => [
            ...$item,
            'free_qty' => $item['free_qty'] ?? 0,
            'discount_pct' => $item['discount_pct'] ?? 0,
        ], $data['items']);

        return $data;
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        $store = Store::query()->findOrFail($this->context->requireCurrentStoreId());

        return [
            'suppliers' => Supplier::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'state_code', 'gstin']),
            'paymentMethods' => PaymentMethod::query()->where('is_active', true)->orderBy('sort')->get(['id', 'name']),
            'gstRates' => Product::GST_RATES,
            'store' => [
                'state_code' => $store->state_code,
                'claims_input_tax' => $store->chargesGst(),
            ],
            'maxLines' => self::MAX_LINES,
        ];
    }
}
