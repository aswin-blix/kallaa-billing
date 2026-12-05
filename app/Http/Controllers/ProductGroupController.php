<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Unit;
use App\Support\Catalogue\DrugDetails;
use App\Support\Catalogue\ProductGroups;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Products with sizes (Phase 12F): chilli powder in 50 g / 100 g / 1 kg, a tablet in 500 mg / 650 mg.
 * One page for the group and all its sizes; each size is still a product of its own.
 */
class ProductGroupController extends Controller
{
    public const MAX_SIZES = 50;

    public function __construct(
        private readonly TenantContext $context,
        private readonly ProductGroups $groups,
    ) {}

    public function create(Request $request): Response
    {
        // "Make sizes" on an existing product: it becomes the first size.
        $from = $request->query('from');
        $first = is_string($from) && $from !== ''
            ? Product::query()->whereKey($from)->whereNull('group_id')->where('item_type', Product::GOODS)->first()
            : null;

        return Inertia::render('products/Group', [
            ...$this->options(),
            'group' => null,
            'sizes' => [],
            'from' => $first ? [
                'id' => $first->id,
                'name' => $first->name,
                'name_ta' => $first->name_ta,
                'category_id' => $first->category_id,
                'brand_id' => $first->brand_id,
                ...$first->only(DrugDetails::FIELDS),
                'unit_id' => $first->unit_id,
                'gst_rate' => $this->rate($first->gst_rate),
                'hsn' => $first->hsn,
                'price_includes_tax' => $first->price_includes_tax,
                'track_stock' => $first->track_stock,
                'track_batches' => $first->track_batches,
                'is_highlighted' => $first->is_highlighted,
            ] : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$group, $sizes, $shared] = $this->validated($request, null);

        // "Make sizes" from an existing product: it joins as the size typed for it, in the same transaction.
        $fromId = $request->input('from_product_id');
        $fromValue = trim((string) $request->input('from_option1_value', ''));
        $saved = DB::transaction(function () use ($group, $sizes, $shared, $request, $fromId, $fromValue): ProductGroup {
            $saved = $this->save(null, $group, $sizes, $shared, $request);
            if (is_string($fromId) && $fromId !== '') {
                if ($fromValue === '') {
                    throw ValidationException::withMessages(['from_option1_value' => __('Type the size of the product you started from.')]);
                }
                $product = Product::query()->whereKey($fromId)->firstOrFail();
                $this->attachChecked($saved, $product, $fromValue, $request->input('from_option2_value'));
            }

            return $saved;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved :name with its sizes.', ['name' => $saved->name])]);

        return redirect()->route('product-groups.edit', $saved);
    }

    public function edit(ProductGroup $productGroup): Response
    {
        $sizes = $productGroup->products()
            ->leftJoin('product_stocks as ps', fn ($j) => $j->on('ps.product_id', '=', 'products.id')
                ->where('ps.store_id', '=', $this->context->currentStoreId()))
            ->select('products.*')
            ->selectRaw('coalesce(ps.qty, 0) as stock_qty')
            ->orderByRaw('products.is_active desc')
            ->orderBy('products.selling_price')
            ->get()
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'option1_value' => $p->option1_value,
                'option2_value' => $p->option2_value ?? '',
                'code' => $p->code,
                'barcode' => $p->barcode ?? '',
                'unit_id' => $p->unit_id,
                'purchase_price' => $p->purchase_price,
                'selling_price' => $p->selling_price,
                'mrp' => $p->mrp ?? '',
                'gst_rate' => $this->rate($p->gst_rate),
                'hsn' => $p->hsn ?? '',
                'min_stock' => $p->min_stock,
                'is_active' => $p->is_active,
                'stock' => (string) $p->getAttribute('stock_qty'),
                'name' => $p->name,
            ]);
        $first = $productGroup->products()->first();

        return Inertia::render('products/Group', [
            ...$this->options(),
            'group' => [
                'id' => $productGroup->id,
                'name' => $productGroup->name,
                'name_ta' => $productGroup->name_ta,
                'category_id' => $productGroup->category_id,
                'brand_id' => $productGroup->brand_id,
                ...$productGroup->only(DrugDetails::FIELDS),
                'option1_name' => $productGroup->option1_name,
                'option2_name' => $productGroup->option2_name,
                'image_url' => $productGroup->image_url,
                'price_includes_tax' => $first->price_includes_tax ?? true,
                'track_stock' => $first->track_stock ?? true,
                'track_batches' => $first->track_batches ?? false,
                'is_highlighted' => $first->is_highlighted ?? false,
            ],
            'sizes' => $sizes,
            'from' => null,
        ]);
    }

    public function update(Request $request, ProductGroup $productGroup): RedirectResponse
    {
        [$group, $sizes, $shared] = $this->validated($request, $productGroup);

        $this->save($productGroup, $group, $sizes, $shared, $request);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved :name with its sizes.', ['name' => $group['name']])]);

        return back();
    }

    /** Put a product that is already in the list into this group as one of its sizes. */
    public function attach(Request $request, ProductGroup $productGroup): RedirectResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'uuid', Rule::exists('products', 'id')->where('account_id', $this->context->requireAccountId())],
            'option1_value' => ['required', 'string', 'max:18'],
            'option2_value' => ['nullable', 'string', 'max:18'],
        ]);
        $product = Product::query()->whereKey($data['product_id'])->firstOrFail();

        $this->attachChecked($productGroup, $product, trim($data['option1_value']), $data['option2_value'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Added as a size.')]);

        return back();
    }

    /** Take a size out of its group: it carries on as a product of its own, with its full name. */
    public function detach(Product $product): RedirectResponse
    {
        abort_if($product->group_id === null, 404);
        $group = $product->group_id;
        $this->groups->detach($product);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Taken out of the group.')]);

        return redirect()->route('product-groups.edit', $group);
    }

    /** Only an empty group can go (the database refuses a group that still has sizes). */
    public function destroy(ProductGroup $productGroup): RedirectResponse
    {
        if ($productGroup->products()->exists()) {
            throw ValidationException::withMessages(['group' => __('Take every size out of the group first.')]);
        }
        $image = $productGroup->image_path;
        $productGroup->delete();
        if ($image !== null) {
            ProductGroups::deleteImageIfUnused($image);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group deleted.')]);

        return redirect()->route('products.index');
    }

    private function attachChecked(ProductGroup $group, Product $product, string $option1, mixed $option2): void
    {
        $option2 = is_string($option2) && trim($option2) !== '' ? trim($option2) : null;
        if ($group->option2_name !== null && $option2 === null) {
            throw ValidationException::withMessages(['option2_value' => __(':name is needed.', ['name' => $group->option2_name])]);
        }
        if ($this->sizeTaken($group, $option1, $option2, [])) {
            throw ValidationException::withMessages(['option1_value' => __('This group already has :size.', ['size' => trim($option1.' '.$option2)])]);
        }

        $this->groups->attach($group, $product, $option1, $option2);
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  list<array<string, mixed>>  $sizes
     * @param  array<string, mixed>  $shared
     */
    private function save(?ProductGroup $existing, array $group, array $sizes, array $shared, Request $request): ProductGroup
    {
        $image = $request->file('image');

        try {
            return $this->groups->save(
                $existing,
                $group,
                $sizes,
                $shared,
                $image instanceof UploadedFile ? $image : null,
                $request->boolean('remove_image'),
                $request->user()?->id,
            );
        } catch (UniqueConstraintViolationException) {
            // Someone saved the same name, code, barcode or size a moment ago.
            throw ValidationException::withMessages(['sizes' => __('A name, code, barcode or size is now used by another product. Check and save again.')]);
        }
    }

    /**
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: array<string, mixed>}
     */
    private function validated(Request $request, ?ProductGroup $existing): array
    {
        $accountId = $this->context->requireAccountId();
        $inAccount = fn (string $table) => Rule::exists($table, 'id')->where('account_id', $accountId);
        $twoOptions = trim((string) $request->input('option2_name', '')) !== '';

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'name_ta' => ['nullable', 'string', 'max:80'],
            'category_id' => ['nullable', 'uuid', $inAccount('categories')],
            'brand_id' => ['nullable', 'uuid', $inAccount('brands')],
            ...DrugDetails::rules(),
            'option1_name' => ['required', 'string', 'max:20'],
            'option2_name' => ['nullable', 'string', 'max:20', 'different:option1_name'],
            'price_includes_tax' => ['boolean'],
            'track_stock' => ['boolean'],
            'track_batches' => ['boolean'],
            'is_highlighted' => ['boolean'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_image' => ['boolean'],
            'sizes' => [$existing ? 'present' : 'required', 'array', 'max:'.self::MAX_SIZES],
            'sizes.*.id' => ['nullable', 'uuid'],
            'sizes.*.option1_value' => ['required', 'string', 'max:18'],
            'sizes.*.option2_value' => [$twoOptions ? 'required' : 'nullable', 'string', 'max:18'],
            'sizes.*.code' => ['nullable', 'string', 'max:20'],
            'sizes.*.barcode' => ['nullable', 'string', 'max:32'],
            'sizes.*.unit_id' => ['required', 'uuid', $inAccount('units')],
            'sizes.*.purchase_price' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'sizes.*.selling_price' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'sizes.*.mrp' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'sizes.*.gst_rate' => ['required', Rule::in(Product::GST_RATES)],
            'sizes.*.hsn' => ['nullable', 'regex:/^[0-9]{4,8}$/', 'not_regex:/^99/'],
            'sizes.*.min_stock' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'sizes.*.is_active' => ['boolean'],
        ], [
            'sizes.required' => __('Add at least one size.'),
            'sizes.*.option1_value.required' => __('Type the size, like 100 g.'),
            'sizes.*.hsn.regex' => __('HSN is 4 to 8 digits.'),
            'sizes.*.hsn.not_regex' => __('Codes starting with 99 are for services. Sizes are for goods.'),
        ]);

        $errors = [];
        $name = trim($data['name']);
        $nameTaken = ProductGroup::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($existing, fn ($q) => $q->whereKeyNot($existing->id))->exists();
        if ($nameTaken) {
            $errors['name'] = __('Another product with sizes already has this name.');
        }

        $rows = [];
        $seenSizes = [];
        $seenCodes = [];
        $seenBarcodes = [];
        $ownIds = array_values(array_filter(array_map(fn ($r) => $r['id'] ?? null, $data['sizes'])));
        foreach ($data['sizes'] as $i => $row) {
            $option1 = trim($row['option1_value']);
            $option2 = $twoOptions ? trim((string) ($row['option2_value'] ?? '')) : null;
            $key = mb_strtolower($option1.'|'.$option2);
            if (isset($seenSizes[$key])) {
                $errors["sizes.{$i}.option1_value"] = __(':size is in the list twice.', ['size' => trim($option1.' '.$option2)]);
            }
            $seenSizes[$key] = true;
            if ($existing && $this->sizeTaken($existing, $option1, $option2, $ownIds)) {
                $errors["sizes.{$i}.option1_value"] = __('This group already has :size.', ['size' => trim($option1.' '.$option2)]);
            }

            $code = strtoupper(trim((string) ($row['code'] ?? '')));
            $barcode = trim((string) ($row['barcode'] ?? ''));
            if ($code !== '') {
                if (isset($seenCodes[$code]) || Product::query()->where('code', $code)->whereNotIn('id', $ownIds)->exists()) {
                    $errors["sizes.{$i}.code"] = __('Another product already has this code.');
                }
                $seenCodes[$code] = true;
            }
            if ($barcode !== '') {
                if (isset($seenBarcodes[$barcode]) || Product::query()->where('barcode', $barcode)->whereNotIn('id', $ownIds)->exists()) {
                    $errors["sizes.{$i}.barcode"] = __('Another product already has this barcode.');
                }
                $seenBarcodes[$barcode] = true;
            }
            if (($row['mrp'] ?? null) !== null && (float) $row['mrp'] < (float) $row['selling_price']) {
                $errors["sizes.{$i}.mrp"] = __('MRP can\'t be lower than the selling price. Shops may not sell above MRP.');
            }

            $rows[] = [
                'id' => $row['id'] ?? null,
                'option1_value' => $option1,
                'option2_value' => $option2 !== '' ? $option2 : null,
                'code' => $code,
                'barcode' => $barcode !== '' ? $barcode : null,
                'unit_id' => $row['unit_id'],
                'purchase_price' => $row['purchase_price'] ?? 0,
                'selling_price' => $row['selling_price'],
                'mrp' => $row['mrp'] ?? null,
                'gst_rate' => $row['gst_rate'],
                'hsn' => ($row['hsn'] ?? '') !== '' ? $row['hsn'] : null,
                'min_stock' => $row['min_stock'] ?? 0,
                'is_active' => (bool) ($row['is_active'] ?? true),
            ];
        }

        // An existing size that belongs to another group (or none) can't be saved through this one.
        if ($existing && $ownIds !== []) {
            $foreign = Product::query()->whereIn('id', $ownIds)->where(fn ($q) => $q
                ->whereNull('group_id')->orWhere('group_id', '<>', $existing->id))->exists();
            if ($foreign) {
                $errors['sizes'] = __('A size was taken out of this group meanwhile. Open the page again.');
            }
        } elseif (! $existing && $ownIds !== []) {
            $errors['sizes'] = __('A size was taken out of this group meanwhile. Open the page again.');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $group = [
            'name' => $name,
            'name_ta' => ($data['name_ta'] ?? '') !== '' ? trim((string) $data['name_ta']) : null,
            'category_id' => $data['category_id'] ?? null,
            'brand_id' => $data['brand_id'] ?? null,
            ...DrugDetails::from($data),
            'option1_name' => trim($data['option1_name']),
            'option2_name' => $twoOptions ? trim((string) $data['option2_name']) : null,
        ];
        $shared = [
            'price_includes_tax' => $request->boolean('price_includes_tax'),
            'track_stock' => $request->boolean('track_stock'),
            'track_batches' => $request->boolean('track_batches') && $request->boolean('track_stock'),
            'is_highlighted' => $request->boolean('is_highlighted'),
        ];

        return [$group, $rows, $shared];
    }

    /**
     * Is this size already in the group, apart from the sizes being saved now?
     *
     * @param  list<string>  $except
     */
    private function sizeTaken(ProductGroup $group, string $option1, ?string $option2, array $except): bool
    {
        return Product::query()
            ->where('group_id', $group->id)
            ->whereNotIn('id', $except)
            ->whereRaw('lower(option1_value) = ?', [mb_strtolower($option1)])
            ->whereRaw("lower(coalesce(option2_value, '')) = ?", [mb_strtolower((string) $option2)])
            ->exists();
    }

    private function rate(string $value): string
    {
        return ProductLookupController::rate($value);
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'categories' => Category::query()->where('is_active', true)->orderBy('sort')->orderBy('name')->get(['id', 'name', 'parent_id']),
            'brands' => Brand::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'drugSchedules' => DrugDetails::SCHEDULES,
            'units' => Unit::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'short_name', 'decimals']),
            'gstRates' => Product::GST_RATES,
            'optionNames' => ProductGroup::OPTION_NAMES,
            'maxSizes' => self::MAX_SIZES,
        ];
    }
}
