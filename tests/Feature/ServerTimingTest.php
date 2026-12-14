<?php

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر القياس', 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الرئيسي']);
});

test('the store owner gets the server timing of each reply with its database time and slowest queries', function (): void {
    $owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => true, 'branch_id' => null]);

    $response = $this->actingAs($owner)->withSession(['active_tenant_id' => $this->tenant->id])->get(route('tenant.reports'));

    $response->assertOk();
    expect($response->headers->get('Server-Timing'))->toMatch('/^boot;dur=[\d.]+, db;dur=[\d.]+;desc="\d+ queries", php;dur=[\d.]+, total;dur=[\d.]+$/');
    $timing = json_decode(base64_decode((string) $response->headers->get('X-Wasla-Timing')), true);
    expect($timing)->toHaveKeys(['total', 'boot', 'db', 'queries', 'php', 'memory_mb', 'slowest'])
        ->and($timing['queries'])->toBeGreaterThan(0)
        ->and(count($timing['slowest']))->toBeLessThanOrEqual(5)
        ->and($timing['slowest'][0])->toHaveKeys(['ms', 'sql']);
});

test('employees and visitors get no server timing', function (): void {
    $employee = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => false, 'branch_id' => $this->branch->id]);

    $this->actingAs($employee)->withSession(['active_tenant_id' => $this->tenant->id])->get(route('tenant.reports'))
        ->assertHeaderMissing('Server-Timing')->assertHeaderMissing('X-Wasla-Timing');
    auth()->logout();
    $this->get('/up')->assertHeaderMissing('Server-Timing')->assertHeaderMissing('X-Wasla-Timing');
});
