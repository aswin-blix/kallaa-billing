<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Category;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\StoreProduct;
use App\Models\Unit;
use App\Support\Catalogue\DrugDetails;
use App\Support\Catalogue\PriceHistory;
use App\Support\Numbering\AccountCodes;
use App\Support\Stock\BatchTracking;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly PriceHistory $history,
    ) {}

    public function index(Request $request): Response
    {
        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'category' => $request->query('category'),
            'brand' => $request->query('brand'),
            'status' => $request->query('status', 'active'),
            'highlighted' => $request->boolean('highlighted'),
            'type' => in_array($request->query('type'), Product::ITEM_TYPES, true) ? $request->query('type') : null,
            'schedule' => in_array($request->query('schedule'), [...DrugDetails::SCHEDULES, 'narcotic'], true) ? $request->query('schedule') : null,
        ];

        $products = $this->listQuery($filters)
            ->paginate(30)
            ->withQueryString()
            ->through(fn (Product $p) => $this->row($p));

        return Inertia::render('products/Index', [
            'products' => $products,
            'filters' => $filters,
            'categories' => Category::query()->orderBy('sort')->orderBy('name')->get(['id', 'name']),
            'brands' => Brand::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('products/Form', [
            ...$this->formOptions(),
            'product' => null,
            'nextCode' => app(AccountCodes::class)->peek('product', $this->context->requireAccountId()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $product = DB::transaction(function () use ($request, $data): Product {
            $product = Product::query()->create($data);
            app(BatchTracking::class)->change($product, false, $product->track_batches);
            $this->saveImage($request, $product);

            return $product;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name added as :code.', ['name' => $product->name, 'code' => $product->code])]);

        return $request->boolean('add_another')
            ? redirect()->route('products.create')
            : redirect()->route('products.edit', $product);
    }

    public function edit(Product $product): Response
    {
        $storeId = $this->context->currentStoreId();
        $override = $storeId ? StoreProduct::query()->where('store_id', $storeId)->where('product_id', $product->id)->first() : null;

        return Inertia::render('products/Form', [
            ...$this->formOptions(),
            'product' => [
                ...$product->toArray(),
                'store_price' => $override?->selling_price,
                'store_min_stock' => $override?->min_stock,
                // Unit, pack size and price basis are fixed once it has stock (keepPackOnceStocked).
                'has_stock' => DB::table('product_stocks')->where('product_id', $product->id)->exists(),
                'group' => $product->group ? [
                    'id' => $product->group->id,
                    'name' => $product->group->name,
                    'option1_name' => $product->group->option1_name,
                    'option2_name' => $product->group->option2_name,
                    'size' => $product->sizeLabel(),
                ] : null,
            ],
            'nextCode' => null,
            'history' => $product->priceChanges()->with('changedBy:id,name')->limit(20)->get()->map(fn (PriceChange $c) => [
                'id' => $c->id,
                'field' => $c->field,
                'old' => $c->old_value,
                'new' => $c->new_value,
                'source' => $c->source,
                'storeId' => $c->store_id,
                'by' => $c->changedBy?->name,
                'at' => $c->created_at->toIso8601String(),
            ]),
        ]);
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $data = $this->validated($request, $product);
        $before = $product->only(PriceHistory::FIELDS);

        DB::transaction(function () use ($request, $product, $data, $before): void {
            $wasTracking = $product->track_batches;
            $product->update($data);
            app(BatchTracking::class)->change($product, $wasTracking, $product->track_batches);
            $this->history->record($product->id, $before, $data, 'form', $request->user()?->id);
            // A size shows its group's picture (set on the group page).
            if ($product->group_id === null) {
                $this->saveImage($request, $product);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved :name.', ['name' => $product->name])]);

        return back();
    }

    /** This store's own selling price and minimum stock (empty = use the catalogue value). */
    public function updateStoreSettings(Request $request, Product $product): RedirectResponse
    {
        $data = $request->validate([
            'selling_price' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'min_stock' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);

        if ($data['selling_price'] !== null && $product->mrp !== null && (float) $data['selling_price'] > (float) $product->mrp) {
            return back()->withErrors(['selling_price' => __('The selling price can\'t be more than the MRP (:mrp).', ['mrp' => $product->mrp])]);
        }

        $storeId = $this->context->requireCurrentStoreId();
        $current = StoreProduct::query()->where('store_id', $storeId)->where('product_id', $product->id)->first();

        DB::transaction(function () use ($request, $product, $data, $storeId, $current): void {
            $this->history->record(
                $product->id,
                ['selling_price' => $current?->selling_price],
                ['selling_price' => $data['selling_price']],
                'form',
                $request->user()?->id,
                $storeId,
            );

            if ($data['selling_price'] === null && $data['min_stock'] === null) {
                StoreProduct::query()->where('store_id', $storeId)->where('product_id', $product->id)->delete();

                return;
            }

            StoreProduct::query()->updateOrCreate(
                ['store_id' => $storeId, 'product_id' => $product->id],
                ['selling_price' => $data['selling_price'], 'min_stock' => $data['min_stock']],
            );
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved the price for this store.')]);

        return back();
    }

    /**
     * Shared list query: catalogue products with this store's effective price.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Product>
     */
    public function listQuery(array $filters): Builder
    {
        $storeId = $this->context->currentStoreId();

        return Product::query()
            ->select('products.*')
            ->selectRaw('sp.selling_price as store_selling_price')
            ->leftJoin('store_products as sp', fn ($join) => $join
                ->on('sp.product_id', '=', 'products.id')
                ->where('sp.store_id', '=', $storeId))
            ->with(['category:id,name', 'brand:id,name', 'unit:id,short_name,decimals', 'secondaryUnit:id,short_name'])
            ->search($filters['search'] ?? null)
            ->when($filters['category'] ?? null, fn (Builder $q, $id) => $q->where(fn (Builder $w) => $w
                ->where('products.category_id', $id)
                ->orWhereIn('products.category_id', Category::query()->where('parent_id', $id)->select('id'))))
            ->when($filters['brand'] ?? null, fn (Builder $q, $id) => $q->where('products.brand_id', $id))
            ->when(($filters['status'] ?? 'active') === 'active', fn (Builder $q) => $q->where('products.is_active', true))
            ->when(($filters['status'] ?? null) === 'inactive', fn (Builder $q) => $q->where('products.is_active', false))
            ->when($filters['highlighted'] ?? false, fn (Builder $q) => $q->where('products.is_highlighted', true))
            ->when($filters['type'] ?? null, fn (Builder $q, $type) => $q->where('products.item_type', $type))
            ->when($filters['schedule'] ?? null, fn (Builder $q, $schedule) => $schedule === 'narcotic'
                ? $q->where('products.is_narcotic', true)
                : $q->where('products.drug_schedule', $schedule))
            ->orderBy('products.name');
    }

    /** @return array<string, mixed> */
    private function row(Product $p): array
    {
        return [
            'id' => $p->id,
            'code' => $p->code,
            'name' => $p->name,
            'name_ta' => $p->name_ta,
            'image_url' => $p->image_url,
            'category' => $p->category?->name,
            'brand' => $p->brand?->name,
            'unit' => $p->unit?->short_name,
            // Prices per pack (decision #108): the list says "per strip".
            'price_unit' => $p->prices_per_pack ? $p->secondaryUnit?->short_name : null,
            'purchase_price' => $p->purchase_price,
            'selling_price' => $p->selling_price,
            'store_selling_price' => $p->getAttribute('store_selling_price'),
            'mrp' => $p->mrp,
            'gst_rate' => $p->gst_rate,
            'barcode' => $p->barcode,
            'track_stock' => $p->track_stock,
            'item_type' => $p->item_type,
            'is_highlighted' => $p->is_highlighted,
            'is_active' => $p->is_active,
            'group_id' => $p->group_id,
            'size' => $p->sizeLabel(),
            'drug_schedule' => $p->drug_schedule,
            'is_narcotic' => $p->is_narcotic,
            'composition' => $p->composition,
        ];
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'categories' => Category::query()->where('is_active', true)->orderBy('sort')->orderBy('name')->get(['id', 'name', 'parent_id']),
            'brands' => Brand::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'units' => Unit::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'short_name', 'decimals']),
            'gstRates' => Product::GST_RATES,
            'drugSchedules' => DrugDetails::SCHEDULES,
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Product $product = null): array
    {
        $accountId = $this->context->requireAccountId();
        $inAccount = fn (string $table) => Rule::exists($table, 'id')->where('account_id', $accountId);
        // Not sent: keep what the item is (a new item is goods).
        $type = $request->input('item_type') ?? $product->item_type ?? Product::GOODS;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'name_ta' => ['nullable', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:20', Rule::unique('products', 'code')->where('account_id', $accountId)->ignore($product?->id)],
            'category_id' => ['nullable', 'uuid', $inAccount('categories')],
            'brand_id' => ['nullable', 'uuid', $inAccount('brands')],
            'item_type' => ['nullable', Rule::in(Product::ITEM_TYPES)],
            'unit_id' => ['required', 'uuid', $inAccount('units')],
            'secondary_unit_id' => ['nullable', 'uuid', 'different:unit_id', $inAccount('units')],
            'secondary_unit_factor' => ['nullable', 'required_with:secondary_unit_id', 'numeric', 'gt:0', 'max:100000'],
            'prices_per_pack' => ['boolean'],
            'purchase_price' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'selling_price' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'mrp' => ['nullable', 'numeric', 'min:0', 'max:9999999', 'gte:selling_price'],
            'gst_rate' => ['required', Rule::in(Product::GST_RATES)],
            'price_includes_tax' => ['boolean'],
            // Services carry a SAC code (chapter 99); goods an HSN code, which never starts with 99.
            'hsn' => ['nullable', 'regex:/^[0-9]{4,8}$/', function (string $attribute, mixed $value, \Closure $fail) use ($type): void {
                $isSac = str_starts_with((string) $value, '99');
                if ($type === Product::SERVICE && ! $isSac) {
                    $fail(__('A service code (SAC) starts with 99, like 998729 for repairs.'));
                } elseif ($type !== Product::SERVICE && $isSac) {
                    $fail(__('Codes starting with 99 are for services. Mark this item as a service, or use its HSN code.'));
                }
            }],
            'barcode' => ['nullable', 'string', 'max:32', Rule::unique('products', 'barcode')->where('account_id', $accountId)->ignore($product?->id)],
            // "0123" and "123" are the same code on a scale label, so compare without leading zeros.
            'scale_code' => ['nullable', 'regex:/^[0-9]{4,6}$/', function (string $attribute, mixed $value, \Closure $fail) use ($product): void {
                $key = ltrim((string) $value, '0') ?: '0';
                if (Product::query()->where('scale_key', $key)->when($product, fn ($q) => $q->whereKeyNot($product->id))->exists()) {
                    $fail(__('Another product already uses this scale code.'));
                }
            }],
            'track_stock' => ['boolean'],
            'allow_negative_stock' => ['boolean'],
            'track_batches' => ['boolean'],
            'min_stock' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'is_highlighted' => ['boolean'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['boolean'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_image' => ['boolean'],
            ...DrugDetails::rules(),
        ], [
            'mrp.gte' => __('MRP can\'t be lower than the selling price. Shops may not sell above MRP.'),
            'hsn.regex' => $type === Product::SERVICE ? __('SAC is 4 to 8 digits.') : __('HSN is 4 to 8 digits.'),
            'barcode.unique' => __('Another product already has this barcode.'),
            'scale_code.regex' => __('Scale code is 4 to 6 digits, as set in the weighing scale.'),
            'scale_code.unique' => __('Another product already uses this scale code.'),
        ]);

        foreach (['price_includes_tax', 'track_stock', 'track_batches', 'allow_negative_stock', 'is_highlighted', 'is_active', 'prices_per_pack'] as $flag) {
            $data[$flag] = $request->boolean($flag);
        }

        // Medicine details: only what the form sent, so a form without them changes nothing.
        $data = [...array_diff_key($data, array_flip(DrugDetails::FIELDS)), ...DrugDetails::from($data)];

        $data['code'] = strtoupper(trim((string) ($data['code'] ?? '')));
        if ($product && $data['code'] === '') {
            unset($data['code']);
        }
        $data['name'] = trim($data['name']);
        $data['item_type'] = $type;
        if ($product && $data['item_type'] === Product::SERVICE && ! $product->isService()
            && DB::table('product_stocks')->where('product_id', $product->id)->where('qty', '<>', 0)->exists()) {
            throw ValidationException::withMessages(['item_type' => __('This item still has stock. Bring its stock to zero (stock count or wastage) before making it a service.')]);
        }

        // A size: name, Tamil name, category, brand, picture and medicine details belong to the group (the database
        // writes them from there anyway); it is always goods.
        if ($product?->group_id !== null) {
            foreach (Product::GROUP_FIELDS as $field) {
                unset($data[$field]);
            }
            if ($data['item_type'] === Product::SERVICE) {
                throw ValidationException::withMessages(['item_type' => __('A size is always goods. Take it out of its group first.')]);
            }
        }

        $data['min_stock'] ??= 0;
        $data['purchase_price'] ??= 0;
        // Batch and expiry are kept only for goods whose stock is counted (Phase 12E).
        $data['track_batches'] = $data['track_batches'] && $data['track_stock'];
        if ($data['item_type'] === Product::SERVICE) {
            // Work, not goods: nothing to count, weigh, scan or print an MRP for.
            $data = [...$data, 'track_stock' => false, 'track_batches' => false, 'allow_negative_stock' => false, 'min_stock' => 0,
                'mrp' => null, 'barcode' => null, 'scale_code' => null, 'secondary_unit_id' => null, ...DrugDetails::none()];
        }
        $data['secondary_unit_factor'] = $data['secondary_unit_id'] ?? null ? $data['secondary_unit_factor'] : null;
        // Prices per pack need a pack (decision #108).
        $data['prices_per_pack'] = $data['prices_per_pack'] && $data['secondary_unit_factor'] !== null;
        if ($product !== null) {
            $this->keepPackOnceStocked($product, $data);
        }
        unset($data['image'], $data['remove_image']);

        return $data;
    }

    /**
     * Once an item has stock, its stock is counted in its unit and its batch MRPs and prices are for its
     * pack: changing either would quietly change what they mean. The database refuses it too
     * (products_pack_locked); this says why, on the field.
     *
     * @param  array<string, mixed>  $data
     */
    private function keepPackOnceStocked(Product $product, array $data): void
    {
        if (! DB::table('product_stocks')->where('product_id', $product->id)->exists()) {
            return;
        }
        $factor = $data['secondary_unit_factor'] === null ? null : StockLedger::dec((string) $data['secondary_unit_factor'], 4);
        $errors = [];
        if ($data['unit_id'] !== $product->unit_id) {
            $errors['unit_id'] = __('This item already has stock counted in this unit, so the unit can\'t change. Make a new item instead.');
        }
        if ($data['prices_per_pack'] !== $product->prices_per_pack) {
            $errors['prices_per_pack'] = __('This item already has stock, so its prices stay per :basis. Make a new item to price it another way.', [
                'basis' => $product->prices_per_pack ? __('pack') : __('unit'),
            ]);
        } elseif ($product->prices_per_pack && ($factor === null || bccomp($factor, StockLedger::dec($product->secondary_unit_factor, 4), 4) !== 0)) {
            $errors['secondary_unit_factor'] = __('This item already has stock and its prices are per pack, so the pack size can\'t change. Make a new item for the new pack.');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function saveImage(Request $request, Product $product): void
    {
        $file = $request->file('image');

        if ($request->boolean('remove_image') || $file instanceof UploadedFile) {
            if ($product->image_path) {
                Storage::disk('public')->delete($product->image_path);
            }
            $product->image_path = null;
        }

        if ($file instanceof UploadedFile) {
            $product->image_path = $file->storeAs(
                'products/'.$product->account_id,
                Str::uuid7().'.'.$file->extension(),
                'public',
            ) ?: null;
        }

        if ($product->isDirty('image_path')) {
            $product->save();
        }
    }
}
