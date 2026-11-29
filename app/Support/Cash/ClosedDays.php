<?php

namespace App\Support\Cash;

use App\Models\DayClosing;
use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;

/** Once a day is closed, cash entries for it can't be added or cancelled. */
class ClosedDays
{
    public function __construct(private readonly TenantContext $context) {}

    public function isClosed(DateTimeInterface|string $date): bool
    {
        $day = $date instanceof DateTimeInterface ? $date->format('Y-m-d') : substr($date, 0, 10);

        return DayClosing::query()
            ->where('store_id', $this->context->requireCurrentStoreId())
            ->whereDate('closing_date', $day)
            ->exists();
    }

    public function guard(DateTimeInterface|string $date, string $field = 'date'): void
    {
        if ($this->isClosed($date)) {
            throw ValidationException::withMessages([$field => __('That day is already closed. Pick another date.')]);
        }
    }
}
