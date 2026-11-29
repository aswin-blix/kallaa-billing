<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetTenantContext;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Store switching and language choice for the logged-in user. */
class WorkspaceController extends Controller
{
    public function switchStore(Request $request, TenantContext $context, string $store): RedirectResponse
    {
        abort_unless(in_array($store, $context->storeIds(), true), 404);

        $request->session()->put(SetTenantContext::SESSION_STORE, $store);

        return back();
    }

    public function setLocale(Request $request): RedirectResponse
    {
        $data = $request->validate(['locale' => ['required', Rule::in(['en', 'ta'])]]);

        $request->user()?->update(['locale' => $data['locale']]);
        $request->session()->put('locale', $data['locale']);

        return back();
    }
}
