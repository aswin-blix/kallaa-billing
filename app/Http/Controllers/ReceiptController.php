<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Receipt;
use App\Models\Sale;
use App\Support\Sales\ReceiptService;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** "Receive": customers paying off their credit bills, and the list of receipts. */
class ReceiptController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ReceiptService $receipts,
    ) {}

    public function index(Request $request): Response
    {
        $storeId = $this->context->requireCurrentStoreId();

        $bills = Sale::query()
            ->where('store_id', $storeId)
            ->where('status', Sale::COMPLETED)
            ->whereNotNull('customer_id')
            ->whereColumn('paid_amount', '<', 'grand_total')->whereRaw('grand_total - paid_amount - returned_amount > 0')
            ->groupBy('customer_id')
            ->select('customer_id')
            ->selectRaw('sum(grand_total - paid_amount - returned_amount) as due')
            ->selectRaw('count(*) as bills')
            ->selectRaw('min(sale_date) as oldest')
            ->get();

        // Customers who owe on this store's bills, or still owe an opening due (any store can collect it).
        $customers = Customer::query()
            ->where(fn ($q) => $q->whereIn('id', $bills->pluck('customer_id'))->orWhere('opening_due', '>', 0))
            ->get(['id', 'code', 'name', 'phone', 'opening_due'])->keyBy('id');
        $billsBy = $bills->keyBy(fn (Sale $row) => (string) $row->customer_id);

        $dues = $customers->map(function (Customer $c) use ($billsBy) {
            $row = $billsBy->get($c->id);
            $billsDue = StockLedger::dec((string) ($row?->getAttribute('due') ?? '0'), 2);

            return [
                'customer' => $c->only(['id', 'code', 'name', 'phone']),
                'due' => bcadd($billsDue, StockLedger::dec($c->opening_due, 2), 2),
                'opening_due' => StockLedger::dec($c->opening_due, 2),
                'bills' => (int) ($row?->getAttribute('bills') ?? 0),
                'oldest' => $row ? (string) $row->getAttribute('oldest') : null,
            ];
        })->sortByDesc(fn (array $r) => (float) $r['due'])->values();

        return Inertia::render('receipts/Index', [
            'dues' => $dues,
            'canCancel' => (bool) $request->user()?->can('billing.cancel'),
            'receipts' => Receipt::query()
                ->where('store_id', $storeId)
                ->with(['customer:id,name,code', 'paymentMethod:id,name', 'createdBy:id,name'])
                ->withCount('allocations')
                ->latest('created_at')
                ->paginate(30)
                ->through(fn (Receipt $r) => [
                    'id' => $r->id,
                    'number' => $r->number,
                    'received_on' => $r->received_on->toDateString(),
                    'customer' => $r->customer?->name,
                    'amount' => $r->amount,
                    'method' => $r->paymentMethod?->name,
                    'reference' => $r->reference,
                    'bills' => $r->allocations_count,
                    'opening_paid' => $r->opening_paid,
                    'by' => $r->createdBy?->name,
                    'cancelled' => $r->cancelled_at !== null,
                    'cancel_reason' => $r->cancel_reason,
                ]),
            'paymentMethods' => PaymentMethod::query()->where('is_active', true)->orderBy('sort')->get(['id', 'name', 'kind']),
            'selected' => is_string($request->query('customer')) ? $request->query('customer') : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $accountId = $this->context->requireAccountId();
        $data = $request->validate([
            'customer_id' => ['required', 'uuid', Rule::exists('customers', 'id')->where('account_id', $accountId)],
            'amount' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'payment_method_id' => ['required', 'uuid', Rule::exists('payment_methods', 'id')->where('account_id', $accountId)->where('is_active', true)],
            'received_on' => ['required', 'date', 'before_or_equal:today'],
            'reference' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:300'],
        ], ['payment_method_id.exists' => __('That payment method is switched off. Choose another.')]);

        $receipt = $this->receipts->receive($data, $request->user()?->id);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Receipt :number saved.', ['number' => $receipt->number])]);

        return redirect()->route('receipts.index');
    }

    public function cancel(Request $request, Receipt $receipt): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $this->receipts->cancel($receipt, $request->user()?->id, $data['reason'] ?? null);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Receipt :number cancelled. The customer owes that amount again.', ['number' => $receipt->number])]);

        return back();
    }
}
