<?php

namespace App\Http\Controllers;

use App\Models\Einvoice;
use App\Models\Store;
use App\Support\Einvoice\EinvoiceService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** E-invoices of the current store: what is registered, what is waiting or failed, and sending them. */
class EinvoiceController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly EinvoiceService $einvoices,
    ) {}

    public function index(Request $request): Response
    {
        $storeId = $this->context->requireCurrentStoreId();
        $store = Store::query()->findOrFail($storeId);
        $status = $request->query('status');
        $status = in_array($status, ['waiting', Einvoice::GENERATED, Einvoice::CANCELLED], true) ? $status : 'waiting';

        $query = Einvoice::query()->where('store_id', $storeId)->with('sale:id,number,customer_name,customer_gstin,grand_total');
        $status === 'waiting'
            ? $query->whereIn('status', [Einvoice::PENDING, Einvoice::FAILED])->orderBy('doc_date')->orderBy('created_at')
            : $query->where('status', $status)->orderByDesc('doc_date')->orderByDesc('created_at');

        $counts = Einvoice::query()->where('store_id', $storeId)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $provider = $this->einvoices->provider();

        return Inertia::render('einvoices/Index', [
            'enabled' => $store->einvoice_enabled,
            'live' => $provider->isLive(),
            'status' => $status,
            'counts' => [
                'waiting' => (int) ($counts[Einvoice::PENDING] ?? 0) + (int) ($counts[Einvoice::FAILED] ?? 0),
                'generated' => (int) ($counts[Einvoice::GENERATED] ?? 0),
                'cancelled' => (int) ($counts[Einvoice::CANCELLED] ?? 0),
            ],
            'rows' => $query->limit(300)->get()->map(fn (Einvoice $e) => [
                'id' => $e->id,
                'sale_id' => $e->sale_id,
                'doc_type' => $e->doc_type,
                'doc_number' => $e->doc_number,
                'doc_date' => $e->doc_date->toDateString(),
                'status' => $e->status,
                'customer' => $e->sale?->customer_name,
                'gstin' => $e->sale?->customer_gstin,
                'total' => $e->sale?->grand_total,
                'irn' => $e->irn,
                'ack_no' => $e->ack_no,
                'error' => $e->error,
                'attempts' => $e->attempts,
                'practice' => $e->provider === 'practice',
            ])->values(),
        ]);
    }

    public function send(Request $request, string $einvoice): RedirectResponse
    {
        $row = Einvoice::query()->where('store_id', $this->context->requireCurrentStoreId())->whereKey($einvoice)->firstOrFail();
        $row = $this->einvoices->send($row);

        Inertia::flash('toast', $row->status === Einvoice::GENERATED
            ? ['type' => 'success', 'message' => __(':number registered. IRN saved.', ['number' => $row->doc_number])]
            : ['type' => 'error', 'message' => __(':number not registered: :error', ['number' => $row->doc_number, 'error' => (string) $row->error])]);

        return back();
    }

    public function sendWaiting(): RedirectResponse
    {
        $storeId = $this->context->requireCurrentStoreId();
        $sent = $this->einvoices->sendWaiting([$storeId]);
        $left = Einvoice::query()->where('store_id', $storeId)->whereIn('status', [Einvoice::PENDING, Einvoice::FAILED])->count();

        Inertia::flash('toast', ['type' => $left > 0 ? 'error' : 'success', 'message' => __(':sent registered, :left still waiting.', ['sent' => $sent, 'left' => $left])]);

        return back();
    }
}
