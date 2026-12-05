<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Licence;
use App\Models\PaymentMethod;
use App\Models\PriceList;
use App\Models\Sale;
use App\Models\Store;
use App\Models\SyncFailure;
use App\Models\User;
use App\Support\Counters\CounterDevices;
use App\Support\Numbering\DocumentNumber;
use App\Support\Numbering\FiscalYear;
use App\Support\Sales\PriceLists;
use App\Support\Sales\SaleService;
use App\Support\Stock\Batches;
use App\Support\Stock\InsufficientStock;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * What a billing counter needs to keep working without internet:
 *
 *  - GET  billing/catalogue: everything to search, price and number bills locally.
 *  - POST billing/sync:      bills made offline, sent in order. Each one is saved (same id twice
 *                            is harmless) or, if it needs a decision, kept as a sync failure for a
 *                            manager. Either way the server has it and the counter can forget it.
 */
class OfflineBillingController extends Controller
{
    public const MAX_BATCH = 25;

    public const MAX_CUSTOMERS = 5000;

    /**
     * Days after the licence ends during which bills made before the end are still saved
     * (the counter may have been offline when it ran out). After that every bill waits for a manager.
     */
    public const LICENCE_GRACE_DAYS = 7;

    /** Placeholder in the catalogue JSON where the (pre-encoded) products go. */
    private const PRODUCTS_SLOT = '__kallaa_products__';

    public function __construct(
        private readonly TenantContext $context,
        private readonly CounterDevices $counters,
        private readonly SaleService $sales,
        private readonly DocumentNumber $numbers,
    ) {}

