<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Which records an employee may see and change, per area and per branch.
 *
 * By default an employee works on the sales, POS invoices and vouchers they created, on every return and
 * purchase of the branches they work in, sees reports of those branches and statements of every branch.
 * Two permissions widen this: «records.view_other_employees» opens every record of the branches they work
 * in, «records.view_other_branches» opens the other branches too. The store owner always has everything.
 *
 * Levels: «none» sees nothing, «view» sees and prints everything, «own» works only on the records
 * the employee created, «full» works on every record of the branch.
 */
class DataScope
{
    public const NONE = 'none';

    public const VIEW = 'view';

    public const OWN = 'own';

    public const FULL = 'full';

    public const VIEW_OTHER_EMPLOYEES = 'records.view_other_employees';

    public const VIEW_OTHER_BRANCHES = 'records.view_other_branches';

    /** @var array<string, string> area => label */
    public const AREAS = [
        'sales' => 'فواتير المبيعات',
        'pos' => 'فواتير نقطة البيع',
        'returns' => 'المردودات',
        'purchases' => 'فواتير المشتريات',
        'receipts' => 'سندات القبض',
        'payments' => 'سندات الصرف',
        'notes' => 'إشعارات دائن ومدين',
        'reports' => 'التقارير',
        'statement' => 'كشف حساب الزبائن والموردين',
    ];

    /**
     * Levels without the two permissions, in the branches the employee works in («own») and elsewhere.
     *
     * @var array<string, array{own: string, other: string}>
     */
    public const DEFAULTS = [
        'sales' => ['own' => self::OWN, 'other' => self::NONE],
        'pos' => ['own' => self::OWN, 'other' => self::NONE],
        'returns' => ['own' => self::FULL, 'other' => self::NONE],
        'purchases' => ['own' => self::FULL, 'other' => self::NONE],
        // Vouchers: the ones the employee wrote, in any branch.
        'receipts' => ['own' => self::OWN, 'other' => self::OWN],
        'payments' => ['own' => self::OWN, 'other' => self::OWN],
        'notes' => ['own' => self::OWN, 'other' => self::OWN],
        'reports' => ['own' => self::VIEW, 'other' => self::NONE],
        'statement' => ['own' => self::VIEW, 'other' => self::VIEW],
    ];

    public static function unrestricted(?User $user): bool
    {
        return ! $user || $user->isTenantOwner() || $user->isSaaSAdmin() || $user->hasOpenPermissions();
    }

    /**
     * The employee's level in every branch of the store for one area.
     *
     * @return array<int, string> branch id => level
     */
    public function branchLevels(User $user, string $area): array
    {
        $branchIds = Branch::withoutGlobalScopes()->where('tenant_id', $user->tenant_id)->orderBy('id')->pluck('id');
        if (self::unrestricted($user)) {
            return $branchIds->mapWithKeys(fn ($id): array => [(int) $id => self::FULL])->all();
        }

        $default = self::DEFAULTS[$area];
        $isRecordArea = ! in_array($area, ['reports', 'statement'], true);
        $seesOtherBranches = $user->hasPermission(self::VIEW_OTHER_BRANCHES);
        $seesOthersHere = $user->hasPermission(self::VIEW_OTHER_EMPLOYEES);
        $levels = [];
        foreach ($branchIds as $branchId) {
            $branchId = (int) $branchId;
            if ($this->isOwnBranch($user, $branchId)) {
                $levels[$branchId] = $isRecordArea && $user->hasPermission(self::VIEW_OTHER_EMPLOYEES, $branchId) ? self::FULL : $default['own'];
            } elseif (! $seesOtherBranches) {
                $levels[$branchId] = $default['other'];
            } else {
                $levels[$branchId] = ! $isRecordArea ? self::VIEW : ($seesOthersHere ? self::FULL : self::OWN);
            }
        }

        return $levels;
    }

    /** A branch the employee works in; one not tied to a branch works in every branch. */
    private function isOwnBranch(User $user, int $branchId): bool
    {
        return ! $user->homeBranchId() || $user->canWorkInBranch($branchId);
    }

