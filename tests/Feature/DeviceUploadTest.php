<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchSyncDevice;
use App\Models\BranchSyncOperation;
use App\Models\CustomerOrder;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\CustomerOrderBook;
use App\Services\DeviceRecords;
use App\Services\SalesInvoiceNumber;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'Offline shop']);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Offline branch']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->product = Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'قهوة', 'cost_price' => 4]);
    BranchProduct::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'retail_price' => 10, 'wholesale_price' => 9, 'stock_quantity' => 50]);
    $this->customer = Party::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'زبون قديم', 'type' => 'customer', 'current_balance' => 100]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id]);
    Http::preventStrayRequests();
});

function workOnDevice(object $context): void
{
    config(['app.desktop' => true, 'branch-sync.mode' => 'edge', 'branch-sync.server_url' => 'https://central.example',
        'branch-sync.token' => 'device-secret', 'branch-sync.tenant_id' => $context->tenant->id, 'branch-sync.branch_id' => $context->branch->id]);
    Http::fake(fn () => Http::failedConnection());
}

/** Sends operations to the real upload endpoint as the central server would receive them. */
function receiveOnCentral(object $context, array $operations): TestResponse
{
    config(['app.desktop' => false, 'branch-sync.mode' => 'central']);
    BranchSyncDevice::query()->firstOrCreate(['token_hash' => hash('sha256', 'central-token')], ['device_uuid' => (string) Str::uuid(),
        'tenant_id' => $context->tenant->id, 'branch_id' => $context->branch->id, 'name' => 'Windows POS']);

    return $context->withToken('central-token')->postJson('/api/branch-sync/operations', ['operations' => $operations]);
}

function centralOperation(string $type, array $payload): array
{
    return ['operation_uuid' => (string) Str::uuid(), 'operation_type' => $type, 'payload' => $payload];
}

test('a customer added on the device gets a temporary number and waits for the upload', function (): void {
    workOnDevice($this);
    Livewire::test('pages::tenant.customers.index')->call('openCreateModal')
        ->set('name', 'زبون جديد')->set('phone', '0599000111')->set('opening_balance', 25)->set('show_balance_on_invoices', false)->call('save')->assertHasNoErrors();

    $party = Party::query()->where('name', 'زبون جديد')->sole();
    $operation = BranchSyncOperation::query()->sole();
    expect(DeviceRecords::isLocalId($party->id))->toBeTrue()
        ->and($party->id)->toBeLessThan(9_007_199_254_740_991)
        ->and((float) $party->current_balance)->toBe(25.0)
        ->and($operation->operation_type)->toBe('party.created')
        ->and($operation->status)->toBe('pending')
        ->and($operation->payload['party']['show_balance_on_invoices'])->toBeFalse()
        ->and($operation->payload['party']['id'])->toBe($party->id);

    // Before the upload it can still be corrected, and the correction is what gets uploaded.
    Livewire::test('pages::tenant.customers.index')->call('editParty', $party->id)->set('phone', '0599000222')->call('save')->assertHasNoErrors();
    expect(BranchSyncOperation::query()->sole()->payload['party']['phone'])->toBe('0599000222');

    // A customer the server already knows is changed there.
    Livewire::test('pages::tenant.customers.index')->call('editParty', $this->customer->id)->set('phone', '1')->call('save')->assertHasErrors('name');
    expect($this->customer->fresh()->phone)->toBeNull();
});

