<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\EmployeeAttendance;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;

beforeEach(function (): void {
    $this->travelTo(now()->setTime(9, 0));
    $store = Tenant::query()->create(['name' => 'Store', 'is_active' => true]);
    $otherStore = Tenant::query()->create(['name' => 'Other store', 'is_active' => true]);
    $this->branches = [
        'main' => Branch::query()->create(['tenant_id' => $store->id, 'name' => 'Main']),
        'second' => Branch::query()->create(['tenant_id' => $store->id, 'name' => 'Second']),
        'foreign' => Branch::query()->create(['tenant_id' => $otherStore->id, 'name' => 'Foreign']),
    ];

    $role = Role::query()->create(['tenant_id' => $store->id, 'name' => 'Branch manager']);
    foreach (['branches.view', 'employees.view', 'employees.advances.view', 'pos.invoice.search', 'pos.invoice.hold'] as $name) {
        $role->permissions()->attach(Permission::query()->firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'test']));
    }
    $this->owner = User::factory()->create(['tenant_id' => $store->id, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true]);
    $this->manager = User::factory()->create(['tenant_id' => $store->id, 'branch_id' => $this->branches['main']->id, 'role_id' => $role->id,
        'type' => 'tenant_user', 'is_owner' => false, 'is_active' => true]);

    $this->employees = array_map(fn (Branch $branch): Employee => Employee::query()->create(['tenant_id' => $branch->tenant_id, 'branch_id' => $branch->id,
        'employee_code' => 'EMP-'.$branch->id, 'first_name' => $branch->name, 'last_name' => 'Worker', 'hire_date' => now()->subYear()]), $this->branches);
});

test('the app offers the owner every branch and an employee only their own', function (): void {
    expect($this->actingAs($this->owner)->getJson('/api/branches')->assertOk()->json('branches.*.name'))->toBe(['Main', 'Second'])
        ->and($this->actingAs($this->manager)->getJson('/api/branches')->assertOk()->json('branches.*.name'))->toBe(['Main']);
});

test('staff lists show the owner the whole store and a branch manager one branch', function (string $path, string $names): void {
    foreach ($this->employees as $employee) {
        EmployeeAttendance::query()->create(['employee_id' => $employee->id, 'date' => today(), 'status' => 'present']);
        EmployeeAdvance::query()->create(['employee_id' => $employee->id, 'amount' => 100, 'installment_amount' => 50,
            'start_installment_date' => today(), 'status' => 'pending', 'paid_amount' => 0]);
    }
    $listed = fn (User $user): array => collect($this->actingAs($user)->getJson($path)->assertOk()->json($names))->sort()->values()->all();

    expect($listed($this->owner))->toBe(['Main', 'Second'])
        ->and($listed($this->manager))->toBe(['Main']);
})->with([
    'employees' => ['/api/employees', 'employees.data.*.first_name'],
    'attendance' => ['/api/employee/attendance', 'attendance.data.*.employee.first_name'],
    'advance requests' => ['/api/employee/advances/requests?status=pending', 'advances.data.*.employee.first_name'],
]);

test('scanning a staff card records arrival then departure, only for employees the scanner manages', function (): void {
    $scan = fn (User $user, string $place) => $this->actingAs($user)
        ->postJson('/api/employee/attendance/scan', ['employee_code' => $this->employees[$place]->employee_code]);

    $scan($this->manager, 'main')->assertOk()->assertJsonPath('type', 'check_in')->assertJsonPath('employee.id', $this->employees['main']->id);
    $this->travel(8)->hours();
    $scan($this->manager, 'main')->assertOk()->assertJsonPath('type', 'check_out')->assertJsonPath('attendance.worked_minutes', 480);

    $scan($this->manager, 'second')->assertNotFound();
    $scan($this->owner, 'second')->assertOk()->assertJsonPath('type', 'check_in');
    $scan($this->owner, 'foreign')->assertNotFound();
});

test('held invoices are listed and deleted within the branch of the employee', function (): void {
    $held = array_map(fn (Branch $branch): Order => Order::query()->create(['tenant_id' => $branch->tenant_id, 'branch_id' => $branch->id,
        'invoice_number' => 'HOLD-'.$branch->id, 'type' => 'pos', 'status' => 'pending', 'subtotal' => 10, 'total' => 10]), $this->branches);
    $listed = fn (User $user, string $query = ''): array => collect($this->actingAs($user)->getJson('/api/pos/held'.$query)
        ->assertOk()->json('orders.*.id'))->sort()->values()->all();

    expect($listed($this->owner))->toBe([$held['main']->id, $held['second']->id])
        ->and($listed($this->owner, '?branch_id='.$this->branches['second']->id))->toBe([$held['second']->id])
        ->and($listed($this->manager))->toBe([$held['main']->id]);

    $this->actingAs($this->manager)->deleteJson('/api/pos/held/'.$held['second']->id)->assertNotFound();
    $this->actingAs($this->manager)->deleteJson('/api/pos/held/'.$held['main']->id)->assertOk();
    $this->actingAs($this->owner)->deleteJson('/api/pos/held/'.$held['foreign']->id)->assertNotFound();
    expect($listed($this->owner))->toBe([$held['second']->id])
        ->and(Order::withoutGlobalScopes()->whereKey($held['foreign']->id)->whereNull('deleted_at')->exists())->toBeTrue();
});
