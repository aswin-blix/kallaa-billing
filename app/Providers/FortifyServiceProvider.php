<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use App\Support\Counters\CounterDevices;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);

        // Owners and admins log in with email or mobile number + password.
        Fortify::authenticateUsing(function (Request $request): ?User {
            $login = trim((string) $request->input(Fortify::username()));
            $digits = preg_replace('/\D+/', '', $login) ?? '';
            $mobile = strlen($digits) >= 10 ? substr($digits, -10) : null;

            $user = app(TenantContext::class)->runAsSystem(fn () => User::query()
                ->where('is_active', true)
                ->where(fn ($query) => $query
                    ->whereRaw('lower(email) = ?', [mb_strtolower($login)])
                    ->when($mobile && ! str_contains($login, '@'), fn ($q) => $q->orWhere('phone', $mobile)))
                ->first());

            return $user && $user->password && Hash::check((string) $request->input('password'), $user->password)
                ? $user
                : null;
        });

        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User) {
                app(TenantContext::class)->runAsSystem(fn () => $event->user->forceFill(['last_login_at' => now()])->saveQuietly());
            }
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(function (Request $request) {
            $device = app(CounterDevices::class)->forRequest($request);

            return Inertia::render('auth/Login', [
                'canResetPassword' => Features::enabled(Features::resetPasswords()),
                'status' => $request->session()->get('status'),
                'counter' => $device ? [
                    'status' => $device->status,
                    'name' => $device->name,
                    'code' => $device->counter_code,
                    'storeName' => $device->store?->name,
                    'storeNameTa' => $device->store?->name_ta,
                    'storeCode' => $device->store?->login_code,
                ] : null,
            ]);
        });

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/VerifyEmail', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn () => Inertia::render('auth/Register', [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/TwoFactorChallenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/ConfirmPassword'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        // Asking to become a counter needs no login: limited per browser address and per store code,
        // so nobody can flood one store's waiting list from many addresses.
        RateLimiter::for('counter-requests', function (Request $request) {
            $code = Str::upper(trim((string) $request->input('store_code')));

            return [
                Limit::perMinute(10)->by('ip:'.$request->ip()),
                Limit::perHour(CounterDevices::REQUESTS_PER_CODE_PER_HOUR)->by('code:'.$code),
            ];
        });

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }
}