    /**
     * The level for records that have no branch: they follow the employee's own branch.
     *
     * @param  array<int, string>  $levels
     */
    private function ownBranchLevel(User $user, string $area, array $levels): string
    {
        return $user->homeBranchId()
            ? ($levels[$user->homeBranchId()] ?? self::NONE)
            : self::DEFAULTS[$area]['own'];
    }

    public function level(User $user, string $area, ?int $branchId): string
    {
        if (self::unrestricted($user)) {
            return self::FULL;
        }
        $levels = $this->branchLevels($user, $area);

        return $branchId === null
            ? $this->ownBranchLevel($user, $area, $levels)
            : ($levels[$branchId] ?? self::NONE);
    }

    /**
     * Branches where the employee sees anything in this area; null means every branch (no restriction).
     *
     * @return list<int>|null
     */
    public function visibleBranchIds(User $user, string $area): ?array
    {
        if (self::unrestricted($user)) {
            return null;
        }
        $levels = $this->branchLevels($user, $area);
        $visible = array_keys(array_filter($levels, fn (string $level): bool => $level !== self::NONE));

        return count($visible) === count($levels) && $levels !== [] && ! in_array(self::OWN, $levels, true)
            ? null
            : $visible;
    }

    /**
     * Branches where the employee may create records in this area (own or full).
     *
     * @return list<int>
     */
    public function creatableBranchIds(User $user, string $area): array
    {
        return array_keys(array_filter(
            $this->branchLevels($user, $area),
            fn (string $level): bool => in_array($level, [self::OWN, self::FULL], true),
        ));
    }

    /**
     * Limits a query to the records the employee may see: «view» and «full» branches whole, «own» branches
     * only for the records they created, nothing elsewhere.
     *
     * @template TQuery of Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public function apply(Builder $query, ?User $user, string $area, string $branchColumn = 'branch_id', string $creatorColumn = 'created_by'): Builder
    {
        if (self::unrestricted($user)) {
            return $query;
        }
        $levels = $this->branchLevels($user, $area);
        $whole = array_keys(array_filter($levels, fn (string $level): bool => in_array($level, [self::VIEW, self::FULL], true)));
        $own = array_keys(array_filter($levels, fn (string $level): bool => $level === self::OWN));
        $ownBranchLevel = $this->ownBranchLevel($user, $area, $levels);

        $query->where(function (Builder $visible) use ($whole, $own, $ownBranchLevel, $branchColumn, $creatorColumn, $user): void {
            $visible->whereRaw('1 = 0');
            if ($whole !== []) {
                $visible->orWhereIn($branchColumn, $whole);
            }
            if ($own !== []) {
                $visible->orWhere(fn (Builder $mine) => $mine->whereIn($branchColumn, $own)->where($creatorColumn, $user->id));
            }
            // Records without a branch follow the employee's own branch.
            if (in_array($ownBranchLevel, [self::VIEW, self::FULL], true)) {
                $visible->orWhereNull($branchColumn);
            } elseif ($ownBranchLevel === self::OWN) {
                $visible->orWhere(fn (Builder $mine) => $mine->whereNull($branchColumn)->where($creatorColumn, $user->id));
            }
        });

        return $query;
    }

    public function canView(?User $user, string $area, ?int $branchId, ?int $createdBy): bool
    {
        if (self::unrestricted($user)) {
            return true;
        }
        $level = $this->level($user, $area, $branchId);

        return in_array($level, [self::VIEW, self::FULL], true)
            || ($level === self::OWN && (int) $createdBy === (int) $user->id);
    }

    /** Editing, deleting and adding payments to an existing record. */
    public function canChange(?User $user, string $area, ?int $branchId, ?int $createdBy): bool
    {
        if (self::unrestricted($user)) {
            return true;
        }
        $level = $this->level($user, $area, $branchId);

        return $level === self::FULL || ($level === self::OWN && (int) $createdBy === (int) $user->id);
    }

    /** A short reason to show when the scope refuses a record. */
    public static function refusal(string $area): string
    {
        return 'لا تملك صلاحية على '.self::AREAS[$area].' في هذا الفرع أو لهذه الفاتورة.';
    }
}
