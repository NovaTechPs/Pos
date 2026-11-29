<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A branch, besides their own, that an employee may switch to and work in.
 *
 * @property int $user_id
 * @property int $branch_id
 */
class UserBranch extends Model
{
    protected $fillable = ['tenant_id', 'user_id', 'branch_id'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
