<?php

use App\Models\Branch;
use App\Models\Party;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);
beforeEach(function (): void {
    Tenant::create(['id' => 1, 'name' => 'API test tenant', 'is_active' => true]);
});

test('can list and create customers', function () {
    $user = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true]);

    Party::create([
        'tenant_id' => 1,
        'name' => 'شركة التقنية المتقدمة',
        'phone' => '0501234567',
        'type' => 'customer',
    ]);

    // 1. List customers
    $response = $this->actingAs($user)->getJson('/api/customers');
    $response->assertStatus(200)
        ->assertJsonStructure([
            'customers' => [
                '*' => ['id', 'code', 'name', 'phone'],
            ],
        ]);

    // 2. Create customer
    $createResponse = $this->actingAs($user)->postJson('/api/customers', [
        'name' => 'محمد أحمد',
        'phone' => '0559876543',
        'email' => 'mohamed@example.com',
    ]);

    $createResponse->assertStatus(201)
        ->assertJsonPath('customer.name', 'محمد أحمد')
        ->assertJsonPath('customer.code', '2');
});

test('can create and list suppliers without exposing another tenant', function () {
    $user = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true]);
    Tenant::create(['id' => 2, 'name' => 'مؤسسة ثانية', 'is_active' => true]);
    $supplier = Party::create(['tenant_id' => 1, 'name' => 'المورد المحلي', 'type' => 'supplier']);
    Party::create(['tenant_id' => 2, 'name' => 'مورد خارجي', 'type' => 'supplier']);

    $this->actingAs($user)->getJson('/api/suppliers')
        ->assertOk()->assertJsonPath('suppliers.0.id', $supplier->id)
        ->assertJsonMissing(['name' => 'مورد خارجي']);

    $this->actingAs($user)->postJson('/api/suppliers', ['name' => 'مورد جديد'])
        ->assertCreated()->assertJsonPath('supplier.type', 'supplier');
});

test('employee customer search includes every active party in the same tenant', function () {
    $ownBranch = Branch::query()->create(['tenant_id' => 1, 'name' => 'Own branch']);
    $otherBranch = Branch::query()->create(['tenant_id' => 1, 'name' => 'Other branch']);
    $role = Role::query()->create(['tenant_id' => 1, 'name' => 'Cashier']);
    $permission = Permission::query()->firstOrCreate(
        ['name' => 'customers.view'],
        ['display_name' => 'View customers', 'group' => 'test'],
    );
    $role->permissions()->attach($permission);
    $user = User::factory()->create([
        'tenant_id' => 1,
        'branch_id' => $ownBranch->id,
        'role_id' => $role->id,
        'type' => 'tenant_user',
        'is_owner' => false,
        'is_active' => true,
    ]);
    $otherBranchParty = Party::query()->create([
        'tenant_id' => 1,
        'branch_id' => $otherBranch->id,
        'name' => 'ستوب ستوك',
        'type' => 'customer',
        'is_active' => true,
    ]);
    Party::query()->create([
        'tenant_id' => 1,
        'name' => 'Inactive party',
        'type' => 'customer',
        'is_active' => false,
    ]);
    Tenant::query()->create(['id' => 2, 'name' => 'Other tenant', 'is_active' => true]);
    Party::query()->create([
        'tenant_id' => 2,
        'name' => 'Outside tenant',
        'type' => 'customer',
        'is_active' => true,
    ]);

    $this->actingAs($user)->getJson('/api/customers')
        ->assertOk()
        ->assertJsonFragment(['id' => $otherBranchParty->id, 'name' => 'ستوب ستوك'])
        ->assertJsonMissing(['name' => 'Inactive party'])
        ->assertJsonMissing(['name' => 'Outside tenant']);
});

test('a customer added without internet and sent again is created once', function () {
    $user = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true]);
    $branch = Branch::create(['name' => 'Main', 'tenant_id' => 1]);
    // The app sends a customer saved on the device with an operation ID, maybe twice.
    $payload = [
        'branch_id' => $branch->id, 'name' => 'زبون جديد', 'phone' => '0590000000',
        'operation_uuid' => '3c2b1a09-8f7e-4d6c-9b5a-0f1e2d3c4b5a', 'offline_sold_at' => now()->toIso8601String(),
    ];

    $first = $this->actingAs($user)->postJson('/api/customers', $payload)->assertCreated();
    $this->actingAs($user)->postJson('/api/customers', $payload)
        ->assertCreated()->assertHeader('Idempotency-Replayed', 'true')
        ->assertJsonPath('customer.id', $first->json('customer.id'));

    expect(Party::query()->where('name', 'زبون جديد')->count())->toBe(1);
    $this->actingAs($user)->getJson('/api/sale-operations/'.$payload['operation_uuid'])
        ->assertOk()->assertJsonPath('result.customer.id', $first->json('customer.id'));
});
