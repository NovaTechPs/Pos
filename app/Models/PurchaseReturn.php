<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Columns a migration adds in a loop, which the static analysis cannot read.
 *
 * @property float $subtotal
 * @property float $discount_rate
 * @property float $discount
 * @property float $tax_amount
 * @property float $paid_amount
 * @property string $discount_type
 * @property string $payment_method
 */
class PurchaseReturn extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    /** @return BelongsTo<Purchase, $this> */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'supplier_id');
    }

    /** @return HasMany<PurchaseReturnItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReturnItem::class);
    }
}
