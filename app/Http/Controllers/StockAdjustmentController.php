<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Support\Stock\Batches;
use App\Support\Stock\StockAdjustmentService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Stock counts and wastage for the current store. */
class StockAdjustmentController extends Controller
{
    public const MAX_LINES = 300;

    public function __construct(
        private readonly TenantContext $context,
        private readonly StockAdjustmentService $service,
    ) {}

    public function index(Request $request): Response
    {
        $storeId = $this->context->requireCurrentStoreId();
        $kind = $this->kind($request->query('kind'));
        $from = $this->date($request->query('from')) ?? now()->startOfMonth()->toDateString();
        $to = $this->date($request->query('to')) ?? now()->toDateString();

        $base = StockAdjustment::query()
            ->where('store_id', $storeId)
            ->where('kind', $kind)
            ->whereBetween('adjusted_on', [$from, $to]);

        $byReason = $kind === 'wastage'
            ? StockAdjustmentItem::query()
                ->where('store_id', $storeId)
                ->whereIn('stock_adjustment_id', (clone $base)->select('id'))
                ->groupBy('reason')
                ->selectRaw('reason, sum(value) as total')
                ->orderByRaw('sum(value)')
                ->toBase()
                ->get()
                ->map(fn ($row) => ['reason' => (string) $row->reason, 'total' => (string) $row->total])
            : collect();

        return Inertia::render('stock/adjustments/Index', [
            'kind' => $kind,
            'adjustments' => (clone $base)
                ->with('createdBy:id,name')
                ->latest('adjusted_on')
                ->latest('created_at')
                ->paginate(40)
                ->withQueryString()
                ->through(fn (StockAdjustment $a) => [
                    'id' => $a->id,
                    'number' => $a->number,
                    'adjusted_on' => $a->adjusted_on->toDateString(),
                    'item_count' => $a->item_count,
                    'value' => $a->value,
                    'notes' => $a->notes,
                    'by' => $a->createdBy?->name,
                ]),
            'filters' => ['from' => $from, 'to' => $to],
            'total' => (string) (clone $base)->sum('value'),
            'byReason' => $byReason,
        ]);
    }

    public function create(Request $request): Response
    {
        $storeId = $this->context->requireCurrentStoreId();
        $kind = $this->kind($request->query('kind'));
        $category = is_string($request->query('category')) && $request->query('category') !== '' ? $request->query('category') : null;

        // A count can start from a whole category (one shelf at a time); a write-off from one product
        // (the Expiry page's "write off").
        $productId = is_string($request->query('product')) && Str::isUuid($request->query('product')) ? $request->query('product') : null;
        $products = ($kind === 'count' && $category) || $productId
            ? Product::query()
                ->where('products.is_active', true)
                ->where('products.track_stock', true)
                ->when($productId, fn (Builder $q, string $id) => $q->whereKey($id), fn (Builder $q) => $q->where(fn (Builder $w) => $w
                    ->where('products.category_id', $category)
                    ->orWhereIn('products.category_id', Category::query()->where('parent_id', $category)->select('id'))))
                ->leftJoin('product_stocks as ps', fn ($join) => $join->on('ps.product_id', '=', 'products.id')->where('ps.store_id', '=', $storeId))
                ->select('products.*')
                ->selectRaw('coalesce(ps.qty, 0) as stock_qty')
                ->with('unit:id,short_name,decimals')
                ->orderBy('products.name')
                ->limit(self::MAX_LINES)
                ->get()
            : collect();
        $batches = Batches::onHand($storeId, Batches::trackedIds($products));
        $preload = $products->map(fn (Product $p) => [
            ...ProductLookupController::present($p),
            'stock' => (string) $p->getAttribute('stock_qty'),
            'batches' => $batches[$p->id] ?? [],
        ]);

        return Inertia::render('stock/adjustments/Form', [
            'kind' => $kind,
            'reasons' => StockAdjustment::REASONS,
            'categories' => $kind === 'count' ? Category::query()->orderBy('sort')->orderBy('name')->get(['id', 'name', 'parent_id']) : [],
            'category' => $category,
            'preload' => $preload,
            'maxLines' => self::MAX_LINES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $accountId = $this->context->requireAccountId();
        $kind = $this->kind($request->input('kind'));

        $data = $request->validate([
            'kind' => ['required', Rule::in(StockAdjustment::KINDS)],
            'adjusted_on' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*.product_id' => ['required', 'uuid', Rule::exists('products', 'id')->where('account_id', $accountId)],
            'lines.*.batch_id' => ['nullable', 'uuid'],
            'lines.*.counted_qty' => [Rule::requiredIf($kind === 'count'), 'nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:9999999'],
            'lines.*.qty' => [Rule::requiredIf($kind === 'wastage'), 'nullable', 'numeric', 'decimal:0,3', 'gt:0', 'max:9999999'],
            'lines.*.reason' => [Rule::requiredIf($kind === 'wastage'), 'nullable', Rule::in(StockAdjustment::REASONS)],
        ], [
            'lines.required' => __('Add at least one product.'),
        ]);

        // A product is listed once, or once per batch (Phase 12E), never both ways.
        $seen = [];
        foreach (array_values($data['lines']) as $i => $line) {
            $product = (string) $line['product_id'];
            $batch = (string) ($line['batch_id'] ?? '');
            if (isset($seen[$product][$batch]) || ($batch === '' && isset($seen[$product])) || isset($seen[$product][''])) {
                throw ValidationException::withMessages(["lines.{$i}.product_id" => __('This product is already in the list.')]);
            }
            $seen[$product][$batch] = true;
        }

        $adjustment = $this->service->record($kind, $data['adjusted_on'], array_values($data['lines']), $data['notes'] ?? null, $request->user()?->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => $kind === 'count'
            ? __('Stock count :number saved.', ['number' => $adjustment->number])
            : __('Wastage :number saved.', ['number' => $adjustment->number])]);

        return redirect()->route('stock.adjustments.show', $adjustment);
    }

    public function show(StockAdjustment $adjustment): Response
    {
        $adjustment->load(['items.product:id,code,name,unit_id', 'items.product.unit:id,short_name,decimals', 'items.batch:id,batch_no,expiry_date', 'createdBy:id,name']);

        return Inertia::render('stock/adjustments/Show', [
            'adjustment' => [
                'id' => $adjustment->id,
                'number' => $adjustment->number,
                'kind' => $adjustment->kind,
                'adjusted_on' => $adjustment->adjusted_on->toDateString(),
                'value' => $adjustment->value,
                'notes' => $adjustment->notes,
                'by' => $adjustment->createdBy?->name,
                'created_at' => $adjustment->created_at->toIso8601String(),
                'items' => $adjustment->items->map(fn (StockAdjustmentItem $i) => [
                    'id' => $i->id,
                    'product' => $i->product?->only(['id', 'code', 'name']),
                    'unit' => $i->product?->unit?->short_name,
                    'decimals' => (int) ($i->product?->unit?->getAttribute('decimals') ?? 0),
                    'qty_before' => $i->qty_before,
                    'counted_qty' => $i->counted_qty,
                    'qty' => $i->qty,
                    'unit_cost' => $i->unit_cost,
                    'value' => $i->value,
                    'reason' => $i->reason,
                    'batch' => $i->batch === null ? null : ['batch_no' => $i->batch->batch_no, 'expiry_date' => $i->batch->expiry_date?->toDateString()],
                ]),
            ],
        ]);
    }

    /** @return 'count'|'wastage' */
    private function kind(mixed $value): string
    {
        return $value === 'wastage' ? 'wastage' : 'count';
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }
}
