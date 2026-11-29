<?php

use App\Models\Branch;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RoleBranch;
use App\Models\Tenant;
use App\Models\User;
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
    $this->branchSet = function (Branch $branch, array $names): RoleBranch {
        $set = RoleBranch::query()->create(['tenant_id' => $this->tenant->id, 'role_id' => $this->role->id, 'branch_id' => $branch->id]);
        $set->permissions()->attach(collect($names)->map(fn (string $name): int => ($this->permission)($name)->id)->all());

        return $set;
    };
});

test('a role gives its own permissions in the branches added to it and the default ones elsewhere', function (): void {
    ($this->branchSet)($this->second, ['sales_invoices.view', 'purchases.create']);
    ($this->branchSet)($this->third, []);

    expect($this->employee->hasPermission('sales_invoices.delete', $this->home->id))->toBeTrue()
        ->and($this->employee->hasPermission('purchases.create', $this->home->id))->toBeFalse()
        ->and($this->employee->hasPermission('sales_invoices.delete', $this->second->id))->toBeFalse()
        ->and($this->employee->hasPermission('sales_invoices.view', $this->second->id))->toBeTrue()
        ->and($this->employee->hasPermission('purchases.create', $this->second->id))->toBeTrue()
        // A branch added with nothing ticked gives nothing there.
        ->and($this->employee->hasPermission('sales_invoices.view', $this->third->id))->toBeFalse()
        // Without a branch named, the branch they work in now counts.
        ->and($this->employee->hasPermission('sales_invoices.delete'))->toBeTrue()
        ->and($this->owner->hasPermission('purchases.create', $this->second->id))->toBeTrue();
});

test('an employee works in their own branch and the branches added to their role', function (): void {
    expect($this->employee->workingBranchIds())->toBe([$this->home->id])
        ->and($this->employee->workInBranch($this->second->id))->toBeFalse();

    ($this->branchSet)($this->second, ['sales_invoices.view']);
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
    ($this->branchSet)($this->second, ['sales_invoices.view']);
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

test('the roles screen adds branches to a role, each with its own permissions', function (): void {
    $view = ($this->permission)('sales_invoices.view');
    $delete = ($this->permission)('sales_invoices.delete');
    $purchases = ($this->permission)('purchases.create');
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id]);

    Livewire::test('pages::tenant.roles.index')
        ->call('edit', $this->role->id)
        ->assertSeeHtml('data-role-branches')->assertSee('+ إضافة فرع')->assertSee('فرع الموظف')->assertDontSee('الصلاحيات الافتراضية')
        // A new branch starts with no permissions.
        ->call('addPermissionBranch', $this->second->id)
        ->assertSet('editingPermissionSet', (string) $this->second->id)
        ->assertSet('selectedPermissions', [])
        ->set('selectedPermissions', [(string) $view->id, (string) $purchases->id])
        ->call('addPermissionBranch', $this->third->id)
        // Back to the employee's own branch: its permissions are kept apart from the other branches.
        // Back to the defaults: their changes are kept apart from the branches.
        ->call('editPermissionSet', 'default')
        ->assertSet('selectedPermissions', [(string) $view->id, (string) $delete->id])
        ->call('save')->assertHasNoErrors();

    $sets = RoleBranch::query()->where('role_id', $this->role->id)->with('permissions')->orderBy('branch_id')->get()
        ->mapWithKeys(fn (RoleBranch $set): array => [(int) $set->branch_id => $set->permissions->pluck('name')->sort()->values()->all()])->all();
    expect($sets)->toBe([$this->second->id => ['purchases.create', 'sales_invoices.view'], $this->third->id => []])
        ->and($this->role->permissions()->pluck('name')->sort()->values()->all())->toBe(['sales_invoices.delete', 'sales_invoices.view']);

    $employee = $this->employee->fresh();
    expect($employee->hasPermission('purchases.create', $this->second->id))->toBeTrue()
        ->and($employee->hasPermission('sales_invoices.delete', $this->second->id))->toBeFalse()
        ->and($employee->hasPermission('sales_invoices.delete', $this->home->id))->toBeTrue();

    // Editing again shows the branches; removing one gives it back the default permissions.
    Livewire::test('pages::tenant.roles.index')
        ->call('edit', $this->role->id)
        ->assertSet('permissionSets.'.$this->second->id, [(string) $view->id, (string) $purchases->id])
        ->call('removePermissionBranch', $this->third->id)
        ->call('save')->assertHasNoErrors();

    expect(RoleBranch::query()->where('role_id', $this->role->id)->pluck('branch_id')->map(fn ($id): int => (int) $id)->all())->toBe([$this->second->id])
        ->and($this->employee->fresh()->hasPermission('sales_invoices.view', $this->third->id))->toBeTrue();
});

test('a branch of another store cannot be added to a role', function (): void {
    $otherTenant = Tenant::query()->create(['name' => 'متجر آخر', 'is_active' => true]);
    $foreignBranch = Branch::query()->create(['tenant_id' => $otherTenant->id, 'name' => 'فرع غريب']);
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id]);

    Livewire::test('pages::tenant.roles.index')
        ->call('edit', $this->role->id)
        ->call('addPermissionBranch', $foreignBranch->id)
        ->assertSet('editingPermissionSet', 'default')
        ->set('permissionSets.'.$foreignBranch->id, [])
        ->call('save')->assertHasNoErrors();

    expect(RoleBranch::query()->where('role_id', $this->role->id)->count())->toBe(0);
});
