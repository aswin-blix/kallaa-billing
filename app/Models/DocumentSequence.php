<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $doc_type
 * @property string $series
 * @property string $fiscal_year
 * @property int $next_number
 */
#[Fillable(['account_id', 'store_id', 'doc_type', 'series', 'fiscal_year', 'next_number'])]
class DocumentSequence extends Model
{
    use BelongsToStore, HasUuids;
}
