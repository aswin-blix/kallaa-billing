<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Licence;
use App\Support\Auth\StoreLogin;
use App\Support\Counters\CounterDevices;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class StoreLoginController extends Controller
{
    public function __construct(
        private readonly StoreLogin $logins,
        private readonly CounterDevices $counters,
        private readonly TenantContext $context,
    ) {}

    /** Manager / staff login: store code + username + password. */
    public function staff(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'store_code' => ['required', 'string', 'max:12'],
            'username' => ['required', 'string', 'max:40'],
            'password' => ['required', 'string'],
        ]);

        $this->logins->staff($request, $data['store_code'], $data['username'], $data['password']);

        return redirect()->intended(route('dashboard'));
    }

    /** Counter login: 4-character passcode on an approved counter. */
    public function passcode(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'passcode' => ['required', 'string', 'size:4'],
        ]);

        $device = $this->counters->forRequest($request);

        if (! $device || $device->status !== 'approved') {
            throw ValidationException::withMessages(['passcode' => __('This browser is not an approved counter yet. Ask your manager to approve it.')]);
        }

        $licence = $this->context->runAsSystem(fn () => Licence::query()->where('store_id', $device->store_id)->first());

        if (! $device->store?->is_active || ! $licence || ! $licence->isUsable()) {
            throw ValidationException::withMessages(['passcode' => __('This store\'s licence is not active. Ask the owner to renew it.')]);
        }

        $this->logins->passcode($request, $device, $data['passcode']);

        return redirect()->intended(route('dashboard'));
    }

    /** An unregistered browser asks to become a counter of a store. */
    public function requestCounter(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'store_code' => ['required', 'string', 'max:12'],
            'counter_name' => ['required', 'string', 'max:60'],
        ]);

        $this->counters->request($request, $data['store_code'], trim($data['counter_name']));

        return back()->with('status', 'counter-requested');
    }
}
