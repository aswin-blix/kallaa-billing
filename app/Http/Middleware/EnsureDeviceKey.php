<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every browser a long-lived, encrypted device key. A browser becomes a
 * billing counter when a manager approves its key for a store.
 */
class EnsureDeviceKey
{
    public const COOKIE = 'kallaa_device';

    public const ATTRIBUTE = 'device_key';

    private const FIVE_YEARS_IN_MINUTES = 60 * 24 * 365 * 5;

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->cookie(self::COOKIE);

        if (! is_string($key) || ! Str::isUuid($key)) {
            $key = (string) Str::uuid7();
            Cookie::queue(Cookie::make(self::COOKIE, $key, self::FIVE_YEARS_IN_MINUTES, httpOnly: true, sameSite: 'lax'));
        }

        $request->attributes->set(self::ATTRIBUTE, $key);

        return $next($request);
    }
}
