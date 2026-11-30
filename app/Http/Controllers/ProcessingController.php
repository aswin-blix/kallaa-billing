<?php

namespace App\Http\Controllers;

use App\Models\Processing;
use App\Models\ProcessingItem;
use App\Support\Stock\ProcessingService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Inertia\Inertia;
use Inertia\Response;

/** Processing / yield: raw items in, finished items out. */
class ProcessingController extends Controller
{
    public const MAX_LINES = 50;

    public function __construct(
        private readonly TenantContext $context,
        private readonly ProcessingService $service,
    ) {}

    public function index(Request $request): Response
    {
        $from = $this->date($request->query('from')) ?? now()->startOfMonth()->toDateString();
        $to = $this->date($request->query('to')) ?? now()->toDateString();

        $base = Processing::query()
            ->where('store_id', $this->context->requireCurrentStoreId())
            ->whereBetween('processed_on', [$from, $to]);

        return Inertia::render('processing/Index', [
            'processings' => (clone $base)
                ->with(['createdBy:id,name', 'items.product:id,name'])
                ->latest('processed_on')
                ->latest('created_at')
                ->paginate(40)
                ->withQueryString()
                ->through(fn (Processing $p) => [
                    'id' => $p->id,
                    'number' => $p->number,
                    'processed_on' => $p->processed_on->toDateString(),
                    'inputs' => $p->items->where('direction', 'in')->map(fn (ProcessingItem $i) => $i->product?->name)->values(),
                    'outputs' => $p->items->where('direction', 'out')->map(fn (ProcessingItem $i) => $i->product?->name)->values(),
                    'input_value' => $p->input_value,
                    'yield_pct' => $p->yield_pct,
                    'by' => $p->createdBy?->name,
                ]),
            'filters' => ['from' => $from, 'to' => $to],
            'summary' => [
                'count' => (clone $base)->count(),
                'value' => (string) (clone $base)->sum('input_value'),
            ],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('processing/Form', ['maxLines' => self::MAX_LINES]);
    }

    public function store(Request $request): RedirectResponse
    {
        $accountId = $this->context->requireAccountId();
        $product = ['required', 'uuid', 'distinct', Rule::exists('products', 'id')->where('account_id', $accountId)];

        $data = $request->validate([
            'processed_on' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:300'],
            'inputs' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'inputs.*.product_id' => $product,
            'inputs.*.qty' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:9999999'],
            'outputs' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'outputs.*.product_id' => $product,
            'outputs.*.qty' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:9999999'],
        ], [
            'inputs.required' => __('Add at least one item used.'),
            'outputs.required' => __('Add at least one item made.'),
            'inputs.*.product_id.distinct' => __('This product is already in the list.'),
            'outputs.*.product_id.distinct' => __('This product is already in the list.'),
        ]);

        // An item cannot be both used and made in the same entry.
        validator($data)->after(function (Validator $v) use ($data): void {
            $used = array_column($data['inputs'], 'product_id');
            foreach ($data['outputs'] as $i => $line) {
                if (in_array($line['product_id'], $used, true)) {
                    $v->errors()->add("outputs.{$i}.product_id", __('An item cannot be both used and made.'));
                }
            }
        })->validate();

        $processing = $this->service->record(
            $data['processed_on'],
            array_values($data['inputs']),
            array_values($data['outputs']),
            $data['notes'] ?? null,
            $request->user()?->id,
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Processing :number saved.', ['number' => $processing->number])]);

        return redirect()->route('processing.show', $processing);
    }

    public function show(Processing $processing): Response
    {
        $processing->load(['items.product:id,code,name,unit_id', 'items.product.unit:id,short_name,decimals', 'createdBy:id,name']);

        return Inertia::render('processing/Show', [
            'processing' => [
                'id' => $processing->id,
                'number' => $processing->number,
                'processed_on' => $processing->processed_on->toDateString(),
                'input_qty' => $processing->input_qty,
                'output_qty' => $processing->output_qty,
                'input_value' => $processing->input_value,
                'yield_pct' => $processing->yield_pct,
                'notes' => $processing->notes,
                'by' => $processing->createdBy?->name,
                'created_at' => $processing->created_at->toIso8601String(),
                'items' => $processing->items->map(fn (ProcessingItem $i) => [
                    'id' => $i->id,
                    'direction' => $i->direction,
                    'product' => $i->product?->only(['id', 'code', 'name']),
                    'unit' => $i->product?->unit?->short_name,
                    'decimals' => (int) ($i->product?->unit?->getAttribute('decimals') ?? 0),
                    'qty' => $i->qty,
                    'unit_cost' => $i->unit_cost,
                    'value' => $i->value,
                    'cost_share_pct' => $i->cost_share_pct,
                ]),
            ],
        ]);
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }
}
