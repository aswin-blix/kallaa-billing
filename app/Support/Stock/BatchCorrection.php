<?php

namespace App\Support\Stock;

use App\Models\StockBatch;
use App\Models\StockBatchChange;
use App\Support\Money\Price;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Correct a batch's expiry date or MRP typed wrong on a purchase (Phase 12E). The quantity is never
 * changed here (that is a stock count); each change is kept in stock_batch_changes.
 */
final class BatchCorrection
{
    /**
     * @param  string  $expiryDate  Y-m-d
     * @param  numeric-string|null  $mrp
     * @return int how many fields changed
     */
    public function correct(StockBatch $batch, string $expiryDate, ?string $mrp, ?int $userId): int
    {
        return DB::transaction(function () use ($batch, $expiryDate, $mrp, $userId): int {
            /** @var StockBatch $locked */
            $locked = StockBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($locked->batch_no === null) {
                throw ValidationException::withMessages(['batch' => __('Stock without a batch has no expiry or MRP to correct.')]);
            }

            $changes = [];
            $oldExpiry = $locked->expiry_date?->toDateString();
            if ($oldExpiry !== $expiryDate) {
                $changes['expiry_date'] = [$oldExpiry, $expiryDate];
            }
            $oldMrp = $locked->mrp;
            $newMrp = $mrp === null ? null : Price::show($mrp);
            if ($oldMrp !== $newMrp) {
                $changes['mrp'] = [$oldMrp, $newMrp];
            }
            if ($changes === []) {
                return 0;
            }

            $locked->forceFill(['expiry_date' => $expiryDate, 'mrp' => $newMrp])->save();
            foreach ($changes as $field => [$old, $new]) {
                StockBatchChange::query()->create([
                    'account_id' => $locked->account_id,
                    'store_id' => $locked->store_id,
                    'batch_id' => $locked->id,
                    'field' => $field,
                    'old_value' => $old,
                    'new_value' => $new,
                    'changed_by' => $userId,
                ]);
            }

            return count($changes);
        });
    }
}
