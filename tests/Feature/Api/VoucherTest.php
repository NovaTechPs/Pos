<?php

use App\Models\Branch;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);
beforeEach(function (): void {
    Tenant::create(['id' => 1, 'name' => 'API test tenant', 'is_active' => true]);
});

test('can create receipt voucher', function () {
    $user = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true]);
    $branch = Branch::create(['name' => 'Main', 'tenant_id' => 1]);
    $customer = Party::create(['name' => 'زبون تجريبي', 'tenant_id' => 1, 'type' => 'customer', 'current_balance' => 100]);

    $response = $this->actingAs($user)->postJson('/api/vouchers/receipts', [
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'amount' => 300.00,
        'notes' => 'دفعة مقدمة من الحساب',
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('voucher.amount', '300.00')
        ->assertJsonPath('voucher.type', 'receipt')
        // Above what the customer owed: the rest is the customer's credit, printed as such.
        ->assertJsonPath('voucher.previous_balance', 100)
        ->assertJsonPath('voucher.party.name', 'زبون تجريبي');
    expect((float) $response->json('voucher.current_balance'))->toBe(-200.0);
});

test('can issue a supplier payment voucher and see it in the tenant voucher list', function () {
    $user = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true]);
    $branch = Branch::create(['name' => 'Main', 'tenant_id' => 1]);
    $supplier = Party::create(['name' => 'مورد', 'tenant_id' => 1, 'type' => 'supplier', 'current_balance' => 500]);

    $this->actingAs($user)->postJson('/api/vouchers/payments', [
        'branch_id' => $branch->id, 'supplier_id' => $supplier->id, 'amount' => 100,
        'payment_method' => 'cash',
    ])->assertCreated()->assertJsonPath('voucher.type', 'payment');

    $this->assertDatabaseHas('parties', ['id' => $supplier->id, 'current_balance' => 400]);
    $this->actingAs($user)->getJson('/api/vouchers?type=payment&branch_id='.$branch->id)
        ->assertOk()->assertJsonPath('vouchers.data.0.party_id', $supplier->id);
});

test('a payment voucher returns the supplier with its balance after the payment', function () {
    $user = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true]);
    $branch = Branch::create(['name' => 'Main', 'tenant_id' => 1]);
    $supplier = Party::create(['name' => 'مورد', 'tenant_id' => 1, 'type' => 'supplier', 'current_balance' => 500]);

    $this->actingAs($user)->postJson('/api/vouchers/payments', [
        'branch_id' => $branch->id, 'supplier_id' => $supplier->id, 'amount' => 120, 'payment_method' => 'cash',
    ])->assertCreated()
        ->assertJsonPath('voucher.party.name', 'مورد')
        ->assertJsonPath('voucher.party.current_balance', '380.00')
        ->assertJsonPath('voucher.expense_category', null);
});

test('an expense voucher needs a known expense type and touches no balance', function () {
    $user = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true]);
    $branch = Branch::create(['name' => 'Main', 'tenant_id' => 1]);
    $payload = ['branch_id' => $branch->id, 'amount' => 75, 'payment_method' => 'cash'];

    $this->actingAs($user)->postJson('/api/vouchers/payments', $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('expense_category');
    $this->actingAs($user)->postJson('/api/vouchers/payments', $payload + ['expense_category' => 'غير موجود'])
        ->assertUnprocessable()->assertJsonValidationErrors('expense_category');

    $this->actingAs($user)->postJson('/api/vouchers/payments', $payload + ['expense_category' => 'كهرباء'])
        ->assertCreated()
        ->assertJsonPath('voucher.party_id', null)
        ->assertJsonPath('voucher.expense_category', 'كهرباء')
        ->assertJsonPath('message', 'تم تسجيل المصروف بنجاح');
    expect(Payment::query()->where('expense_category', 'كهرباء')->sole()->isExpense())->toBeTrue();
});

test('a payment voucher sent again with its operation ID is saved once', function () {
    $user = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true]);
    $branch = Branch::create(['name' => 'Main', 'tenant_id' => 1]);
    $supplier = Party::create(['name' => 'مورد', 'tenant_id' => 1, 'type' => 'supplier', 'current_balance' => 500]);
    // The app keeps a voucher saved without internet and may send it again if no answer came back.
    $payload = [
        'branch_id' => $branch->id, 'supplier_id' => $supplier->id, 'amount' => 100, 'payment_method' => 'cash',
        'operation_uuid' => '7d1f8c9e-2a4b-4c6d-8e0f-1a2b3c4d5e6f', 'offline_sold_at' => now()->toIso8601String(),
    ];

    $first = $this->actingAs($user)->postJson('/api/vouchers/payments', $payload)->assertCreated();
    $this->actingAs($user)->postJson('/api/vouchers/payments', $payload)
        ->assertCreated()->assertHeader('Idempotency-Replayed', 'true')
        ->assertJsonPath('voucher.id', $first->json('voucher.id'));

    expect(Payment::query()->where('type', 'payment')->count())->toBe(1);
    $this->assertDatabaseHas('parties', ['id' => $supplier->id, 'current_balance' => 400]);
    $this->actingAs($user)->getJson('/api/sale-operations/'.$payload['operation_uuid'])
        ->assertOk()->assertJsonPath('status', 'confirmed')
        ->assertJsonPath('result.voucher.id', $first->json('voucher.id'));
});
