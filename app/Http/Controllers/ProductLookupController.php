<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductStock;
use App\Support\Stock\Batches;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Small JSON search used by item pickers (purchases now, billing later). */
class ProductLookupController extends Controller
{
    public function __invoke(Request $request, TenantContext $context): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));

        $products = Product::query()
            ->where('products.is_active', true)
            ->with(['unit:id,short_name,decimals', 'secondaryUnit:id,short_name'])
            ->search($term)
            // An exact code or barcode match comes first (scanner input).
            ->orderByRaw('CASE WHEN products.barcode = ? OR lower(products.code) = ? THEN 0 ELSE 1 END', [$term, mb_strtolower($term)])
            ->orderBy('products.name')
            ->limit(20)
            ->get();

        $storeId = $context->requireCurrentStoreId();
        $stock = ProductStock::query()
            ->where('store_id', $storeId)
            ->whereIn('product_id', $products->pluck('id'))
            ->pluck('qty', 'product_id');

        // Stock counts, write-offs and transfers ask for the batches on hand (Phase 12E).
        $batches = $request->boolean('batches')
            ? Batches::onHand($storeId, Batches::trackedIds($products))
            : null;

        return response()->json([
            'data' => $products->map(fn (Product $p) => [
                ...self::present($p),
                'stock' => $stock[$p->id] ?? '0.000',
                ...($batches === null ? [] : ['batches' => $batches[$p->id] ?? []]),
            ])->values(),
        ]);
    }

    /** "18.00" → "18", "0.25" → "0.25" (the form values in Product::GST_RATES). */
    public static function rate(string $value): string
    {
        return str_contains($value, '.') ? (rtrim(rtrim($value, '0'), '.') ?: '0') : $value;
    }

    /** @return array<string, mixed> */
    public static function present(Product $product): array
    {
        return [
            'id' => $product->id,
            'code' => $product->code,
            'name' => $product->name,
            'name_ta' => $product->name_ta,
            'barcode' => $product->barcode,
            'unit' => $product->unit?->short_name,
            'decimals' => (int) ($product->unit?->getAttribute('decimals') ?? 0),
            'gst_rate' => self::rate($product->gst_rate),
            'purchase_price' => $product->purchase_price,
            'selling_price' => $product->selling_price,
            'mrp' => $product->mrp,
            // Prices (and a purchase line's rate, MRP and selling price) are for this many stock units (decision #108).
            'price_per' => $product->pricePer(),
            'price_unit' => $product->prices_per_pack ? $product->secondaryUnit?->short_name : null,
            // The pack it is bought in ("strip" of 15), if any: purchases can be typed in it.
            'pack_unit' => $product->secondary_unit_factor !== null ? $product->secondaryUnit?->short_name : null,
            'pack_size' => $product->secondary_unit_factor,
            'track_stock' => $product->track_stock,
            'track_batches' => $product->track_batches,
            'group_id' => $product->group_id,
        ];
    }
}
