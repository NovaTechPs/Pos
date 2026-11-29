<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserBranch;
use App\Models\UserBranchPermission;
use App\Services\DataScope;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'متجر الفروع', 'is_active' => true]);
    $this->home = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'طوباس']);
    $this->second = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'نابلس']);
    $this->third = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'جنين']);
    $this->permission = fn (string $name): Permission => Permission::query()->firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'Sales']);
    $this->role = Role::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'بائع']);
    $this->role->permissions()->attach([($this->permission)('sales_invoices.view')->id, ($this->permission)('sales_invoices.delete')->id]);
    $this->employee = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->home->id, 'role_id' => $this->role->id, 'type' => 'tenant_user', 'is_owner' => false]);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => true]);
    $this->tenant->update(['owner_id' => $this->owner->id]);
    $this->override = fn (Branch $branch, string $name, bool $granted): UserBranchPermission => UserBranchPermission::query()->create([
        'tenant_id' => $this->tenant->id, 'user_id' => $this->employee->id, 'branch_id' => $branch->id,
        'permission_id' => ($this->permission)($name)->id, 'is_granted' => $granted,
    ]);
    $this->profile = fn (): Employee => Employee::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->home->id, 'user_id' => $this->employee->id,
        'employee_code' => 'E-1', 'first_name' => 'بائع', 'last_name' => 'أول', 'hire_date' => '2026-01-01', 'basic_salary' => 1000]);
});

test('an employee has the job permissions in every branch, except what is granted or withdrawn in one branch', function (): void {
    ($this->override)($this->second, 'sales_invoices.delete', false);
    ($this->override)($this->second, 'purchases.create', true);

    expect($this->employee->hasPermission('sales_invoices.delete', $this->home->id))->toBeTrue()
        ->and($this->employee->hasPermission('sales_invoices.delete', $this->second->id))->toBeFalse()
        ->and($this->employee->hasPermission('sales_invoices.view', $this->second->id))->toBeTrue()
        ->and($this->employee->hasPermission('purchases.create', $this->second->id))->toBeTrue()
        ->and($this->employee->hasPermission('purchases.create', $this->home->id))->toBeFalse()
        // Without a branch named, the branch they work in now counts.
        ->and($this->employee->hasPermission('sales_invoices.delete'))->toBeTrue()
        ->and($this->owner->hasPermission('purchases.create', $this->second->id))->toBeTrue();
});

test('an employee works only in their own branch and the branches added for them', function (): void {
    expect($this->employee->workingBranchIds())->toBe([$this->home->id])
        ->and($this->employee->workInBranch($this->second->id))->toBeFalse();

    UserBranch::query()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->employee->id, 'branch_id' => $this->second->id]);
    ($this->override)($this->second, 'sales_invoices.delete', false);
    $this->employee->forgetBranchAccess();

    expect($this->employee->workingBranchIds())->toBe([$this->home->id, $this->second->id])
        ->and($this->employee->workInBranch($this->third->id))->toBeFalse()
        ->and($this->employee->workInBranch($this->second->id))->toBeTrue()
        ->and((int) $this->employee->branch_id)->toBe($this->second->id)
        ->and($this->employee->homeBranchId())->toBe($this->home->id)
        ->and($this->employee->activeBranchId())->toBe($this->second->id)
        ->and($this->employee->can('sales_invoices.delete'))->toBeFalse()
        ->and($this->employee->isDirty('branch_id'))->toBeFalse();

    // Saving the account while working elsewhere keeps their own branch.
    $this->employee->name = 'اسم جديد';
    $this->employee->save();
    expect((int) $this->employee->fresh()->branch_id)->toBe($this->home->id)
        // The data scope still treats their own branch as theirs.
        ->and(app(DataScope::class)->level($this->employee, 'returns', $this->home->id))->toBe(DataScope::FULL)
        ->and(app(DataScope::class)->level($this->employee, 'returns', $this->second->id))->toBe(DataScope::NONE);
});

