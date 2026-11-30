<?php

namespace App\Http\Middleware;

use App\Models\Account;
use App\Models\Device;
use App\Models\Store;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Works out which account and stores the logged-in user may see, and which
 * store they are working in, then applies it to the database session.
 */
class SetTenantContext
{
    public const SESSION_STORE = 'current_store_id';

    /** Set when someone logs in with a passcode on a billing counter. */
    public const SESSION_COUNTER = 'counter_device_id';

    /** When that counter was approved; a later re-approval doesn't bring old sessions back. */
    public const SESSION_COUNTER_APPROVED_AT = 'counter_approved_at';

    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->clear();

        /** @var User|null $user */
        $user = $request->user();

        if ($user && ! $user->is_active) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();

            return redirect()->route('login')->withErrors(['email' => __('This login has been switched off. Ask your store manager.')]);
        }

        if ($user && $request->session()->has(self::SESSION_COUNTER) && ! $this->counterStillApproved($request)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();

            return redirect()->route('login')->withErrors(['passcode' => __('This counter has been removed by your manager. Ask them to approve it again.')]);
        }

        if ($user && $user->account_id && $this->accountSuspended($user)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();

            return redirect()->route('login')->withErrors(['email' => __('This account is paused. Please contact Kallaa support.')]);
        }

        if ($user && $request->session()->has(self::SESSION_COUNTER)) {
            $user->limitToCounter();
        }

        if ($user && $user->account_id) {
            $storeIds = $this->storeIdsFor($user);
            if ($user->isCounterSession()) {
                // counterStillApproved() has pinned the current store to the counter's store.
                $storeIds = array_values(array_intersect($storeIds, [$request->session()->get(self::SESSION_STORE)]));
            }
            $current = $request->session()->get(self::SESSION_STORE);

            if (! in_array($current, $storeIds, true)) {
                $current = $storeIds[0] ?? null;
                $request->session()->put(self::SESSION_STORE, $current);
            }

            $this->context->set($user->account_id, $storeIds, $current);
        }

        app()->setLocale($user->locale ?? $request->session()->get('locale', config('app.locale')));

        return $next($request);
    }

    public function terminate(): void
    {
        $this->context->clear();
    }

    /**
     * A counter login only lasts while that counter stays approved (without having been removed and approved
     * again since), only in the browser that holds the counter's device cookie, and only in its store.
     */
    private function counterStillApproved(Request $request): bool
    {
        $deviceId = $request->session()->get(self::SESSION_COUNTER);

        $device = $this->context->runAsSystem(fn () => Device::query()->whereKey((string) $deviceId)->first());

        if (! $device || $device->status !== 'approved'
            || $device->device_key !== $request->attributes->get(EnsureDeviceKey::ATTRIBUTE)
            || $request->session()->get(self::SESSION_COUNTER_APPROVED_AT) !== $device->approved_at?->toIso8601String()) {
            return false;
        }

        $request->session()->put(self::SESSION_STORE, $device->store_id);

        return true;
    }

    /** Suspended by the platform admin: nobody in the account can work until it is reactivated. */
    private function accountSuspended(User $user): bool
    {
        return $this->context->runAsSystem(fn () => Account::query()->whereKey($user->account_id)->value('status')) === 'suspended';
    }

    /** @return list<string> */
    private function storeIdsFor(User $user): array
    {
        return $this->context->runAsSystem(function () use ($user): array {
            $query = Store::query()
                ->where('account_id', $user->account_id)
                ->where('is_active', true)
                ->orderBy('name');

            if (! $user->isOwner()) {
                $query->whereIn('id', DB::table('store_user')
                    ->where('account_id', $user->account_id)
                    ->where('user_id', $user->id)
                    ->select('store_id'));
            }

            /** @var list<string> $ids */
            $ids = $query->pluck('id')->values()->all();

            return $ids;
        });
    }
}