test('vouchers saved on the device move the local balance and queue one operation each', function (): void {
    workOnDevice($this);
    Livewire::test('pages::tenant.accounting.receipts')->call('selectParty', $this->customer->id)
        ->set('amount', '30')->call('saveReceipt')->assertHasNoErrors();
    Livewire::test('pages::tenant.accounting.payment')->call('setExpenseMode', true)->set('expenseCategory', 'كهرباء')
        ->set('amount', '12')->call('savePayment')->assertHasNoErrors();

    $receipt = Payment::query()->where('type', 'receipt')->sole();
    $code = app(DeviceRecords::class)->code($this->tenant->id);
    expect((float) $this->customer->fresh()->current_balance)->toBe(70.0)
        ->and($receipt->voucher_number)->toBe('REC-'.$code.'-1')
        ->and(BranchSyncOperation::query()->pluck('operation_type')->all())->toBe(['voucher.created', 'voucher.created'])
        ->and(BranchSyncOperation::query()->orderBy('id')->first()->payload['voucher'])->toMatchArray([
            'type' => 'receipt', 'party_id' => $this->customer->id, 'voucher_number' => 'REC-'.$code.'-1'])
        ->and((float) BranchSyncOperation::query()->orderBy('id')->first()->payload['voucher']['amount'])->toBe(30.0);

    // Not sent yet: an edit replaces the waiting operation, and a delete removes it.
    Livewire::test('pages::tenant.accounting.receipts')->call('editVoucherNow', $receipt->id)->set('amount', '40')->call('saveReceipt')->assertHasNoErrors();
    expect((float) BranchSyncOperation::query()->orderBy('id')->first()->payload['voucher']['amount'])->toBe(40.0)
        ->and(BranchSyncOperation::query()->count())->toBe(2);
    Livewire::test('pages::tenant.accounting.receipts')->call('confirmDelete', $receipt->id)->call('delete');
    expect(BranchSyncOperation::query()->count())->toBe(1)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(100.0);
});

test('a voucher that may have reached the server can no longer be changed on the device', function (): void {
    workOnDevice($this);
    Livewire::test('pages::tenant.accounting.receipts')->call('selectParty', $this->customer->id)->set('amount', '30')->call('saveReceipt');
    BranchSyncOperation::query()->update(['received_at' => now()]);
    $receipt = Payment::query()->sole();

    Livewire::test('pages::tenant.accounting.receipts')->call('editVoucherNow', $receipt->id)->assertSet('voucherLocked', true)
        ->set('amount', '99')->call('saveReceipt');
    Livewire::test('pages::tenant.accounting.receipts')->call('confirmDelete', $receipt->id)->call('delete');
    expect((float) $receipt->fresh()->amount)->toBe(30.0)
        ->and((float) BranchSyncOperation::query()->sole()->payload['voucher']['amount'])->toBe(30.0);
});

test('failing to reach the server keeps the operation editable, while a lost answer does not', function (): void {
    workOnDevice($this);
    Livewire::test('pages::tenant.accounting.receipts')->call('selectParty', $this->customer->id)->set('amount', '30')->call('saveReceipt');
    $this->artisan('branch-sync:push')->assertSuccessful();
    expect(BranchSyncOperation::query()->sole()->received_at)->toBeNull()
        ->and(BranchSyncOperation::query()->sole()->attempts)->toBe(1);

    Http::swap(new Factory);
    Http::fake(fn () => Http::failedConnection('cURL error 28: Operation timed out'));
    $this->artisan('branch-sync:push')->assertSuccessful();
    expect(BranchSyncOperation::query()->sole()->received_at)->not->toBeNull()
        ->and(BranchSyncOperation::query()->sole()->status)->toBe('pending');
});

test('a quotation saved at the point of sale on the device is queued for the server', function (): void {
    workOnDevice($this);
    Shift::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'opened_by' => $this->user->id,
        'opened_at' => now(), 'status' => 'open', 'opening_cash' => 0]);
    Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $this->product->id)
        ->call('selectCustomer', $this->customer->id)->call('saveAsQuote')->assertSet('errorMessage', null);

    $order = CustomerOrder::query()->sole();
    $payload = BranchSyncOperation::query()->where('operation_type', 'customer_order.created')->sole()->payload['order'];
    expect($payload['reference'])->toBe($order->reference)
        ->and($payload['party_id'])->toBe($this->customer->id)
        ->and($payload['items'])->toHaveCount(1);
    $this->get('/dashboard/sales-orders/'.$order->id.'/pdf')->assertOk()->assertDontSee('data-desktop-central-page', false);
});

