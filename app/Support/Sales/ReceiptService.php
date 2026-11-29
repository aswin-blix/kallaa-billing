<?php

namespace App\Support\Sales;

use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Receipt;
use App\Models\Sale;
use App\Support\Numbering\DocumentNumber;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Receive": a customer pays money against their credit bills in the current store.
 * The amount pays off the oldest unpaid bills first.
 */
class ReceiptService
{
    public const DOC_TYPE = 'receipt';

    /** Receipt numbers carry an R so they never read like a purchase number: SK10/2627/R0001. */
    public const MARK = 'R';

    public function __construct(
        private readonly TenantContext $context,
        private readonly DocumentNumber $numbers,
    ) {}

    /** @return numeric-string what the customer owes on this store's bills */
    public function storeDue(string $customerId): string
    {
        $due = Sale::query()
            ->where('store_id', $this->context->requireCurrentStoreId())
            ->where('customer_id', $customerId)
            ->where('status', Sale::COMPLETED)
            ->sum(DB::raw('grand_total - paid_amount'));

        return StockLedger::dec((string) $due, 2);
    }

    /**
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

            $bills = Sale::query()
                ->where('store_id', $storeId)
                ->where('customer_id', $customer->id)
                ->where('status', Sale::COMPLETED)
                ->whereColumn('paid_amount', '<', 'grand_total')
                ->orderBy('sold_at')
                ->lockForUpdate()
                ->get();

            $due = '0.00';
            foreach ($bills as $bill) {
                $due = bcadd($due, $bill->balance_due, 2);
            }

            if (bccomp($amount, $due, 2) > 0) {
                throw ValidationException::withMessages(['amount' => bccomp($due, '0', 2) === 0
                    ? __(':name has no unpaid bills in this store.', ['name' => $customer->name])
                    : __('That is more than :name owes in this store (:due).', ['name' => $customer->name, 'due' => $due])]);
            }

            $receivedOn = (string) ($data['received_on'] ?? now()->toDateString());
            $receipt = Receipt::query()->create([
                'store_id' => $storeId,
                'number' => $this->numbers->next(self::DOC_TYPE, '0', now(), self::MARK),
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

            $newDue = bcsub($customer->due_amount, $amount, 2);
            $customer->forceFill(['due_amount' => bccomp($newDue, '0', 2) < 0 ? '0.00' : $newDue])->save();

            return $receipt->refresh();
        });
    }
}
