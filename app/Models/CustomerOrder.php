<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An order request from the online shop, or one a staff member took for a customer («طلبية», source
 * staff). It is not a sale: stock and balances change only when it is turned into an invoice, which is
 * then linked through order_id. A staff order waits («بانتظار البضاعة») until the branch holds all of it.
 */
class CustomerOrder extends Model
{
    /** @var array<string, string> */
    public const STATUSES = ['new' => 'جديد', 'waiting' => 'بانتظار البضاعة', 'ready' => 'جاهزة للتجهيز',
        'processing' => 'قيد التجهيز', 'invoiced' => 'تمت الفوترة', 'cancelled' => 'ملغى'];

    /** Not invoiced nor cancelled yet. */
    public const OPEN = ['new', 'waiting', 'ready', 'processing'];

    protected $fillable = ['tenant_id', 'branch_id', 'party_id', 'customer_account_id', 'store_customer_id', 'reference', 'tracking_token', 'customer_name',
        'customer_phone', 'customer_address', 'notes', 'price_list', 'status', 'total', 'order_id', 'source', 'created_by', 'visit_date'];

    protected $casts = ['total' => 'decimal:2', 'visit_date' => 'date'];

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** @return HasMany<CustomerOrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CustomerOrderItem::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withoutGlobalScopes();
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class)->withoutGlobalScopes();
    }
}
