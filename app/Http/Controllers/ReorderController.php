<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Support\Money\Price;
use App\Support\Purchases\PurchaseService;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What to buy: products at or below their minimum stock in this store, with a suggested quantity,
 * the last supplier and the last price. Selected lines become draft purchases, one per supplier.
 *
 * Suggested qty = enough for the chosen number of days at the last 30 days' sales,
 * and at least twice the minimum stock, minus what is on the shelf.
 */
class ReorderController extends Controller
{
    public const MAX_ROWS = 500;

    public const SALES_DAYS = 30;

    public const COVER_DAYS = [7, 14, 30];

    public function __construct(
        private readonly TenantContext $context,
        private readonly PurchaseService $purchases,
    ) {}

    public function index(Request $request): Response
    {
        $storeId = $this->context->requireCurrentStoreId();
        $cover = in_array((int) $request->query('cover'), self::COVER_DAYS, true) ? (int) $request->query('cover') : 14;
        $category = is_string($request->query('category')) && $request->query('category') !== '' ? $request->query('category') : null;

        $sold = DB::table('stock_movements')
            ->where('store_id', $storeId)
            ->whereIn('type', ['sale', 'sale_cancel', 'sale_return', 'challan', 'challan_cancel'])
            ->where('moved_at', '>=', now()->subDays(self::SALES_DAYS))
            ->groupBy('product_id')
            ->selectRaw('product_id, -sum(qty) as sold');

        // The latest posted purchase line of each product in this store.
        $last = DB::table('purchase_items as pi')
            ->join('purchases as pu', 'pu.id', '=', 'pi.purchase_id')
            ->where('pu.store_id', $storeId)
            ->where('pu.status', 'posted')
            ->selectRaw('DISTINCT ON (pi.product_id) pi.product_id, pu.supplier_id, pu.purchase_date, pu.prices_include_tax, pi.rate, pi.gst_rate')
            ->orderBy('pi.product_id')
            ->orderByDesc('pu.purchase_date')
            ->orderByDesc('pu.created_at');

        $rows = Product::query()
            ->where('products.is_active', true)
            ->where('products.track_stock', true)
            ->leftJoin('product_stocks as ps', fn ($j) => $j->on('ps.product_id', '=', 'products.id')->where('ps.store_id', '=', $storeId))
            ->leftJoin('store_products as sp', fn ($j) => $j->on('sp.product_id', '=', 'products.id')->where('sp.store_id', '=', $storeId))
            ->leftJoinSub($sold, 'sold', 'sold.product_id', '=', 'products.id')
            ->leftJoinSub($last, 'last', 'last.product_id', '=', 'products.id')
            ->leftJoin('suppliers as su', 'su.id', '=', 'last.supplier_id')
            ->whereRaw('coalesce(sp.min_stock, products.min_stock) > 0')
            ->whereRaw('coalesce(ps.qty, 0) <= coalesce(sp.min_stock, products.min_stock)')
            ->when($category, fn ($q, $id) => $q->where(fn ($w) => $w
                ->where('products.category_id', $id)
                ->orWhereIn('products.category_id', Category::query()->where('parent_id', $id)->select('id'))))
            ->select('products.*')
            ->selectRaw('coalesce(ps.qty, 0) as stock_qty, coalesce(sp.min_stock, products.min_stock) as effective_min')
            ->selectRaw('greatest(coalesce(sold.sold, 0), 0) as sold_qty')
            ->selectRaw('last.supplier_id as last_supplier_id, su.name as last_supplier_name, last.purchase_date as last_date, last.prices_include_tax as last_incl, last.rate as last_rate, last.gst_rate as last_gst')
            ->with('unit:id,short_name,decimals')
            ->orderByRaw('su.name NULLS LAST')
            ->orderBy('products.name')
            ->limit(self::MAX_ROWS)
            ->get();

        return Inertia::render('reorder/Index', [
            'rows' => $rows->map(function (Product $p) use ($cover): array {
                $decimals = (int) ($p->unit?->getAttribute('decimals') ?? 0);
                $stock = StockLedger::dec($p->getAttribute('stock_qty'), 3);
                $min = StockLedger::dec($p->getAttribute('effective_min'), 3);
                $daily = bcdiv(StockLedger::dec($p->getAttribute('sold_qty'), 3), (string) self::SALES_DAYS, 6);
                $target = max((float) bcmul($daily, (string) $cover, 3), (float) bcmul($min, '2', 3));
                $suggest = max($target - (float) $stock, 0);
                $suggest = $decimals === 0 ? ceil($suggest) : round($suggest, $decimals);

                return [
                    'id' => $p->id,
                    'code' => $p->code,
                    'name' => $p->name,
                    'unit' => $p->unit?->short_name,
                    'decimals' => $decimals,
                    'stock' => $stock,
                    'min_stock' => $min,
                    'daily_sales' => bcround($daily, 3),
                    'suggested' => (string) $suggest,
                    'supplier_id' => $p->getAttribute('last_supplier_id'),
                    'supplier' => $p->getAttribute('last_supplier_name'),
                    'last_date' => $p->getAttribute('last_date'),
                    'last_rate' => $this->exTaxRate($p),
                ];
            }),
            'cover' => $cover,
            'coverOptions' => self::COVER_DAYS,
            'category' => $category,
            'categories' => Category::query()->orderBy('sort')->orderBy('name')->get(['id', 'name', 'parent_id']),
            'suppliers' => Supplier::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'limit' => self::MAX_ROWS,
        ]);
    }

