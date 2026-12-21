<?php

use App\Models\Branch;
use App\Models\Order;
use App\Models\Party;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'تقارير الجهاز', 'is_active' => true]);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $customer = Party::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'زبون الجهاز', 'type' => 'customer']);
    Order::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_id' => $customer->id,
        'invoice_number' => 'K7QX-55', 'type' => 'pos', 'status' => 'completed', 'subtotal' => 80, 'total' => 80, 'total_cost' => 50,
        'tax_amount' => 0, 'discount' => 0, 'delivery_fee' => 0, 'paid_amount' => 80]);
    config(['app.desktop' => true, 'branch-sync.mode' => 'edge']);
});

test('reports open from the server when online and on the device data when offline', function (): void {
    $this->get('/dashboard/reports')->assertOk()->assertSee('data-desktop-central-page', false)
        ->assertSee('تقارير بيانات هذا الجهاز');
    $this->get('/dashboard/reports?local=1')->assertOk()->assertDontSee('data-desktop-central-page', false)
        ->assertSee('data-device-local-notice', false);
});

test('a report on the device shows and prints what was saved on the device', function (): void {
    $filters = ['from' => today()->toDateString(), 'to' => today()->toDateString(), 'party_id' => null, 'product_id' => null, 'search' => '',
        'party_type' => 'all', 'balance_side' => 'all', 'stock_filter' => 'all', 'source' => '', 'sale_kind' => ''];
    Livewire::withQueryParams(['report' => 'sales'] + $filters)->test('pages::tenant.reports.center')->assertOk()->assertSet('report', 'sales');

    $printed = $this->get(route('tenant.reports.print', ['report' => 'sales', 'branch_id' => 0] + $filters))->assertSuccessful();
    // The daily sales summary of the device holds its one invoice of 80.
    expect($printed->streamedContent())->toContain('ملخص المبيعات')->toContain('80.00')->not->toContain('data-desktop-central-page');
});
