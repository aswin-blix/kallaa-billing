<?php

namespace App\Http\Controllers;

use App\Models\StockTransfer;
use App\Models\StockTransferBatch;
use App\Models\StockTransferItem;
use App\Models\Store;
use App\Support\Stock\StockTransferService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Stock transfers sent from, or coming to, the current store. */
class StockTransferController extends Controller
{
    public const MAX_LINES = 200;

    public function __construct(
        private readonly TenantContext $context,
        private readonly StockTransferService $service,
    ) {}

    public function index(Request $request): Response
    {
        $storeId = $this->context->requireCurrentStoreId();
        $direction = in_array($request->query('direction'), ['in', 'out'], true) ? $request->query('direction') : 'all';
        $status = in_array($request->query('status'), [StockTransfer::IN_TRANSIT, StockTransfer::RECEIVED, StockTransfer::CANCELLED], true) ? $request->query('status') : null;

        $query = StockTransfer::query()
            ->where(fn (Builder $q) => match ($direction) {
                'in' => $q->where('to_store_id', $storeId),
                'out' => $q->where('store_id', $storeId),
                default => $q->where('store_id', $storeId)->orWhere('to_store_id', $storeId),
            })
            ->when($status, fn (Builder $q, string $s) => $q->where('status', $s))
            ->with(['fromStore:id,name', 'toStore:id,name', 'sentBy:id,name'])
            // Transfers waiting for this store come first.
            ->orderByRaw("CASE WHEN status = 'in_transit' AND to_store_id = ? THEN 0 ELSE 1 END", [$storeId])
            ->latest('sent_on')
            ->latest('created_at');

        return Inertia::render('transfers/Index', [
            'transfers' => $query->paginate(40)->withQueryString()->through(fn (StockTransfer $t) => [
                ...$this->summary($t, $storeId),
                'by' => $t->sentBy?->name,
            ]),
            'filters' => ['direction' => $direction, 'status' => $status],
            'waiting' => StockTransfer::query()->where('to_store_id', $storeId)->where('status', StockTransfer::IN_TRANSIT)->count(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('transfers/Form', [
            'stores' => $this->destinations()->get(['id', 'name', 'city']),
            'maxLines' => self::MAX_LINES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $accountId = $this->context->requireAccountId();

        $data = $request->validate([
            'to_store_id' => ['required', 'uuid', Rule::in($this->destinations()->pluck('id')->all())],
            'sent_on' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:300'],
            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*.product_id' => ['required', 'uuid', 'distinct', Rule::exists('products', 'id')->where('account_id', $accountId)],
            'lines.*.qty' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:9999999'],
        ], [
            'to_store_id.in' => __('Pick another store of your business.'),
            'lines.required' => __('Add at least one product.'),
            'lines.*.product_id.distinct' => __('This product is already in the list.'),
        ]);

        $transfer = $this->service->send($data['to_store_id'], $data['sent_on'], array_values($data['lines']), $data['notes'] ?? null, $request->user()?->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Transfer :number sent.', ['number' => $transfer->number])]);

        return redirect()->route('transfers.show', $transfer);
    }

    public function show(StockTransfer $transfer): Response
    {
        $storeId = $this->context->requireCurrentStoreId();
        $transfer->load(['fromStore:id,name', 'toStore:id,name', 'sentBy:id,name', 'receivedBy:id,name', 'items.product:id,code,name,unit_id', 'items.product.unit:id,short_name,decimals', 'items.batches']);

        return Inertia::render('transfers/Show', [
            'transfer' => [
                ...$this->summary($transfer, $storeId),
                'notes' => $transfer->notes,
                'sent_by' => $transfer->sentBy?->name,
                'received_by' => $transfer->receivedBy?->name,
                'received_at' => $transfer->received_at?->toIso8601String(),
                'cancelled_at' => $transfer->cancelled_at?->toIso8601String(),
                'items' => $transfer->items->map(fn (StockTransferItem $i) => [
                    'id' => $i->id,
                    'product' => $i->product?->only(['id', 'code', 'name']),
                    'unit' => $i->product?->unit?->short_name,
                    'decimals' => (int) ($i->product?->unit?->getAttribute('decimals') ?? 0),
                    'qty' => $i->qty,
                    'unit_cost' => $i->unit_cost,
                    'value' => $i->value,
                    // The batches it was sent from, first expiry first (Phase 12E); stock with no batch is left out.
                    'batches' => $i->batches->whereNotNull('batch_no')->sortBy(fn (StockTransferBatch $b) => [$b->expiry_date?->toDateString() ?? '9999', $b->batch_no])
                        ->map(fn (StockTransferBatch $b) => ['batch_no' => (string) $b->batch_no, 'expiry_date' => $b->expiry_date?->toDateString(), 'qty' => $b->qty])->values(),
                ]),
            ],
            'can' => [
                'receive' => $transfer->status === StockTransfer::IN_TRANSIT && $transfer->to_store_id === $storeId,
                'cancel' => $transfer->status === StockTransfer::IN_TRANSIT && $transfer->store_id === $storeId,
            ],
        ]);
    }

    public function receive(Request $request, StockTransfer $transfer): RedirectResponse
    {
        $this->service->receive($transfer, $request->user()?->id);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Transfer :number received. Stock added.', ['number' => $transfer->number])]);

        return back();
    }

    public function cancel(Request $request, StockTransfer $transfer): RedirectResponse
    {
        $this->service->cancel($transfer, $request->user()?->id);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Transfer :number cancelled. Stock is back.', ['number' => $transfer->number])]);

        return back();
    }

    /** @return Builder<Store> Other active stores of the account. */
    private function destinations(): Builder
    {
        return Store::query()
            ->where('id', '!=', $this->context->requireCurrentStoreId())
            ->where('is_active', true)
            ->orderBy('name');
    }

    /** @return array<string, mixed> */
    private function summary(StockTransfer $t, string $storeId): array
    {
        return [
            'id' => $t->id,
            'number' => $t->number,
            'status' => $t->status,
            'direction' => $t->store_id === $storeId ? 'out' : 'in',
            'sent_on' => $t->sent_on->toDateString(),
            'from' => $t->fromStore?->name,
            'to' => $t->toStore?->name,
            'item_count' => $t->item_count,
            'value' => $t->value,
        ];
    }
}
