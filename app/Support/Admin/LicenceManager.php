<?php

namespace App\Support\Admin;

use App\Models\Device;
use App\Models\Licence;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Licence changes made by the platform admin. Every change is written to the audit log.
 *
 *  - renew:   adds months to the expiry date, or to today when it has already expired,
 *             so a late renewal never pays for days the shop couldn't use.
 *  - devices: the limit can't go below the counters already approved (revoke some first).
 */
class LicenceManager
{
    public function __construct(private readonly Audit $audit) {}

    public function renew(Licence $licence, int $months, ?string $note = null): void
    {
        $from = $licence->expires_on->isPast() && ! $licence->expires_on->isToday()
            ? Carbon::today()
            : Carbon::parse($licence->expires_on);
        $old = $licence->expires_on->toDateString();
        $new = $from->copy()->addMonthsNoOverflow($months)->toDateString();

        $licence->update(['expires_on' => $new]);
        $this->audit->record('licence.renewed', "Licence renewed for {$months} months: {$old} → {$new}", $licence->account_id, $licence->store_id, [
            'months' => $months, 'from' => $old, 'to' => $new, 'note' => $note,
        ]);
    }

    public function setExpiry(Licence $licence, string $date, ?string $note = null): void
    {
        $old = $licence->expires_on->toDateString();
        $licence->update(['expires_on' => $date]);
        $this->audit->record('licence.expiry_set', "Licence expiry changed: {$old} → {$date}", $licence->account_id, $licence->store_id, [
            'from' => $old, 'to' => $date, 'note' => $note,
        ]);
    }

    public function setDevices(Licence $licence, int $maxDevices): void
    {
        $approved = Device::query()->where('store_id', $licence->store_id)->where('status', 'approved')->count();
        if ($maxDevices < $approved) {
            throw ValidationException::withMessages(['max_devices' => __('This store already has :count approved counters. Revoke some first.', ['count' => $approved])]);
        }

        $old = $licence->max_devices;
        if ($old === $maxDevices) {
            return;
        }
        $licence->update(['max_devices' => $maxDevices]);
        $this->audit->record('licence.devices', "Counter limit changed: {$old} → {$maxDevices}", $licence->account_id, $licence->store_id, [
            'from' => $old, 'to' => $maxDevices,
        ]);
    }

    public function setPlan(Licence $licence, string $plan): void
    {
        if ($licence->plan === $plan) {
            return;
        }
        $old = $licence->plan;
        $licence->update(['plan' => $plan]);
        $this->audit->record('licence.plan', "Plan changed: {$old} → {$plan}", $licence->account_id, $licence->store_id);
    }

    public function setStatus(Licence $licence, bool $active, ?string $reason = null): void
    {
        $status = $active ? 'active' : 'suspended';
        if ($licence->status === $status) {
            return;
        }
        $licence->update(['status' => $status]);
        $this->audit->record($active ? 'licence.resumed' : 'licence.suspended', $active ? 'Licence resumed' : 'Licence suspended', $licence->account_id, $licence->store_id, [
            'reason' => $reason,
        ]);
    }
}
