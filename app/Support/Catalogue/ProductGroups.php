<?php

namespace App\Support\Catalogue;

use App\Models\Product;
use App\Models\ProductGroup;
use App\Support\Stock\BatchTracking;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Products with sizes (Phase 12F). A group holds what its sizes share; each size is an ordinary
 * product, so billing, stock, GST, returns and offline work on it unchanged.
 *
 * The shared fields are copied onto the sizes by the database (trigger products_group_fields), not
 * here: this class only saves the group and the per-size details.
 */
class ProductGroups
{
    /** Fields each size keeps for itself. */
    public const SIZE_FIELDS = [
        'option1_value', 'option2_value', 'code', 'barcode', 'unit_id', 'purchase_price', 'selling_price', 'mrp',
        'gst_rate', 'hsn', 'min_stock', 'is_active',
    ];

    public function __construct(
        private readonly PriceHistory $history,
        private readonly TenantContext $context,
        private readonly BatchTracking $batches,
    ) {}

    /**
     * Create or change a group and its sizes in one go.
     *
     * @param  array<string, mixed>  $group  name, name_ta, category_id, brand_id, option1_name, option2_name
     * @param  list<array<string, mixed>>  $sizes  rows with SIZE_FIELDS and an optional id (an existing size)
     * @param  array<string, mixed>  $shared  price_includes_tax, track_stock, track_batches, is_highlighted: the same for every size
     */
    public function save(?ProductGroup $existing, array $group, array $sizes, array $shared, ?UploadedFile $image, bool $removeImage, ?int $userId): ProductGroup
    {
        return DB::transaction(function () use ($existing, $group, $sizes, $shared, $image, $removeImage, $userId): ProductGroup {
            $model = $existing ?? new ProductGroup;
            if ($existing !== null) {
                // Changes to a group and its sizes are made one at a time.
                ProductGroup::query()->whereKey($existing->id)->lockForUpdate()->first();
            }
            $model->fill($group);
            $oldImage = $model->image_path;
            if ($removeImage || $image !== null) {
                $model->image_path = null;
            }
            if ($image !== null) {
                $folder = 'products/'.($model->account_id ?? $this->context->requireAccountId());
                $model->image_path = $image->storeAs($folder, Str::uuid7().'.'.$image->extension(), 'public') ?: null;
            }
            $model->save();

            foreach ($sizes as $row) {
                $attributes = [
                    ...array_intersect_key($row, array_flip(self::SIZE_FIELDS)),
                    ...$shared,
                    'group_id' => $model->id,
                    'item_type' => Product::GOODS,
                    // The trigger writes the real name; this only satisfies NOT NULL before it runs.
                    'name' => $model->name,
                ];
                if (($attributes['option2_value'] ?? null) !== null && $model->option2_name === null) {
                    $attributes['option2_value'] = null;
                }

                if (! empty($row['id'])) {
                    $product = Product::query()->whereKey($row['id'])->where('group_id', $model->id)->lockForUpdate()->first();
                    if ($product === null) {
                        throw ValidationException::withMessages(['sizes' => __('A size was taken out of this group meanwhile. Open the page again.')]);
                    }
                    if (($attributes['code'] ?? '') === '') {
                        unset($attributes['code']);
                    }
                    $before = $product->only(PriceHistory::FIELDS);
                    $wasTracking = $product->track_batches;
                    $product->update($attributes);
                    $this->batches->change($product, $wasTracking, $product->track_batches);
                    $this->history->record($product->id, $before, $attributes, 'form', $userId);
                } else {
                    $product = Product::query()->create($attributes);
                    $this->batches->change($product, false, $product->track_batches);
                }
            }

            if ($oldImage !== null && $oldImage !== $model->image_path) {
                self::deleteImageIfUnused($oldImage);
            }

            return $model->refresh();
        });
    }

    /**
     * Put an existing product into a group as one of its sizes. Its own name, category, brand and
     * picture give way to the group's; bills already made keep the name they printed.
     */
    public function attach(ProductGroup $group, Product $product, string $option1, ?string $option2): void
    {
        if ($product->isService()) {
            throw ValidationException::withMessages(['product_id' => __('Services can\'t be sizes. Only goods can.')]);
        }
        if ($product->group_id !== null) {
            throw ValidationException::withMessages(['product_id' => __('This product already belongs to a group. Take it out of that group first.')]);
        }

        DB::transaction(function () use ($group, $product, $option1, $option2): void {
            $oldImage = $product->image_path;
            $product->update([
                'group_id' => $group->id,
                'option1_value' => $option1,
                'option2_value' => $group->option2_name !== null ? $option2 : null,
            ]);
            if ($oldImage !== null && $oldImage !== $group->image_path) {
                self::deleteImageIfUnused($oldImage);
            }
        });
    }

    /** Take a size out of its group: it becomes a product on its own and keeps its full name. */
    public function detach(Product $product): void
    {
        DB::transaction(function () use ($product): void {
            // The trigger only fills in fields while the product is in a group, so after this the
            // product keeps the name, category, brand and picture it had.
            $product->update(['group_id' => null, 'option1_value' => null, 'option2_value' => null]);
        });
    }

    /** A picture file may be shared by a group, its sizes and products that left the group. */
    public static function deleteImageIfUnused(string $path): void
    {
        $used = Product::query()->where('image_path', $path)->exists()
            || ProductGroup::query()->where('image_path', $path)->exists();
        if (! $used) {
            Storage::disk('public')->delete($path);
        }
    }
}