test('a device gives invoices its own numbers so they never repeat a number of the website', function (): void {
    Order::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_name' => 'x',
        'invoice_number' => 'A'.$this->branch->id.'-1', 'type' => 'pos', 'status' => 'completed', 'subtotal' => 1, 'total' => 1]);
    expect(SalesInvoiceNumber::next($this->tenant->id, $this->branch->id))->toBe('A'.$this->branch->id.'-2');

    workOnDevice($this);
    $first = SalesInvoiceNumber::next($this->tenant->id, $this->branch->id);
    expect($first)->toMatch('/^A'.$this->branch->id.'[A-Z][A-Z0-9]{3}-1$/');
    Order::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_name' => 'x',
        'invoice_number' => $first, 'type' => 'pos', 'status' => 'completed', 'subtotal' => 1, 'total' => 1]);
    expect(SalesInvoiceNumber::next($this->tenant->id, $this->branch->id))->toBe(substr($first, 0, -1).'2');

    // The website's own sequence is not disturbed by the device's invoices.
    config(['app.desktop' => false, 'branch-sync.mode' => 'central']);
    expect(SalesInvoiceNumber::next($this->tenant->id, $this->branch->id))->toBe('A'.$this->branch->id.'-2');
});

test('the server creates the new customer then links what was saved for them, once', function (): void {
    $localId = DeviceRecords::FIRST_LOCAL_ID + 77;
    $sale = fn (int $customerId): array => [
        'order' => ['sync_uuid' => '7d0b1c52-7a70-4c57-9f53-1f0f6b3d8a11', 'invoice_number' => 'A1KXYZ-1', 'created_at' => now()->toISOString(),
            'created_by' => $this->user->id, 'customer_id' => $customerId, 'customer_name' => 'زبون جديد', 'type' => 'pos',
            'subtotal' => 20, 'tax_amount' => 0, 'discount_type' => 'fixed', 'discount_rate' => 0, 'discount' => 0, 'delivery_fee' => 0,
            'total' => 20, 'total_cost' => 8, 'total_profit' => 12, 'paid_amount' => 0, 'payment_status' => 'unpaid'],
        'shift' => ['sync_uuid' => '1d0b1c52-7a70-4c57-9f53-1f0f6b3d8a22', 'opening_cash' => 0, 'opened_at' => now()->toISOString()],
        'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 10, 'total_price' => 20, 'cost_price' => 4, 'total_cost' => 8, 'discount' => 0]],
        'payment' => null,
    ];
    $operations = [
        centralOperation('party.created', ['party' => ['id' => $localId, 'name' => 'زبون جديد', 'type' => 'customer', 'opening_balance' => 5, 'show_balance_on_invoices' => false, 'created_by' => $this->user->id]]),
        centralOperation('sale.upsert', $sale($localId)),
        centralOperation('voucher.created', ['voucher' => ['voucher_number' => 'REC-KXYZ-1', 'type' => 'receipt', 'party_id' => $localId, 'order_sync_uuid' => '7d0b1c52-7a70-4c57-9f53-1f0f6b3d8a11',
            'amount' => 15, 'payment_method' => 'cash', 'payment_date' => '2026-12-14', 'created_by' => $this->user->id]]),
        centralOperation('customer_order.created', ['order' => ['reference' => 'ORD-261214-ABCDE', 'party_id' => $localId, 'created_by' => $this->user->id,
            'created_at' => now()->toISOString(), 'items' => [['product_id' => $this->product->id, 'quantity' => 3, 'price' => 9]]]]),
    ];

    $response = receiveOnCentral($this, $operations)->assertOk();
    expect(array_values($response->json('accepted')))->toBe(['synced', 'synced', 'synced', 'synced']);
    $party = Party::query()->where('name', 'زبون جديد')->sole();
    expect($response->json('results.'.$operations[0]['operation_uuid']))->toBe(['party_id' => $party->id, 'code' => $party->code])
        ->and(DeviceRecords::isLocalId($party->id))->toBeFalse()
        ->and(ctype_digit($party->code))->toBeTrue()
        ->and($party->show_balance_on_invoices)->toBeFalse()
        // 5 opening + 20 unpaid sale - 15 receipt
        ->and((float) $party->current_balance)->toBe(10.0)
        ->and((int) Order::query()->sole()->customer_id)->toBe($party->id)
        ->and((float) Order::query()->sole()->paid_amount)->toBe(15.0)
        ->and((int) Payment::query()->sole()->branch_id)->toBe($this->branch->id)
        ->and(CustomerOrder::query()->sole()->reference)->toBe('ORD-261214-ABCDE')
        ->and((int) CustomerOrder::query()->sole()->party_id)->toBe($party->id);

    // The answer got lost and the device sends everything again.
    $again = receiveOnCentral($this, $operations)->assertOk();
    expect($again->json())->toBe($response->json())
        ->and(Party::query()->count())->toBe(2)->and(Payment::query()->count())->toBe(1)
        ->and((float) $party->fresh()->current_balance)->toBe(10.0);
});

