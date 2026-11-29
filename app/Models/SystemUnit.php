<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Platform-wide unit list (Kg, Gram, Litre ...). Read-only for the app.
 *
 * @property int $id
 * @property string $name
 * @property string|null $name_ta
 * @property string $short_name
 * @property string $code
 * @property int $decimals
 */
class SystemUnit extends Model
{
    public $timestamps = false;
}
