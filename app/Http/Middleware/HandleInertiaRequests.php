<?php

namespace App\Http\Middleware;

use App\Models\Account;
use App\Models\Licence;
use App\Models\Store;
use App\Models\User;
use App\Support\Business\BusinessType;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    public function __construct(private readonly TenantContext $context) {}

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user?->only(['id', 'name', 'email', 'username', 'role', 'is_platform_admin', 'locale']),
                'permissions' => $user?->permissions() ?? [],
                'onCounter' => $request->hasSession() && $request->session()->has(SetTenantContext::SESSION_COUNTER),
            ],
            'tenant' => fn () => $this->tenant(),
            'locale' => app()->getLocale(),
            // Sent once per locale and file version: the client keeps it across visits and says so in
            // X-Inertia-Except-Once-Props, so the ~70 KB Tamil list isn't sent with every page.
            'translations' => Inertia::once(fn () => $this->translations(app()->getLocale()))
                ->as($this->translationsKey(app()->getLocale())),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /** @return array<string, mixed>|null */
    private function tenant(): ?array
    {
        if (! $this->context->hasAccount()) {
            return null;
        }

        $account = Account::query()->find($this->context->accountId());
        $stores = Store::query()
            ->whereIn('id', $this->context->storeIds())
            ->orderBy('name')
            ->get(['id', 'name', 'name_ta', 'city']);
        $current = $stores->firstWhere('id', $this->context->currentStoreId());
        $licence = $current ? Licence::query()->where('store_id', $current->id)->first() : null;

        return [
            'account' => $account?->only(['id', 'name']),
            // What this kind of business needs: menus and form fields follow it.
            'business' => BusinessType::present($account),
            // No login codes here: these props are on every page, including the billing page a counter
            // keeps offline. The dashboard sends the code to those who manage staff.
            'stores' => $stores->map->only(['id', 'name', 'name_ta', 'city'])->values(),
            'currentStore' => $current?->only(['id', 'name', 'name_ta', 'city']),
            'licence' => $licence ? [
                'plan' => $licence->plan,
                'status' => $licence->status,
                'expiresOn' => $licence->expires_on->toDateString(),
                'daysLeft' => $licence->daysLeft(),
                'maxDevices' => $licence->max_devices,
            ] : null,
        ];
    }

    private function translationsKey(string $locale): string
    {
        $path = lang_path("{$locale}.json");

        return 'translations-'.$locale.'-'.(File::exists($path) ? File::lastModified($path).'-'.File::size($path) : '0');
    }

    /** @return array<string, string> */
    private function translations(string $locale): array
    {
        if ($locale === 'en') {
            return [];
        }

        $path = lang_path("{$locale}.json");

        return File::exists($path) ? (array) json_decode(File::get($path), true) : [];
    }
}