test('the server refuses a voucher for a customer that did not arrive, and accepts it after the customer', function (): void {
    $localId = DeviceRecords::FIRST_LOCAL_ID + 5;
    $voucher = centralOperation('voucher.created', ['voucher' => ['voucher_number' => 'REC-KXYZ-9', 'type' => 'receipt', 'party_id' => $localId,
        'amount' => 15, 'payment_method' => 'cash', 'payment_date' => '2026-12-14']]);
    expect(receiveOnCentral($this, [$voucher])->json('accepted.'.$voucher['operation_uuid']))->toBe('conflict')
        ->and(Payment::query()->count())->toBe(0);

    $party = centralOperation('party.created', ['party' => ['id' => $localId, 'name' => 'متأخر', 'type' => 'customer']]);
    expect(array_values(receiveOnCentral($this, [$party, $voucher])->json('accepted')))->toBe(['synced', 'synced'])
        ->and((float) Party::query()->where('name', 'متأخر')->sole()->current_balance)->toBe(-15.0);
});

test('after the upload every local record of a new customer carries the central number', function (): void {
    workOnDevice($this);
    $device = app(DeviceRecords::class);
    $party = $device->createParty($this->tenant->id, $this->branch->id, ['name' => 'زبون جديد', 'type' => 'customer', 'opening_balance' => 0, 'current_balance' => 0]);
    Shift::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'opened_by' => $this->user->id,
        'opened_at' => now(), 'status' => 'open', 'opening_cash' => 0]);
    $pos = Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $this->product->id)->call('selectCustomer', $party->id);
    Livewire::test('pages::tenant.accounting.receipts')->call('selectParty', $party->id)->set('amount', '30')->call('saveReceipt')->assertHasNoErrors();
    app(CustomerOrderBook::class)->save($this->user, ['branch_id' => $this->branch->id, 'customer_id' => $party->id,
        'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'price' => 9]]]);

    Http::swap(new Factory);
    Http::fake(function ($request) use ($party) {
        $accepted = $results = [];
        foreach ($request['operations'] ?? [] as $operation) {
            $accepted[$operation['operation_uuid']] = 'synced';
            if ($operation['operation_type'] === 'party.created') {
                $results[$operation['operation_uuid']] = ['party_id' => 5001, 'code' => '812'];
            } else {
                // Payloads keep the temporary number: the server translates it.
                expect(data_get($operation, 'payload.voucher.party_id') ?? data_get($operation, 'payload.order.party_id'))->toBe($party->id);
            }
        }

        return Http::response(['accepted' => $accepted, 'results' => $results]);
    });
    Livewire::test('pages::tenant.device-upload.index')->call('upload')->call('uploadNext')
        ->assertSet('uploading', false)->assertSet('errorMessage', null)->assertSee('رُفعت كل العمليات (3)');

    expect(Party::query()->find($party->id))->toBeNull()
        ->and(Party::query()->find(5001)->only(['name', 'code']))->toBe(['name' => 'زبون جديد', 'code' => '812'])
        ->and((float) Party::query()->find(5001)->current_balance)->toBe(-30.0)
        ->and((int) Payment::query()->sole()->party_id)->toBe(5001)
        ->and((int) CustomerOrder::query()->sole()->party_id)->toBe(5001)
        ->and(BranchSyncOperation::query()->where('status', 'synced')->count())->toBe(3);
    // The invoice that was open meanwhile follows the customer.
    $pos->call('$refresh')->assertSet('selectedCustomerId', 5001);
});

