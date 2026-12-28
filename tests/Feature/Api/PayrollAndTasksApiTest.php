<?php

use App\Models\Branch;
use App\Models\CasualJob;
use App\Models\Employee;
use App\Models\EmployeeBonus;
use App\Models\EmployeeDeduction;
use App\Models\EmployeeLeave;
use App\Models\EmployeePayment;
use App\Models\EmployeeTask;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo('2026-11-05 10:00:00');
    $this->tenant = Tenant::create(['name' => 'HR tenant', 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true, 'is_active' => true]);
    $this->worker = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => false, 'is_active' => true,
        'role_id' => Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Worker'])->id]);
    // Paid by production, so the salary does not depend on attendance in October.
    $this->employee = Employee::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'user_id' => $this->worker->id, 'employee_code' => 'E1',
        'first_name' => 'سامي', 'last_name' => 'علي', 'hire_date' => '2026-01-01', 'salary_type' => 'production', 'basic_salary' => 10, 'is_active' => true]);
    $this->colleague = Employee::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'employee_code' => 'E2',
        'first_name' => 'منى', 'last_name' => 'يوسف', 'hire_date' => '2026-11-01', 'salary_type' => 'production', 'basic_salary' => 10, 'is_active' => true]);
    $this->actingAs($this->owner);
});

function keyed(array $body = []): array
{
    return $body + ['branch_id' => test()->branch->id, 'operation_uuid' => (string) Str::uuid()];
}

