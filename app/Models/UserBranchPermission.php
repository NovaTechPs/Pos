<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A permission granted (or withdrawn) for one employee in one branch, overriding their job.
 *
 * @property int $user_id
 * @property int $branch_id
 * @property int $permission_id
 * @property bool $is_granted
 */
class UserBranchPermission extends Model
{
    protected $fillable = ['tenant_id', 'user_id', 'branch_id', 'permission_id', 'is_granted'];

    protected function casts(): array
    {
        return ['is_granted' => 'boolean'];
    }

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

    /** @return BelongsTo<Permission, $this> */
    public function permission(): BelongsTo
    {
        return $this->belongsTo(Permission::class);
    }
}