test('with upload on request nothing is sent until asked, and the pages open on the device', function (): void {
    workOnDevice($this);
    Livewire::test('pages::tenant.device-upload.index')->call('setUploadMode', 'manual');
    Livewire::test('pages::tenant.accounting.receipts')->call('selectParty', $this->customer->id)->set('amount', '30')->call('saveReceipt');
    Http::swap(new Factory);
    Http::fake(fn ($request) => Http::response(['accepted' => collect($request['operations'])->pluck('operation_uuid')
        ->mapWithKeys(fn (string $uuid): array => [$uuid => 'synced'])->all()]));

    $this->artisan('branch-sync:push')->assertSuccessful();
    Http::assertNothingSent();
    expect(BranchSyncOperation::query()->sole()->status)->toBe('pending');

    $this->get('/dashboard/receipts')->assertOk()->assertSee('data-device-local-notice', false)->assertDontSee('data-desktop-central-page', false);
    $this->get('/dashboard/receipts?central=1')->assertOk()->assertSee('data-desktop-central-page', false);

    Livewire::test('pages::tenant.device-upload.index')->assertSee('بانتظار الرفع (1)')->assertSee('سند قبض')
        ->call('upload')->call('uploadNext')->assertSet('errorMessage', null)
        ->set('filter', 'synced')->assertSee('رُفعت (1)');
    expect(BranchSyncOperation::query()->sole()->status)->toBe('synced');
});

test('the upload page explains a server that is not updated yet and shows refused operations', function (): void {
    workOnDevice($this);
    Livewire::test('pages::tenant.accounting.receipts')->call('selectParty', $this->customer->id)->set('amount', '30')->call('saveReceipt');
    $status = 422;
    $accepted = 'conflict';
    Http::swap(new Factory);
    Http::fake(function ($request) use (&$status, &$accepted) {
        $uuid = $request['operations'][0]['operation_uuid'];

        return Http::response(['accepted' => [$uuid => $accepted], 'messages' => [$uuid => 'الزبون غير موجود']], $status);
    });
    $page = Livewire::test('pages::tenant.device-upload.index')->call('upload')->call('uploadNext')->assertSee('انشر آخر تحديث على السيرفر');
    expect(BranchSyncOperation::query()->sole()->status)->toBe('pending');

    $status = 200;
    $page->call('upload')->call('uploadNext')->assertSet('filter', 'conflict')->assertSee('الزبون غير موجود')->assertSee('إعادة المحاولة');
    $accepted = 'synced';
    $page->call('retry', BranchSyncOperation::query()->sole()->id)->call('uploadNext')->assertSet('errorMessage', null);
    expect(BranchSyncOperation::query()->sole()->status)->toBe('synced');
});

test('the web app has no upload page and keeps its own voucher numbers', function (): void {
    $this->get('/dashboard/device-upload')->assertNotFound();
    $this->get('/dashboard/pos')->assertOk()->assertDontSee('/dashboard/device-upload', false);
    Livewire::test('pages::tenant.accounting.receipts')->call('selectParty', $this->customer->id)->set('amount', '30')->call('saveReceipt')->assertHasNoErrors();
    expect(Payment::query()->sole()->voucher_number)->toStartWith('REC-0')
        ->and(BranchSyncOperation::query()->count())->toBe(0)
        ->and(TenantSetting::get($this->tenant->id, 'desktop_device_code'))->toBeNull();
});
