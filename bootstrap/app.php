<?php

use App\Http\Middleware\EnsureDeviceKey;
use App\Http\Middleware\EnsureLicenceActive;
use App\Http\Middleware\EnsureOwnPassword;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepPlatformAdminOut;
use App\Http\Middleware\SetTenantContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->alias([
            'licence.active' => EnsureLicenceActive::class,
            'platform.admin' => EnsurePlatformAdmin::class,
            'shop' => KeepPlatformAdminOut::class,
        ]);

        // The account/store must be known before route-model binding loads {device} or {user},
        // otherwise row-level security hides the record and the route 404s.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureDeviceKey::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: SetTenantContext::class);
        // The admin area runs as system, so {account} / {store} bindings must happen inside it.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsurePlatformAdmin::class);

        $middleware->web(append: [
            HandleAppearance::class,
            EnsureDeviceKey::class,
            SetTenantContext::class,
            EnsureOwnPassword::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
