<?php

namespace App\Providers;

use App\Http\Requests\Auth\TenantAwareTwoFactorLoginRequest;
use App\Models\User;
use App\Support\Tenancy\TenantAwareUserProvider;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
        $this->app->bind(TwoFactorLoginRequest::class, TenantAwareTwoFactorLoginRequest::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureTenancy();
    }

    /**
     * Wire the account/store context into auth, database connections and queue jobs.
     */
    protected function configureTenancy(): void
    {
        // One gate per ability in config/permissions.php, e.g. can:staff.manage.
        $abilities = array_unique(array_merge(...array_values(config('permissions'))));
        foreach ($abilities as $ability) {
            Gate::define($ability, fn (User $user) => $user->hasPermission($ability));
        }

        Auth::provider('tenant-eloquent', fn (Application $app, array $config) => new TenantAwareUserProvider($app->make('hash'), $config['model']));

        // A reconnect starts a fresh database session; restore the context on it.
        Event::listen(function (ConnectionEstablished $event): void {
            $context = $this->app->make(TenantContext::class);

            if ($context->isActive() && $event->connection->getName() === config('database.default')) {
                $context->apply($event->connection);
            }
        });

        // Queue workers are long-lived: never let one job's context leak into the next.
        Event::listen(JobProcessing::class, fn () => $this->app->make(TenantContext::class)->clear());
        Event::listen(JobProcessed::class, fn () => $this->app->make(TenantContext::class)->clear());
        Event::listen(JobFailed::class, fn () => $this->app->make(TenantContext::class)->clear());
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
