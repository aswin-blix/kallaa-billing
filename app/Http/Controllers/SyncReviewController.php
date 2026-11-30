<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\Sale;
use App\Models\SyncFailure;
use App\Models\User;
use App\Support\Sales\SaleService;
use App\Support\Stock\InsufficientStock;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Offline bills that need a manager: bills the server held back (accept or discard) and bills
 * saved with something to check (stock below zero, price changed, renumbered...).
 */
class SyncReviewController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly SaleService $sales,
    ) {}

    /** Bills shown per list, oldest first; dealing with them brings up the next ones. */
    public const LIST_LIMIT = 100;

    public function index(): Response
    {
        $storeId = $this->context->requireCurrentStoreId();

        $open = SyncFailure::query()->where('store_id', $storeId)->where('status', SyncFailure::OPEN);
        $failures = (clone $open)
            ->with('user:id,name')
            ->orderBy('created_at')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (SyncFailure $f) => [
                'id' => $f->id,
                'number' => $f->number,
                'grand_total' => $f->grand_total,
                'error' => $f->error,
                'attempts' => $f->attempts,
                'by' => $f->user?->name,
                'sold_at' => is_string($f->payload['sold_at'] ?? null) ? $f->payload['sold_at'] : null,
                'items' => count((array) ($f->payload['items'] ?? [])),
                'created_at' => $f->created_at->toIso8601String(),
            ]);

        $unchecked = Sale::query()->where('store_id', $storeId)->whereNotNull('sync_issues')->whereNull('reviewed_at');
        $flagged = (clone $unchecked)
            ->with('createdBy:id,name')
            ->orderBy('sold_at')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (Sale $s) => [
                'id' => $s->id,
                'number' => $s->number,
                'printed_number' => $s->printed_number,
                'sold_at' => $s->sold_at->toIso8601String(),
                'grand_total' => $s->grand_total,
                'status' => $s->status,
                'by' => $s->createdBy?->name,
                'issues' => $s->sync_issues ?? [],
            ]);

        return Inertia::render('billing/Review', [
            'failures' => $failures,
            'failuresTotal' => $failures->count() < self::LIST_LIMIT ? $failures->count() : $open->count(),
            'flagged' => $flagged,
            'flaggedTotal' => $flagged->count() < self::LIST_LIMIT ? $flagged->count() : $unchecked->count(),
        ]);
    }

    /** Save a held bill as it was made (the manager vouches for the prices). */
    public function accept(Request $request, SyncFailure $failure): RedirectResponse
    {
        $this->ensureOpen($failure);
        /** @var User $manager */
        $manager = $request->user();

        $counter = $failure->device_id ? Device::query()->find($failure->device_id) : null;
        if (! $counter) {
            throw ValidationException::withMessages(['failure' => __('The counter that made this bill is unknown, so it can\'t be numbered. Discard it and enter it again.')]);
        }

        try {
            $sale = DB::transaction(function () use ($failure, $manager, $counter): Sale {
                $data = validator((array) $failure->payload, OfflineBillingController::rules($this->context->requireAccountId()))->validate();
                ['sale' => $sale] = $this->sales->createOffline($data, $manager, $counter, trusted: true, createdBy: $failure->user_id);

                $sale->forceFill([
                    'sync_issues' => [...($sale->sync_issues ?? []), ['code' => 'accepted', 'message' => __('Held back (":error") and accepted by :name.', ['error' => $failure->error, 'name' => $manager->name])]],
                    'reviewed_at' => now(),
                    'reviewed_by' => $manager->id,
                ])->save();
                $failure->update(['status' => SyncFailure::ACCEPTED, 'resolved_by' => $manager->id, 'resolved_at' => now()]);

                return $sale;
            });
        } catch (InsufficientStock $e) {
            throw ValidationException::withMessages(['failure' => $e->getMessage()]);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['failure' => (string) collect($e->errors())->flatten()->first()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Bill :number saved.', ['number' => $sale->number])]);

        return back();
    }

    public function discard(Request $request, SyncFailure $failure): RedirectResponse
    {
        $this->ensureOpen($failure);
        $data = $request->validate(['note' => ['required', 'string', 'max:200']], ['note.required' => __('Say why, for the record.')]);

        $failure->update([
            'status' => SyncFailure::DISCARDED,
            'resolved_by' => $request->user()?->id,
            'resolved_at' => now(),
            'resolution_note' => $data['note'],
        ]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Bill discarded.')]);

        return back();
    }

    public function checked(Request $request, Sale $sale): RedirectResponse
    {
        if ($sale->sync_issues !== null && $sale->reviewed_at === null) {
            $sale->forceFill(['reviewed_at' => now(), 'reviewed_by' => $request->user()?->id])->save();
        }

        return back();
    }

    private function ensureOpen(SyncFailure $failure): void
    {
        if ($failure->status !== SyncFailure::OPEN) {
            throw ValidationException::withMessages(['failure' => __('This bill was already dealt with.')]);
        }
    }
}