test('a payroll goes from adjustments to an approved and paid salary, each saved once', function (): void {
    $bonus = keyed(['kind' => 'bonus', 'employee_id' => $this->employee->id, 'amount' => 200, 'date' => '2026-10-10', 'reason' => 'جرد ممتاز']);
    $this->postJson('/api/payroll/adjustments', $bonus)->assertCreated()->assertJsonPath('adjustment.employee_name', 'سامي علي');
    $this->postJson('/api/payroll/adjustments', $bonus)->assertCreated();
    $this->postJson('/api/payroll/adjustments', keyed(['kind' => 'deduction', 'category' => 'damage', 'amount' => 50, 'reason' => 'كسر رف'] + $bonus + []))->assertStatus(409);
    $deduction = $this->postJson('/api/payroll/adjustments', keyed(['kind' => 'deduction', 'category' => 'damage', 'employee_id' => $this->employee->id,
        'amount' => 50, 'date' => '2026-10-11', 'reason' => 'كسر رف']))->assertCreated()->json('adjustment.id');
    expect(EmployeeBonus::query()->count())->toBe(1);

    $period = $this->postJson('/api/payroll/periods', keyed(['title' => 'تشرين الأول', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31']))
        ->assertCreated()->assertJsonPath('period.status', 'draft')->json('period.id');
    $this->postJson("/api/payroll/periods/{$period}/payments", keyed(['employee_id' => $this->employee->id, 'amount' => 10, 'payment_date' => '2026-11-01',
        'payment_method' => 'cash']))->assertUnprocessable();
    $this->postJson("/api/payroll/periods/{$period}/calculate")->assertOk()->assertJsonCount(1, 'payrolls')->assertJsonPath('payrolls.0.net', 150)
        ->assertJsonPath('period.net', 150);
    $this->postJson("/api/payroll/periods/{$period}/approve", ['net' => 140])->assertUnprocessable();
    $this->postJson("/api/payroll/periods/{$period}/approve", ['net' => 150])->assertOk()->assertJsonPath('period.status', 'approved');
    $this->deleteJson("/api/payroll/adjustments/deduction/{$deduction}")->assertUnprocessable();
    expect(EmployeeDeduction::query()->count())->toBe(1);

    $payment = keyed(['employee_id' => $this->employee->id, 'amount' => 100, 'payment_date' => '2026-11-01', 'payment_method' => 'cash']);
    $this->postJson("/api/payroll/periods/{$period}/payments", $payment)->assertCreated()->assertJsonPath('payroll.remaining', 50);
    $this->postJson("/api/payroll/periods/{$period}/payments", $payment)->assertCreated();
    expect(EmployeePayment::query()->count())->toBe(1)->and((float) Payment::query()->sole()->amount)->toBe(100.0);
    $this->getJson('/api/payroll/periods')->assertOk()->assertJsonPath('periods.0.paid', 100)->assertJsonPath('periods.0.employees', 1)->assertJsonPath('can.pay', true);
    $this->getJson("/api/payroll/periods/{$period}")->assertOk()->assertJsonPath('payrolls.0.payment_status', 'partial');

    $this->getJson("/api/payroll/ledger?employee_id={$this->employee->id}&month=2026-10")->assertOk()->assertJsonPath('ledger.net_due', 150)
        ->assertJsonPath('ledger.employee_name', 'سامي علي');
    $this->getJson("/api/payroll/ledger?employee_id={$this->employee->id}&month=2026-12")->assertUnprocessable();
});

test('leave and departure requests are reviewed and recorded', function (): void {
    $leave = EmployeeLeave::create(['employee_id' => $this->employee->id, 'type' => 'annual', 'start_date' => '2026-11-10', 'end_date' => '2026-11-30', 'status' => 'pending', 'total_days' => 21]);
    $this->getJson('/api/payroll/requests/leave')->assertOk()->assertJsonPath('requests.data.0.days', 21);
    $this->postJson("/api/payroll/requests/leave/{$leave->id}", ['approve' => true])->assertUnprocessable();
    $this->postJson("/api/payroll/requests/leave/{$leave->id}", ['approve' => false])->assertOk()->assertJsonPath('request.status', 'rejected');
    $this->postJson('/api/payroll/requests/leave', keyed(['employee_id' => $this->employee->id, 'type' => 'sick', 'start_date' => '2026-11-10', 'end_date' => '2026-11-11']))
        ->assertCreated()->assertJsonPath('request.status', 'approved')->assertJsonPath('request.days', 2);
    $this->postJson('/api/payroll/requests/departure', keyed(['employee_id' => $this->employee->id, 'date' => '2026-11-04', 'start_time' => '10:00', 'end_time' => '11:30', 'is_deductible' => true]))
        ->assertCreated()->assertJsonPath('request.minutes', 90);
});

test('a one-off job is paid once with a voucher and deleted with it', function (): void {
    $job = keyed(['worker_name' => 'أبو أحمد', 'title' => 'تنزيل بضاعة', 'job_date' => '2026-11-04', 'amount' => 80, 'payment_method' => 'cash']);
    $id = $this->postJson('/api/payroll/casual-jobs', $job)->assertCreated()->json('job.id');
    $this->postJson('/api/payroll/casual-jobs', $job)->assertCreated();
    $this->getJson('/api/payroll/casual-jobs')->assertOk()->assertJsonCount(1, 'jobs')->assertJsonPath('month_total', 80);
    expect((float) Payment::query()->sole()->amount)->toBe(80.0);
    $this->deleteJson("/api/payroll/casual-jobs/{$id}")->assertOk();
    expect(CasualJob::query()->count())->toBe(0)->and(Payment::query()->count())->toBe(0);
});

test('payroll needs its permission and stays inside the store', function (): void {
    $this->actingAs($this->worker)->getJson('/api/payroll/periods')->assertForbidden();
    $this->worker->role->permissions()->attach(Permission::firstOrCreate(['name' => 'payroll.view'], ['display_name' => 'p', 'group' => 'p']));
    $this->actingAs($this->worker->fresh())->getJson('/api/payroll/periods')->assertOk()->assertJsonPath('can.edit', false);
    $this->postJson('/api/payroll/adjustments', [])->assertForbidden();

    $other = Tenant::create(['name' => 'Other', 'is_active' => true]);
    $this->actingAs(User::factory()->create(['tenant_id' => $other->id, 'is_owner' => true, 'is_active' => true]));
    $this->getJson("/api/payroll/ledger?employee_id={$this->employee->id}&month=2026-10")->assertNotFound();
    $this->getJson('/api/payroll/employees')->assertOk()->assertJsonCount(0, 'employees');
});

test('a manager gives a task and its employee carries it out, also without internet', function (): void {
    $body = keyed(['employee_id' => $this->employee->id, 'title' => 'ترتيب المخزن', 'priority' => 'high', 'due_date' => '2026-11-06', 'steps' => ['الرفوف', ' ', 'الأرض']]);
    $task = $this->postJson('/api/employee-tasks', $body)->assertCreated()->assertJsonCount(2, 'task.steps')->json('task');
    $this->postJson('/api/employee-tasks', $body)->assertCreated();
    $this->postJson('/api/employee-tasks', keyed(['employee_id' => $this->colleague->id, 'title' => 'غيرها', 'priority' => 'normal']))->assertCreated();
    $this->getJson('/api/employee-tasks')->assertOk()->assertJsonCount(2, 'tasks.data')->assertJsonCount(2, 'employees');

    $this->actingAs($this->worker)->getJson('/api/employee-tasks')->assertOk()->assertJsonCount(1, 'tasks.data')->assertJsonPath('summary.open', 1)
        ->assertJsonPath('can_manage', false)->assertJsonCount(0, 'employees');
    $status = fn (string $status, int $id) => $this->postJson("/api/employee-tasks/{$id}/status", keyed(['status' => $status, 'offline_sold_at' => '2026-11-05T07:00:00Z']));
    $status('completed', $task['id'])->assertUnprocessable();
    foreach ($task['steps'] as $step) {
        $this->postJson("/api/employee-tasks/{$task['id']}/steps/{$step['id']}", keyed(['done' => true]))->assertOk()->assertJsonPath('task.status', 'in_progress');
    }
    // Ticked twice (from another device): it stays ticked.
    $this->postJson("/api/employee-tasks/{$task['id']}/steps/{$task['steps'][0]['id']}", keyed(['done' => true]))->assertOk()->assertJsonPath('task.steps.0.done', true);
    $status('completed', $task['id'])->assertOk()->assertJsonPath('task.status', 'completed');
    expect(EmployeeTask::query()->findOrFail($task['id'])->completed_at->utc()->format('H:i'))->toBe('07:00');
    $status('cancelled', $task['id'])->assertForbidden();
    $status('completed', $task['id'] + 1)->assertNotFound();
    $this->postJson('/api/employee-tasks', $body)->assertForbidden();
    $this->getJson('/api/employee-tasks/recurring')->assertForbidden();
});

test('a repeated task makes its tasks, pauses and is deleted alone', function (): void {
    $body = ['employee_id' => $this->employee->id, 'title' => 'فتح المحل', 'priority' => 'normal', 'frequency' => 'daily', 'steps' => ['الإنارة']];
    $this->postJson('/api/employee-tasks/recurring', keyed(['frequency' => 'weekly'] + $body))->assertUnprocessable();
    $id = $this->postJson('/api/employee-tasks/recurring', keyed($body))->assertCreated()->assertJsonPath('recurring.schedule', 'يومياً')->json('recurring.id');
    $task = $this->getJson('/api/employee-tasks')->assertOk()->assertJsonPath('tasks.data.0.recurring', true)->json('tasks.data.0');
    $this->putJson("/api/employee-tasks/{$task['id']}", ['employee_id' => $this->colleague->id, 'title' => 'فتح', 'priority' => 'low', 'steps' => ['الإنارة']])
        ->assertOk()->assertJsonPath('task.employee_name', 'منى يوسف')->assertJsonPath('task.steps.0.id', $task['steps'][0]['id']);
    $this->postJson("/api/employee-tasks/recurring/{$id}/active", ['active' => false])->assertOk()->assertJsonPath('recurring.active', false);
    $this->putJson("/api/employee-tasks/recurring/{$id}", ['frequency' => 'monthly', 'day_of_month' => 5] + $body)->assertOk()->assertJsonPath('recurring.day_of_month', 5);
    $this->deleteJson("/api/employee-tasks/recurring/{$id}")->assertOk();
    expect(EmployeeTask::query()->count())->toBe(1);
    $this->deleteJson("/api/employee-tasks/{$task['id']}")->assertOk();
    expect(EmployeeTask::query()->count())->toBe(0);
});
