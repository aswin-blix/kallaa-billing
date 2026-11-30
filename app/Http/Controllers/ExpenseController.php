<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Support\BusinessTime;
use App\Support\Cash\ClosedDays;
use App\Support\Numbering\DocumentNumber;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Store expenses: list, add, cancel. Numbers SK10/2627/E0001. */
class ExpenseController extends Controller
{
    public const MARK = 'E';

    public function __construct(
        private readonly TenantContext $context,
        private readonly DocumentNumber $numbers,
        private readonly ClosedDays $closedDays,
    ) {}

    public function index(Request $request): Response
    {
        $storeId = $this->context->requireCurrentStoreId();
        $from = $this->date($request->query('from')) ?? now()->startOfMonth()->toDateString();
        $to = $this->date($request->query('to')) ?? now()->toDateString();
        $category = is_string($request->query('category')) ? $request->query('category') : null;

        $base = Expense::query()
            ->where('store_id', $storeId)
            ->whereBetween('spent_on', [$from, $to])
            ->when($category, fn ($q) => $q->where('expense_category_id', $category));

        $byCategory = (clone $base)
            ->whereNull('cancelled_at')
            ->join('expense_categories as ec', 'ec.id', '=', 'expenses.expense_category_id')
            ->groupBy('ec.name')
            ->orderByRaw('sum(expenses.amount) desc')
            ->get([DB::raw('ec.name as name'), DB::raw('sum(expenses.amount) as total')])
            ->map(fn ($row) => ['name' => (string) $row->getAttribute('name'), 'total' => (string) $row->getAttribute('total')]);

        return Inertia::render('expenses/Index', [
            'expenses' => (clone $base)
                ->with(['category:id,name', 'paymentMethod:id,name', 'createdBy:id,name'])
                ->latest('spent_on')
                ->latest('created_at')
                ->paginate(40)
                ->withQueryString()
                ->through(fn (Expense $e) => [
                    'id' => $e->id,
                    'number' => $e->number,
                    'spent_on' => $e->spent_on->toDateString(),
                    'category' => $e->category?->name,
                    'amount' => $e->amount,
                    'method' => $e->paymentMethod?->name,
                    'paid_to' => $e->paid_to,
                    'reference' => $e->reference,
                    'notes' => $e->notes,
                    'by' => $e->createdBy?->name,
                    'cancelled' => $e->cancelled_at !== null,
                ]),
            'filters' => ['from' => $from, 'to' => $to, 'category' => $category],
            'total' => (string) ((clone $base)->whereNull('cancelled_at')->sum('amount')),
            'byCategory' => $byCategory,
            'categories' => ExpenseCategory::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'paymentMethods' => PaymentMethod::query()->where('is_active', true)->orderBy('sort')->get(['id', 'name', 'kind']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $accountId = $this->context->requireAccountId();
        $data = $request->validate([
            'expense_category_id' => ['required', 'uuid', Rule::exists('expense_categories', 'id')->where('account_id', $accountId)],
            'payment_method_id' => ['required', 'uuid', Rule::exists('payment_methods', 'id')->where('account_id', $accountId)->where('is_active', true)],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'spent_on' => ['required', 'date', 'before_or_equal:today'],
            'paid_to' => ['nullable', 'string', 'max:120'],
            'reference' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:300'],
        ], ['payment_method_id.exists' => __('That payment method is switched off. Choose another.')]);

        $this->closedDays->guard($data['spent_on'], 'spent_on');

        $expense = DB::transaction(fn () => Expense::query()->create([
            ...$data,
            // Numbered in the financial year of the day the money was spent, not the day it was typed in.
            'number' => $this->numbers->next('expense', '0', Carbon::parse($data['spent_on'], BusinessTime::ZONE), self::MARK),
            'created_by' => $request->user()?->id,
        ]));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Expense :number saved.', ['number' => $expense->number])]);

        return back();
    }

    public function cancel(Request $request, Expense $expense): RedirectResponse
    {
        if ($expense->cancelled_at !== null) {
            throw ValidationException::withMessages(['expense' => __('This expense is already cancelled.')]);
        }
        $this->closedDays->guard($expense->spent_on, 'expense');

        $expense->forceFill(['cancelled_at' => now(), 'cancelled_by' => $request->user()?->id])->save();
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Expense :number cancelled.', ['number' => $expense->number])]);

        return back();
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }
}
