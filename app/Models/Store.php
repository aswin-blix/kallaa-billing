<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Database\Factories\StoreFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property string $id
 * @property string $account_id
 * @property string $login_code
 * @property string $name
 * @property string|null $name_ta
 * @property string|null $gstin
 * @property string|null $address
 * @property string|null $city
 * @property string|null $state
 * @property string|null $state_code
 * @property string|null $pincode
 * @property string|null $phone
 * @property string $invoice_prefix
 * @property bool $is_active
 * @property string|null $upi_id
 * @property int $receipt_width
 * @property string|null $receipt_footer
 * @property string $scale_prefix
 * @property int $scale_item_digits
 * @property string $scale_value weight | price
 */
#[Fillable(['account_id', 'login_code', 'name', 'name_ta', 'gstin', 'address', 'city', 'state', 'state_code', 'pincode', 'phone', 'invoice_prefix', 'is_active', 'upi_id', 'receipt_width', 'receipt_footer', 'scale_prefix', 'scale_item_digits', 'scale_value'])]
class Store extends Model
{
    use BelongsToAccount, HasUuids;

    /** @use HasFactory<StoreFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'receipt_width' => 'integer', 'scale_item_digits' => 'integer'];
    }

    /** @return HasOne<Licence, $this> */
    public function licence(): HasOne
    {
        return $this->hasOne(Licence::class);
    }

    /** @return HasMany<Device, $this> */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('account_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
