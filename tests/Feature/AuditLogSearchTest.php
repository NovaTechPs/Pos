<?php

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر السجل', 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الرئيسي']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => true, 'branch_id' => null]);
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id]);
});

test('the system log finds an invoice by its number and a record by its id', function (string $typed): void {
    $invoice = Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'invoice_number' => 'A1-616',
        'type' => 'pos', 'status' => 'completed', 'subtotal' => 100, 'total' => 100, 'total_cost' => 0, 'tax_amount' => 0,
        'discount' => 0, 'delivery_fee' => 0, 'paid_amount' => 0]);
    Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'invoice_number' => 'B9-001',
        'type' => 'pos', 'status' => 'completed', 'subtotal' => 5, 'total' => 5, 'total_cost' => 0, 'tax_amount' => 0,
        'discount' => 0, 'delivery_fee' => 0, 'paid_amount' => 0]);
    $logs = AuditLog::query()->where('tenant_id', $this->tenant->id)->where('subject_id', $invoice->id)->pluck('id');
    expect($logs)->not->toBeEmpty();

    $byNumber = Livewire::test('pages::tenant.system.logs')->set('search', $typed)->instance()->logs;
    expect(collect($byNumber->items())->pluck('subject_id')->unique()->all())->toBe([$invoice->id]);

    $byId = Livewire::test('pages::tenant.system.logs')->set('search', (string) $logs->first())->instance()->logs;
    expect(collect($byId->items())->pluck('id')->all())->toContain($logs->first());
})->with(['A1-616', 'a1-616']);
