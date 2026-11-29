<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * After Kallaa support set someone's password, they must choose their own before doing anything
 * else. Support then can't keep using the password it chose, and the owner sees it was reset.
 */
class EnsureOwnPassword
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->password_reset_by_admin_at !== null
            && ! $request->routeIs('own-password.*', 'logout')) {
            return $request->expectsJson()
                ? response()->json(['message' => __('Choose your own password first.')], 403)
                : redirect()->route('own-password.edit');
        }

        return $next($request);
    }
}
