<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Support\Stock\PackQty;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Stock balance, movement history and opening stock for the current store. */
class StockController extends Controller
{
    public const MAX_OPENING_ROWS = 300;

    /** Low = at or below the store's (or catalogue) minimum stock. */
    private const MIN_STOCK_SQL = 'coalesce(sp.min_stock, products.min_stock)';

    public function __construct(
        private readonly TenantContext $context,
        private readonly StockLedger $ledger,
    ) {}

    public function index(Request $request): Response
    {
        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'category' => $request->query('category'),
            'level' => $request->query('level', 'all'), // all | low | out | in
        ];

        $query = $this->balanceQuery()
            ->search($filters['search'])
            ->when($filters['category'], fn (Builder $q, $id) => $q->where(fn (Builder $w) => $w
                ->where('products.category_id', $id)
                ->orWhereIn('products.category_id', Category::query()->where('parent_id', $id)->select('id'))))
            ->when($filters['level'] === 'out', fn (Builder $q) => $q->whereRaw('coalesce(ps.qty, 0) <= 0'))
            ->when($filters['level'] === 'low', fn (Builder $q) => $q->whereRaw('coalesce(ps.qty, 0) <= '.self::MIN_STOCK_SQL)->whereRaw(self::MIN_STOCK_SQL.' > 0'))
            ->when($filters['level'] === 'in', fn (Builder $q) => $q->whereRaw('coalesce(ps.qty, 0) > 0'))
            ->orderBy('products.name');

        $summary = $this->joinedStock(Product::query())
            ->toBase()
            ->selectRaw('coalesce(sum(greatest(coalesce(ps.qty, 0), 0) * coalesce(ps.avg_cost, 0)), 0) as stock_value')
            ->selectRaw('count(*) filter (where coalesce(ps.qty, 0) <= 0) as out_count')
            ->selectRaw('count(*) filter (where coalesce(ps.qty, 0) > 0 and coalesce(ps.qty, 0) <= '.self::MIN_STOCK_SQL.') as low_count')
            ->first();

