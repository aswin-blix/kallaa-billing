<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * A product with sizes (Phase 12F): what the sizes share, typed once. Each size is a Product with
 * group_id set; the database copies name, Tamil name, category, brand and picture from here onto
 * every size (trigger products_group_fields), so they can never differ.
 *
 * @property string $id
 * @property string $account_id
 * @property string $name
 * @property string|null $name_ta
 * @property string|null $category_id
 * @property string|null $brand_id
 * @property string|null $image_path
 * @property string $option1_name e.g. Size, Strength, Weight
 * @property string|null $option2_name e.g. Colour
 * @property string|null $drug_schedule
 * @property string|null $manufacturer
 * @property string|null $composition
 * @property bool $is_narcotic
 * @property-read string|null $image_url
 */
#[Fillable(['account_id', 'name', 'name_ta', 'category_id', 'brand_id', 'image_path', 'option1_name', 'option2_name', 'drug_schedule', 'manufacturer', 'composition', 'is_narcotic'])]
class ProductGroup extends Model
{
    use BelongsToAccount, HasUuids;

    /** Words offered for what the sizes are called. Any other word may be typed. */
    public const OPTION_NAMES = ['Size', 'Weight', 'Volume', 'Strength', 'Pack', 'Colour'];

    protected $appends = ['image_url'];

    protected function casts(): array
    {
        return ['is_narcotic' => 'boolean'];
    }

    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path ? Storage::disk('public')->url($this->image_path) : null;
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'group_id');
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return BelongsTo<Brand, $this> */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }
}
