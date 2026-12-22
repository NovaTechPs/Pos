<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchSyncDevice;
use App\Models\BranchSyncOperation;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\DeviceRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'متجر بدون نت', 'is_active' => true]);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->product = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'قهوة', 'cost_price' => 4]);
    $this->stock = BranchProduct::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'retail_price' => 10, 'stock_quantity' => 50]);
    $this->customer = Party::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'زبون', 'type' => 'customer', 'is_active' => true, 'current_balance' => 0]);
    $this->supplier = Party::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'مورد', 'type' => 'supplier', 'is_active' => true, 'current_balance' => 0]);
    $this->shift = Shift::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'opened_by' => $this->user->id, 'opened_at' => now(), 'status' => 'open', 'opening_cash' => 0]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    config(['app.desktop' => true, 'branch-sync.mode' => 'edge', 'branch-sync.server_url' => 'https://central.example',
        'branch-sync.token' => 'device-secret', 'branch-sync.tenant_id' => $this->tenant->id, 'branch-sync.branch_id' => $this->branch->id]);
    TenantSetting::set($this->tenant->id, 'desktop_shared_stock_'.$this->branch->id, json_encode([$this->product->id => 50]));
    Http::preventStrayRequests();
    Http::fake(fn () => Http::failedConnection());
});

/** Sells some units in the POS, on the account of a customer when one is given. */
function sellOffline(object $context, int $quantity, ?Party $customer = null, float $paid = 0): Order
{
    $page = Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $context->product->id);
    $page->call('updateCartField', array_key_first($page->get('cart')), 'quantity', $quantity);
    if ($customer) {
        $page->set('selectedCustomerId', $customer->id)->set('customerPaymentConfirmed', true)->set('paid_amount', $paid);
    }
    $page->call('checkoutAndPrint')->assertSet('errorMessage', null);

    return Order::query()->latest('id')->firstOrFail();
}

function openForEdit(Order $order): Testable
{
    return Livewire::test('pages::tenant.pos.sales')->call('loadInvoice', $order->id)->call('editLoadedInvoice');
}

function sharedStock(object $context): float
{
    return (float) json_decode(TenantSetting::get($context->tenant->id, 'desktop_shared_stock_'.$context->branch->id), true)[$context->product->id];
}

/** @param  iterable<BranchSyncOperation>  $operations */
function uploadToCentral(object $context, iterable $operations): array
{
    config(['app.desktop' => false, 'branch-sync.mode' => 'central']);
    BranchSyncDevice::query()->firstOrCreate(['token_hash' => hash('sha256', 'central-token')], ['device_uuid' => (string) Str::uuid(),
        'tenant_id' => $context->tenant->id, 'branch_id' => $context->branch->id, 'name' => 'Windows POS']);

    return $context->withToken('central-token')->postJson('/api/branch-sync/operations', ['operations' => collect($operations)
        ->map(fn (BranchSyncOperation $operation): array => $operation->only(['operation_uuid', 'operation_type', 'payload']))->values()->all()])
        ->assertOk()->json();
}

function buyOffline(object $context, float $paid = 10): object
{
    Livewire::test('pages::tenant.purchases.invoices')->call('selectSupplier', $context->supplier->id)
        ->call('selectProduct', $context->product->id)->set('selectedQuantity', 12)->set('selectedPurchasePrice', 3)->call('commitRowToCart')
        ->call('setInvoiceDiscount', 6)->set('paidAmount', $paid)->set('paymentMethod', 'card')->call('saveInvoice')->assertSet('errorMessage', null);

    return DB::table('purchases')->latest('id')->first();
}

