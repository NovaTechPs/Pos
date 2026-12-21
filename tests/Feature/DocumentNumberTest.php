<?php

use App\Models\Branch;
use App\Models\CustomerOrder;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\PurchaseReturn;
use App\Models\Tenant;
use App\Services\DeviceRecords;
use App\Services\DocumentNumber;
use App\Services\SalesInvoiceNumber;

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'Numbers tenant']);
    $this->otherTenant = Tenant::query()->create(['name' => 'Other tenant']);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->supplier = Party::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Supplier', 'type' => 'supplier']);
    $this->voucher = fn (string $number, string $type = 'receipt', ?int $tenantId = null): Payment => Payment::query()->create([
        'tenant_id' => $tenantId ?? $this->tenant->id, 'type' => $type, 'voucher_number' => $number, 'amount' => 10, 'payment_method' => 'cash', 'payment_date' => now(),
    ]);
});

test('receipt and payment vouchers get short running numbers that skip older long ones', function (): void {
    expect(DocumentNumber::voucher($this->tenant->id, 'receipt'))->toBe('RC-1')
        ->and(DocumentNumber::voucher($this->tenant->id, 'payment'))->toBe('PY-1');

    ($this->voucher)('RCV-20261218120000-ABCD');
    ($this->voucher)('RC-9');
    ($this->voucher)('RC-10')->delete();
    ($this->voucher)('RC-500', 'receipt', $this->otherTenant->id);
    ($this->voucher)('PY-3', 'payment');

    expect(DocumentNumber::voucher($this->tenant->id, 'receipt'))->toBe('RC-11')
        ->and(DocumentNumber::voucher($this->tenant->id, 'payment'))->toBe('PY-4');
});

test('staff customer orders get short running numbers that skip older long ones', function (): void {
    $otherBranch = Branch::query()->create(['tenant_id' => $this->otherTenant->id, 'name' => 'Other']);
    $order = fn (string $reference, ?int $tenantId = null): CustomerOrder => CustomerOrder::query()->create([
        'tenant_id' => $tenantId ?? $this->tenant->id, 'branch_id' => $tenantId ? $otherBranch->id : $this->branch->id, 'reference' => $reference, 'tracking_token' => str()->random(48),
        'customer_name' => 'Customer', 'customer_phone' => '', 'price_list' => 'wholesale', 'status' => 'waiting', 'total' => 10, 'source' => 'staff',
    ]);

    expect(DocumentNumber::customerOrder($this->tenant->id))->toBe('ORD-1');

    $order('ORD-261221-IOSRH');
    $order('ORD-7');
    $order('WEB-261221-ABCDE');
    $order('ORD-90', $this->otherTenant->id);

    expect(DocumentNumber::customerOrder($this->tenant->id))->toBe('ORD-8')
        ->and(DocumentNumber::onlineOrder($this->tenant->id))->toBe('WEB-1');

    $order('WEB-3');

    expect(DocumentNumber::onlineOrder($this->tenant->id))->toBe('WEB-4');

    config(['app.desktop' => true, 'branch-sync.mode' => 'edge']);
    $code = app(DeviceRecords::class)->code($this->tenant->id);

    expect(DocumentNumber::customerOrder($this->tenant->id))->toBe('ORD-'.$code.'-1');
});

test('purchase returns and POS cash returns get short running numbers', function (): void {
    PurchaseReturn::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'reference_number' => 'PR-20261218120000-ABCD', 'total' => 5]);
    PurchaseReturn::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, 'reference_number' => 'PR4', 'total' => 5]);
    Order::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'invoice_number' => 'RN'.$this->branch->id.'-2',
        'type' => 'return', 'source' => 'pos', 'status' => 'completed', 'subtotal' => -5, 'total' => -5]);

    expect(DocumentNumber::purchaseReturn($this->tenant->id))->toBe('PR5')
        ->and(SalesInvoiceNumber::nextCashReturn($this->tenant->id, $this->branch->id))->toBe('RN'.$this->branch->id.'-3')
        ->and(SalesInvoiceNumber::next($this->tenant->id, $this->branch->id, true))->toBe('R'.$this->branch->id.'-1')
        ->and(SalesInvoiceNumber::isCashReturn('RN'.$this->branch->id.'-3'))->toBeTrue()
        ->and(SalesInvoiceNumber::isCashReturn('RET-CASH-'.str()->uuid()))->toBeTrue()
        ->and(SalesInvoiceNumber::isCashReturn('R'.$this->branch->id.'-1'))->toBeFalse();
});
