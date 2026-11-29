<?php

namespace App\Http\Controllers;

use App\Models\DayClosing;
use App\Support\Cash\DayCash;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Day closing: count the drawer, compare with the cash Kallaa expects, record what was taken out
 * and the float left for tomorrow. Closed days lock expenses. Only the latest closing can be reopened.
 */
class DayClosingController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly DayCash $cash,
    ) {}

    public function index(Request $request): Response
    {
        $storeId = $this->context->requireCurrentStoreId();
        $latest = DayClosing::query()->where('store_id', $storeId)->latest('closing_date')->first();

        $date = $this->date($request->query('date')) ?? now()->toDateString();
        $closed = DayClosing::query()->where('store_id', $storeId)->whereDate('closing_date', $date)->first();
        $tooEarly = $latest !== null && $date < $latest->closing_date->toDateString();

        $closings = DayClosing::query()
            ->where('store_id', $storeId)
            ->with('closedBy:id,name')
            ->latest('closing_date')
            ->paginate(31)
            ->withQueryString()
            ->through(fn (DayClosing $c) => [
                ...$this->present($c),
                'changed' => $this->changed($c),
                'can_reopen' => $latest?->id === $c->id,
            ]);

        return Inertia::render('day-closing/Index', [
            'date' => $date,
            'today' => now()->toDateString(),
            'preview' => $closed || $tooEarly ? null : $this->cash->figures($date),
            'closedId' => $closed?->id,
            'tooEarly' => $tooEarly,
            'latestDate' => $latest?->closing_date->toDateString(),
            'closings' => $closings,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $storeId = $this->context->requireCurrentStoreId();

        $data = $request->validate([
            'closing_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'counted_cash' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'handed_over' => ['nullable', 'numeric', 'min:0', 'lte:counted_cash'],
            'notes' => ['nullable', 'string', 'max:300'],
        ], [
            'handed_over.lte' => __('You cannot take out more than you counted.'),
        ]);

        $date = $data['closing_date'];
        $latest = DayClosing::query()->where('store_id', $storeId)->max('closing_date');
        if ($latest !== null && substr((string) $latest, 0, 10) >= $date) {
            throw ValidationException::withMessages(['closing_date' => __('Days are closed in order. The last closed day is :date.', ['date' => substr((string) $latest, 0, 10)])]);
        }

        $figures = $this->cash->figures($date);
        $counted = StockLedger::dec($data['counted_cash'], 2);
        $handed = StockLedger::dec($data['handed_over'] ?? null, 2);

        $closing = DayClosing::query()->create([
            ...$figures,
            'closing_date' => $date,
            'counted_cash' => $counted,
            'difference' => bcsub($counted, $figures['expected_cash'], 2),
            'handed_over' => $handed,
            'closing_float' => bcsub($counted, $handed, 2),
            'notes' => $data['notes'] ?? null,
            'closed_by' => $request->user()?->id,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Day closed. :float left in the drawer for tomorrow.', ['float' => '₹'.number_format((float) $closing->closing_float, 2)])]);

        return redirect()->route('day-closing.show', $closing);
    }

    public function show(DayClosing $closing): Response
    {
        $closing->load('closedBy:id,name');
        $live = $this->cash->figures($closing->closing_date->toDateString());
        $latest = DayClosing::query()->where('store_id', $closing->store_id)->latest('closing_date')->value('id');

        return Inertia::render('day-closing/Show', [
            'closing' => [...$this->present($closing), 'summary' => $closing->summary, 'notes' => $closing->notes],
            'live' => $this->changed($closing, $live) ? $live : null,
            'canReopen' => $latest === $closing->id,
        ]);
    }

    public function destroy(DayClosing $closing): RedirectResponse
    {
        $latest = DayClosing::query()->where('store_id', $closing->store_id)->latest('closing_date')->value('id');
        if ($latest !== $closing->id) {
            throw ValidationException::withMessages(['closing' => __('Only the last closed day can be reopened.')]);
        }

        $date = $closing->closing_date->toDateString();
        $closing->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Day reopened. Close it again when ready.')]);

        return redirect()->route('day-closing.index', ['date' => $date]);
    }

    /** @return array<string, mixed> */
    private function present(DayClosing $c): array
    {
        return [
            'id' => $c->id,
            'closing_date' => $c->closing_date->toDateString(),
            ...$c->only(['opening_cash', 'cash_sales', 'cash_received', 'cash_refunds', 'cash_expenses', 'cash_supplier_payments', 'expected_cash', 'counted_cash', 'difference', 'handed_over', 'closing_float']),
            'by' => $c->closedBy?->name,
            'closed_at' => $c->created_at->toIso8601String(),
        ];
    }

    /**
     * Something moved cash for that day after it was closed (a late cancel, a back-dated payment).
     *
     * @param  array<string, mixed>|null  $live
     */
    private function changed(DayClosing $c, ?array $live = null): bool
    {
        $live ??= $this->cash->figures($c->closing_date->toDateString());

        return bccomp(StockLedger::dec($live['expected_cash'], 2), StockLedger::dec($c->expected_cash, 2), 2) !== 0;
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && $value <= now()->toDateString() ? $value : null;
    }
}
