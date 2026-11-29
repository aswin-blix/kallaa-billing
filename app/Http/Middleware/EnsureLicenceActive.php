<?php

namespace App\Http\Middleware;

use App\Models\Licence;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks store work (billing, stock, purchases) when the current store's
 * licence has expired or been suspended. Owners can still see the dashboard,
 * staff and counters, so they can sort it out.
 */
class EnsureLicenceActive
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $storeId = $this->context->currentStoreId();
        $licence = $storeId ? Licence::query()->where('store_id', $storeId)->first() : null;

        if (! $licence || ! $licence->isUsable()) {
            return $request->expectsJson()
                ? response()->json(['message' => __('This store\'s licence is not active.')], 402)
                : redirect()->route('licence.inactive');
        }

        return $next($request);
    }
}
