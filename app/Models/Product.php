<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use App\Models\Concerns\HasAccountCode;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * A catalogue item shared by all stores of the account. Stores may override
 * the selling price, MRP and minimum stock in store_products.
 *
 * @property string $id
 * @property string $account_id
 * @property string $code
 * @property string $name
 * @property string|null $name_ta
 * @property string|null $category_id
 * @property string|null $brand_id
 * @property string $unit_id
 * @property string|null $secondary_unit_id
 * @property string|null $secondary_unit_factor
 * @property string $purchase_price
 * @property string $selling_price
 * @property string|null $mrp
 * @property string $gst_rate
 * @property bool $price_includes_tax
 * @property string|null $hsn
 * @property string|null $barcode
 * @property string|null $scale_code
 * @property bool $track_stock
 * @property bool $allow_negative_stock
 * @property string $min_stock
 * @property bool $is_highlighted
 * @property string|null $image_path
 * @property string|null $description
 * @property bool $is_active
 * @property-read string|null $image_url
 */
#[Fillable([
    'account_id', 'code', 'name', 'name_ta', 'category_id', 'brand_id', 'unit_id', 'secondary_unit_id',
    'secondary_unit_factor', 'purchase_price', 'selling_price', 'mrp', 'gst_rate', 'price_includes_tax',
    'hsn', 'barcode', 'scale_code', 'track_stock', 'allow_negative_stock', 'min_stock', 'is_highlighted', 'image_path',
    'description', 'is_active',
])]
class Product extends Model
{
    use BelongsToAccount, HasAccountCode, HasUuids;

    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    protected static string $codeKind = 'product';

    /** GST slabs, incl. the 40% slab from Sept 2025; 12% and 28% kept for older items. */
    public const GST_RATES = ['0', '0.25', '3', '5', '12', '18', '28', '40'];

    protected $appends = ['image_url'];

    protected function casts(): array
    {
        return [
            'secondary_unit_factor' => 'decimal:4',
            'purchase_price' => 'decimal:2',
            'selling_price' => 'decimal:2',
            'mrp' => 'decimal:2',
            'gst_rate' => 'decimal:2',
            'min_stock' => 'decimal:3',
            'price_includes_tax' => 'boolean',
            'track_stock' => 'boolean',
            'allow_negative_stock' => 'boolean',
            'is_highlighted' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path ? Storage::disk('public')->url($this->image_path) : null;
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

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<Unit, $this> */
    public function secondaryUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'secondary_unit_id');
    }

    /** @return HasMany<StoreProduct, $this> */
    public function storeSettings(): HasMany
    {
        return $this->hasMany(StoreProduct::class);
    }

    /** @return HasMany<PriceChange, $this> */
    public function priceChanges(): HasMany
    {
        return $this->hasMany(PriceChange::class)->latest('created_at');
    }

    /**
     * Name, Tamil name, code or barcode contains every word typed.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        foreach (preg_split('/\s+/', trim((string) $term)) ?: [] as $word) {
            if ($word === '') {
                continue;
            }
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($word)).'%';
            $query->where(fn (Builder $q) => $q
                ->whereRaw('lower(products.name) like ?', [$like])
                ->orWhereRaw('lower(coalesce(products.name_ta, \'\')) like ?', [$like])
                ->orWhereRaw('lower(products.code) like ?', [$like])
                ->orWhere('products.barcode', $word));
        }
    }
}
