<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/** Choosing your own password after Kallaa support set one for you. */
class OwnPasswordController extends Controller
{
    public function edit(Request $request): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($user->password_reset_by_admin_at === null) {
            return redirect()->route('dashboard');
        }

        return Inertia::render('auth/ChooseOwnPassword', [
            'resetOn' => $user->password_reset_by_admin_at->timezone((string) config('app.timezone'))->format('d M Y, h:i A'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'confirmed', Password::defaults()]]);

        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['password' => $data['password'], 'password_reset_by_admin_at' => null])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Your new password is saved.')]);

        return redirect()->route('dashboard');
    }
}
