<?php

use App\Models\Branch;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر المطابقة', 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الرئيسي']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => true, 'branch_id' => null, 'name' => 'المالك']);
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id]);
    $this->order = fn (Party $party, string $number, float $total, string $date, array $extra = []): Order => Order::create($extra + [
        'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_id' => $party->id, 'created_by' => $this->owner->id,
        'invoice_number' => $number, 'type' => 'pos', 'status' => 'completed', 'subtotal' => $total, 'total' => $total, 'total_cost' => 0,
        'tax_amount' => 0, 'discount' => 0, 'delivery_fee' => 0, 'paid_amount' => 0, 'created_at' => $date, 'created_device' => 'Windows · Chrome',
    ]);

    // Opening 50 + A1-1 100 − receipt 30 + A1-2 100 = 220, but the stored balance never got A1-2.
    $this->broken = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون مختلف', 'type' => 'customer', 'opening_balance' => 50, 'current_balance' => 120]);
    ($this->order)($this->broken, 'A1-1', 100, '2026-11-01 10:00:00');
    Payment::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'party_id' => $this->broken->id, 'created_by' => $this->owner->id,
        'type' => 'receipt', 'voucher_number' => 'RCV-1', 'amount' => 30, 'payment_method' => 'cash', 'payment_date' => '2026-11-05 10:00:00']);
    $this->missed = ($this->order)($this->broken, 'A1-2', 100, '2026-11-24 10:00:00');

    $this->clean = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون سليم', 'type' => 'customer', 'opening_balance' => 0, 'current_balance' => 40]);
    ($this->order)($this->clean, 'A1-3', 40, '2026-11-10 10:00:00');
});

test('the balance check lists only mismatched parties with the documents the stored balance missed', function (): void {
    $this->get(route('tenant.balance-check'))->assertSuccessful()->assertSee('مطابقة الأرصدة');

    Livewire::test('pages::tenant.reports.balance-check')
        ->assertSeeHtml('data-balance-check-count')->assertSee('1 حساب')
        ->assertSee('زبون مختلف')->assertDontSee('زبون سليم')
        ->assertSeeInOrder(['120.00', '220.00', '100.00'])
        ->assertSee('فهي على الأغلب لم تدخل الرصيد')
        ->assertSeeInOrder(['A1-2', 'فاتورة مبيعات', '220.00', 'المالك', 'Windows · Chrome'])
        ->assertDontSee('A1-1 ↗')->assertDontSee('RCV-1')
        ->assertSee(route('tenant.pos', ['invoice' => $this->missed->id]));
});

test('correcting sets the stored balance to the statement and records the old one', function (): void {
    Livewire::test('pages::tenant.reports.balance-check')
        ->assertSeeHtml('data-balance-check-correct')
        ->call('correct', $this->broken->id)
        ->assertSeeHtml('data-balance-check-clean')->assertSee('كل الأرصدة مطابقة');

    expect((float) $this->broken->fresh()->current_balance)->toBe(220.0)
        ->and((float) $this->clean->fresh()->current_balance)->toBe(40.0)
        ->and(DB::table('party_balance_corrections')->where('party_id', $this->broken->id)->first())
        ->previous_balance->toEqual(120)->corrected_balance->toEqual(220);
});

test('only the owner or an employee who may edit customers can correct a balance', function (): void {
    $employee = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => false, 'branch_id' => $this->branch->id]);
    $this->actingAs($employee);

    Livewire::test('pages::tenant.reports.balance-check')
        ->assertSee('زبون مختلف')->assertDontSeeHtml('data-balance-check-correct')
        ->call('correct', $this->broken->id)->assertForbidden();

    expect((float) $this->broken->fresh()->current_balance)->toBe(120.0);
});
