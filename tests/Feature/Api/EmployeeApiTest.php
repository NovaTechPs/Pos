<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);
beforeEach(function (): void {
    Tenant::create(['id' => 1, 'name' => 'API test tenant', 'is_active' => true]);
});

test('can fetch employee profile and clock attendance', function () {
    $accountBranch = Branch::create(['tenant_id' => 1, 'name' => 'Account branch']);
    $employeeBranch = Branch::create(['tenant_id' => 1, 'name' => 'Work branch']);
    $user = User::factory()->create([
        'tenant_id' => 1,
        'branch_id' => $accountBranch->id,
        'type' => 'tenant_user',
        'is_owner' => false,
        'is_active' => true,
    ]);
    $employee = Employee::create([
        'user_id' => $user->id,
        'tenant_id' => 1,
        'branch_id' => $employeeBranch->id,
        'employee_code' => 'EMP-001',
        'first_name' => 'محمد',
        'last_name' => 'علي',
        'hire_date' => now(),
    ]);

    // 1. Get profile
    $response = $this->actingAs($user)->getJson('/api/employee/profile');
    $response->assertStatus(200)
        ->assertJsonPath('employee.id', $employee->id);

    // 2. Clock in
    $clockResponse = $this->actingAs($user)->postJson('/api/employee/attendance/clock', [
        'type' => 'check_in',
    ]);

    $clockResponse->assertStatus(200)
        ->assertJsonPath('attendance.status', 'present');

    $this->actingAs($user)->postJson('/api/employee/attendance/clock', [
        'employee_id' => $employee->id,
        'type' => 'check_in',
    ])->assertStatus(409);
});

describe('attendance and requests made without internet', function (): void {
    beforeEach(function (): void {
        $this->travelTo(now()->setTime(18, 0));
        $this->branch = Branch::create(['tenant_id' => 1, 'name' => 'Work branch']);
        $this->user = User::factory()->create(['tenant_id' => 1, 'branch_id' => $this->branch->id, 'type' => 'tenant_user', 'is_owner' => false, 'is_active' => true]);
        $this->employee = Employee::create(['user_id' => $this->user->id, 'tenant_id' => 1, 'branch_id' => $this->branch->id,
            'employee_code' => 'EMP-002', 'first_name' => 'محمد', 'last_name' => 'علي', 'hire_date' => now()->subYear()]);
        $this->actingAs($this->user);
        $this->send = fn (string $path, array $data, $madeAt, ?string $uuid = null) => $this->postJson('/api/employee/'.$path, $data + [
            'branch_id' => $this->branch->id, 'operation_uuid' => $uuid ?? (string) Str::uuid(), 'offline_sold_at' => $madeAt->toIso8601String()]);
    });

    test('attendance keeps its own times and is recorded once', function (): void {
        $in = now()->subDay()->setTime(8, 0);
        $uuid = (string) Str::uuid();
        ($this->send)('attendance/clock', ['type' => 'check_in'], $in, $uuid)->assertOk()
            ->assertJsonPath('attendance.date', $in->toDateString())->assertJsonPath('attendance.check_in', '08:00:00');
        ($this->send)('attendance/clock', ['type' => 'check_in'], $in, $uuid)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        ($this->send)('attendance/clock', ['type' => 'check_out'], $in->copy()->setTime(16, 0))->assertOk()
            ->assertJsonPath('attendance.check_out', '16:00:00')->assertJsonPath('attendance.worked_minutes', 480);
        expect($this->employee->attendanceSessions()->sole()->device_name)->toBe('بدون إنترنت');

        // A check-in inside hours already recorded, or too old to trust, is left to the manager.
        ($this->send)('attendance/clock', ['type' => 'check_in'], $in->copy()->setTime(12, 0))->assertUnprocessable();
        ($this->send)('attendance/clock', ['type' => 'check_in'], now()->subDays(8))->assertUnprocessable();
        expect($this->employee->attendanceSessions()->count())->toBe(1);
    });

    test('a request is checked against the day it was made', function (): void {
        $madeAt = now()->subDays(2);
        $day = $madeAt->toDateString();
        $leave = ['type' => 'sick', 'start_date' => $day, 'end_date' => $day];
        ($this->send)('leaves', $leave, $madeAt)->assertCreated()->assertJsonPath('leave.total_days', 1);
        ($this->send)('advances', ['amount' => 100, 'installment_amount' => 50, 'start_installment_date' => $day], $madeAt)->assertCreated();
        // A request made now still cannot start in the past.
        $this->postJson('/api/employee/leaves', $leave)->assertUnprocessable();
        ($this->send)('leaves', $leave, now())->assertUnprocessable();
    });
});
