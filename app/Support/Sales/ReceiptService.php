<?php

namespace App\Support\Sales;

use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Receipt;
use App\Models\Sale;
use App\Support\BusinessTime;
use App\Support\Cash\ClosedDays;
use App\Support\Numbering\DocumentNumber;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Receive": a customer pays money against their credit bills in the current store (oldest first),
 * then against their opening due. A receipt entered by mistake can be cancelled.
 */
class ReceiptService
{
    public const DOC_TYPE = 'receipt';

    /** Receipt numbers carry an R so they never read like a purchase number: SK10/2627/R0001. */
    public const MARK = 'R';

    public function __construct(
        private readonly TenantContext $context,
        private readonly DocumentNumber $numbers,
        private readonly ClosedDays $closedDays,
        private readonly CustomerDues $dues,
    ) {}

    /** @return numeric-string what the customer owes on this store's bills */
    public function storeDue(string $customerId): string
    {
        $due = Sale::query()
            ->where('store_id', $this->context->requireCurrentStoreId())
            ->where('customer_id', $customerId)
            ->where('status', Sale::COMPLETED)
            ->sum(DB::raw('grand_total - paid_amount - returned_amount'));

        return StockLedger::dec((string) $due, 2);
    }

    /**
     * The amount pays this store's oldest unpaid bills first, then what is left of the customer's
     * opening due (which belongs to the account, so any store can collect it).
     *
     * @param  array<string, mixed>  $data  customer_id, amount, payment_method_id, received_on, reference, notes
     */
    public function receive(array $data, ?int $userId): Receipt
    {
        return DB::transaction(function () use ($data, $userId): Receipt {
            $storeId = $this->context->requireCurrentStoreId();
            /** @var Customer $customer */
            $customer = Customer::query()->whereKey((string) $data['customer_id'])->lockForUpdate()->firstOrFail();
            /** @var PaymentMethod $method */
            $method = PaymentMethod::query()->findOrFail((string) $data['payment_method_id']);
            $amount = StockLedger::dec((string) $data['amount'], 2);
            $receivedOn = (string) ($data['received_on'] ?? now()->toDateString());
            $this->closedDays->guard($receivedOn, 'received_on');

            $bills = Sale::query()
                ->where('store_id', $storeId)
                ->where('customer_id', $customer->id)
                ->where('status', Sale::COMPLETED)
                ->whereColumn('paid_amount', '<', 'grand_total')->whereRaw('grand_total - paid_amount - returned_amount > 0')
                ->orderBy('sold_at')
                ->orderBy('number') // same moment: the earlier number first, whatever plan Postgres picks
                ->lockForUpdate()
                ->get();

            $billsDue = '0.00';
            foreach ($bills as $bill) {
                $billsDue = bcadd($billsDue, $bill->balance_due, 2);
            }
            $openingDue = StockLedger::dec($customer->opening_due, 2);
            $due = bcadd($billsDue, $openingDue, 2);

            if (bccomp($amount, $due, 2) > 0) {
                throw ValidationException::withMessages(['amount' => bccomp($due, '0', 2) === 0
                    ? __(':name has no unpaid bills in this store.', ['name' => $customer->name])
                    : __('That is more than :name owes in this store (:due).', ['name' => $customer->name, 'due' => $due])]);
            }

            $receipt = Receipt::query()->create([
                'store_id' => $storeId,
                // Numbered in the financial year of the date it is for, not the day it was typed in.
                'number' => $this->numbers->next(self::DOC_TYPE, '0', Carbon::parse($receivedOn, BusinessTime::ZONE), self::MARK),
                'customer_id' => $customer->id,
                'payment_method_id' => $method->id,
                'amount' => $amount,
                'received_on' => $receivedOn,
                'reference' => ($data['reference'] ?? null) ?: null,
                'notes' => ($data['notes'] ?? null) ?: null,
                'created_by' => $userId,
            ]);

            $left = $amount;
            foreach ($bills as $bill) {
                if (bccomp($left, '0', 2) <= 0) {
                    break;
                }
                $pay = bccomp($left, $bill->balance_due, 2) >= 0 ? $bill->balance_due : $left;

                $bill->payments()->create([
                    'store_id' => $storeId,
                    'receipt_id' => $receipt->id,
                    'payment_method_id' => $method->id,
                    'kind' => $method->kind,
                    'amount' => $pay,
                    'paid_on' => $receivedOn,
                    'reference' => $receipt->reference,
                    'created_by' => $userId,
                ]);
                $bill->forceFill(['paid_amount' => bcadd($bill->paid_amount, $pay, 2)])->save();
                $left = bcsub($left, $pay, 2);
            }

            // Whatever is left pays the opening due (never more than it, checked above).
            if (bccomp($left, '0', 2) > 0) {
                $customer->forceFill(['opening_due' => bcsub($openingDue, $left, 2)])->save();
                $receipt->forceFill(['opening_paid' => $left])->save();
            }

            $this->dues->adjust($customer, bcsub('0', $amount, 2), "receipt {$receipt->number}");

            return $receipt->refresh();
        });
    }

