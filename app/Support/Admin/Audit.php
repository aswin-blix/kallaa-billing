<?php

namespace App\Support\Admin;

use App\Models\PlatformAuditLog;
use Illuminate\Support\Facades\Auth;

/** Writes the platform audit log for admin actions. */
class Audit
{
    /** @param array<string, mixed> $details */
    public function record(string $action, string $summary, ?string $accountId = null, ?string $storeId = null, array $details = []): void
    {
        PlatformAuditLog::query()->create([
            'admin_id' => Auth::id(),
            'account_id' => $accountId,
            'store_id' => $storeId,
            'action' => $action,
            'summary' => mb_substr($summary, 0, 300),
            'details' => $details === [] ? null : $details,
        ]);
    }
}
