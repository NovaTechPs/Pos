<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

/** The app checks the code itself, offline too, with this same recipe. */
function invoicePinMatches(array $pin, string $code): bool
{
    return hash('sha256', 'wasla-invoice-pin|'.$pin['salt'].'|'.$code) === $pin['hash'];
}

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Pin tenant', 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->role = Role::create(['tenant_id' => $this->tenant->id, 'name' => 'Cashier']);
    $this->employee = User::factory()->create([
        'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'role_id' => $this->role->id,
        'type' => 'tenant_user', 'is_owner' => false, 'email' => 'cashier@example.test',
        'password' => bcrypt('password123'),
    ]);
    Employee::create([
        'user_id' => $this->employee->id, 'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'employee_code' => 'EMP-0100', 'first_name' => 'سامي', 'last_name' => 'علي', 'hire_date' => today(),
    ]);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => true, 'type' => 'tenant_user']);
});

test('the manager sets, changes and removes an employee code from the employee form', function (): void {
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id]);

    $form = fn () => Livewire::test('pages::tenant.employees.index')->call('edit', $this->employee->id);
    $form()->assertSet('has_invoice_pin', false)->set('invoice_pin', '12a4')->call('save')->assertHasErrors(['invoice_pin']);
    $form()->set('invoice_pin', '2468')->call('save')->assertHasNoErrors();
    $pin = $this->employee->fresh()->invoicePinForApp();
    expect(invoicePinMatches($pin, '2468'))->toBeTrue()->and(invoicePinMatches($pin, '1111'))->toBeFalse();

    // Saving other details with the field blank keeps the code.
    $form()->assertSet('has_invoice_pin', true)->assertSee('data-invoice-pin-field', false)->call('save')->assertHasNoErrors();
    expect($this->employee->fresh()->invoicePinForApp())->toBe($pin);

    $form()->set('invoice_pin', '1357')->call('save')->assertHasNoErrors();
    expect(invoicePinMatches($this->employee->fresh()->invoicePinForApp(), '1357'))->toBeTrue();

    $form()->set('remove_invoice_pin', true)->call('save')->assertHasNoErrors();
    expect($this->employee->fresh()->invoicePinForApp())->toBeNull();
});

test('the app gets the code at login and when it asks, but never the code itself', function (): void {
    $this->employee->setInvoicePin('2468');
    $this->employee->save();

    $login = $this->postJson('/api/login', ['email' => 'cashier@example.test', 'password' => 'password123'])->assertOk();
    expect(invoicePinMatches($login->json('invoice_pin'), '2468'))->toBeTrue()
        ->and($login->json('user'))->not->toHaveKeys(['invoice_pin_salt', 'invoice_pin_hash'])
        ->and($login->getContent())->not->toContain('"2468"');

    $this->actingAs($this->employee, 'sanctum');
    $asked = $this->getJson('/api/invoice-pin')->assertOk();
    expect($asked->json('invoice_pin'))->toBe($login->json('invoice_pin'));

    $this->employee->setInvoicePin(null);
    $this->employee->save();
    $this->getJson('/api/invoice-pin')->assertOk()->assertJsonPath('invoice_pin', null);
});
