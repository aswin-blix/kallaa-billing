<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Shop pages are not for the platform admin: send them to the admin area instead. */
class KeepPlatformAdminOut
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User && $user->is_platform_admin) {
            return $request->expectsJson()
                ? response()->json(['message' => __('Platform admins use the admin area.')], 403)
                : redirect()->route('admin.dashboard');
        }

        return $next($request);
    }
}