test('the branch switcher lists the employee branches and each request works in the chosen one', function (): void {
    UserBranch::query()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->employee->id, 'branch_id' => $this->second->id]);
    ($this->override)($this->second, 'sales_invoices.delete', false);
    $this->actingAs($this->employee)->withSession(['active_tenant_id' => $this->tenant->id]);

    Livewire::test('tenant-switcher')
        ->assertSet('canSwitchBranches', true)
        ->assertSee('نابلس')->assertDontSee('جنين')
        ->call('switchBranch', $this->third->id)
        ->assertSet('currentBranchId', $this->home->id)
        ->call('switchBranch', $this->second->id)
        ->assertSet('currentBranchId', $this->second->id);

    expect(session('active_branch_id'))->toBe($this->second->id);

    $this->get(route('tenant.employees'));
    $user = auth()->user();
    expect((int) $user->branch_id)->toBe($this->second->id)
        ->and($user->can('sales_invoices.delete'))->toBeFalse()
        ->and($user->can('sales_invoices.view'))->toBeTrue();
});

test('the employees screen saves the branches an employee works in and their permissions per branch', function (): void {
    ($this->profile)();
    $delete = ($this->permission)('sales_invoices.delete');
    $purchases = ($this->permission)('purchases.create');
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id]);

    Livewire::test('pages::tenant.employees.index')
        ->call('edit', $this->employee->id)
        ->assertSeeHtml('data-employee-branches')
        ->assertSeeHtml('data-employee-branch-permissions')
        ->assertSee('حسب الوظيفة (مسموح)')->assertSee('حسب الوظيفة (غير مسموح)')
        ->set('extraBranchIds', [(string) $this->second->id])
        ->set('permissionBranchId', $this->second->id)
        ->assertSeeHtml('data-employee-permission="'.$this->second->id.'-sales_invoices.delete"')
        ->set("branchPermissions.{$this->second->id}.{$delete->id}", 'deny')
        ->set("branchPermissions.{$this->second->id}.{$purchases->id}", 'grant')
        ->set("branchPermissions.{$this->third->id}.{$purchases->id}", 'maybe')
        ->call('save')->assertHasNoErrors();

    expect(UserBranch::query()->where('user_id', $this->employee->id)->pluck('branch_id')->map(fn ($id): int => (int) $id)->all())->toBe([$this->second->id])
        ->and(UserBranchPermission::query()->where('user_id', $this->employee->id)->orderBy('permission_id')->get()
            ->map(fn (UserBranchPermission $row): array => [(int) $row->branch_id, (int) $row->permission_id, $row->is_granted])->all())
        ->toEqualCanonicalizing([[$this->second->id, $delete->id, false], [$this->second->id, $purchases->id, true]]);

    $employee = $this->employee->fresh();
    expect($employee->hasPermission('sales_invoices.delete', $this->second->id))->toBeFalse()
        ->and($employee->hasPermission('purchases.create', $this->second->id))->toBeTrue()
        ->and($employee->hasPermission('sales_invoices.delete', $this->home->id))->toBeTrue();

    // Editing again shows the saved choices.
    Livewire::test('pages::tenant.employees.index')
        ->call('edit', $this->employee->id)
        ->assertSet('extraBranchIds', [(string) $this->second->id])
        ->assertSet("branchPermissions.{$this->second->id}.{$delete->id}", 'deny');
});

test('only who may set permissions changes an employee permissions per branch', function (): void {
    ($this->override)($this->second, 'sales_invoices.delete', false);
    $managerRole = Role::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'مشرف']);
    $managerRole->permissions()->attach([($this->permission)('employees.view')->id, ($this->permission)('employees.edit')->id]);
    $manager = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->home->id, 'role_id' => $managerRole->id, 'type' => 'tenant_user', 'is_owner' => false]);
    ($this->profile)();
    $this->actingAs($manager)->withSession(['active_tenant_id' => $this->tenant->id]);

    Livewire::test('pages::tenant.employees.index')
        ->call('edit', $this->employee->id)
        ->assertDontSeeHtml('data-employee-branch-permissions')
        ->set('branchPermissions', [])
        ->call('save')->assertHasNoErrors();

    expect(UserBranchPermission::query()->where('user_id', $this->employee->id)->count())->toBe(1);
});
