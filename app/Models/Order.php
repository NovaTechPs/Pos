<?php

namespace App\Models;

use App\Services\DeviceLabel;
use App\Services\ScannedCode;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Order extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected static function booted(): void
    {
        static::creating(function (self $order): void {
            $order->sync_uuid ??= (string) Str::uuid();
            if ($order->type === 'return' && $order->original_order_id) {
                $original = self::query()->find($order->original_order_id);
                $order->source ??= $original?->source;
                $order->sale_kind ??= $original?->sale_kind;
            }
            $order->source ??= match ($order->type) {
                'pos' => 'pos', 'online' => 'online', default => request()->is('api/*') ? 'api' : 'web',
            };
            $order->sale_kind ??= $order->type === 'wholesale' ? 'wholesale' : 'retail';
            $order->created_device ??= DeviceLabel::fromRequest();
        });
        static::updated(function (self $order): void {
            // A cash invoice moved to a customer: its receipts, saved without one, now carry that customer.
            if ($order->wasChanged('customer_id') && $order->customer_id) {
                Payment::query()->where('tenant_id', $order->tenant_id)->where('order_id', $order->id)
                    ->where('type', 'receipt')->whereNull('party_id')->update(['party_id' => $order->customer_id]);
            }
        });
    }

    protected $guarded = [];

    protected $casts = [
        'invoice_date' => 'date',
    ];

    /**
     * Matches the invoice number, or the number an invoice carried before it was
     * renumbered into the shared sequence (old printed receipts still show it).
     * A number typed on the Arabic keyboard layout is matched as its English keys too.
     * A part of a number is matched in either letter case, which a plain «like» does not do on PostgreSQL. A whole
     * number is also matched as capitals, the way invoice numbers are written.
     *
     * @param  Builder<Order>  $query
     */
    public function scopeWhereInvoiceNumber(Builder $query, string $number, bool $partial = false): void
    {
        $typed = ScannedCode::documentNumber($number);
        $numbers = array_unique($partial ? [$number, $typed] : [$number, $typed, strtoupper($typed)]);
        $query->where(function (Builder $inner) use ($numbers, $partial): void {
            foreach ($numbers as $candidate) {
                foreach (['invoice_number', 'previous_invoice_number'] as $column) {
                    if ($partial) {
                        $inner->orWhereLike($this->qualifyColumn($column), '%'.$candidate.'%');
                    } else {
                        $inner->orWhere($this->qualifyColumn($column), $candidate);
                    }
                }
            }
        });
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return BelongsTo<Order, $this> */
    public function originalOrder(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_order_id');
    }

    /** @return HasMany<Order, $this> */
    public function returns(): HasMany
    {
        return $this->hasMany(self::class, 'original_order_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'customer_id');
    }
}