test('an invoice not uploaded yet is edited on the device and only its last version is uploaded', function (): void {
    $order = sellOffline($this, 3, $this->customer, 10);
    $operation = BranchSyncOperation::query()->sole();
    expect((float) $this->customer->fresh()->current_balance)->toBe(20.0)->and(sharedStock($this))->toBe(47.0);

    $page = openForEdit($order)->assertSet('invoiceEditMode', true)->assertSet('errorMessage', null);
    $page->call('updateCartField', array_key_first($page->get('cart')), 'quantity', 5)
        ->set('customerPaymentConfirmed', true)->set('paid_amount', 15)->call('checkout')->assertSet('errorMessage', null);

    $edited = BranchSyncOperation::query()->sole();
    expect(Order::query()->sole()->invoice_number)->toBe($order->invoice_number)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(45.0)
        ->and(sharedStock($this))->toBe(45.0)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(35.0)
        ->and((float) Payment::query()->sole()->amount)->toBe(15.0)
        ->and($edited->id)->toBe($operation->id)
        ->and($edited->payload['order'])->toMatchArray(['sync_uuid' => $order->sync_uuid, 'total' => 50, 'paid_amount' => 15])
        ->and($edited->payload['items'][0]['quantity'])->toEqual(5)
        ->and($edited->payload['payment']['amount'])->toEqual(15);

    // The server saves the edited invoice, once.
    $order->fresh()->forceFill(['sync_uuid' => (string) Str::uuid(), 'invoice_number' => 'DEVICE-COPY'])->save();
    Payment::query()->update(['voucher_number' => 'DEVICE-COPY']);
    expect(uploadToCentral($this, [$edited])['accepted'][$edited->operation_uuid])->toBe('synced');
    $central = Order::query()->where('sync_uuid', $order->sync_uuid)->sole();
    expect((float) $central->total)->toBe(50.0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(40.0)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(70.0);
});

test('an invoice not uploaded yet is deleted on the device and never uploaded', function (): void {
    $order = sellOffline($this, 3);

    Livewire::test('pages::tenant.pos.sales')->call('loadInvoice', $order->id)->call('deleteInvoice')
        ->assertSet('errorMessage', null)->assertSet('pendingSyncOperations', 0);

    $this->assertSoftDeleted($order);
    expect(BranchSyncOperation::query()->count())->toBe(0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(50.0)
        ->and(sharedStock($this))->toBe(50.0);
});

test('an invoice that may have reached the server is not changed on the device', function (array $state): void {
    $order = sellOffline($this, 3);
    BranchSyncOperation::query()->sole()->forceFill($state)->save();

    openForEdit($order)->assertSet('invoiceEditMode', false)
        ->assertSet('errorMessage', fn (string $message): bool => str_contains($message, 'وصلت إلى السيرفر'));
    Livewire::test('pages::tenant.pos.sales')->call('loadInvoice', $order->id)->call('deleteInvoice')
        ->assertSet('errorMessage', fn (string $message): bool => str_contains($message, 'وصلت إلى السيرفر'));

    $this->assertNotSoftDeleted($order);
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(47.0)->and(sharedStock($this))->toBe(47.0);
})->with([
    'uploaded' => [['status' => 'synced']],
    'sent without an answer' => [['status' => 'pending', 'received_at' => '2026-12-22 10:00:00']],
]);

test('an invoice sent while it was open for editing keeps its saved version', function (): void {
    $order = sellOffline($this, 3);
    $page = openForEdit($order);
    $page->call('updateCartField', array_key_first($page->get('cart')), 'quantity', 5);
    BranchSyncOperation::query()->sole()->forceFill(['received_at' => now()])->save();

    $page->call('checkout')->assertSet('errorMessage', fn (string $message): bool => str_contains($message, 'وصلت إلى السيرفر'));

    expect((float) $order->fresh()->total)->toBe(30.0)
        ->and((float) $order->items()->sole()->quantity)->toBe(3.0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(47.0)->and(sharedStock($this))->toBe(47.0);
});

test('an invoice the server refused is corrected and uploaded again under a new identifier', function (): void {
    $order = sellOffline($this, 3);
    $refused = BranchSyncOperation::query()->sole();
    $refused->forceFill(['status' => 'conflict', 'received_at' => now(), 'last_error' => 'المخزون غير كافٍ'])->save();

    $page = openForEdit($order);
    $page->call('updateCartField', array_key_first($page->get('cart')), 'quantity', 1)->call('checkout')->assertSet('errorMessage', null);

    $waiting = BranchSyncOperation::query()->sole();
    expect($waiting->status)->toBe('pending')->and($waiting->last_error)->toBeNull()->and($waiting->received_at)->toBeNull()
        ->and($waiting->operation_uuid)->not->toBe($refused->operation_uuid)
        ->and($waiting->payload['items'][0]['quantity'])->toEqual(1);
});

test('an invoice of a closed shift is not changed on the device', function (): void {
    $order = sellOffline($this, 3);
    $this->shift->update(['status' => 'closed']);

    openForEdit($order)->assertSet('invoiceEditMode', false)->assertSet('errorMessage', fn (string $message): bool => str_contains($message, 'وردية مغلقة'));
    Livewire::test('pages::tenant.pos.sales')->call('loadInvoice', $order->id)->call('deleteInvoice')
        ->assertSet('errorMessage', fn (string $message): bool => str_contains($message, 'وردية مغلقة'));
    expect(BranchSyncOperation::query()->count())->toBe(1);
});

test('a customer made after the invoice is uploaded before it once the invoice names them', function (): void {
    $order = sellOffline($this, 3);
    sellOffline($this, 1);
    $new = app(DeviceRecords::class)->createParty($this->tenant->id, $this->branch->id, ['name' => 'زبون جديد', 'type' => 'customer', 'is_active' => true]);
    sellOffline($this, 2);

    openForEdit($order)->set('selectedCustomerId', $new->id)->set('customerPaymentConfirmed', true)->set('paid_amount', 0)
        ->call('checkout')->assertSet('errorMessage', null);

    $queue = BranchSyncOperation::query()->orderBy('id')->get();
    expect($queue->pluck('operation_type')->all())->toBe(['party.created', 'sale.upsert', 'sale.upsert', 'sale.upsert'])
        ->and($queue->pluck('id')->all())->toBe(range($queue->first()->id, $queue->first()->id + 3))
        ->and($queue[1]->payload['order']['sync_uuid'])->toBe($order->sync_uuid)
        ->and($queue[1]->payload['order']['customer_id'])->toBe($new->id)
        ->and($queue[2]->payload['items'][0]['quantity'])->toEqual(1)
        ->and($queue[3]->payload['items'][0]['quantity'])->toEqual(2);
});

test('a receipt kept from a deleted invoice is uploaded as a voucher of its own', function (): void {
    $order = sellOffline($this, 3, $this->customer, 10);

    Livewire::test('pages::tenant.pos.sales')->call('loadInvoice', $order->id)->call('deleteInvoice')
        ->assertSet('showDeleteReceiptsModal', true)->call('deleteInvoice', false)->assertSet('errorMessage', null);

    $operation = BranchSyncOperation::query()->sole();
    expect($operation->operation_type)->toBe('voucher.created')
        ->and($operation->payload['voucher'])->toMatchArray(['type' => 'receipt', 'party_id' => $this->customer->id, 'order_sync_uuid' => null, 'amount' => 10])
        ->and((float) $this->customer->fresh()->current_balance)->toBe(-10.0);

    Payment::query()->update(['voucher_number' => 'DEVICE-COPY']);
    expect(uploadToCentral($this, [$operation])['accepted'][$operation->operation_uuid])->toBe('synced')
        ->and((float) $this->customer->fresh()->current_balance)->toBe(-20.0);
});

test('an invoice with a receipt voucher of its own waits for that voucher to be deleted first', function (): void {
    $order = sellOffline($this, 3, $this->customer);
    $voucher = Payment::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'party_id' => $this->customer->id,
        'order_id' => $order->id, 'type' => 'receipt', 'voucher_number' => 'REC-1', 'amount' => 5, 'payment_method' => 'cash', 'payment_date' => now()]);
    app(DeviceRecords::class)->queueVoucher($voucher, $this->branch->id);

    openForEdit($order)->assertSet('invoiceEditMode', false)->assertSet('errorMessage', fn (string $message): bool => str_contains($message, 'سند قبض مستقل'));
    expect(BranchSyncOperation::query()->count())->toBe(2);
});

test('a cash return not uploaded yet is edited and deleted on the device', function (): void {
    Livewire::test('pages::tenant.pos.sales')->call('openCashReturnModal')->call('selectCashReturnProduct', $this->product->id)
        ->set('cashReturnQuantity', 2)->set('cashReturnPrice', 10)->set('cashReturnReason', 'لم يعد يريده')
        ->call('saveCashReturn')->assertHasNoErrors();
    $return = Order::query()->where('type', 'return')->sole();
    expect((float) $this->stock->fresh()->stock_quantity)->toBe(52.0)->and(sharedStock($this))->toBe(52.0);

    Livewire::test('pages::tenant.pos.sales')->call('editCashReturn', $return->id)->assertSet('errorMessage', null)
        ->assertSet('showCashReturnModal', true)->set('cashReturnQuantity', 3)->set('cashReturnReason', 'تصحيح')
        ->call('saveCashReturn')->assertHasNoErrors();
    $operation = BranchSyncOperation::query()->sole();
    expect($operation->payload['items'][0]['quantity'])->toEqual(-3)
        ->and($operation->payload['payment']['amount'])->toEqual(30)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(53.0)->and(sharedStock($this))->toBe(53.0);

    Livewire::test('pages::tenant.pos.sales')->call('loadInvoice', $return->id)->call('deleteInvoice')->assertSet('errorMessage', null);
    $this->assertSoftDeleted($return);
    expect(BranchSyncOperation::query()->count())->toBe(0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(50.0)->and(sharedStock($this))->toBe(50.0);
});

test('a purchase invoice not uploaded yet is edited on the device with its discount and payment', function (float $paid, float $owed): void {
    $purchase = buyOffline($this);
    $page = Livewire::test('pages::tenant.purchases.invoices')->call('loadPurchase', $purchase->id)->call('editLoadedInvoice')
        ->assertSet('invoiceEditMode', true)->assertSet('discount', 6.0)->assertSet('paidAmount', 10.0)->assertSet('paymentMethod', 'card');
    $page->call('updateItemQuantity', array_key_first($page->get('cart')), 10)->set('paidAmount', $paid)
        ->call('saveInvoice')->assertSet('errorMessage', null);

    $operation = BranchSyncOperation::query()->sole();
    expect((float) DB::table('purchases')->sole()->total)->toBe(24.0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(60.0)
        ->and((float) $this->supplier->fresh()->current_balance)->toBe($owed)
        ->and((float) Payment::query()->sum('amount'))->toBe($paid)
        ->and($operation->payload['purchase'])->toMatchArray(['sync_uuid' => $purchase->sync_uuid, 'total' => 24, 'discount' => 6, 'paid_amount' => $paid])
        ->and($operation->payload['purchase']['items'][0]['quantity'])->toEqual(10);

    // The server ends with the same amounts as the device.
    DB::table('purchases')->update(['sync_uuid' => (string) Str::uuid(), 'reference_number' => 'DEVICE-COPY']);
    expect(uploadToCentral($this, [$operation])['accepted'][$operation->operation_uuid])->toBe('synced')
        ->and((float) $this->supplier->fresh()->current_balance)->toBe($owed * 2)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(70.0);
})->with(['same payment' => [10.0, 14.0], 'nothing paid' => [0.0, 24.0], 'more than the total' => [30.0, -6.0]]);

test('a purchase invoice not uploaded yet is deleted on the device and never uploaded', function (): void {
    $purchase = buyOffline($this);

    Livewire::test('pages::tenant.purchases.invoices')->call('loadPurchase', $purchase->id)->call('deleteInvoice')->assertSet('errorMessage', null);

    expect(DB::table('purchases')->whereNull('deleted_at')->count())->toBe(0)
        ->and(BranchSyncOperation::query()->count())->toBe(0)
        ->and(Payment::query()->count())->toBe(0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(50.0)
        ->and((float) $this->supplier->fresh()->current_balance)->toBe(0.0);
});