    /** Selected lines become draft purchases, one per supplier, priced at the last purchase rate. */
    public function drafts(Request $request): RedirectResponse
    {
        $accountId = $this->context->requireAccountId();

        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_ROWS],
            'lines.*.product_id' => ['required', 'uuid', 'distinct', Rule::exists('products', 'id')->where('account_id', $accountId)],
            'lines.*.supplier_id' => ['required', 'uuid', Rule::exists('suppliers', 'id')->where('account_id', $accountId)],
            'lines.*.qty' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:9999999'],
            'lines.*.rate' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ], [
            'lines.required' => __('Tick at least one product.'),
            'lines.*.supplier_id.required' => __('Pick a supplier.'),
        ]);

        $products = Product::query()->whereIn('id', array_column($data['lines'], 'product_id'))->get()->keyBy('id');

        /** @var array<string, list<array<string, mixed>>> $groups */
        $groups = [];
        foreach ($data['lines'] as $line) {
            /** @var Product $product */
            $product = $products[$line['product_id']];
            $groups[$line['supplier_id']][] = [
                'product_id' => $product->id,
                'qty' => (string) $line['qty'],
                'free_qty' => 0,
                'rate' => (string) ($line['rate'] ?? $product->purchase_price),
                'discount_pct' => 0,
                'gst_rate' => ProductLookupController::rate($product->gst_rate),
            ];
        }

        $created = DB::transaction(function () use ($groups, $request): array {
            $drafts = [];
            foreach ($groups as $supplierId => $items) {
                $drafts[] = $this->purchases->saveDraft(null, [
                    'supplier_id' => $supplierId,
                    'purchase_date' => now()->toDateString(),
                    'prices_include_tax' => false,
                    'notes' => __('From reorder suggestions'),
                    'items' => $items,
                ], $request->user()?->id);
            }

            return $drafts;
        });

        $count = count($created);
        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('{1} 1 draft purchase created. Check it and post when the goods arrive.|[2,*] :count draft purchases created, one per supplier.', $count, ['count' => $count])]);

        return $count === 1
            ? redirect()->route('purchases.edit', $created[0])
            : redirect()->route('purchases.index', ['status' => 'draft']);
    }

    /** Last purchase rate before tax, so drafts can use "prices exclude tax". */
    private function exTaxRate(Product $p): ?string
    {
        $rate = $p->getAttribute('last_rate');
        if ($rate === null) {
            return null;
        }
        $rate = Price::of($rate);
        if ($p->getAttribute('last_incl')) {
            $divisor = bcadd('1', bcdiv(StockLedger::dec($p->getAttribute('last_gst'), 2), '100', 6), 6);
            $rate = bcdiv($rate, $divisor, 8);
        }

        return Price::show(bcround($rate, 2));
    }
}
