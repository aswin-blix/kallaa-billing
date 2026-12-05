<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Device;
use App\Models\PaymentMethod;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Counters\CounterDevices;
use App\Support\Einvoice\EinvoiceService;
use App\Support\Sales\PriceLists;
use App\Support\Sales\SaleService;
use App\Support\Sales\ScaleBarcode;
use App\Support\Sales\UpiQr;
use App\Support\Stock\Batches;
use App\Support\Stock\InsufficientStock;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The billing counter screen (Simple / Quick / Expert) and its JSON helpers. */
class BillingController extends Controller
{
    public const MAX_LINES = 300;

    public function __construct(
        private readonly TenantContext $context,
        private readonly CounterDevices $counters,
        private readonly SaleService $sales,
    ) {}

    public function create(Request $request): Response
    {
        $store = $this->currentStore();
        $counter = $this->counterFor($request);
        /** @var User $user */
        $user = $request->user();

        $tiles = SaleService::sellable($store->id)
            ->where('products.is_highlighted', true)
            ->orderBy('products.name')
            ->limit(60)
            ->get();

        return Inertia::render('billing/Pos', [
            'store' => [
                'name' => $store->name,
                'is_tax_invoice' => $store->chargesGst(),
                'state_code' => $store->state_code,
                'has_upi' => $store->upi_id !== null && $store->upi_id !== '',
            ],
            'counter' => $counter ? ['id' => $counter->id, 'code' => $counter->counter_code, 'name' => $counter->name] : null,
            'paymentMethods' => PaymentMethod::query()->where('is_active', true)->orderBy('sort')->get(['id', 'name', 'kind']),
            'canChangePrice' => $user->can('billing.change-price'),
            'canManageCounters' => $user->can('counters.manage'),
            'canReview' => $user->can('billing.review'),
            'tiles' => self::presentAll($tiles, $store->id),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'name_ta']),
            'maxLines' => self::MAX_LINES,
        ]);
    }

    /** Item search for the bill: name, code, barcode or a weighing-scale label. */
    public function lookup(Request $request): JsonResponse
    {
        $store = $this->currentStore();
        $term = trim((string) $request->query('q', ''));
        $category = $request->query('category');

        if ($scale = ScaleBarcode::parse($term, $store)) {
            $product = SaleService::sellable($store->id)
                // scale_key: the code without leading zeros (indexed; see migration 001500).
                ->where('products.scale_key', $scale['scale_code'])
                ->first();

            if ($product) {
                $price = StockLedger::dec((string) $product->getAttribute('store_price'), 2);
                $qty = $scale['kind'] === 'weight'
                    ? $scale['value']
                    : (bccomp($price, '0', 2) > 0 ? bcround(bcdiv($scale['value'], $price, 8), 3) : '1.000');

                return response()->json(['data' => [[...self::present($product, Batches::forProducts($store->id, $product->track_batches ? [$product->id] : [], now()->toDateString())), 'scale_qty' => $qty]], 'exact' => true]);
            }
        }

        $query = SaleService::sellable($store->id)->search($term);
        if (is_string($category) && $category !== '') {
            $query->where('products.category_id', $category);
        }

        $products = $query
            ->orderByRaw('CASE WHEN products.barcode = ? OR lower(products.code) = ? THEN 0 ELSE 1 END', [$term, mb_strtolower($term)])
            ->orderByDesc('products.is_highlighted')
            ->orderBy('products.name')
            ->limit($term === '' ? 60 : 20)
            ->get();

        $exact = $term !== '' && $products->isNotEmpty()
            && ($products->first()->barcode === $term || mb_strtolower($products->first()->code) === mb_strtolower($term));

        return response()->json([
            'data' => self::presentAll($products, $store->id),
            'exact' => $exact,
        ]);
    }

    /** Customer search for credit bills. */
    public function customers(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));
        $like = '%'.mb_strtolower(str_replace(['%', '_'], ['\%', '\_'], $term)).'%';
        $digits = preg_replace('/\D/', '', $term) ?? '';

        $customers = Customer::query()
            ->where('is_active', true)
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q
                ->whereRaw('lower(name) like ?', [$like])
                ->orWhereRaw('lower(code) like ?', [$like])
                ->when(strlen($digits) >= 3, fn ($q) => $q->orWhere('phone', 'like', '%'.$digits.'%'))))
            ->orderBy('name')
            ->limit(15)
            ->get(['id', 'code', 'name', 'phone', 'gstin', 'state_code', 'credit_limit', 'due_amount', 'price_list_id']);

        return response()->json(['data' => $customers]);
    }

    /** A price list's rates, for a counter that has no offline catalogue. A switched-off list is "no list". */
    public function priceList(PriceList $priceList): JsonResponse
    {
        return response()->json(['data' => $priceList->is_active ? PriceLists::present($priceList) : null]);
    }

    public function store(Request $request, EinvoiceService $einvoices): RedirectResponse
    {
        $accountId = $this->context->requireAccountId();
        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'mode' => ['required', Rule::in(['simple', 'quick', 'expert'])],
            'customer_id' => ['nullable', 'uuid', Rule::exists('customers', 'id')->where('account_id', $accountId)],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'regex:/^[0-9+ ]{10,15}$/'],
            'bill_discount' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'notes' => ['nullable', 'string', 'max:300'],
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'items.*.product_id' => ['required', 'uuid'],
            'items.*.qty' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:99999'],
            // Typed in the product's pack (strips) or in stock units (decision #111).
            'items.*.unit' => ['nullable', Rule::in(['pack', 'base'])],
            'items.*.rate' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999'],
            'items.*.discount_pct' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'payments' => ['present', 'array', 'max:6'],
            'payments.*.payment_method_id' => ['required', 'uuid'],
            'payments.*.amount' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'payments.*.reference' => ['nullable', 'string', 'max:40'],
        ], [
            'items.required' => __('Add at least one item.'),
            'items.min' => __('Add at least one item.'),
        ]);

        $counter = $this->counterFor($request);
        if (! $counter) {
            throw ValidationException::withMessages(['sale' => __('Bills can only be made on an approved billing counter.')]);
        }

        /** @var User $user */
        $user = $request->user();

        try {
            $sale = $this->sales->create($data, $user, $counter);
        } catch (InsufficientStock $e) {
            throw ValidationException::withMessages(['sale' => $e->getMessage()]);
        }
        // Register the e-invoice (bills to GST customers when e-invoicing is on). A failure is kept on
        // the e-invoice and shown on the bill; it never undoes the bill.
        $einvoices->sendFor($sale);

        Inertia::flash('sale', [
            'id' => $sale->id,
            'number' => $sale->number,
            'grand_total' => $sale->grand_total,
            'paid_amount' => $sale->paid_amount,
            'change_returned' => $sale->change_returned,
            'balance_due' => $sale->balance_due,
            'customer_phone' => $sale->customer_phone,
            'print_url' => route('sales.print', $sale),
            'share_url' => $sale->shareUrl(),
        ]);

        return redirect()->route('billing.create');
    }

    /** QR code for paying this amount by UPI to the store. */
    public function upiQr(Request $request): HttpResponse
    {
        $amount = $request->validate(['amount' => ['required', 'numeric', 'gt:0', 'max:9999999']])['amount'];
        $link = UpiQr::link($this->currentStore(), (string) $amount);
        abort_if($link === null, 404);

        return response(UpiQr::svg($link), 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'private, max-age=300']);
    }

    /** The approved counter this browser is for the current store, if any. */
    private function counterFor(Request $request): ?Device
    {
        $device = $this->counters->forRequest($request);

        return $device && $device->status === 'approved' && $device->store_id === $this->context->currentStoreId()
            ? $device
            : null;
    }

    private function currentStore(): Store
    {
        return Store::query()->findOrFail($this->context->requireCurrentStoreId());
    }

    /**
     * @param  array<string, list<array<string, mixed>>>|null  $batches  from Batches::forProducts() for a list; null loads them
     * @return array<string, mixed>
     */
    public static function present(Product $product, ?array $batches = null): array
    {
        if ($product->track_batches && $batches === null) {
            $batches = Batches::forProducts(app(TenantContext::class)->requireCurrentStoreId(), [$product->id], now()->toDateString());
        }

        return [
            'id' => $product->id,
            'code' => $product->code,
            'name' => $product->name,
            'name_ta' => $product->name_ta,
            'barcode' => $product->barcode,
            'category_id' => $product->category_id,
            'unit' => $product->unit?->short_name,
            'decimals' => (int) ($product->unit->decimals ?? 0),
            'price' => (string) $product->getAttribute('store_price'),
            'mrp' => $product->getAttribute('store_mrp') !== null ? (string) $product->getAttribute('store_mrp') : null,
            // Price and MRP are for this many stock units: a strip of 15 when prices are per pack (decision #108).
            'price_per' => $product->pricePer(),
            'price_unit' => $product->prices_per_pack ? $product->secondaryUnit?->short_name : null,
            // A line may be typed in this pack (decision #111).
            'pack_unit' => $product->secondary_unit_factor !== null ? $product->secondaryUnit?->short_name : null,
            'pack_size' => $product->secondary_unit_factor !== null ? StockLedger::dec($product->secondary_unit_factor, 4) : null,
            'gst_rate' => ProductLookupController::rate($product->gst_rate),
            'price_includes_tax' => $product->price_includes_tax,
            'track_stock' => $product->track_stock,
            'allow_negative_stock' => $product->allow_negative_stock,
            'stock' => (string) $product->getAttribute('stock_qty'),
            // Batch and expiry (Phase 12E): the batches it will be sold from, nearest expiry first.
            'track_batches' => $product->track_batches,
            'batches' => $product->track_batches ? ($batches[$product->id] ?? []) : [],
            'image_url' => $product->image_url,
            // Medicines (Phase 12G): the schedule decides what the bill must ask; the salt helps find the same medicine.
            'drug_schedule' => $product->drug_schedule,
            'composition' => $product->composition,
            'is_narcotic' => $product->is_narcotic,
            ...self::groupFields($product->group_id, $product->getAttribute('group_name'), $product->getAttribute('group_name_ta'), $product->sizeLabel()),
        ];
    }

    /**
     * A list of products for the billing screen, with the batches of those that keep them (one query).
     *
     * @param  iterable<Product>  $products
     * @return list<array<string, mixed>>
     */
    public static function presentAll(iterable $products, string $storeId): array
    {
        $list = is_array($products) ? array_values($products) : iterator_to_array($products, false);
        $tracked = array_values(array_map(fn (Product $p) => $p->id, array_filter($list, fn (Product $p) => $p->track_batches)));
        $batches = Batches::forProducts($storeId, $tracked, now()->toDateString());

        return array_map(fn (Product $p) => self::present($p, $batches), $list);
    }

    /**
     * A size's group, so the billing screen can show the sizes together (Phase 12F).
     *
     * @return array{group_id: string|null, group_name: string|null, group_name_ta: string|null, size: string|null}
     */
    public static function groupFields(?string $groupId, mixed $name, mixed $nameTa, ?string $size): array
    {
        return [
            'group_id' => $groupId,
            'group_name' => $groupId !== null && is_string($name) ? $name : null,
            'group_name_ta' => $groupId !== null && is_string($nameTa) ? $nameTa : null,
            'size' => $groupId !== null ? $size : null,
        ];
    }
}
