<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Licence;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Store;
use App\Models\SyncFailure;
use App\Models\User;
use App\Support\Counters\CounterDevices;
use App\Support\Numbering\DocumentNumber;
use App\Support\Numbering\FiscalYear;
use App\Support\Sales\SaleService;
use App\Support\Stock\InsufficientStock;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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

    public function __construct(
        private readonly TenantContext $context,
        private readonly CounterDevices $counters,
        private readonly SaleService $sales,
        private readonly DocumentNumber $numbers,
    ) {}

    public function catalogue(Request $request): JsonResponse
    {
        $store = Store::query()->findOrFail($this->context->requireCurrentStoreId());
        $counter = $this->counterFor($request);
        $licence = Licence::query()->where('store_id', $store->id)->first();
        $now = now();

        $products = SaleService::sellable($store->id)->orderBy('products.name')->get()
            ->map(fn (Product $p) => [
                ...BillingController::present($p),
                'scale_code' => $p->scale_code !== null ? (ltrim($p->scale_code, '0') ?: '0') : null,
                'is_highlighted' => $p->is_highlighted,
            ])->values();

        return response()->json([
            'version' => $now->toIso8601String(),
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'name_ta' => $store->name_ta,
                'address' => collect([$store->address, $store->city, $store->pincode])->filter()->implode(', '),
                'phone' => $store->phone,
                'gstin' => $store->gstin,
                'receipt_width' => $store->receipt_width,
                'receipt_footer' => $store->receipt_footer,
                'is_tax_invoice' => $store->gstin !== null && $store->gstin !== '',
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
            'products' => $products,
            'customers' => Customer::query()->where('is_active', true)->orderBy('name')->limit(self::MAX_CUSTOMERS)
                ->get(['id', 'code', 'name', 'phone', 'gstin', 'state_code', 'credit_limit', 'due_amount']),
            'paymentMethods' => PaymentMethod::query()->where('is_active', true)->orderBy('sort')->get(['id', 'name', 'kind']),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'name_ta']),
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

        foreach ((array) $request->input('sales') as $raw) {
            $raw = (array) $raw;
            $id = is_string($raw['id'] ?? null) ? $raw['id'] : null;
            if ($id === null || ! Str::isUuid($id)) {
                $results[] = ['id' => $id, 'status' => 'invalid', 'error' => __('This bill has no valid id.')];

                continue;
            }

            try {
                $data = $this->validated($raw);
                if (! $counter) {
                    throw ValidationException::withMessages(['sale' => __('This browser is no longer an approved counter.')]);
                }
                if ($licence && Carbon::parse($data['sold_at'])->toDateString() > $licence->expires_on->toDateString()) {
                    throw ValidationException::withMessages(['sale' => __('Billed after the licence ended.')]);
                }

                ['sale' => $sale, 'duplicate' => $duplicate] = $this->sales->createOffline($data, $user, $counter);
                $results[] = [
                    'id' => $id,
                    'status' => $duplicate ? 'duplicate' : 'synced',
                    'number' => $sale->number,
                    'printed_number' => $sale->printed_number,
                    'issues' => $sale->sync_issues ?? [],
                ];
            } catch (ValidationException|InsufficientStock $e) {
                $message = $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage();
                $this->keepForReview($id, $raw, (string) $message, $user, $counter);
                $results[] = ['id' => $id, 'status' => 'held', 'error' => $message];
            }
        }

        return response()->json(['results' => $results]);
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
            'items' => ['required', 'array', 'min:1', 'max:'.BillingController::MAX_LINES],
            'items.*.product_id' => ['required', 'uuid'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:99999'],
            'items.*.rate' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'items.*.discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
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

    /** @param array<string, mixed> $raw */
    private function keepForReview(string $id, array $raw, string $error, User $user, ?Device $counter): void
    {
        $existing = SyncFailure::query()->find($id);
        if ($existing) {
            $existing->update(['error' => mb_substr($error, 0, 500), 'attempts' => $existing->attempts + 1]);

            return;
        }

        SyncFailure::query()->create([
            'id' => $id,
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
