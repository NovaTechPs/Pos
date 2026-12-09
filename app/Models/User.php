<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements PasskeyUser
{
    protected $attributes = ['is_active' => true, 'is_owner' => false, 'type' => 'tenant_user'];

    use HasApiTokens, Notifiable, PasskeyAuthenticatable, SoftDeletes, TwoFactorAuthenticatable;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        // A deactivated or deleted account is signed out of the mobile and desktop apps at once.
        static::updated(function (self $user): void {
            if ($user->wasChanged('is_active') && ! $user->is_active) {
                $user->tokens()->delete();
            }
        });
        static::deleted(fn (self $user) => $user->tokens()->delete());
    }

    protected $fillable = [
        'name',
        'email',
        'password',
        'type',
        'is_active',
        'tenant_id',
        'branch_id',
        'is_owner',
        'role_id',
    ];

    /** The employee's own branch while they work in another one (see workInBranch). */
    private ?int $homeBranchId = null;

    /** The employee's own role while they work in another branch with another role (see workInBranch). */
    private ?int $homeRoleId = null;

    private bool $isWorkingElsewhere = false;

    /** @var array<int, int>|null branch id => role id */
    private ?array $branchRoleIds = null;

    /** @var array<int, list<string>> role id => permission names */
    private array $rolePermissionNames = [];

    private ?bool $hasOpenPermissions = null;

    /** The store setting with which the owner opens every permission and branch to every employee, while testing. */
    public const OPEN_PERMISSIONS_SETTING = 'permissions_open_to_all';

    /**
     * Whether this employee's store has every permission opened to its employees for now: they may
     * do and see everything in every branch, until the owner turns the setting off.
     */
    public function hasOpenPermissions(): bool
    {
        if ($this->is_owner || $this->isSaaSAdmin() || ! $this->tenant_id) {
            return false;
        }

        return $this->hasOpenPermissions ??= TenantSetting::getBool((int) $this->tenant_id, self::OPEN_PERMISSIONS_SETTING);
    }

    /** @var list<int>|null */
    private ?array $workingBranchIds = null;

    protected $hidden = [
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'remember_token',
        'invoice_pin_salt',
        'invoice_pin_hash',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_owner' => 'boolean',
        ];
    }

    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }

    /** @return HasMany<Tenant, $this> */
    public function ownedTenants(): HasMany
    {
        return $this->hasMany(Tenant::class, 'owner_id');
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function canAccessApplication(): bool
    {
        return $this->is_active && (! $this->tenant_id || $this->tenant?->is_active === true);
    }

    /** @return HasMany<Tenant, $this> */
    public function tenants(): HasMany
    {
        return $this->hasMany(Tenant::class, 'owner_id');
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return HasOne<Employee, $this> */
    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    public function isSaaSAdmin(): bool
    {
        return $this->type === 'saas_admin';
    }

    /**
     * Sets, or with null removes, the 4-digit code for opening previous invoices in the cashier app.
     * The app checks sha256("wasla-invoice-pin|salt|code") against the hash, offline too.
     */
    public function setInvoicePin(?string $pin): void
    {
        $this->invoice_pin_salt = $pin === null ? null : Str::random(32);
        $this->invoice_pin_hash = $pin === null ? null : hash('sha256', 'wasla-invoice-pin|'.$this->invoice_pin_salt.'|'.$pin);
    }

    public function hasInvoicePin(): bool
    {
        return $this->invoice_pin_hash !== null;
    }

    /** @return array{salt: string, hash: string}|null What the app needs to check the code, or null for none. */
    public function invoicePinForApp(): ?array
    {
        return $this->hasInvoicePin() ? ['salt' => $this->invoice_pin_salt, 'hash' => $this->invoice_pin_hash] : null;
    }

    public function isTenantOwner(): bool
    {
        return $this->type === 'tenant_user' && $this->is_owner;
    }

    public function isBranchManager(): bool
    {
        return ! $this->is_owner && $this->role?->name === 'Branch Manager';
    }

    public function isTenantEmployee(): bool
    {
        return ! is_null($this->tenant_id) && $this->is_owner === false;
    }

    public function activeBranchId(): ?int
    {
        if ($this->isSaaSAdmin() || $this->isTenantOwner()) {
            $selectedBranchId = session('active_branch_id');

            if ($selectedBranchId) {
                return (int) $selectedBranchId;
            }
        }

        $branchId = $this->branch_id ?: session('active_branch_id');

        return $branchId ? (int) $branchId : null;
    }

    public function isCashier(): bool
    {
        return ! $this->is_owner && $this->role?->name === 'Cashier';
    }

    /**
     * Whether the user holds a permission in a branch (by default the branch they work in now): the
     * permissions of the role they have in that branch — their own role in their own branch, the role
     * chosen for them on the employees screen in any other branch they work in, nothing elsewhere.
     * While the owner has opened every permission (see hasOpenPermissions) an employee holds them all.
     */
    public function hasPermission(string $permissionName, ?int $branchId = null): bool
    {
        if ($this->isSaaSAdmin() || $this->isTenantOwner() || $this->hasOpenPermissions()) {
            return true;
        }

        if ($branchId !== null && $branchId !== $this->activeBranchId()) {
            return in_array($permissionName, $this->rolePermissionNames($this->roleIdForBranch($branchId)), true);
        }

        $role = $this->role;

        if (! $role || (int) $role->tenant_id !== (int) $this->tenant_id) {
            return false;
        }

        if ($role->relationLoaded('permissions')) {
            return $role->permissions->contains('name', $permissionName);
        }

        return $role->permissions()->where('name', $permissionName)->exists();
    }

    /**
     * The role the employee has in a branch: their own role in their own branch (or anywhere when not tied
     * to a branch), the role chosen for them in another branch they work in, none elsewhere.
     */
    public function roleIdForBranch(int $branchId): ?int
    {
        $homeBranchId = $this->homeBranchId();
        $homeRoleId = $this->homeRoleId ?? ($this->role_id ? (int) $this->role_id : null);

        if (! $homeBranchId || $branchId === $homeBranchId) {
            return $homeRoleId;
        }

        return $this->branchRoleIds()[$branchId] ?? null;
    }

    /**
     * The branches, besides their own, where the employee works, with their role in each.
     *
     * @return array<int, int> branch id => role id
     */
    public function branchRoleIds(): array
    {
        if ($this->branchRoleIds !== null) {
            return $this->branchRoleIds;
        }

        $roles = [];
        if ($this->exists && $this->tenant_id) {
            $rows = DB::table('user_branch_roles')
                ->join('roles', 'roles.id', '=', 'user_branch_roles.role_id')
                ->where('user_branch_roles.user_id', $this->id)
                ->where('user_branch_roles.tenant_id', $this->tenant_id)
                ->where('roles.tenant_id', $this->tenant_id)
                ->get(['user_branch_roles.branch_id', 'user_branch_roles.role_id']);
            foreach ($rows as $row) {
                $roles[(int) $row->branch_id] = (int) $row->role_id;
            }
        }

        return $this->branchRoleIds = $roles;
    }

    /** @return list<string> */
    private function rolePermissionNames(?int $roleId): array
    {
        if (! $roleId) {
            return [];
        }

        return $this->rolePermissionNames[$roleId] ??= array_values(DB::table('permission_role')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->join('roles', 'roles.id', '=', 'permission_role.role_id')
            ->where('permission_role.role_id', $roleId)
            ->where('roles.tenant_id', $this->tenant_id)
            ->pluck('permissions.name')
            ->all());
    }

    /** Forgets the cached branches and roles after they change. */
    public function forgetBranchAccess(): void
    {
        $this->branchRoleIds = null;
        $this->workingBranchIds = null;
        $this->rolePermissionNames = [];
    }

    /** The branch the employee belongs to, even while they work in another one. */
    public function homeBranchId(): ?int
    {
        $branchId = $this->homeBranchId ?? $this->branch_id;

        return $branchId ? (int) $branchId : null;
    }

    /**
     * Branches the user may work in: every branch for owners and for employees not tied to one,
     * otherwise their own branch and the branches given to them with a role on the employees screen.
     *
     * @return list<int>
     */
    public function workingBranchIds(): array
    {
        if ($this->workingBranchIds !== null) {
            return $this->workingBranchIds;
        }

        $isUnrestricted = $this->isSaaSAdmin() || $this->isTenantOwner();
        $tenantId = (int) ($isUnrestricted ? (session('active_tenant_id') ?: $this->tenant_id) : $this->tenant_id);
        $branches = DB::table('branches')->where('tenant_id', $tenantId)->orderBy('id');
        $homeBranchId = $this->homeBranchId();

        if ($homeBranchId && ! $isUnrestricted && ! $this->hasOpenPermissions()) {
            $branches->whereIn('id', [$homeBranchId, ...array_keys($this->branchRoleIds())]);
        }

        return $this->workingBranchIds = array_values($branches->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    public function canWorkInBranch(?int $branchId): bool
    {
        return $branchId !== null && in_array($branchId, $this->workingBranchIds(), true);
    }

    /**
     * Makes an employee work in another of their branches for this request, with the role they have there:
     * everything that reads their branch or role uses it, while their own branch and role stay saved.
     * Returns false when the branch is not theirs.
     */
    public function workInBranch(?int $branchId): bool
    {
        $homeBranchId = $this->homeBranchId();
        if (! $branchId || ! $homeBranchId || $this->isSaaSAdmin() || $this->isTenantOwner() || ! $this->canWorkInBranch($branchId)) {
            return false;
        }

        if (! $this->isWorkingElsewhere) {
            $this->homeBranchId = $homeBranchId;
            $this->homeRoleId = $this->role_id ? (int) $this->role_id : null;
            $this->isWorkingElsewhere = true;
        }

        $this->setAttribute('branch_id', $branchId);
        // With every permission opened, a branch without a role of its own keeps the employee's own role.
        $this->setAttribute('role_id', $this->roleIdForBranch($branchId) ?? ($this->hasOpenPermissions() ? $this->homeRoleId : null));
        $this->syncOriginalAttributes(['branch_id', 'role_id']);
        $this->unsetRelation('role');

        return true;
    }

    /**
     * Branches of the store whose selling prices this user may change.
     * Owners: every branch. Employees: the branches they work in where they hold `products.price.edit`
     * or `products.branch_prices.edit`, plus the branches ticked for their role on the roles screen.
     *
     * @return list<int>
     */
    public function priceEditableBranchIds(?int $tenantId = null): array
    {
        $tenantId ??= (int) (session('active_tenant_id') ?: $this->tenant_id);

        if (! $tenantId) {
            return [];
        }

        $branches = DB::table('branches')->where('tenant_id', $tenantId);

        if ($this->isSaaSAdmin() || $this->isTenantOwner()) {
            return array_values($branches->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all());
        }

        if ((int) $this->tenant_id !== $tenantId) {
            return [];
        }

        $branchIds = [];

        $workBranchIds = $this->homeBranchId() ? $this->workingBranchIds() : array_filter([$this->activeBranchId()]);
        foreach ($workBranchIds as $workBranchId) {
            if ($this->hasPermission('products.branch_prices.edit', $workBranchId) || $this->hasPermission('products.price.edit', $workBranchId)) {
                $branchIds[] = (int) $workBranchId;
            }
        }

        if ($this->role_id) {
            $grantedBranchIds = DB::table('role_price_branches')
                ->join('roles', 'roles.id', '=', 'role_price_branches.role_id')
                ->where('role_price_branches.tenant_id', $tenantId)
                ->where('roles.tenant_id', $tenantId)
                ->where('role_price_branches.role_id', $this->role_id)
                ->pluck('role_price_branches.branch_id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            $branchIds = [...$branchIds, ...$grantedBranchIds];
        }

        if ($branchIds === []) {
            return [];
        }

        return array_values($branches->whereIn('id', array_unique($branchIds))->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    public function canEditBranchPrice(?int $branchId, ?int $tenantId = null): bool
    {
        return $branchId !== null && in_array($branchId, $this->priceEditableBranchIds($tenantId), true);
    }

    public function canEditAnyBranchPrice(?int $tenantId = null): bool
    {
        return $this->priceEditableBranchIds($tenantId) !== [];
    }

    public function loadRolePermissions(): void
    {
        if ($this->isSaaSAdmin() || $this->isTenantOwner()) {
            return;
        }

        $this->load([
            'role' => fn ($query) => $query->where('tenant_id', $this->tenant_id),
            'role.permissions',
        ]);
    }
}
