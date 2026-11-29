<?php

namespace App\Support\Sales;

use App\Models\Customer;
use App\Support\Stock\StockLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * What a customer owes across all stores (customers.due_amount): unpaid credit bills plus what is left
 * of their opening due (customers.opening_due). The services keep it up to date as bills, cancels
 * and receipts happen; this class makes the changes in one place.
 */
class CustomerDues
{
    /**
     * Change due_amount by $delta. It should never go below zero; if it would, something drifted:
     * that is logged (not hidden) and the figure is kept at zero.
     *
     * @param  numeric-string  $delta
     */
    public function adjust(Customer $customer, string $delta, string $why): void
    {
        $due = bcadd(StockLedger::dec($customer->due_amount, 2), $delta, 2);
        if (bccomp($due, '0', 2) < 0) {
            Log::warning('Customer due would go below zero', ['customer_id' => $customer->id, 'due' => $customer->due_amount, 'change' => $delta, 'why' => $why]);
            $due = '0.00';
        }
        $customer->forceFill(['due_amount' => $due])->save();
    }

    /**
     * The opening balance was set or changed: what is still owed of it follows, minus what was
     * already received against it. Call inside a transaction after saving the customer.
     *
     * @param  numeric-string|null  $before  opening balance before the change (null for a new customer)
     */
    public function openingBalanceChanged(Customer $customer, ?string $before): void
    {
        DB::transaction(function () use ($customer, $before): void {
            /** @var Customer $locked */
            $locked = Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $owedBefore = $before === null ? '0.00' : self::owed($before);
            $paid = bcsub($owedBefore, StockLedger::dec($locked->opening_due, 2), 2);
            $owedNow = self::owed($locked->opening_balance);

            if (bccomp($owedNow, $paid, 2) < 0) {
                throw ValidationException::withMessages(['opening_balance' => __(':amount was already received against the opening due, so it can\'t be lower than that.', ['amount' => $paid])]);
            }

            $openingDue = bcsub($owedNow, $paid, 2);
            $change = bcsub($openingDue, StockLedger::dec($locked->opening_due, 2), 2);
            if (bccomp($change, '0', 2) === 0) {
                return;
            }
            $locked->forceFill(['opening_due' => $openingDue])->save();
            $this->adjust($locked, $change, 'opening balance changed');
        });
    }

    /**
     * Only money they owe counts (a negative opening balance, an advance, is not a due).
     *
     * @return numeric-string
     */
    private static function owed(mixed $opening): string
    {
        $value = StockLedger::dec(is_scalar($opening) ? (string) $opening : '0', 2);

        return bccomp($value, '0', 2) > 0 ? $value : '0.00';
    }
}
