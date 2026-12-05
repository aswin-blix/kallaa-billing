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
use Illuminate\Support\Carbon;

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
 * @property string $gst_scheme regular | composition
 * @property string $gst_filing monthly | quarterly
 * @property bool $gst_turnover_above_5cr
 * @property bool $einvoice_enabled
 * @property string|null $gst_legal_name
 * @property string|null $drug_licence_no
 * @property Carbon|null $drug_licence_valid_until
 * @property string|null $pharmacist_name
 * @property string|null $pharmacist_reg_no
 */
#[Fillable(['account_id', 'login_code', 'name', 'name_ta', 'gstin', 'address', 'city', 'state', 'state_code', 'pincode', 'phone', 'invoice_prefix', 'is_active', 'upi_id', 'receipt_width', 'receipt_footer', 'scale_prefix', 'scale_item_digits', 'scale_value', 'gst_scheme', 'gst_filing', 'gst_turnover_above_5cr', 'einvoice_enabled', 'gst_legal_name', 'drug_licence_no', 'drug_licence_valid_until', 'pharmacist_name', 'pharmacist_reg_no'])]
class Store extends Model
{
    use BelongsToAccount, HasUuids;

    /** @use HasFactory<StoreFactory> */
    use HasFactory;

    public const GST_REGULAR = 'regular';

    public const GST_COMPOSITION = 'composition';

    public const GST_UNREGISTERED = 'unregistered';

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'receipt_width' => 'integer', 'scale_item_digits' => 'integer', 'gst_turnover_above_5cr' => 'boolean', 'einvoice_enabled' => 'boolean', 'drug_licence_valid_until' => 'date'];
    }

    /** regular | composition | unregistered (no GSTIN). */
    public function gstStatus(): string
    {
        if ($this->gstin === null || $this->gstin === '') {
            return self::GST_UNREGISTERED;
        }

        return $this->gst_scheme === self::GST_COMPOSITION ? self::GST_COMPOSITION : self::GST_REGULAR;
    }

    /**
     * Whether bills are tax invoices that charge GST, and purchases earn input tax credit.
     * Composition shops have a GSTIN but must issue bills of supply and cannot claim credit
     * (CGST Act s.10(4)).
     */
    public function chargesGst(): bool
    {
        return $this->gstStatus() === self::GST_REGULAR;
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
