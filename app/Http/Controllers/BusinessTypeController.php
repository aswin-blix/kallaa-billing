<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Support\Business\BusinessType;
use App\Support\Catalogue\AccountDefaults;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** "What kind of business is this?" — the owner's answer for the whole account. */
class BusinessTypeController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function edit(): Response
    {
        $account = $this->account();

        return Inertia::render('store/BusinessType', [
            'current' => $account->business_type,
            'options' => BusinessType::options(),
        ]);
    }

    public function update(Request $request, AccountDefaults $defaults): RedirectResponse
    {
        $data = $request->validate([
            'business_type' => ['required', Rule::in(BusinessType::keys())],
        ], [
            'business_type.required' => __('Choose the kind of business.'),
        ]);

        BusinessType::apply($this->account(), $data['business_type'], $defaults);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved. Kallaa now shows what a :type needs.', [
            'type' => mb_strtolower((string) __(BusinessType::TYPES[$data['business_type']]['label'])),
        ])]);

        return back();
    }

    private function account(): Account
    {
        return Account::query()->findOrFail($this->context->requireAccountId());
    }
}
