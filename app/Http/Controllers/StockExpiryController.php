<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\StockBatch;
use App\Models\User;
use App\Support\Money\Price;
use App\Support\Stock\BatchCorrection;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Stock > Expiry (Phase 12E): the batches on hand in this store, nearest expiry first, valued at
 * average cost; expired and soon-expiring goods; correct a batch's expiry date or MRP.
 */
class StockExpiryController extends Controller
{
    /** The windows a shop looks ahead, in days. */
    public const WINDOWS = ['30', '60', '90'];

    public function __construct(private readonly TenantContext $context) {}

    public function index(Request $request): Response
    {
        $storeId = $this->context->requireCurrentStoreId();
        $today = now()->toDateString();
        $show = (string) $request->query('show', 'all');
        $show = in_array($show, ['all', 'expired', ...self::WINDOWS], true) ? $show : 'all';
        $search = trim((string) $request->query('search', ''));

        $rows = self::onHand($storeId)
            ->when($show === 'expired', fn (Builder $q) => $q->where('stock_batches.expiry_date', '<', $today))
            ->when(in_array($show, self::WINDOWS, true), fn (Builder $q) => $q
                ->where('stock_batches.expiry_date', '>=', $today)
                ->where('stock_batches.expiry_date', '<=', Carbon::parse($today)->addDays((int) $show)->toDateString()))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->whereIn('stock_batches.product_id', Product::query()->search($search)->select('products.id'))
                ->orWhere('stock_batches.batch_no', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtoupper($search)).'%')))
            ->leftJoin('units', 'units.id', '=', 'products.unit_id')
            ->select([
                'stock_batches.id', 'stock_batches.product_id', 'stock_batches.batch_no', 'stock_batches.expiry_date', 'stock_batches.mrp', 'stock_batches.qty',
                'products.code', 'products.name', 'products.name_ta', 'units.short_name as unit', 'units.decimals',
            ])
            ->selectRaw('coalesce(ps.avg_cost, 0) as avg_cost')
            ->selectRaw('(SELECT max(c.created_at) FROM stock_batch_changes c WHERE c.batch_id = stock_batches.id) as corrected_at')
            ->orderBy('stock_batches.expiry_date')->orderBy('products.name')->orderBy('stock_batches.batch_no')
            ->paginate(50)->withQueryString()
            ->through(fn (StockBatch $b) => [
                'id' => $b->id,
                'product_id' => $b->product_id,
                'code' => $b->getAttribute('code'),
                'name' => $b->getAttribute('name'),
                'name_ta' => $b->getAttribute('name_ta'),
                'unit' => $b->getAttribute('unit'),
                'decimals' => (int) ($b->getAttribute('decimals') ?? 0),
                'batch_no' => $b->batch_no,
                'expiry_date' => $b->expiry_date?->toDateString(),
                'days_left' => $b->expiry_date === null ? null : (int) Carbon::parse($today)->diffInDays($b->expiry_date, false),
                'mrp' => $b->mrp,
                'qty' => $b->qty,
                'value' => bcmul($b->qty, StockLedger::dec((string) $b->getAttribute('avg_cost'), 4), 2),
                'corrected_at' => $b->getAttribute('corrected_at') === null ? null : Carbon::parse((string) $b->getAttribute('corrected_at'))->toIso8601String(),
            ]);

        return Inertia::render('stock/Expiry', [
            'rows' => $rows,
            'filters' => ['show' => $show, 'search' => $search],
            'summary' => self::summary($storeId, $today),
        ]);
    }

    public function update(Request $request, StockBatch $batch, BatchCorrection $correction): RedirectResponse
    {
        abort_unless($batch->store_id === $this->context->requireCurrentStoreId(), 404);
        $data = $request->validate([
            'expiry_date' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'mrp' => ['nullable', 'numeric', 'gt:0', 'max:9999999999'],
        ]);
        /** @var User $user */
        $user = $request->user();

        $changed = $correction->correct($batch, $data['expiry_date'], isset($data['mrp']) ? Price::of((string) $data['mrp']) : null, $user->id);
        Inertia::flash('toast', ['type' => 'success', 'message' => $changed > 0
            ? __('Batch :batch corrected.', ['batch' => $batch->batch_no])
            : __('Nothing to change.')]);

        return back();
    }

    /**
     * Expired, and expiring within 30 and 90 days: how many batches and their value at average cost.
     * Also used by the dashboard.
     *
     * @return array{expired: array{count: int, value: numeric-string}, within30: array{count: int, value: numeric-string}, within90: array{count: int, value: numeric-string}}
     */
    public static function summary(string $storeId, string $today): array
    {
        $in30 = Carbon::parse($today)->addDays(30)->toDateString();
        $in90 = Carbon::parse($today)->addDays(90)->toDateString();
        $value = 'stock_batches.qty * coalesce(ps.avg_cost, 0)';

        $row = self::onHand($storeId)->toBase()
            ->selectRaw('count(*) filter (where stock_batches.expiry_date < ?) as expired_count', [$today])
            ->selectRaw("coalesce(sum({$value}) filter (where stock_batches.expiry_date < ?), 0) as expired_value", [$today])
            ->selectRaw('count(*) filter (where stock_batches.expiry_date >= ? and stock_batches.expiry_date <= ?) as within30_count', [$today, $in30])
            ->selectRaw("coalesce(sum({$value}) filter (where stock_batches.expiry_date >= ? and stock_batches.expiry_date <= ?), 0) as within30_value", [$today, $in30])
            ->selectRaw('count(*) filter (where stock_batches.expiry_date >= ? and stock_batches.expiry_date <= ?) as within90_count', [$today, $in90])
            ->selectRaw("coalesce(sum({$value}) filter (where stock_batches.expiry_date >= ? and stock_batches.expiry_date <= ?), 0) as within90_value", [$today, $in90])
            ->first();

        $pick = fn (string $key): array => [
            'count' => (int) ($row->{$key.'_count'} ?? 0),
            'value' => StockLedger::dec(number_format((float) ($row->{$key.'_value'} ?? 0), 2, '.', ''), 2),
        ];

        return ['expired' => $pick('expired'), 'within30' => $pick('within30'), 'within90' => $pick('within90')];
    }

    /** @return Builder<StockBatch> named batches with stock in this store */
    private static function onHand(string $storeId): Builder
    {
        return StockBatch::query()
            ->join('products', 'products.id', '=', 'stock_batches.product_id')
            ->leftJoin('product_stocks as ps', fn ($j) => $j->on('ps.product_id', '=', 'stock_batches.product_id')->on('ps.store_id', '=', 'stock_batches.store_id'))
            ->where('stock_batches.store_id', $storeId)
            ->whereNotNull('stock_batches.batch_no')
            ->where('stock_batches.qty', '>', 0);
    }
}
