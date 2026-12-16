<?php

use App\Models\Branch;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);
beforeEach(function (): void {
    Tenant::create(['id' => 1, 'name' => 'API test tenant', 'is_active' => true]);
});

test('can create and list expenses', function () {
    $user = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true]);
    $branch = Branch::create(['name' => 'Main', 'tenant_id' => 1]);

    // 1. Create expense
    $response = $this->actingAs($user)->postJson('/api/expenses', [
        'branch_id' => $branch->id,
        'amount' => 150.00,
        'notes' => 'شراء أدوات نظافة',
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('expense.amount', '150.00');

    // 2. List expenses
    $listResponse = $this->actingAs($user)->getJson('/api/expenses?branch_id='.$branch->id);
    $listResponse->assertStatus(200)
        ->assertJsonStructure([
            'expenses' => [
                '*' => ['id', 'amount', 'notes'],
            ],
        ]);
});

test('an expense and a receipt made without internet keep their time and are saved once', function () {
    $this->travelTo(now()->startOfSecond());
    $user = User::factory()->create(['tenant_id' => 1, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true]);
    $branch = Branch::create(['name' => 'Main', 'tenant_id' => 1]);
    $madeAt = now()->subHours(30);

    foreach ([
        ['/api/expenses', 'expense', '7d1f8c9e-2a4b-4c6d-8e0f-1a2b3c4d5e70'],
        ['/api/vouchers/receipts', 'voucher', '7d1f8c9e-2a4b-4c6d-8e0f-1a2b3c4d5e71'],
    ] as [$path, $key, $uuid]) {
        $payload = [
            'branch_id' => $branch->id, 'amount' => 20,
            'operation_uuid' => $uuid, 'offline_sold_at' => $madeAt->toIso8601String(),
        ];
        $id = $this->actingAs($user)->postJson($path, $payload)->assertCreated()->json($key.'.id');
        $this->actingAs($user)->postJson($path, $payload)
            ->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath($key.'.id', $id);

        expect(Payment::query()->findOrFail($id)->payment_date->equalTo($madeAt))->toBeTrue();
    }
    expect(Payment::query()->count())->toBe(2);
});
