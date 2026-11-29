<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Receipt;
use App\Models\Sale;
use App\Support\Sales\ReceiptService;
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

        $dues = Sale::query()
            ->where('store_id', $storeId)
            ->where('status', Sale::COMPLETED)
            ->whereNotNull('customer_id')
            ->whereColumn('paid_amount', '<', 'grand_total')
            ->groupBy('customer_id')
            ->select('customer_id')
            ->selectRaw('sum(grand_total - paid_amount) as due')
            ->selectRaw('count(*) as bills')
            ->selectRaw('min(sale_date) as oldest')
            ->get();

        $customers = Customer::query()->whereIn('id', $dues->pluck('customer_id'))->get(['id', 'code', 'name', 'phone'])->keyBy('id');

        return Inertia::render('receipts/Index', [
            'dues' => $dues->map(fn (Sale $row) => [
                'customer' => $customers->get((string) $row->customer_id)?->only(['id', 'code', 'name', 'phone']),
                'due' => (string) $row->getAttribute('due'),
                'bills' => (int) $row->getAttribute('bills'),
                'oldest' => (string) $row->getAttribute('oldest'),
            ])->filter(fn (array $r) => $r['customer'] !== null)->sortByDesc(fn (array $r) => (float) $r['due'])->values(),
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
                    'by' => $r->createdBy?->name,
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
            'payment_method_id' => ['required', 'uuid', Rule::exists('payment_methods', 'id')->where('account_id', $accountId)],
            'received_on' => ['required', 'date', 'before_or_equal:today'],
            'reference' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        $receipt = $this->receipts->receive($data, $request->user()?->id);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Receipt :number saved.', ['number' => $receipt->number])]);

        return redirect()->route('receipts.index');
    }
}
