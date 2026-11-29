<?php

namespace App\Http\Controllers;

use App\Models\Store;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** The current store's bill settings: UPI ID, receipt paper and footer, weighing-scale labels. */
class BillSettingsController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function edit(): Response
    {
        $store = $this->store();

        return Inertia::render('store/BillSettings', [
            'settings' => $store->only(['name', 'gstin', 'upi_id', 'receipt_width', 'receipt_footer', 'scale_prefix', 'scale_item_digits', 'scale_value']),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'upi_id' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9.\-_]{2,}@[A-Za-z0-9.\-]{2,}$/'],
            'receipt_width' => ['required', Rule::in([58, 80])],
            'receipt_footer' => ['nullable', 'string', 'max:200'],
            'scale_prefix' => ['required', 'regex:/^[0-9]{1,2}$/'],
            'scale_item_digits' => ['required', 'integer', 'between:4,6'],
            'scale_value' => ['required', Rule::in(['weight', 'price'])],
        ], [
            'upi_id.regex' => __('A UPI ID looks like shopname@okaxis.'),
        ]);

        $this->store()->update($data);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Bill settings saved.')]);

        return back();
    }

    private function store(): Store
    {
        return Store::query()->findOrFail($this->context->requireCurrentStoreId());
    }
}