        return Inertia::render('stock/Index', [
            'rows' => $query->paginate(50)->withQueryString()->through(fn (Product $p) => [
                'id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'name_ta' => $p->name_ta,
                'category' => $p->category?->name,
                'unit' => $p->unit?->short_name,
                'decimals' => (int) ($p->unit?->getAttribute('decimals') ?? 0),
                'qty' => (string) ($p->getAttribute('stock_qty') ?? '0'),
                // "10 strip + 3 pcs" for an item with a pack (decision #111).
                'pack_label' => $p->secondary_unit_factor !== null && $p->secondaryUnit !== null && bccomp(StockLedger::dec((string) ($p->getAttribute('stock_qty') ?? '0'), 3), '0', 3) > 0
                    ? PackQty::label(StockLedger::dec((string) $p->getAttribute('stock_qty'), 3), StockLedger::dec($p->secondary_unit_factor, 4), $p->unit?->short_name, $p->secondaryUnit->short_name)
                    : null,
                'avg_cost' => (string) ($p->getAttribute('stock_avg_cost') ?? '0'),
                'min_stock' => (string) $p->getAttribute('effective_min_stock'),
                'last_moved_at' => $p->getAttribute('stock_last_moved_at'),
            ]),
            'filters' => $filters,
            'categories' => Category::query()->orderBy('sort')->orderBy('name')->get(['id', 'name']),
            'summary' => [
                'stockValue' => round((float) ($summary->stock_value ?? 0), 2),
                'outCount' => (int) ($summary->out_count ?? 0),
                'lowCount' => (int) ($summary->low_count ?? 0),
            ],
        ]);
    }

    public function movements(Request $request): Response
    {
        $filters = [
            'product' => $request->query('product'),
            'type' => $request->query('type'),
            'from' => $request->query('from'),
            'to' => $request->query('to'),
        ];

        $product = is_string($filters['product']) && $filters['product'] !== ''
            ? Product::query()->with('unit:id,short_name,decimals')->find($filters['product'])
            : null;

        $query = StockMovement::query()
            ->where('store_id', $this->context->requireCurrentStoreId())
            ->with(['product:id,code,name,unit_id', 'product.unit:id,short_name,decimals', 'createdBy:id,name'])
            ->when($product, fn (Builder $q) => $q->where('product_id', $product?->id))
            ->when(in_array($filters['type'], StockMovement::TYPES, true), fn (Builder $q) => $q->where('type', $filters['type']))
            ->when($this->date($filters['from']), fn (Builder $q, Carbon $d) => $q->where('moved_at', '>=', $d->startOfDay()))
            ->when($this->date($filters['to']), fn (Builder $q, Carbon $d) => $q->where('moved_at', '<=', $d->endOfDay()))
            ->orderByDesc('moved_at')
            ->orderByDesc('created_at');

        return Inertia::render('stock/Movements', [
            'rows' => $query->paginate(50)->withQueryString()->through(fn (StockMovement $m) => [
                'id' => $m->id,
                'moved_at' => $m->moved_at->toIso8601String(),
                'type' => $m->type,
                'qty' => $m->qty,
                'unit_cost' => $m->unit_cost,
                'value' => $m->value,
                'qty_after' => $m->qty_after,
                'avg_cost_after' => $m->avg_cost_after,
                'batch_no' => $m->batch_no,
                'expiry_date' => $m->expiry_date?->toDateString(),
                'reference' => $m->reference,
                'source_type' => $m->source_type,
                'source_id' => $m->source_id,
                'note' => $m->note,
                'by' => $m->createdBy?->name,
                'product' => $m->product?->only(['id', 'code', 'name']),
                'unit' => $m->product?->unit?->short_name,
                'decimals' => (int) ($m->product?->unit?->getAttribute('decimals') ?? 0),
            ]),
            'filters' => $filters,
            'product' => $product ? ProductLookupController::present($product) : null,
            'types' => StockMovement::TYPES,
        ]);
    }

    public function opening(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));

        $products = Product::query()
            ->where('products.is_active', true)
            ->where('products.track_stock', true)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('stock_movements as sm')
                ->whereColumn('sm.product_id', 'products.id')
                ->where('sm.store_id', $this->context->requireCurrentStoreId()))
            ->with(['unit:id,short_name,decimals', 'category:id,name'])
            ->search($search)
            ->orderBy('products.name');

        $total = (clone $products)->count();

        return Inertia::render('stock/Opening', [
            'rows' => $products->limit(self::MAX_OPENING_ROWS)->get()->map(fn (Product $p) => [
                'id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'category' => $p->category?->name,
                'unit' => $p->unit?->short_name,
                'decimals' => (int) ($p->unit?->getAttribute('decimals') ?? 0),
                // Opening stock is costed per stock unit; the purchase price may be per strip (decision #108).
                'purchase_price' => $p->perStockUnit($p->purchase_price),
                'mrp' => $p->mrp,
                'track_batches' => $p->track_batches,
            ]),
            'total' => $total,
            'limit' => self::MAX_OPENING_ROWS,
            'search' => $search,
        ]);
    }

    public function storeOpening(Request $request): RedirectResponse
    {
        $accountId = $this->context->requireAccountId();
        $storeId = $this->context->requireCurrentStoreId();

        $data = $request->validate([
            'as_of' => ['required', 'date', 'before_or_equal:today'],
            'rows' => ['required', 'array', 'max:'.self::MAX_OPENING_ROWS],
            'rows.*.product_id' => ['required', 'uuid', Rule::exists('products', 'id')->where('account_id', $accountId)],
            'rows.*.qty' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:9999999'],
            'rows.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            // Batch-tracked products (Phase 12E): one row per batch on the shelf.
            'rows.*.batch_no' => ['nullable', 'string', 'max:30'],
            'rows.*.expiry_date' => ['nullable', 'date', 'required_with:rows.*.batch_no'],
            'rows.*.mrp' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ]);

        $rows = array_values(array_filter($data['rows'], fn (array $r) => is_numeric($r['qty'] ?? null) && (float) $r['qty'] > 0));
        if ($rows === []) {
            throw ValidationException::withMessages(['rows' => __('Enter a quantity for at least one product.')]);
        }

        $count = DB::transaction(function () use ($rows, $data, $storeId, $request): int {
            $products = Product::query()->whereIn('id', array_column($rows, 'product_id'))->get()->keyBy('id');
            // Locked first, so two opening-stock saves can't both see "never moved".
            $this->ledger->lock($products->keys());
            $already = StockMovement::query()->where('store_id', $storeId)->whereIn('product_id', $products->keys())->distinct()->pluck('product_id')->flip();
            $movedAt = Carbon::parse($data['as_of'])->startOfDay();
            $saved = [];

            foreach ($rows as $row) {
                /** @var Product $product */
                $product = $products[$row['product_id']];
                if (isset($already[$product->id]) || ! $product->track_stock) {
                    continue; // opening stock is only for items that have never moved here
                }

                $this->ledger->move($product, [
                    'type' => 'opening',
                    'qty' => (string) $row['qty'],
                    'unit_cost' => (string) ($row['unit_cost'] ?? $product->perStockUnit($product->purchase_price)),
                    'batch' => [
                        'batch_no' => $row['batch_no'] ?? null,
                        'expiry_date' => $row['expiry_date'] ?? null,
                        'mrp' => isset($row['mrp']) ? (string) $row['mrp'] : $product->mrp,
                    ],
                    'source_type' => 'opening',
                    'note' => __('Opening stock'),
                    'created_by' => $request->user()?->id,
                    'moved_at' => $movedAt,
                ]);
                $saved[$product->id] = true;
            }

            return count($saved);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('{0} Nothing saved: those products already have stock entries.|{1} Opening stock saved for 1 product.|[2,*] Opening stock saved for :count products.', $count, ['count' => $count])]);

        return redirect()->route('stock.index');
    }

    /** @return Builder<Product> */
    private function balanceQuery(): Builder
    {
        return $this->joinedStock(Product::query())
            ->select('products.*')
            ->selectRaw('ps.qty as stock_qty, ps.avg_cost as stock_avg_cost, ps.last_moved_at as stock_last_moved_at')
            ->selectRaw(self::MIN_STOCK_SQL.' as effective_min_stock')
            ->with(['unit:id,short_name,decimals', 'secondaryUnit:id,short_name', 'category:id,name']);
    }

    /**
     * Active stock-tracked products joined to this store's stock and overrides.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    private function joinedStock(Builder $query): Builder
    {
        $storeId = $this->context->requireCurrentStoreId();

        return $query
            ->leftJoin('product_stocks as ps', fn ($join) => $join->on('ps.product_id', '=', 'products.id')->where('ps.store_id', '=', $storeId))
            ->leftJoin('store_products as sp', fn ($join) => $join->on('sp.product_id', '=', 'products.id')->where('sp.store_id', '=', $storeId))
            ->where('products.track_stock', true)
            ->where('products.is_active', true);
    }

    private function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return Carbon::parse($value);
    }
}
