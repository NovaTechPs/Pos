<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserBranchRole;
use App\Services\DataScope;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'متجر الفروع', 'is_active' => true]);
    $this->home = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'طوباس']);
    $this->second = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'نابلس']);
    $this->third = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'جنين']);
    $this->permission = fn (string $name): Permission => Permission::query()->firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'Sales']);
    $this->manager = Role::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'مدير فرع']);
    $this->manager->permissions()->attach([($this->permission)('sales_invoices.view')->id, ($this->permission)('sales_invoices.delete')->id]);
    $this->cashier = Role::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'كاشير']);
    $this->cashier->permissions()->attach([($this->permission)('sales_invoices.view')->id, ($this->permission)('purchases.create')->id]);
    $this->employee = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->home->id, 'role_id' => $this->manager->id, 'type' => 'tenant_user', 'is_owner' => false]);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => true]);
    $this->tenant->update(['owner_id' => $this->owner->id]);
    $this->assign = fn (Branch $branch, Role $role): UserBranchRole => UserBranchRole::query()->create([
        'tenant_id' => $this->tenant->id, 'user_id' => $this->employee->id, 'branch_id' => $branch->id, 'role_id' => $role->id,
    ]);
    $this->profile = fn (): Employee => Employee::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->home->id, 'user_id' => $this->employee->id,
        'employee_code' => 'E-1', 'first_name' => 'أحمد', 'last_name' => 'علي', 'hire_date' => '2026-01-01', 'basic_salary' => 1000]);
});

test('an employee has his own role in his branch, the role chosen for him in another branch, and nothing elsewhere', function (): void {
    ($this->assign)($this->second, $this->cashier);

    expect($this->employee->hasPermission('sales_invoices.delete', $this->home->id))->toBeTrue()
        ->and($this->employee->hasPermission('purchases.create', $this->home->id))->toBeFalse()
        ->and($this->employee->hasPermission('sales_invoices.delete', $this->second->id))->toBeFalse()
        ->and($this->employee->hasPermission('purchases.create', $this->second->id))->toBeTrue()
        ->and($this->employee->hasPermission('sales_invoices.view', $this->third->id))->toBeFalse()
        // Without a branch named, the branch he works in now counts.
        ->and($this->employee->hasPermission('sales_invoices.delete'))->toBeTrue()
        ->and($this->owner->hasPermission('purchases.create', $this->third->id))->toBeTrue();
});

test('working in another branch gives the employee his role there, while his own branch and role stay saved', function (): void {
    expect($this->employee->workingBranchIds())->toBe([$this->home->id])
        ->and($this->employee->workInBranch($this->second->id))->toBeFalse();

    ($this->assign)($this->second, $this->cashier);
    $this->employee->forgetBranchAccess();

    expect($this->employee->workingBranchIds())->toBe([$this->home->id, $this->second->id])
        ->and($this->employee->workInBranch($this->third->id))->toBeFalse()
        ->and($this->employee->workInBranch($this->second->id))->toBeTrue()
        ->and((int) $this->employee->branch_id)->toBe($this->second->id)
        ->and((int) $this->employee->role_id)->toBe($this->cashier->id)
        ->and($this->employee->role->name)->toBe('كاشير')
        ->and($this->employee->homeBranchId())->toBe($this->home->id)
        ->and($this->employee->can('sales_invoices.delete'))->toBeFalse()
        ->and($this->employee->can('purchases.create'))->toBeTrue()
        // His own branch still answers with his own role.
        ->and($this->employee->hasPermission('sales_invoices.delete', $this->home->id))->toBeTrue()
        ->and($this->employee->isDirty(['branch_id', 'role_id']))->toBeFalse();

    // Saving the account while working elsewhere keeps his own branch and role.
    $this->employee->name = 'اسم جديد';
    $this->employee->save();
    $saved = $this->employee->fresh();
    expect((int) $saved->branch_id)->toBe($this->home->id)
        ->and((int) $saved->role_id)->toBe($this->manager->id)
        ->and(app(DataScope::class)->level($this->employee, 'returns', $this->second->id))->toBe(DataScope::FULL)
        ->and(app(DataScope::class)->level($this->employee, 'returns', $this->third->id))->toBe(DataScope::NONE);
});

test('the branch switcher lists the employee branches and each request works in the chosen one with its role', function (): void {
    ($this->assign)($this->second, $this->cashier);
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
        ->and($user->can('purchases.create'))->toBeTrue();
});

