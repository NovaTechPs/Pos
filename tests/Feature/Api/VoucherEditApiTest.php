<?php

use App\Models\Branch;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر السندات', 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الرئيسي']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true, 'branch_id' => null]);
    $this->customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'محل النور', 'code' => 'C-1', 'type' => 'customer',
        'opening_balance' => 0, 'current_balance' => 50]);
    $this->supplier = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'مورد الأواني', 'code' => 'S-1', 'type' => 'supplier',
        'opening_balance' => 0, 'current_balance' => 200]);
    $this->voucher = fn (array $attributes) => Payment::create($attributes + [
        'tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'payment_method' => 'cash', 'payment_date' => '2026-12-01',
    ]);
    $this->actingAs($this->owner);
});

test('a receipt opens with its details and saves a new amount, correcting the customer balance', function (): void {
    $receipt = ($this->voucher)(['party_id' => $this->customer->id, 'type' => 'receipt', 'voucher_number' => 'R-1', 'amount' => 30]);

    $this->getJson("/api/vouchers/{$receipt->id}")->assertOk()
        ->assertJsonPath('voucher.title', 'سند قبض')->assertJsonPath('voucher.party', 'محل النور')
        ->assertJsonPath('voucher.amount', 30)->assertJsonPath('voucher.editable', true);

    $this->putJson("/api/vouchers/{$receipt->id}", ['amount' => 40, 'payment_date' => '2026-12-02', 'payment_method' => 'card', 'notes' => 'دفعة'])
        ->assertOk()->assertJsonPath('voucher.amount', 40)->assertJsonPath('voucher.payment_method', 'card')
        ->assertJsonPath('message', 'تم تحديث سند القبض R-1.');

    // Ten more received: the customer owes ten less.
    expect((float) $this->customer->fresh()->current_balance)->toBe(40.0)
        ->and($receipt->fresh()->notes)->toBe('دفعة')->and($receipt->fresh()->payment_date->format('Y-m-d'))->toBe('2026-12-02');
});

test('a receipt on an invoice keeps the invoice paid amount in step', function (): void {
    $order = Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'invoice_number' => 'W-1', 'type' => 'wholesale',
        'status' => 'completed', 'customer_id' => $this->customer->id, 'subtotal' => 100, 'total' => 100, 'paid_amount' => 30, 'delivery_fee' => 0]);
    $receipt = ($this->voucher)(['party_id' => $this->customer->id, 'order_id' => $order->id, 'type' => 'receipt', 'voucher_number' => 'R-2', 'amount' => 30]);

    $this->putJson("/api/vouchers/{$receipt->id}", ['amount' => 100, 'payment_date' => '2026-12-01', 'payment_method' => 'cash'])->assertOk();

    expect((float) $order->fresh()->paid_amount)->toBe(100.0)->and($order->fresh()->payment_status)->toBe('paid');
});

test('a payment voucher lowers what the store owes the supplier', function (): void {
    $payment = ($this->voucher)(['party_id' => $this->supplier->id, 'type' => 'payment', 'voucher_number' => 'P-1', 'amount' => 80]);

    $this->putJson("/api/vouchers/{$payment->id}", ['amount' => 50, 'payment_date' => '2026-12-01', 'payment_method' => 'cash'])
        ->assertOk()->assertJsonPath('message', 'تم تحديث سند الصرف P-1.');

    expect((float) $this->supplier->fresh()->current_balance)->toBe(230.0);
});

test('vouchers of a return, another store or without the permission are refused', function (): void {
    $return = Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'invoice_number' => 'RT-1', 'type' => 'return',
        'status' => 'completed', 'customer_id' => $this->customer->id, 'subtotal' => -20, 'total' => -20, 'paid_amount' => 20]);
    $refund = ($this->voucher)(['party_id' => $this->customer->id, 'order_id' => $return->id, 'type' => 'receipt', 'voucher_number' => 'R-3', 'amount' => 20]);
    $this->getJson("/api/vouchers/{$refund->id}")->assertOk()->assertJsonPath('voucher.editable', false);
    $this->putJson("/api/vouchers/{$refund->id}", ['amount' => 5, 'payment_date' => '2026-12-01', 'payment_method' => 'cash'])
        ->assertUnprocessable()->assertJsonValidationErrors('voucher');

    $other = Tenant::create(['name' => 'متجر آخر', 'is_active' => true]);
    $foreign = Payment::withoutEvents(fn () => Payment::create(['tenant_id' => $other->id, 'type' => 'receipt', 'voucher_number' => 'X-1',
        'amount' => 5, 'payment_method' => 'cash', 'payment_date' => '2026-12-01']));
    $this->getJson("/api/vouchers/{$foreign->id}")->assertNotFound();

    $cashier = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => false, 'is_active' => true, 'branch_id' => $this->branch->id]);
    $receipt = ($this->voucher)(['party_id' => $this->customer->id, 'type' => 'receipt', 'voucher_number' => 'R-4', 'amount' => 10]);
    // A user without the permission cannot see the voucher, let alone change it.
    expect($this->actingAs($cashier)->putJson("/api/vouchers/{$receipt->id}", ['amount' => 1, 'payment_date' => '2026-12-01', 'payment_method' => 'cash'])
        ->status())->toBeIn([403, 404]);
    expect((float) $receipt->fresh()->amount)->toBe(10.0);
});
