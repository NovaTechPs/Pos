<?php

use Livewire\Component;
use Livewire\Attributes\On;
use App\Models\User;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Branch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Models\Tenant;

new class extends Component
{
    /*
    |--------------------------------------------------------------------------
    | Data
    |--------------------------------------------------------------------------
    */

    public $employees = [];
    public $employeeProfiles = [];
    public $roles = [];
    public $branches = [];

    /*
    |--------------------------------------------------------------------------
    | Form
    |--------------------------------------------------------------------------
    */

    public $user_id = null;

    public string $email = '';
    public string $password = '';

    public $employee_profile_id = null;
    public $branch_id = null;
    public $role_id = null;

    /**
     * The employee's own data scope per branch and area; an empty value follows the job.
     *
     * @var array<int|string, array<string, string>>
     */
    public array $branchScopes = [];

    /**
     * Branches, besides their own, the employee may switch to and work in.
     *
     * @var list<int|string>
     */
    public array $extraBranchIds = [];

    /**
     * Permissions changed for this employee per branch: «grant» adds one the job lacks, «deny» withdraws
     * one the job gives; an empty value follows the job.
     *
     * @var array<int|string, array<int|string, string>>
     */
    public array $branchPermissions = [];

    /** The branch whose permissions are open in the form. */
    public $permissionBranchId = null;

    public string $permissionSearch = '';

    public bool $is_active = true;

    /** A partner is another store owner: full permissions, and a salary like any employee. */
    public bool $is_partner = false;

    /*
    |--------------------------------------------------------------------------
    | UI
    |--------------------------------------------------------------------------
    */

    public bool $showModal = false;
    public bool $isEditing = false;

    /*
    |--------------------------------------------------------------------------
    | Filters
    |--------------------------------------------------------------------------
    */

    public string $search = '';
    public string $statusFilter = 'all';
    public string $branchFilter = 'all';

    /*
    |--------------------------------------------------------------------------
    | Lifecycle
    |--------------------------------------------------------------------------
    */

    public function mount(): void
    {
        $this->loadData();
    }

    /*
    |--------------------------------------------------------------------------
    | Tenant
    |--------------------------------------------------------------------------
    */

    private function getTenantId(): ?int
    {
        $tenantId = session('active_tenant_id');

        return $tenantId ? (int) $tenantId : null;
    }

    /*
    |--------------------------------------------------------------------------
    | Validation
    |--------------------------------------------------------------------------
    */

    protected function rules(): array
    {
        $tenantId = $this->getTenantId();

        return [
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($this->user_id),
            ],

            'password' => [
                $this->isEditing ? 'nullable' : 'required',
                'string',
                'min:8',
            ],

            'branch_id' => [
                'required',
                'integer',
                Rule::exists('branches', 'id')
                    ->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],

            'employee_profile_id' => [
                'required',
                'integer',
                Rule::exists('employees', 'id')->where(function ($query) use ($tenantId): void {
                    $query->where('tenant_id', $tenantId)
                        ->where(function ($query): void {
                            $query->whereNull('user_id');

                            if ($this->user_id) {
                                $query->orWhere('user_id', $this->user_id);
                            }
                        });
                }),
            ],

            'role_id' => [
                $this->is_partner && $this->actorIsOwner() ? 'nullable' : 'required',
                'integer',
                Rule::exists('roles', 'id')
                    ->where(fn ($query) => $query->where('tenant_id', $tenantId)),
            ],

            'is_active' => [
                'boolean',
            ],

        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Load Data
    |--------------------------------------------------------------------------
    */

    #[On('tenant-changed')]
    public function loadData(): void
    {
        $this->resetValidation();

        $tenantId = $this->getTenantId();

        if (!$tenantId) {
            $this->employees = collect();
            $this->employeeProfiles = collect();
            $this->roles = collect();
            $this->branches = collect();

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Employees
        |--------------------------------------------------------------------------
        */

        $this->employees = User::query()
            ->with([
                'role:id,name',
                'branch:id,name',
            ])
            ->where('tenant_id', $tenantId)
            ->when(! $this->actorIsOwner(), fn ($query) => $query->where('is_owner', false))

            ->when(
                filled(trim($this->search)),
                function ($query) {
                    $search = trim($this->search);

                    $query->where(function ($query) use ($search) {
                        $query
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhereHas('role', function ($roleQuery) use ($search) {
                                $roleQuery->where(
                                    'name',
                                    'like',
                                    "%{$search}%"
                                );
                            })
                            ->orWhereHas('branch', function ($branchQuery) use ($search) {
                                $branchQuery->where(
                                    'name',
                                    'like',
                                    "%{$search}%"
                                );
                            });
                    });
                }
            )

            ->when(
                $this->statusFilter === 'active',
                fn ($query) => $query->where('is_active', true)
            )

            ->when(
                $this->statusFilter === 'inactive',
                fn ($query) => $query->where('is_active', false)
            )

            ->when(
                $this->branchFilter !== 'all',
                fn ($query) => $query->where(
                    'branch_id',
                    $this->branchFilter
                )
            )

            ->orderBy('name')
            ->get();

        /*
        |--------------------------------------------------------------------------
        | Roles
        |--------------------------------------------------------------------------
        */

        $this->roles = Role::query()
            ->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get();

        /*
        |--------------------------------------------------------------------------
        | Branches
        |--------------------------------------------------------------------------
        */

        $this->branches = Branch::query()
            ->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get();

        $this->employeeProfiles = Employee::query()
            ->where('tenant_id', $tenantId)
            ->whereNull('user_id')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();
    }

    /*
    |--------------------------------------------------------------------------
    | Filters
    |--------------------------------------------------------------------------
    */

    public function updatedSearch(): void
    {
        $this->loadData();
    }

    public function updatedStatusFilter(): void
    {
        $this->loadData();
    }

    public function updatedBranchFilter(): void
    {
        $this->loadData();
    }

    public function updatedEmployeeProfileId(): void
    {
        $profile = Employee::query()
            ->where('tenant_id', $this->getTenantId())
            ->whereKey($this->employee_profile_id)
            ->first();

        if ($profile?->branch_id) {
            $this->branch_id = $profile->branch_id;
        }
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->statusFilter = 'all';
        $this->branchFilter = 'all';

        $this->loadData();
    }

    /*
    |--------------------------------------------------------------------------
    | Modal
    |--------------------------------------------------------------------------
    */

    public function openCreateModal(): void
    {
        $this->resetInputFields();

        $this->isEditing = false;
        $this->showModal = true;
    }

    public function edit(int $id): void
    {
        $tenantId = $this->getTenantId();

        if (!$tenantId) {
            $this->flashError('يرجى اختيار المتجر أولاً.');

            return;
        }

        $employee = User::query()
            ->where('tenant_id', $tenantId)
            ->when(! $this->actorIsOwner(), fn ($query) => $query->where('is_owner', false))
            ->findOrFail($id);

        $this->user_id = $employee->id;
        $this->is_partner = (bool) $employee->is_owner;
        $this->email = $employee->email;
        $this->role_id = $employee->role_id;
        $this->is_active = (bool) $employee->is_active;
        $linkedProfile = Employee::query()->where('user_id', $employee->id)->first();
        $this->employee_profile_id = $linkedProfile?->id;
        $this->branch_id = $linkedProfile?->branch_id ?? $employee->branch_id;
        $this->branchScopes = [];
        foreach (\App\Models\UserBranchScope::query()->where('user_id', $employee->id)->get() as $override) {
            $this->branchScopes[$override->branch_id][$override->area] = $override->level;
        }
        $this->extraBranchIds = \App\Models\UserBranch::query()->where('user_id', $employee->id)
            ->where('branch_id', '!=', (int) $this->branch_id)->pluck('branch_id')->map(fn ($id): string => (string) $id)->all();
        $this->branchPermissions = [];
        foreach (\App\Models\UserBranchPermission::query()->where('user_id', $employee->id)->get() as $override) {
            $this->branchPermissions[$override->branch_id][$override->permission_id] = $override->is_granted ? 'grant' : 'deny';
        }
        $this->permissionBranchId = $this->branch_id;

        if ($linkedProfile && !$this->employeeProfiles->contains('id', $linkedProfile->id)) {
            $this->employeeProfiles->push($linkedProfile);
        }

        $this->password = '';

        $this->resetValidation();

        $this->isEditing = true;
        $this->showModal = true;
    }

    public function closeModal(): void
    {
        $this->showModal = false;

        $this->resetInputFields();
    }

    /*
    |--------------------------------------------------------------------------
    | Save
    |--------------------------------------------------------------------------
    */

    private function actorIsOwner(): bool
    {
        return (bool) auth()->user()?->isTenantOwner();
    }

    public function save(): void
    {
        $this->authorize($this->user_id ? 'employees.edit' : 'employees.create');
        $tenantId = $this->getTenantId();

        if (!$tenantId) {
            $this->flashError(
                'يرجى اختيار متجر أولاً لتتمكن من إدارة الموظفين.'
            );

            return;
        }

        if ($this->user_id && ! $this->is_partner) {
            $target = User::query()->where('tenant_id', $tenantId)->where('is_owner', true)->find($this->user_id);
            $isFounder = $target && (int) Tenant::query()->whereKey($tenantId)->value('owner_id') === (int) $target->id;
            if ($target && ((int) $target->id === (int) auth()->id() || $isFounder)) {
                $this->addError('is_partner', 'لا يمكن إلغاء صفة صاحب المتجر عن حسابك أو عن مؤسس المتجر.');

                return;
            }
        }

        $validated = $this->validate();

        /*
        |--------------------------------------------------------------------------
        | Create
        |--------------------------------------------------------------------------
        */

        $existingUserId = $this->user_id;

        DB::transaction(function () use ($validated, $tenantId, $existingUserId): void {
            $profile = Employee::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($validated['employee_profile_id'])
                ->where(function ($query) use ($existingUserId): void {
                    $query->whereNull('user_id');

                    if ($existingUserId) {
                        $query->orWhere('user_id', $existingUserId);
                    }
                })
                ->lockForUpdate()
                ->firstOrFail();

            if (!$this->isEditing) {
                $employee = new User();
                $employee->tenant_id = $tenantId;
                $employee->type = 'tenant_user';
                $employee->is_owner = false;
            } else {
                $employee = User::query()
                    ->where('tenant_id', $tenantId)
                    ->when(! $this->actorIsOwner(), fn ($query) => $query->where('is_owner', false))
                    ->findOrFail($this->user_id);
            }

            // Only an owner can make or keep a partner, and nobody can lock themselves or the store's founder out.
            $makePartner = $this->actorIsOwner() && $this->is_partner;
            $isSelf = (int) $employee->id === (int) auth()->id();
            $isFounder = $employee->exists && (int) Tenant::query()->whereKey($tenantId)->value('owner_id') === (int) $employee->id;
            if ($employee->is_owner && ! $makePartner && ($isSelf || $isFounder)) {
                throw ValidationException::withMessages(['is_partner' => 'لا يمكن إلغاء صفة صاحب المتجر عن حسابك أو عن مؤسس المتجر.']);
            }
            if ($isSelf && ! $validated['is_active']) {
                throw ValidationException::withMessages(['is_active' => 'لا يمكنك تعطيل حسابك.']);
            }
            $employee->is_owner = $makePartner;

            $employee->name = trim($profile->first_name.' '.$profile->last_name);
            $employee->email = $validated['email'];
            $employee->branch_id = $validated['branch_id'];
            $employee->role_id = $validated['role_id'] ?? null;
            $employee->is_active = $validated['is_active'];

            if (filled($validated['password'] ?? null)) {
                $employee->password = Hash::make($validated['password']);
            }

            $employee->save();

            Employee::query()
                ->where('user_id', $employee->id)
                ->where('id', '!=', $profile->id)
                ->update(['user_id' => null]);

            $profile->user_id = $employee->id;
            $profile->branch_id = $employee->branch_id;
            $profile->save();

            $this->saveBranchScopes($employee, $tenantId);
            $this->saveBranchAccess($employee, $tenantId);

        });

        $message = $this->isEditing
            ? 'تم تحديث بيانات الموظف بنجاح.'
            : 'تم إضافة الموظف بنجاح.';

        $this->closeModal();
        $this->loadData();

        session()->flash('message', $message);
    }

    /*
    |--------------------------------------------------------------------------
    | Delete
    |--------------------------------------------------------------------------
    */

    public function delete(int $id): void
    {
        $this->authorize('employees.delete');
        $tenantId = $this->getTenantId();

        if (!$tenantId) {
            $this->flashError('يرجى اختيار المتجر أولاً.');

            return;
        }

        $employee = User::query()
            ->where('tenant_id', $tenantId)
            ->where('is_owner', false)
            ->findOrFail($id);

        $employee->delete();

        $this->loadData();

        session()->flash(
            'message',
            'تم إزالة حساب الموظف بنجاح.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */


    private function resetInputFields(): void
    {
        $this->user_id = null;

        $this->email = '';
        $this->password = '';

        $this->employee_profile_id = null;
        $this->is_partner = false;
        $this->branch_id = null;
        $this->role_id = null;
        $this->branchScopes = [];
        $this->extraBranchIds = [];
        $this->branchPermissions = [];
        $this->permissionBranchId = null;
        $this->permissionSearch = '';

        $this->is_active = true;

        $this->resetValidation();
    }

    /** Keeps only real overrides: a known branch, a known area and a level that area accepts. */
    private function saveBranchScopes(User $employee, int $tenantId): void
    {
        \App\Models\UserBranchScope::query()->where('user_id', $employee->id)->delete();
        if ($employee->is_owner) {
            return;
        }
        $branchIds = \App\Models\Branch::query()->where('tenant_id', $tenantId)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        foreach ($this->branchScopes as $branchId => $areas) {
            if (! in_array((int) $branchId, $branchIds, true) || ! is_array($areas)) {
                continue;
            }
            foreach ($areas as $area => $level) {
                $accepted = \App\Services\DataScope::AREAS[$area][1] ?? [];
                if ($level === '' || $level === null || ! in_array($level, $accepted, true)) {
                    continue;
                }
                \App\Models\UserBranchScope::query()->create([
                    'tenant_id' => $tenantId, 'user_id' => $employee->id, 'branch_id' => (int) $branchId,
                    'area' => $area, 'level' => $level,
                ]);
            }
        }
    }

    /**
     * Saves the extra branches the employee works in and, for whoever may set permissions,
     * the permissions granted or withdrawn in each branch. A partner has everything everywhere.
     */
    private function saveBranchAccess(User $employee, int $tenantId): void
    {
        $branchIds = Branch::query()->where('tenant_id', $tenantId)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $homeBranchId = (int) $employee->branch_id;

        \App\Models\UserBranch::query()->where('user_id', $employee->id)->delete();
        if (! $employee->is_owner) {
            $extraBranchIds = collect($this->extraBranchIds)->map(fn ($id): int => (int) $id)
                ->filter(fn (int $id): bool => $id !== $homeBranchId && in_array($id, $branchIds, true))->unique();
            foreach ($extraBranchIds as $branchId) {
                \App\Models\UserBranch::query()->create(['tenant_id' => $tenantId, 'user_id' => $employee->id, 'branch_id' => $branchId]);
            }
        }

        if (! auth()->user()?->can('roles.permissions')) {
            return;
        }

        \App\Models\UserBranchPermission::query()->where('user_id', $employee->id)->delete();
        if ($employee->is_owner) {
            return;
        }
        $permissionIds = \App\Models\Permission::query()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        foreach ($this->branchPermissions as $branchId => $permissions) {
            if (! in_array((int) $branchId, $branchIds, true) || ! is_array($permissions)) {
                continue;
            }
            foreach ($permissions as $permissionId => $choice) {
                if (! in_array($choice, ['grant', 'deny'], true) || ! in_array((int) $permissionId, $permissionIds, true)) {
                    continue;
                }
                \App\Models\UserBranchPermission::query()->create([
                    'tenant_id' => $tenantId, 'user_id' => $employee->id, 'branch_id' => (int) $branchId,
                    'permission_id' => (int) $permissionId, 'is_granted' => $choice === 'grant',
                ]);
            }
        }
    }

    /** Clears every change made for this employee in the branch open in the form. */
    public function resetBranchPermissions(): void
    {
        unset($this->branchPermissions[(int) $this->permissionBranchId]);
    }

    /**
     * Permissions grouped for the branch permissions panel.
     *
     * @return \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<int, \App\Models\Permission>>
     */
    public function permissionGroups(): \Illuminate\Support\Collection
    {
        $search = trim($this->permissionSearch);

        return \App\Models\Permission::query()
            ->orderBy('group')->orderBy('display_name')
            ->get(['id', 'name', 'display_name', 'group'])
            ->filter(fn ($permission): bool => $search === ''
                || str_contains(mb_strtolower(__($permission->display_name)), mb_strtolower($search))
                || str_contains($permission->name, $search))
            ->groupBy('group');
    }

    private function flashError(string $message): void
    {
        session()->flash('error', $message);
    }

    /*
    |--------------------------------------------------------------------------
    | Render
    |--------------------------------------------------------------------------
    */

    public function render()
    {
        return $this->view()->layout('layouts::tenant');
    }
};

?>

<flux:main data-search-nav class="space-y-6">

    {{-- ============================================================
        HEADER
    ============================================================= --}}

    <div class="space-y-5">

        <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">

            <div class="min-w-0">

                <div class="flex items-center gap-3">

                    <div
                        class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-zinc-900 text-white shadow-sm dark:bg-white dark:text-zinc-900"
                    >
                        <flux:icon.users class="size-5" />
                    </div>

                    <div class="min-w-0">

                        <flux:heading
                            size="xl"
                            level="1"
                            class="truncate"
                        >
                            إدارة الموظفين
                        </flux:heading>

                        <flux:subheading class="mt-1">
                            إدارة حسابات الموظفين وتعيين الفروع والأدوار والصلاحيات.
                        </flux:subheading>

                    </div>

                </div>

            </div>

            <flux:button
                variant="primary"
                icon="user-plus"
                wire:click="openCreateModal"
                wire:loading.attr="disabled"
                wire:target="openCreateModal"
                class="shrink-0"
            >
                إضافة موظف جديد
            </flux:button>

        </div>

        {{-- ========================================================
            FLASH MESSAGES
        ========================================================= --}}

        @if (session()->has('message'))

            <div
                class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-300"
            >
                <div class="flex items-center gap-2">

                    <flux:icon.check-circle class="size-5 shrink-0" />

                    <span>
                        {{ session('message') }}
                    </span>

                </div>
            </div>

        @endif

        @if (session()->has('error'))

            <div
                class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900/50 dark:bg-red-950/30 dark:text-red-300"
            >
                <div class="flex items-center gap-2">

                    <flux:icon.exclamation-triangle class="size-5 shrink-0" />

                    <span>
                        {{ session('error') }}
                    </span>

                </div>
            </div>

        @endif

    </div>


    {{-- ============================================================
        STATISTICS
    ============================================================= --}}

    @php
        $totalEmployees = $employees->count();
        $activeEmployees = $employees->where('is_active', true)->count();
        $inactiveEmployees = $employees->where('is_active', false)->count();
    @endphp

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">

        {{-- Total --}}

        <div
            class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-800 dark:bg-zinc-900"
        >
            <div class="flex items-center justify-between">

                <div>

                    <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">
                        إجمالي الموظفين
                    </p>

                    <p class="mt-2 text-2xl font-semibold text-zinc-900 dark:text-white">
                        {{ $totalEmployees }}
                    </p>

                </div>

                <div
                    class="flex h-11 w-11 items-center justify-center rounded-xl bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                >
                    <flux:icon.users class="size-5" />
                </div>

            </div>
        </div>

        {{-- Active --}}

        <div
            class="rounded-2xl border border-emerald-200/70 bg-emerald-50/60 p-5 shadow-sm dark:border-emerald-900/50 dark:bg-emerald-950/20"
        >
            <div class="flex items-center justify-between">

                <div>

                    <p class="text-sm font-medium text-emerald-700 dark:text-emerald-400">
                        الموظفون النشطون
                    </p>

                    <p class="mt-2 text-2xl font-semibold text-emerald-800 dark:text-emerald-300">
                        {{ $activeEmployees }}
                    </p>

                </div>

                <div
                    class="flex h-11 w-11 items-center justify-center rounded-xl bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300"
                >
                    <flux:icon.check-circle class="size-5" />
                </div>

            </div>
        </div>

        {{-- Inactive --}}

        <div
            class="rounded-2xl border border-zinc-200 bg-zinc-50 p-5 shadow-sm dark:border-zinc-800 dark:bg-zinc-900"
        >
            <div class="flex items-center justify-between">

                <div>

                    <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">
                        الحسابات المعطلة
                    </p>

                    <p class="mt-2 text-2xl font-semibold text-zinc-700 dark:text-zinc-300">
                        {{ $inactiveEmployees }}
                    </p>

                </div>

                <div
                    class="flex h-11 w-11 items-center justify-center rounded-xl bg-zinc-200 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400"
                >
                    <flux:icon.user-minus class="size-5" />
                </div>

            </div>
        </div>

    </div>


    {{-- ============================================================
        FILTERS
    ============================================================= --}}

    <div
        class="rounded-2xl border border-zinc-200 bg-white p-4 shadow-sm dark:border-zinc-800 dark:bg-zinc-900"
    >

        <div class="flex flex-col gap-3 lg:flex-row lg:items-center">

            {{-- Search --}}

            <div class="min-w-0 flex-1">

                <div class="relative">

                    <flux:input
                        data-search-input wire:model.live.debounce.350ms="search"
                        icon="magnifying-glass"
                        placeholder="ابحث بالاسم أو البريد أو الفرع أو الدور..."
                    />

                </div>

            </div>


            {{-- Status --}}

            <div class="w-full lg:w-44">

                <flux:select wire:model.live="statusFilter">

                    <option value="all">
                        كل الحالات
                    </option>

                    <option value="active">
                        نشط فقط
                    </option>

                    <option value="inactive">
                        معطل فقط
                    </option>

                </flux:select>

            </div>


            {{-- Branch --}}

            <div class="w-full lg:w-52">

                <flux:select wire:model.live="branchFilter">

                    <option value="all">
                        كل الفروع
                    </option>

                    @foreach ($branches as $branch)

                        <option value="{{ $branch->id }}">
                            {{ $branch->name }}
                        </option>

                    @endforeach

                </flux:select>

            </div>


            {{-- Clear --}}

            @if (
                filled($search) ||
                $statusFilter !== 'all' ||
                $branchFilter !== 'all'
            )

                <flux:button
                    variant="ghost"
                    icon="x-mark"
                    wire:click="clearFilters"
                    wire:loading.attr="disabled"
                    wire:target="clearFilters"
                    class="shrink-0"
                >
                    مسح
                </flux:button>

            @endif

        </div>

        <div class="mt-3 flex items-center justify-between gap-3 text-xs text-zinc-500">

            <span>
                عرض {{ $employees->count() }} موظف
            </span>

            <span
                wire:loading
                wire:target="search,statusFilter,branchFilter,clearFilters"
                class="inline-flex items-center gap-2"
            >
                <flux:icon.arrow-path class="size-3.5 animate-spin" />
                جاري تحديث النتائج...
            </span>

        </div>

    </div>


    {{-- ============================================================
        EMPLOYEES TABLE
    ============================================================= --}}

    <div
        class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-sm dark:border-zinc-800 dark:bg-zinc-900"
    >

        <flux:table>

            <flux:table.columns>

                <flux:table.column>
                    الموظف
                </flux:table.column>

                <flux:table.column>
                    البريد الإلكتروني
                </flux:table.column>

                <flux:table.column>
                    الفرع
                </flux:table.column>

                <flux:table.column>
                    الدور الوظيفي
                </flux:table.column>

                <flux:table.column align="center">
                    الحالة
                </flux:table.column>

                <flux:table.column align="end">
                    الإجراءات
                </flux:table.column>

            </flux:table.columns>


            <flux:table.rows>

                @forelse ($employees as $employee)

                    <flux:table.row data-search-option
                        wire:key="employee-{{ $employee->id }}"
                    >

                        {{-- Employee --}}

                        <flux:table.cell>

                            <div class="flex items-center gap-3">

                                <div
                                    class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-zinc-100 text-sm font-semibold text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                                >
                                    {{ mb_strtoupper(mb_substr($employee->name, 0, 1)) }}
                                </div>

                                <div class="min-w-0">

                                    <div class="font-medium text-zinc-900 dark:text-white">
                                        {{ $employee->name }}
                                    </div>

                                    <div class="mt-0.5 text-xs text-zinc-400">
                                        #{{ $employee->id }}
                                    </div>

                                </div>

                            </div>

                        </flux:table.cell>


                        {{-- Email --}}

                        <flux:table.cell>

                            <span class="text-sm text-zinc-600 dark:text-zinc-300">
                                {{ $employee->email }}
                            </span>

                        </flux:table.cell>


                        {{-- Branch --}}

                        <flux:table.cell>

                            @if ($employee->branch)

                                <flux:badge
                                    size="sm"
                                    variant="subtle"
                                    color="zinc"
                                >
                                    {{ $employee->branch->name }}
                                </flux:badge>

                            @else

                                <span class="text-xs text-zinc-400">
                                    غير محدد
                                </span>

                            @endif

                        </flux:table.cell>


                        {{-- Role --}}

                        <flux:table.cell>

                            @if ($employee->is_owner)
                                <span class="me-1 inline-flex rounded-full bg-amber-100 px-2 py-0.5 text-xs font-black text-amber-800">صاحب متجر</span>
                            @endif
                            @if ($employee->role)

                                <flux:badge
                                    size="sm"
                                    variant="subtle"
                                    color="indigo"
                                >
                                    {{ $employee->role->name }}
                                </flux:badge>

                            @else

                                <span class="text-xs text-zinc-400">
                                    بدون دور
                                </span>

                            @endif

                        </flux:table.cell>


                        {{-- Status --}}

                        <flux:table.cell align="center">

                            @if ($employee->is_active)

                                <flux:badge
                                    size="sm"
                                    color="emerald"
                                    variant="solid"
                                >
                                    <span class="mr-1 inline-block size-1.5 rounded-full bg-white"></span>
                                    نشط
                                </flux:badge>

                            @else

                                <flux:badge
                                    size="sm"
                                    color="zinc"
                                    variant="solid"
                                >
                                    معطل
                                </flux:badge>

                            @endif

                        </flux:table.cell>


                        {{-- Actions --}}

                        <flux:table.cell align="end">

                            <div class="flex items-center justify-end gap-1">

                                <flux:button
                                    variant="ghost"
                                    size="sm"
                                    icon="pencil-square"
                                    data-search-open wire:click="edit({{ $employee->id }})"
                                    wire:loading.attr="disabled"
                                    wire:target="edit({{ $employee->id }})"
                                    title="تعديل الموظف"
                                />

                                <flux:button
                                    variant="ghost"
                                    size="sm"
                                    icon="trash"
                                    class="text-red-500 hover:bg-red-50 dark:hover:bg-red-950/30"
                                    wire:click="delete({{ $employee->id }})"
                                    wire:confirm="هل أنت متأكد من إزالة حساب هذا الموظف؟"
                                    wire:loading.attr="disabled"
                                    wire:target="delete({{ $employee->id }})"
                                    title="حذف الموظف"
                                />

                            </div>

                        </flux:table.cell>

                    </flux:table.row>

                @empty

                    <flux:table.row>

                        <flux:table.cell
                            colspan="6"
                            align="center"
                            class="py-16"
                        >

                            <div class="mx-auto flex max-w-md flex-col items-center">

                                <div
                                    class="mb-4 flex h-16 w-16 items-center justify-center rounded-2xl bg-zinc-100 text-zinc-400 dark:bg-zinc-800"
                                >
                                    <flux:icon.users class="size-8" />
                                </div>

                                @if (
                                    filled($search) ||
                                    $statusFilter !== 'all' ||
                                    $branchFilter !== 'all'
                                )

                                    <flux:heading size="lg">
                                        لا توجد نتائج
                                    </flux:heading>

                                    <p class="mt-2 text-sm text-zinc-500">
                                        لم نجد موظفين يطابقون معايير البحث والفلاتر الحالية.
                                    </p>

                                    <flux:button
                                        variant="ghost"
                                        class="mt-4"
                                        wire:click="clearFilters"
                                    >
                                        مسح الفلاتر
                                    </flux:button>

                                @else

                                    <flux:heading size="lg">
                                        لا يوجد موظفون بعد
                                    </flux:heading>

                                    <p class="mt-2 text-sm text-zinc-500">
                                        أضف أول موظف إلى المتجر وعيّن له الفرع والدور المناسب.
                                    </p>

                                    <flux:button
                                        variant="primary"
                                        icon="user-plus"
                                        class="mt-4"
                                        wire:click="openCreateModal"
                                    >
                                        إضافة أول موظف
                                    </flux:button>

                                @endif

                            </div>

                        </flux:table.cell>

                    </flux:table.row>

                @endforelse

            </flux:table.rows>

        </flux:table>

    </div>


    {{-- ============================================================
        CREATE / EDIT MODAL
    ============================================================= --}}

    <flux:modal
        wire:model="showModal"
        class="md:w-[680px]"
    >

        <form
            wire:submit="save"
            class="space-y-6"
        >

            {{-- Modal Header --}}

            <div>

                <div class="flex items-start gap-3">

                    <div
                        class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl
                        {{ $isEditing
                            ? 'bg-indigo-50 text-indigo-600 dark:bg-indigo-950/40 dark:text-indigo-400'
                            : 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300'
                        }}"
                    >
                        @if ($isEditing)

                            <flux:icon.pencil-square class="size-5" />

                        @else

                            <flux:icon.user-plus class="size-5" />

                        @endif
                    </div>

                    <div>

                        <flux:heading size="lg">

                            {{ $isEditing ? 'تعديل بيانات الموظف' : 'إضافة موظف جديد' }}

                        </flux:heading>

                        <flux:subheading class="mt-1">

                            {{ $isEditing
                                ? 'حدّث حساب الدخول واربطه بملف الموظف، ثم اختر الفرع والدور.'
                                : 'اختر ملف الموظف الموجود لإنشاء حساب دخول مرتبط به.'
                            }}

                        </flux:subheading>

                    </div>

                </div>

            </div>


            {{-- Account Information --}}

            <div class="space-y-4">

                <div class="text-xs font-semibold uppercase tracking-wider text-zinc-400">
                    بيانات الدخول
                </div>


                <flux:field>

                    <flux:label>
                        ملف الموظف
                    </flux:label>

                    <flux:select wire:model="employee_profile_id">
                        <option value="">اختر ملف الموظف الذي أُضيف من الرواتب</option>
                        @foreach ($employeeProfiles as $profile)
                            <option value="{{ $profile->id }}">
                                {{ $profile->first_name }} {{ $profile->last_name }} — {{ $profile->employee_code }}
                            </option>
                        @endforeach
                    </flux:select>

                    <flux:error name="employee_profile_id" />

                    @if ($employeeProfiles->isEmpty())
                        <flux:description>
                            أضف ملف الموظف أولًا من «الرواتب ← الموظفين»، ثم ارجع هنا لإنشاء حساب الدخول.
                        </flux:description>
                    @endif

                </flux:field>


                {{-- Email --}}

                <flux:field>

                    <flux:label>
                        البريد الإلكتروني
                    </flux:label>

                    <flux:input
                        type="email"
                        wire:model="email"
                        placeholder="employee@example.com"
                        autocomplete="email"
                        dir="ltr"
                    />

                    <flux:error name="email" />

                </flux:field>


                {{-- Password --}}

                <flux:field>

                    <flux:label>

                        كلمة المرور

                        @if ($isEditing)
                            <span class="text-xs font-normal text-zinc-400">
                                — اتركها فارغة إذا لم ترد تغييرها
                            </span>
                        @endif

                    </flux:label>

                    <flux:input
                        type="password"
                        wire:model="password"
                        placeholder="{{ $isEditing ? '••••••••' : '8 أحرف على الأقل' }}"
                        autocomplete="{{ $isEditing ? 'new-password' : 'new-password' }}"
                        dir="ltr"
                    />

                    <flux:error name="password" />

                </flux:field>

            </div>


            {{-- Assignment --}}

            <div class="space-y-4">

                <div class="text-xs font-semibold uppercase tracking-wider text-zinc-400">
                    التعيين الوظيفي
                </div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">

                    {{-- Branch --}}

                    <flux:field>

                        <flux:label>
                            الفرع
                        </flux:label>

                        <flux:select wire:model.live="branch_id">

                            <option value="">
                                اختر الفرع
                            </option>

                            @foreach ($branches as $branch)

                                <option value="{{ $branch->id }}">
                                    {{ $branch->name }}
                                </option>

                            @endforeach

                        </flux:select>

                        <flux:error name="branch_id" />

                    </flux:field>


                    {{-- Role --}}

                    <flux:field>

                        @if (auth()->user()?->isTenantOwner())
                            <flux:checkbox wire:model.live="is_partner" label="شريك / صاحب متجر (كل الصلاحيات، وراتبه من ملف الموظف المرتبط)" class="mb-3" />
                            <flux:error name="is_partner" />
                        @endif

                        <flux:label>
                            الدور الوظيفي
                        </flux:label>

                        <flux:select wire:model.live="role_id">

                            <option value="">
                                اختر الدور
                            </option>

                            @foreach ($roles as $role)

                                <option value="{{ $role->id }}">
                                    {{ $role->name }}
                                </option>

                            @endforeach

                        </flux:select>

                        <flux:error name="role_id" />

                    </flux:field>

                </div>

            </div>


            {{-- Data scope: the job's defaults, with this employee's exceptions per branch --}}
            @if (! $is_partner && count($branches) > 0)
                @php
                    $scopeService = app(\App\Services\DataScope::class);
                    $jobScopes = collect(\App\Services\DataScope::AREAS)->mapWithKeys(fn ($area, $key) => [$key => $scopeService->roleDefault($role_id ? (int) $role_id : null, $key)]);
                @endphp
                <div data-employee-branch-scopes class="rounded-xl border border-zinc-200 dark:border-zinc-800">
                    <div class="border-b border-zinc-200 px-4 py-3 dark:border-zinc-800">
                        <div class="text-sm font-semibold text-zinc-800 dark:text-zinc-200">نطاق البيانات حسب الفرع</div>
                        <p class="mt-0.5 text-xs text-zinc-500">يتبع وظيفته في كل فرع، إلا ما تغيّره هنا لهذا الموظف فقط.</p>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="bg-zinc-50 text-xs text-zinc-500 dark:bg-zinc-800/60">
                                <tr>
                                    <th class="px-3 py-2 text-start font-semibold">الفرع</th>
                                    @foreach (\App\Services\DataScope::AREAS as [$scopeLabel])
                                        <th class="px-3 py-2 text-start font-semibold">{{ $scopeLabel }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                @foreach ($branches as $scopeBranch)
                                    @php $isOwnBranch = ! $branch_id || (int) $branch_id === (int) $scopeBranch->id; @endphp
                                    <tr wire:key="employee-scope-branch-{{ $scopeBranch->id }}">
                                        <td class="whitespace-nowrap px-3 py-2 font-medium text-zinc-800 dark:text-zinc-200">
                                            {{ $scopeBranch->name }}@if ($isOwnBranch && $branch_id) <span class="text-xs text-zinc-400">(فرعه)</span>@endif
                                        </td>
                                        @foreach (\App\Services\DataScope::AREAS as $scopeArea => [$scopeLabel, $scopeLevels])
                                            @php $inherited = $jobScopes[$scopeArea][$isOwnBranch ? 'own' : 'other']; @endphp
                                            <td class="px-3 py-2">
                                                <select wire:model="branchScopes.{{ $scopeBranch->id }}.{{ $scopeArea }}" data-employee-scope="{{ $scopeBranch->id }}-{{ $scopeArea }}"
                                                    class="w-full min-w-28 rounded-lg border border-zinc-300 bg-white px-2 py-1.5 text-xs dark:border-zinc-700 dark:bg-zinc-900">
                                                    <option value="">حسب الوظيفة ({{ \App\Services\DataScope::LEVELS[$inherited] }})</option>
                                                    @foreach ($scopeLevels as $scopeLevel)
                                                        <option value="{{ $scopeLevel }}">{{ \App\Services\DataScope::LEVELS[$scopeLevel] }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif


            {{-- Branches the employee works in, and their permissions in each one --}}
            @if (! $is_partner && $branch_id && count($branches) > 1)
                <div data-employee-branches class="rounded-xl border border-zinc-200 dark:border-zinc-800">
                    <div class="border-b border-zinc-200 px-4 py-3 dark:border-zinc-800">
                        <div class="text-sm font-semibold text-zinc-800 dark:text-zinc-200">الفروع التي يعمل بها</div>
                        <p class="mt-0.5 text-xs text-zinc-500">يعمل في فرعه دائماً، ويستطيع التنقّل إلى ما تحدده هنا من مبدّل الفرع أعلى الشاشة.</p>
                    </div>
                    <div class="flex flex-wrap gap-2 p-4">
                        @foreach ($branches as $workBranch)
                            @if ((int) $workBranch->id === (int) $branch_id)
                                <span class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-700 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">
                                    <flux:icon.check class="size-3.5" /> {{ $workBranch->name }} (فرعه)
                                </span>
                            @else
                                <label wire:key="employee-work-branch-{{ $workBranch->id }}" class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-medium has-[:checked]:border-indigo-400 has-[:checked]:bg-indigo-50 has-[:checked]:text-indigo-700 dark:border-zinc-700 dark:has-[:checked]:border-indigo-700 dark:has-[:checked]:bg-indigo-950/40 dark:has-[:checked]:text-indigo-300">
                                    <input type="checkbox" wire:model.live="extraBranchIds" value="{{ $workBranch->id }}" data-employee-work-branch="{{ $workBranch->id }}" class="rounded border-zinc-300">
                                    {{ $workBranch->name }}
                                </label>
                            @endif
                        @endforeach
                    </div>
                </div>
            @endif

            @if (! $is_partner && $branch_id && auth()->user()?->can('roles.permissions'))
                @php
                    $workBranchIds = collect($extraBranchIds)->map(fn ($id) => (int) $id)->prepend((int) $branch_id)->unique()->all();
                    $workBranches = collect($branches)->filter(fn ($b) => in_array((int) $b->id, $workBranchIds, true))->sortBy(fn ($b) => (int) $b->id === (int) $branch_id ? 0 : 1)->values();
                    $openBranchId = in_array((int) $permissionBranchId, $workBranchIds, true) ? (int) $permissionBranchId : (int) $branch_id;
                    $jobPermissionIds = $role_id
                        ? \App\Models\Role::query()->where('tenant_id', session('active_tenant_id'))->find($role_id)?->permissions()->pluck('permissions.id')->map(fn ($id) => (int) $id)->all() ?? []
                        : [];
                    $changedCount = collect($branchPermissions[$openBranchId] ?? [])->filter(fn ($choice) => in_array($choice, ['grant', 'deny'], true))->count();
                @endphp
                <div data-employee-branch-permissions class="rounded-xl border border-zinc-200 dark:border-zinc-800">
                    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-zinc-200 px-4 py-3 dark:border-zinc-800">
                        <div>
                            <div class="text-sm font-semibold text-zinc-800 dark:text-zinc-200">صلاحيات الموظف حسب الفرع</div>
                            <p class="mt-0.5 text-xs text-zinc-500">يأخذ صلاحيات وظيفته في كل فرع، إلا ما تسمح به أو تمنعه هنا لهذا الموظف في الفرع المختار.</p>
                        </div>
                        @if ($changedCount > 0)
                            <flux:button size="sm" variant="ghost" icon="arrow-uturn-left" wire:click="resetBranchPermissions">إلغاء تغييرات هذا الفرع ({{ $changedCount }})</flux:button>
                        @endif
                    </div>

                    <div class="flex flex-wrap gap-2 border-b border-zinc-100 px-4 py-3 dark:border-zinc-800">
                        @foreach ($workBranches as $permissionBranch)
                            @php $branchChanges = collect($branchPermissions[$permissionBranch->id] ?? [])->filter(fn ($choice) => in_array($choice, ['grant', 'deny'], true))->count(); @endphp
                            <button type="button" wire:key="employee-permission-branch-{{ $permissionBranch->id }}" wire:click="$set('permissionBranchId', {{ $permissionBranch->id }})" data-employee-permission-branch="{{ $permissionBranch->id }}"
                                @class([
                                    'rounded-lg px-3 py-1.5 text-xs font-semibold',
                                    'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' => (int) $permissionBranch->id === $openBranchId,
                                    'border border-zinc-300 text-zinc-700 dark:border-zinc-700 dark:text-zinc-300' => (int) $permissionBranch->id !== $openBranchId,
                                ])>
                                {{ $permissionBranch->name }}@if ((int) $permissionBranch->id === (int) $branch_id) (فرعه)@endif
                                @if ($branchChanges > 0)<span class="ms-1 rounded bg-amber-400 px-1 text-[10px] text-zinc-900">{{ $branchChanges }}</span>@endif
                            </button>
                        @endforeach
                    </div>

                    <div class="px-4 pt-3">
                        <flux:input size="sm" icon="magnifying-glass" wire:model.live.debounce.300ms="permissionSearch" placeholder="ابحث عن صلاحية..." />
                    </div>

                    <div class="max-h-96 space-y-4 overflow-y-auto p-4">
                        @foreach ($this->permissionGroups() as $group => $groupPermissions)
                            <div wire:key="employee-permission-group-{{ $openBranchId }}-{{ md5($group) }}">
                                <div class="mb-2 text-xs font-semibold text-zinc-500">{{ $group ? __('Permission Group: '.$group) : __('General') }}</div>
                                <div class="divide-y divide-zinc-100 rounded-lg border border-zinc-100 dark:divide-zinc-800 dark:border-zinc-800">
                                    @foreach ($groupPermissions as $permission)
                                        @php
                                            $fromJob = in_array((int) $permission->id, $jobPermissionIds, true);
                                            $choice = $branchPermissions[$openBranchId][$permission->id] ?? '';
                                        @endphp
                                        <div wire:key="employee-permission-{{ $openBranchId }}-{{ $permission->id }}" class="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                                            <span @class(['text-zinc-800 dark:text-zinc-200', 'font-semibold text-emerald-700 dark:text-emerald-400' => $choice === 'grant', 'font-semibold text-red-600 line-through dark:text-red-400' => $choice === 'deny'])>
                                                {{ __($permission->display_name) }}
                                            </span>
                                            <select wire:model.live="branchPermissions.{{ $openBranchId }}.{{ $permission->id }}" data-employee-permission="{{ $openBranchId }}-{{ $permission->name }}"
                                                class="w-40 shrink-0 rounded-lg border border-zinc-300 bg-white px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-900">
                                                <option value="">حسب الوظيفة ({{ $fromJob ? 'مسموح' : 'غير مسموح' }})</option>
                                                <option value="grant">مسموح</option>
                                                <option value="deny">ممنوع</option>
                                            </select>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif


            {{-- Status --}}

            <div
                class="rounded-xl border border-zinc-200 bg-zinc-50 p-4 dark:border-zinc-800 dark:bg-zinc-950/40"
            >

                <label class="flex cursor-pointer items-center justify-between gap-4">

                    <div class="flex items-center gap-3">

                        <div
                            class="flex h-9 w-9 items-center justify-center rounded-lg
                            {{ $is_active
                                ? 'bg-emerald-100 text-emerald-600 dark:bg-emerald-950/40 dark:text-emerald-400'
                                : 'bg-zinc-200 text-zinc-500 dark:bg-zinc-800'
                            }}"
                        >
                            <flux:icon.check-circle class="size-5" />
                        </div>

                        <div>

                            <div class="text-sm font-medium text-zinc-900 dark:text-white">
                                حساب الموظف نشط
                            </div>

                            <div class="mt-0.5 text-xs text-zinc-500">
                                يمكن للموظف تسجيل الدخول واستخدام النظام.
                            </div>

                        </div>

                    </div>

                    <input
                        type="checkbox"
                        wire:model="is_active"
                        class="size-5 rounded border-zinc-300 text-indigo-600 focus:ring-indigo-500"
                    >

                </label>

            </div>


            {{-- Footer --}}

            <div
                class="flex flex-col-reverse gap-2 border-t border-zinc-100 pt-5 sm:flex-row sm:justify-end dark:border-zinc-800"
            >

                <flux:button
                    type="button"
                    variant="ghost"
                    wire:click="closeModal"
                    wire:loading.attr="disabled"
                >
                    إلغاء
                </flux:button>

                <flux:button
                    type="submit"
                    variant="primary"
                    icon="{{ $isEditing ? 'check' : 'user-plus' }}"
                    wire:loading.attr="disabled"
                    wire:target="save"
                >

                    <span wire:loading.remove wire:target="save">
                        {{ $isEditing ? 'حفظ التعديلات' : 'إضافة الموظف' }}
                    </span>

                    <span
                        wire:loading
                        wire:target="save"
                        class="inline-flex items-center gap-2"
                    >
                        <flux:icon.arrow-path class="size-4 animate-spin" />
                        جاري الحفظ...
                    </span>

                </flux:button>

            </div>

        </form>

    </flux:modal>

</flux:main>
