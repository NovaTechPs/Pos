<?php

namespace App\Models;

use App\Services\DataScope;
use Carbon\CarbonImmutable;
use Database\Factories\AccountNoteFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A credit note (إشعار دائن) or debit note (إشعار مدين) on a customer's or supplier's account.
 *
 * A debit note debits the account: the party owes us more, or we owe it less. A credit note
 * credits it: the party owes us less, or we owe it more. No cash moves with either.
 *
 * @property CarbonImmutable $note_date
 */
class AccountNote extends Model
{
    /** @use HasFactory<AccountNoteFactory> */
    use HasFactory;

    use SoftDeletes;

    public const CREDIT = 'credit';

    public const DEBIT = 'debit';

    /** @var array<string, string> */
    public const TYPES = [
        self::CREDIT => 'إشعار دائن',
        self::DEBIT => 'إشعار مدين',
    ];

    /** @var array<string, string> */
    public const PREFIXES = [
        self::CREDIT => 'CN-',
        self::DEBIT => 'DN-',
    ];

    protected $fillable = [
        'tenant_id', 'branch_id', 'party_id', 'created_by', 'type', 'note_number', 'amount', 'note_date', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'note_date' => 'date',
        ];
    }

    public function label(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    /** The note's movement on the account statement: positive debits it, negative credits it. */
    public function ledgerAmount(): float
    {
        return ($this->type === self::DEBIT ? 1 : -1) * (float) $this->amount;
    }

    /**
     * Notes the user may see: per branch, all of them or only the ones they wrote. The owner sees every note.
     *
     * @param  Builder<AccountNote>  $query
     * @return Builder<AccountNote>
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        return app(DataScope::class)->apply($query, $user, 'notes', 'account_notes.branch_id', 'account_notes.created_by');
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class)->withTrashed();
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
