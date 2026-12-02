<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line of an uploaded GSTR-2B statement: a supplier's invoice, credit note or debit note.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $period YYYY-MM
 * @property string $supplier_gstin
 * @property string|null $supplier_name
 * @property string $doc_type I | C | D
 * @property string $doc_number
 * @property string $doc_key
 * @property Carbon|null $doc_date
 * @property numeric-string $doc_value
 * @property numeric-string $taxable_amount
 * @property numeric-string $igst_amount
 * @property numeric-string $cgst_amount
 * @property numeric-string $sgst_amount
 * @property numeric-string $cess_amount
 * @property bool $itc_available
 * @property string|null $reason
 * @property int|null $uploaded_by
 * @property Carbon $created_at
 */
#[Fillable([
    'account_id', 'store_id', 'period', 'supplier_gstin', 'supplier_name', 'doc_type', 'doc_number', 'doc_key', 'doc_date',
    'doc_value', 'taxable_amount', 'igst_amount', 'cgst_amount', 'sgst_amount', 'cess_amount', 'itc_available', 'reason', 'uploaded_by',
])]
class Gstr2bEntry extends Model
{
    use BelongsToStore, HasUuids;

    protected $table = 'gstr2b_entries';

    protected function casts(): array
    {
        return [
            'doc_date' => 'date',
            'doc_value' => 'decimal:2',
            'taxable_amount' => 'decimal:2',
            'igst_amount' => 'decimal:2',
            'cgst_amount' => 'decimal:2',
            'sgst_amount' => 'decimal:2',
            'cess_amount' => 'decimal:2',
            'itc_available' => 'boolean',
        ];
    }
}