    /**
     * Sent with an ETag: a counter whose copy is still current gets 304 Not Modified instead of
     * the whole catalogue again.
     */
    public function catalogue(Request $request): Response
    {
        $store = Store::query()->findOrFail($this->context->requireCurrentStoreId());
        $counter = $this->counterFor($request);
        $licence = Licence::query()->where('store_id', $store->id)->first();
        $now = now();
        $images = Storage::disk('public');

        // Batch and expiry (Phase 12E): the batches each product will be sold from, nearest expiry first.
        $batches = Batches::forProducts($store->id, null, $now->toDateString());

        // Each product is encoded as it is read, so memory stays near the size of the JSON.
        $products = [];
        foreach (SaleService::sellableRows($store->id)->orderBy('products.name')->orderBy('products.id')->cursor() as $p) {
            $products[] = (string) json_encode([
                'id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'name_ta' => $p->name_ta,
                'barcode' => $p->barcode,
                'category_id' => $p->category_id,
                'unit' => $p->unit,
                'decimals' => (int) ($p->decimals ?? 0),
                'price' => StockLedger::dec((string) $p->store_price, 2),
                'mrp' => $p->store_mrp !== null ? StockLedger::dec((string) $p->store_mrp, 2) : null,
                'price_per' => StockLedger::dec((string) $p->price_per, 4),
                'price_unit' => $p->price_unit,
                'pack_unit' => $p->pack_size !== null ? $p->pack_unit : null,
                'pack_size' => $p->pack_size !== null ? StockLedger::dec((string) $p->pack_size, 4) : null,
                'gst_rate' => ProductLookupController::rate((string) $p->gst_rate),
                'price_includes_tax' => (bool) $p->price_includes_tax,
                'track_stock' => (bool) $p->track_stock,
                'allow_negative_stock' => (bool) $p->allow_negative_stock,
                'stock' => StockLedger::dec((string) $p->stock_qty, 3),
                'track_batches' => (bool) $p->track_batches,
                'batches' => $batches[$p->id] ?? [],
                'image_url' => $p->image_path ? $images->url($p->image_path) : null,
                'scale_code' => $p->scale_code !== null ? (ltrim($p->scale_code, '0') ?: '0') : null,
                'is_highlighted' => (bool) $p->is_highlighted,
                'drug_schedule' => $p->drug_schedule,
                'composition' => $p->composition,
                'is_narcotic' => (bool) $p->is_narcotic,
                ...BillingController::groupFields(
                    $p->group_id,
                    $p->group_name,
                    $p->group_name_ta,
                    $p->group_id !== null ? trim($p->option1_value.' '.($p->option2_value ?? '')) : null,
                ),
            ]);
        }

        $catalogue = [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'name_ta' => $store->name_ta,
                'address' => collect([$store->address, $store->city, $store->pincode])->filter()->implode(', '),
                'phone' => $store->phone,
                'gstin' => $store->gstin,
                'receipt_width' => $store->receipt_width,
                'receipt_footer' => $store->receipt_footer,
                'is_tax_invoice' => $store->chargesGst(),
                'is_composition' => $store->gstStatus() === Store::GST_COMPOSITION,
                'state_code' => $store->state_code,
                'scale_prefix' => $store->scale_prefix,
                'scale_item_digits' => $store->scale_item_digits,
                'scale_value' => $store->scale_value,
                'licence_expires_on' => $licence?->expires_on->toDateString(),
            ],
            // The counter's own bill series: offline bills continue from here.
            'numbering' => $counter ? [
                'prefix' => strtoupper($store->invoice_prefix),
                'series' => $counter->counter_code,
                'fiscal_year' => FiscalYear::code($now),
                'next' => $this->numbers->peek(SaleService::DOC_TYPE, (string) $counter->counter_code, $now),
            ] : null,
            'products' => self::PRODUCTS_SLOT,
            'customers' => Customer::query()->where('is_active', true)->orderBy('name')->limit(self::MAX_CUSTOMERS)
                ->get(['id', 'code', 'name', 'phone', 'gstin', 'state_code', 'credit_limit', 'due_amount', 'price_list_id']),
            // Wholesale / dealer rates, so a list customer gets their rate offline too.
            'priceLists' => PriceList::query()->where('is_active', true)->orderBy('name')->get()
                ->map(fn (PriceList $list) => PriceLists::present($list))->values(),
            'paymentMethods' => PaymentMethod::query()->where('is_active', true)->orderBy('sort')->get(['id', 'name', 'kind']),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'name_ta']),
        ];

        $body = str_replace(
            '"'.self::PRODUCTS_SLOT.'"',
            '['.implode(',', $products).']',
            (string) json_encode($catalogue),
        );
        unset($products);

        $etag = '"'.md5($body).'"';
        $headers = ['ETag' => $etag, 'Cache-Control' => 'private, no-cache'];
        if (in_array($etag, $request->getETags(), true)) {
            return response()->noContent(304, $headers);
        }

        // "version" (when it was made) is left out of the ETag so an unchanged catalogue matches.
        return response('{"version":'.json_encode($now->toIso8601String()).','.substr($body, 1), 200, [
            ...$headers,
            'Content-Type' => 'application/json',
        ]);
    }

    public function sync(Request $request): JsonResponse
    {
        $request->validate(['sales' => ['required', 'array', 'min:1', 'max:'.self::MAX_BATCH]]);

        /** @var User $user */
        $user = $request->user();
        $counter = $this->counterFor($request);
        $licence = Licence::query()->where('store_id', $this->context->requireCurrentStoreId())->first();
        $results = [];

        // Each answer carries the bill's place in the batch, so the counter can drop even a bill whose
        // id is missing or broken (it is keyed by its own outbox id, not by what the payload says).
        foreach (array_values((array) $request->input('sales')) as $index => $raw) {
            $results[] = ['index' => $index, ...$this->syncOne((array) $raw, $user, $counter, $licence)];
        }

        return response()->json(['results' => $results]);
    }

    /**
     * Save, hold or answer one bill from a sync batch.
     *
     * @param  array<mixed>  $raw
     * @return array<string, mixed>
     */
    private function syncOne(array $raw, User $user, ?Device $counter, ?Licence $licence): array
    {
        $id = is_string($raw['id'] ?? null) ? $raw['id'] : null;
        if ($id === null || ! Str::isUuid($id)) {
            return ['id' => $id, 'status' => 'invalid', 'error' => __('This bill has no valid id.')];
        }

        // The person who made the bill on the counter (maybe not the login sending it now).
        [$maker, $makerIssues] = $this->maker($raw, $user);

        // Already with a manager, or already decided: never save it a second way.
        if ($answer = $this->alreadyHeld($id)) {
            return $answer;
        }

        try {
            $data = $this->validated($raw);
            if (! $counter) {
                throw ValidationException::withMessages(['sale' => __('This browser is no longer an approved counter.')]);
            }
            if ($problem = $this->licenceProblem($licence, (string) $data['sold_at'])) {
                throw ValidationException::withMessages(['sale' => $problem]);
            }

            ['sale' => $sale, 'duplicate' => $duplicate] = $this->sales->createOffline(
                $data, $maker, $counter, syncedBy: $user->id, issues: $makerIssues,
            );

            return [
                'id' => $id,
                'status' => $duplicate ? 'duplicate' : 'synced',
                'number' => $sale->number,
                'printed_number' => $sale->printed_number,
                'issues' => $sale->sync_issues ?? [],
            ];
        } catch (ValidationException|InsufficientStock $e) {
            $message = (string) ($e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage());
            $idTaken = $e instanceof ValidationException && array_key_exists('id', $e->errors());

            return $this->hold($id, $raw, $message, $maker, $counter, newId: $idTaken);
        } catch (Throwable $e) {
            // One bill must never stop the others: the server keeps it for a manager instead.
            report($e);

            return $this->hold($id, $raw, __('The server could not save this bill. A manager can try it again from the review page.'), $maker, $counter);
        }
    }

    /**
     * Who made this bill: the user the counter says, if they belong to this store (even if switched
     * off since), otherwise the login sending it, with a note for the manager.
     *
     * @param  array<string, mixed>  $raw
     * @return array{0: User, 1: list<array{code: string, message: string}>}
     */
    private function maker(array $raw, User $sender): array
    {
        $id = $raw['user_id'] ?? null;
        if ($id === null || $id === '' || (string) $id === (string) $sender->id) {
            return [$sender, []];
        }

        $storeId = $this->context->requireCurrentStoreId();
        $maker = ctype_digit((string) $id) ? User::query()->whereKey((int) $id)->first() : null;
        $inStore = $maker !== null && ($maker->isOwner() || DB::table('store_user')->where('user_id', $maker->id)->where('store_id', $storeId)->exists());

        if ($maker !== null && $inStore) {
            return [$maker, []];
        }

        return [$sender, [[
            'code' => 'unknown_cashier',
            'message' => __('Made by a login that is not part of this store; saved under :name, who sent it.', ['name' => $sender->name]),
        ]]];
    }

    /**
     * The answer for a bill that is (or was) held for review: still open → held again; accepted →
     * the saved bill; discarded → the counter drops it. Null when it was never held.
     *
     * @return array<string, mixed>|null
     */
    private function alreadyHeld(string $id): ?array
    {
        $failure = SyncFailure::query()
            ->where(fn ($q) => $q->whereKey($id)->orWhere('payload->original_id', $id))
            ->first();

        if ($failure === null) {
            return null;
        }

        if ($failure->status === SyncFailure::DISCARDED) {
            return ['id' => $id, 'status' => 'discarded', 'error' => __('A manager discarded this bill, so it was not saved.')];
        }

        if ($failure->status === SyncFailure::ACCEPTED && ($sale = Sale::query()->whereKey($failure->id)->first())) {
            return [
                'id' => $id,
                'status' => 'duplicate',
                'number' => $sale->number,
                'printed_number' => $sale->printed_number,
                'issues' => $sale->sync_issues ?? [],
            ];
        }

        $failure->update(['attempts' => $failure->attempts + 1]);

        return ['id' => $id, 'status' => 'held', 'error' => $failure->error];
    }

    /**
     * Why this store's licence doesn't allow saving an offline bill now, or null. The bill's own
     * time comes from the counter, so it is never the only check.
     */
    private function licenceProblem(?Licence $licence, string $soldAt): ?string
    {
        if ($licence === null) {
            return __('This store has no licence.');
        }
        if ($licence->status !== 'active') {
            return __('This store\'s licence is paused.');
        }
        if (now()->toDateString() > $licence->expires_on->addDays(self::LICENCE_GRACE_DAYS)->toDateString()) {
            return __('The licence ended more than :days days ago.', ['days' => self::LICENCE_GRACE_DAYS]);
        }
        if (Carbon::parse($soldAt)->toDateString() > $licence->expires_on->toDateString()) {
            return __('Billed after the licence ended.');
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function rules(string $accountId): array
    {
        return [
            'id' => ['required', 'uuid'],
            'number' => ['nullable', 'string', 'max:16'],
            'sold_at' => ['required', 'date'],
            'mode' => ['required', Rule::in(['simple', 'quick', 'expert'])],
            'customer_id' => ['nullable', 'uuid', Rule::exists('customers', 'id')->where('account_id', $accountId)],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'regex:/^[0-9+ ]{10,15}$/'],
            'bill_discount' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'notes' => ['nullable', 'string', 'max:300'],
            'grand_total' => ['nullable', 'numeric'],
            'user_id' => ['nullable', 'integer'],
            'catalogue_at' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1', 'max:'.BillingController::MAX_LINES],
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
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function validated(array $raw): array
    {
        return Validator::make($raw, self::rules($this->context->requireAccountId()))->validate();
    }

    /**
     * Keep a bill for the review page and tell the counter it can forget it. If even that fails,
     * the counter keeps the bill and tries again later.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function hold(string $id, array $raw, string $error, User $user, ?Device $counter, bool $newId = false): array
    {
        try {
            $this->keepForReview($id, $raw, $error, $user, $counter, $newId);
        } catch (Throwable $e) {
            report($e);

            return ['id' => $id, 'status' => 'error', 'error' => __('The server could not save this bill. It will be sent again.')];
        }

        return ['id' => $id, 'status' => 'held', 'error' => $error];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  bool  $newId  the bill's id is used elsewhere: keep it under a new id (accepting it saves the bill under that id)
     */
    private function keepForReview(string $id, array $raw, string $error, User $user, ?Device $counter, bool $newId = false): void
    {
        $existing = $newId ? null : SyncFailure::query()->find($id);
        if ($existing) {
            // A manager's decision is never overwritten.
            if ($existing->status === SyncFailure::OPEN) {
                $existing->update(['error' => mb_substr($error, 0, 500), 'attempts' => $existing->attempts + 1]);
            }

            return;
        }

        try {
            $this->createFailure($newId ? (string) Str::uuid7() : $id, $id, $raw, $error, $user, $counter);
        } catch (UniqueConstraintViolationException) {
            // A failure with this id exists where this store can't see it.
            $this->createFailure((string) Str::uuid7(), $id, $raw, $error, $user, $counter);
        }
    }

    /** @param array<string, mixed> $raw */
    private function createFailure(string $failureId, string $billId, array $raw, string $error, User $user, ?Device $counter): void
    {
        if ($failureId !== $billId) {
            $raw = [...$raw, 'id' => $failureId, 'original_id' => $billId];
        }

        SyncFailure::query()->create([
            'id' => $failureId,
            'store_id' => $this->context->requireCurrentStoreId(),
            'device_id' => $counter?->id,
            'user_id' => $user->id,
            'number' => is_string($raw['number'] ?? null) ? mb_substr($raw['number'], 0, 16) : null,
            'grand_total' => is_numeric($raw['grand_total'] ?? null) ? (string) $raw['grand_total'] : null,
            'payload' => $raw,
            'error' => mb_substr($error, 0, 500),
            'status' => SyncFailure::OPEN,
        ]);
    }

    private function counterFor(Request $request): ?Device
    {
        $device = $this->counters->forRequest($request);

        return $device && $device->status === 'approved' && $device->store_id === $this->context->currentStoreId()
            ? $device
            : null;
    }
}
