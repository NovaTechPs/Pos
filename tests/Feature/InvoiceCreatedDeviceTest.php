<?php

use App\Models\Branch;
use App\Models\Order;
use App\Models\Party;
use App\Models\Purchase;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DeviceLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Livewire\Livewire;

uses(RefreshDatabase::class);

const IPHONE_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.2 Mobile/15E148 Safari/604.1';

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'متجر الأجهزة']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع الرئيسي']);
    $this->user->update(['branch_id' => $this->branch->id]);
    $this->actingAs($this->user);
    $this->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
});

test('the device label names the phone, system and browser from the user agent', function (string $userAgent, ?string $hintedModel, ?string $expected): void {
    expect(DeviceLabel::fromUserAgent($userAgent, $hintedModel))->toBe($expected);
})->with([
    'iPhone Safari' => [IPHONE_USER_AGENT, null, 'iPhone · iOS 18.2 · Safari'],
    'iPhone Chrome' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/126.0 Mobile/15E148 Safari/604.1', null, 'iPhone · iOS 17.5 · Chrome'],
    'Android with model' => ['Mozilla/5.0 (Linux; Android 14; SM-S928B Build/UP1A) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Mobile Safari/537.36', null, 'Android 14 · SM-S928B · Chrome'],
    'Android reduced agent with client hint' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Mobile Safari/537.36', 'Pixel 8', 'Android 10 · Pixel 8 · Chrome'],
    'Windows Edge' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36 Edg/126.0', null, 'Windows · Edge'],
    'Flutter app' => ['Dart/3.5 (dart:io)', null, 'تطبيق POS'],
    'unknown agent' => ['curl/8.0', null, null],
]);

test('a sale and a purchase remember the device they were created from', function (): void {
    app()->instance('request', Request::create('/', 'POST', server: ['HTTP_USER_AGENT' => IPHONE_USER_AGENT]));

    $order = Order::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'invoice_number' => 'SALE-DEVICE', 'type' => 'pos', 'status' => 'completed', 'subtotal' => 10, 'total' => 10, 'paid_amount' => 10]);
    $purchase = Purchase::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'reference_number' => 'PUR-DEVICE', 'total' => 10, 'paid_amount' => 0, 'payment_status' => 'unpaid']);

    expect($order->fresh()->created_device)->toBe('iPhone · iOS 18.2 · Safari')
        ->and($purchase->fresh()->created_device)->toBe('iPhone · iOS 18.2 · Safari');
});

test('sales, purchase and POS screens show the device a saved invoice came from', function (): void {
    $customer = Party::query()->create(['tenant_id' => $this->tenant->id, 'type' => 'customer', 'name' => 'زبون الجهاز']);
    $supplier = Party::query()->create(['tenant_id' => $this->tenant->id, 'type' => 'supplier', 'name' => 'مورد الجهاز']);
    $sale = Order::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_id' => $customer->id,
        'customer_name' => $customer->name, 'invoice_number' => 'SALE-SHOWN', 'type' => 'wholesale', 'status' => 'completed',
        'subtotal' => 10, 'total' => 10, 'paid_amount' => 10, 'created_by' => $this->user->id, 'created_device' => 'iPhone · iOS 18.2 · Safari']);
    $posSale = Order::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'invoice_number' => 'POS-SHOWN', 'type' => 'pos', 'status' => 'completed', 'subtotal' => 10, 'total' => 10, 'paid_amount' => 10,
        'created_by' => $this->user->id, 'created_device' => 'Android 14 · SM-S928B · Chrome']);
    $purchase = Purchase::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $supplier->id,
        'reference_number' => 'PUR-SHOWN', 'total' => 10, 'paid_amount' => 0, 'payment_status' => 'unpaid',
        'created_by' => $this->user->id, 'created_device' => 'Windows · Chrome']);

    Livewire::test('pages::tenant.sales.invoices')->call('openInvoiceFromSearch', $sale->id)
        ->assertSee('أُنشئت من: iPhone · iOS 18.2 · Safari');
    Livewire::test('pages::tenant.purchases.invoices')->call('openPurchaseFromSearch', $purchase->id)
        ->assertSee('أُنشئت من: Windows · Chrome');
    Livewire::test('pages::tenant.pos.sales')->call('loadInvoice', $posSale->id)
        ->assertSee('Android 14 · SM-S928B · Chrome');
});