test('the employees screen saves the other branches an employee works in, each with its role', function (): void {
    ($this->profile)();
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id]);

    Livewire::test('pages::tenant.employees.index')
        ->call('edit', $this->employee->id)
        ->assertSeeHtml('data-employee-branch-roles')->assertSee('فروع أخرى يعمل بها')
        ->call('addBranchRole')
        ->set('branchRoles.0.branch_id', (string) $this->second->id)
        ->set('branchRoles.0.role_id', (string) $this->cashier->id)
        ->call('addBranchRole')
        ->call('save')
        ->assertHasErrors(['branchRoles.1.branch_id', 'branchRoles.1.role_id'])
        ->call('removeBranchRole', 1)
        ->call('save')->assertHasNoErrors();

    expect(UserBranchRole::query()->where('user_id', $this->employee->id)->get()
        ->map(fn (UserBranchRole $row): array => [(int) $row->branch_id, (int) $row->role_id])->all())
        ->toBe([[$this->second->id, $this->cashier->id]]);

    // Editing again shows it; his own branch cannot be added twice.
    Livewire::test('pages::tenant.employees.index')
        ->call('edit', $this->employee->id)
        ->assertSet('branchRoles', [['branch_id' => (string) $this->second->id, 'role_id' => (string) $this->cashier->id]])
        ->call('addBranchRole')
        ->set('branchRoles.1.branch_id', (string) $this->home->id)
        ->set('branchRoles.1.role_id', (string) $this->cashier->id)
        ->call('save')->assertHasErrors(['branchRoles.1.branch_id' => 'not_in']);
});

test('the roles screen lists the two permissions that open other employees and other branches', function (): void {
    $this->seed(PermissionSeeder::class);
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id]);

    Livewire::test('pages::tenant.roles.index')
        ->call('edit', $this->cashier->id)
        ->assertSee('رؤية فواتير وسندات الموظفين الآخرين')
        ->assertSee('رؤية فواتير وسندات الفروع الأخرى')
        ->assertDontSeeHtml('data-role-data-scopes')
        ->assertDontSeeHtml('data-role-branches');
});

test('the owner opens every permission and branch to every employee for now, and closes it again', function (): void {
    $order = fn (Branch $branch, string $number): Order => Order::query()->create([
        'tenant_id' => $this->tenant->id, 'branch_id' => $branch->id, 'created_by' => $this->owner->id,
        'invoice_number' => $number, 'type' => 'wholesale', 'status' => 'completed', 'subtotal' => 10, 'total' => 10, 'paid_amount' => 10,
    ]);
    $order($this->third, 'THIRD-1');
    $visible = fn (User $user): array => app(DataScope::class)->apply(Order::query(), $user, 'sales')->pluck('invoice_number')->all();
    expect($this->employee->hasPermission('backup.restore'))->toBeFalse()
        ->and($visible($this->employee))->toBe([]);

    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id]);
    Livewire::test('pages::settings.store')
        ->assertSeeHtml('data-open-permissions-setting')
        ->set('openPermissions', true)
        ->call('save')->assertHasNoErrors();

    $employee = $this->employee->fresh();
    expect($employee->hasOpenPermissions())->toBeTrue()
        ->and($employee->hasPermission('backup.restore'))->toBeTrue()
        ->and($employee->hasPermission('purchases.create', $this->third->id))->toBeTrue()
        ->and($employee->workingBranchIds())->toBe([$this->home->id, $this->second->id, $this->third->id])
        ->and($visible($employee))->toBe(['THIRD-1'])
        // His role stays as it was.
        ->and($this->manager->permissions()->count())->toBe(2);

    // An employee holding every permission sees the store settings but cannot close or reopen them.
    $this->actingAs($employee)->withSession(['active_tenant_id' => $this->tenant->id]);
    Livewire::test('pages::settings.store')
        ->assertDontSeeHtml('data-open-permissions-setting')
        ->set('openPermissions', false)
        ->call('save');
    expect($this->employee->fresh()->hasOpenPermissions())->toBeTrue();

    // The owner closes it: the role's permissions apply again.
    $this->actingAs($this->owner);
    Livewire::test('pages::settings.store')->set('openPermissions', false)->call('save')->assertHasNoErrors();
    expect($this->employee->fresh()->hasPermission('backup.restore'))->toBeFalse()
        ->and($visible($this->employee->fresh()))->toBe([]);
});
