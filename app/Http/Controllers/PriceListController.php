<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Support\Sales\PriceLists;
use App\Support\Sales\SaleService;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Price lists: wholesale and dealer rates. A list has a simple rule ("X% below the selling price")
 * and, where needed, a fixed rate per item. Customers are put on a list from their own form.
 */
class PriceListController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function index(): Response
    {
        $customers = Customer::query()->whereNotNull('price_list_id')
            ->selectRaw('price_list_id, count(*) as n')->groupBy('price_list_id')->pluck('n', 'price_list_id');
        $items = PriceListItem::query()
            ->selectRaw('price_list_id, count(*) as n')->groupBy('price_list_id')->pluck('n', 'price_list_id');

        return Inertia::render('price-lists/Index', [
            'lists' => PriceList::query()->orderByDesc('is_active')->orderBy('name')->get()
                ->map(fn (PriceList $list) => [
                    'id' => $list->id,
                    'name' => $list->name,
                    'discount_pct' => StockLedger::dec((string) $list->discount_pct, 2),
                    'is_active' => $list->is_active,
                    'customers' => (int) ($customers[$list->id] ?? 0),
                    'items' => (int) ($items[$list->id] ?? 0),
                ])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $list = PriceList::query()->create($this->validated($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Price list added. Now put customers on it from their details.')]);

        return to_route('price-lists.show', $list);
    }

    public function show(Request $request, PriceList $priceList): Response
    {
        $search = trim((string) $request->query('search', ''));
        $onlyFixed = $request->boolean('fixed');
        $like = '%'.mb_strtolower(str_replace(['%', '_'], ['\%', '\_'], $search)).'%';

        $page = SaleService::sellable($this->context->requireCurrentStoreId())
            ->leftJoin('price_list_items as pli', fn ($j) => $j->on('pli.product_id', '=', 'products.id')->where('pli.price_list_id', '=', $priceList->id))
            ->addSelect('pli.price as list_price')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->whereRaw('lower(products.name) like ?', [$like])
                ->orWhereRaw('lower(products.code) like ?', [$like])
                ->orWhere('products.barcode', $search)))
            ->when($onlyFixed, fn ($q) => $q->whereNotNull('pli.price'))
            ->orderBy('products.name')->orderBy('products.id')
            ->paginate(50)->withQueryString()
            ->through(function (Product $p) use ($priceList) {
                $storePrice = StockLedger::dec((string) $p->getAttribute('store_price'), 2);
                $fixed = $p->getAttribute('list_price') !== null ? StockLedger::dec((string) $p->getAttribute('list_price'), 2) : null;

                return [
                    'id' => $p->id,
                    'code' => $p->code,
                    'name' => $p->name,
                    'name_ta' => $p->name_ta,
                    'unit' => $p->unit?->short_name,
                    'selling_price' => $storePrice,
                    'mrp' => $p->getAttribute('store_mrp') !== null ? StockLedger::dec((string) $p->getAttribute('store_mrp'), 2) : null,
                    'rule_price' => PriceLists::price($storePrice, (string) $priceList->discount_pct, null),
                    'fixed_price' => $fixed,
                ];
            });

        return Inertia::render('price-lists/Show', [
            'list' => [
                'id' => $priceList->id,
                'name' => $priceList->name,
                'discount_pct' => StockLedger::dec((string) $priceList->discount_pct, 2),
                'is_active' => $priceList->is_active,
                'customers' => Customer::query()->where('price_list_id', $priceList->id)->orderBy('name')->limit(20)->get(['id', 'name', 'code']),
                'customer_count' => Customer::query()->where('price_list_id', $priceList->id)->count(),
            ],
            'rows' => $page,
            'filters' => ['search' => $search, 'fixed' => $onlyFixed],
        ]);
    }

    public function update(Request $request, PriceList $priceList): RedirectResponse
    {
        $priceList->update($this->validated($request, $priceList));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved.')]);

        return back();
    }

    /** Only a list no customer is on can be deleted; otherwise switch it off. */
    public function destroy(PriceList $priceList): RedirectResponse
    {
        try {
            DB::transaction(fn () => $priceList->delete());
        } catch (QueryException) {
            return back()->withErrors(['delete' => __('Customers are on this list, so it can\'t be deleted. Untick "Active" to stop using it.')]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Deleted.')]);

        return to_route('price-lists.index');
    }

    /**
     * Save fixed rates. An empty rate removes the item's fixed rate (it goes back to the list's rule).
     * A rate may not be above the item's MRP.
     */
    public function saveItems(Request $request, PriceList $priceList): RedirectResponse
    {
        $accountId = $this->context->requireAccountId();
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'uuid', 'distinct', Rule::exists('products', 'id')->where('account_id', $accountId)],
            'items.*.price' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ], [
            'items.*.price.numeric' => __('Enter a rate in rupees, like 45.50.'),
        ]);

        /** @var list<array{product_id: string, price: string|int|float|null}> $items */
        $items = array_values($data['items']);
        $mrps = SaleService::priced($this->context->requireCurrentStoreId())
            ->whereIn('products.id', array_column($items, 'product_id'))->get()->keyBy('id');

        $errors = [];
        foreach ($items as $i => $item) {
            if ($item['price'] === null || $item['price'] === '') {
                continue;
            }
            $product = $mrps->get($item['product_id']);
            $mrp = $product?->getAttribute('store_mrp');
            if ($mrp !== null && bccomp(StockLedger::dec((string) $item['price'], 2), StockLedger::dec((string) $mrp, 2), 2) > 0) {
                $errors["items.{$i}.price"] = __(':product: the rate can\'t be more than the MRP (:mrp).', ['product' => $product->name, 'mrp' => StockLedger::dec((string) $mrp, 2)]);
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($items, $priceList): void {
            foreach ($items as $item) {
                if ($item['price'] === null || $item['price'] === '') {
                    PriceListItem::query()->where('price_list_id', $priceList->id)->where('product_id', $item['product_id'])->delete();

                    continue;
                }
                PriceListItem::query()->updateOrCreate(
                    ['price_list_id' => $priceList->id, 'product_id' => $item['product_id']],
                    ['price' => StockLedger::dec((string) $item['price'], 2)],
                );
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Rates saved.')]);

        return back();
    }

    /** @return array{name: string, discount_pct: string, is_active: bool} */
    private function validated(Request $request, ?PriceList $existing = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('price_lists', 'name')
                ->where('account_id', $this->context->requireAccountId())->ignore($existing?->id)],
            'discount_pct' => ['nullable', 'numeric', 'min:0', 'max:90'],
            'is_active' => ['boolean'],
        ], [
            'name.unique' => __('You already have a price list with this name.'),
            'discount_pct.max' => __('The discount can be at most 90%.'),
        ]);

        return [
            'name' => trim((string) $data['name']),
            'discount_pct' => StockLedger::dec((string) ($data['discount_pct'] ?? 0), 2),
            'is_active' => (bool) ($data['is_active'] ?? $existing->is_active ?? true),
        ];
    }
}