    /**
     * Cancel a receipt entered by mistake: its payments come off the bills, the opening due it paid is
     * owed again, and the customer owes what they owed before. Not for a closed day, and not once one
     * of its bills was cancelled (that bill's refund already counted this money).
     */
    public function cancel(Receipt $receipt, ?int $userId, ?string $reason): Receipt
    {
        return DB::transaction(function () use ($receipt, $userId, $reason): Receipt {
            // Same lock order as Receive and billing: customer, then the receipt, then bills.
            /** @var Customer $customer */
            $customer = Customer::query()->whereKey($receipt->customer_id)->lockForUpdate()->firstOrFail();
            /** @var Receipt $locked */
            $locked = Receipt::query()->whereKey($receipt->id)->lockForUpdate()->firstOrFail();

            if ($locked->store_id !== $this->context->requireCurrentStoreId()) {
                throw ValidationException::withMessages(['receipt' => __('Switch to the store this receipt belongs to first.')]);
            }
            if ($locked->cancelled_at !== null) {
                throw ValidationException::withMessages(['receipt' => __('This receipt is already cancelled.')]);
            }
            $this->closedDays->guard($locked->received_on, 'receipt');

            $allocations = $locked->allocations()->get();
            $sales = Sale::query()->whereIn('id', $allocations->pluck('sale_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($sales as $sale) {
                if (! $sale->isCompleted()) {
                    throw ValidationException::withMessages(['receipt' => __('Bill :number was cancelled after this payment, so the receipt can\'t be cancelled.', ['number' => $sale->number])]);
                }
                // Money paid back on a return may have come out of what this receipt paid.
                if ($sale->returns()->where('refund_amount', '>', 0)->exists()) {
                    throw ValidationException::withMessages(['receipt' => __('Money was paid back on a return of bill :number, so the receipt can\'t be cancelled.', ['number' => $sale->number])]);
                }
            }

            foreach ($allocations as $allocation) {
                /** @var Sale $sale */
                $sale = $sales[$allocation->sale_id];
                $sale->forceFill(['paid_amount' => bcsub($sale->paid_amount, $allocation->amount, 2)])->save();
                $allocation->delete();
            }

            if (bccomp($locked->opening_paid, '0', 2) > 0) {
                $customer->forceFill(['opening_due' => bcadd($customer->opening_due, $locked->opening_paid, 2)])->save();
            }
            $this->dues->adjust($customer, $locked->amount, "receipt {$locked->number} cancelled");

            $locked->forceFill([
                'cancelled_at' => now(),
                'cancelled_by' => $userId,
                'cancel_reason' => $reason ?: null,
            ])->save();

            return $locked->refresh();
        });
    }
}
