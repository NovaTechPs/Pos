<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\CustomerOrder;
use App\Models\Order;
use App\Models\Party;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantNavigation;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Orders store', 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true, 'is_active' => true]);
    $this->kettle = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Kettle', 'product_number' => 'K1', 'cost_price' => 5]);
    $this->stock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->kettle->id, 'stock_quantity' => 1, 'retail_price' => 25, 'wholesale_price' => 20]);
    $this->party = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'محل النور', 'phone' => '0598000000',
        'type' => 'customer', 'is_active' => true, 'opening_balance' => 0, 'current_balance' => 0]);
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
});

test('the invoices menu offers a new order and the orders list', function (): void {
    $invoices = collect(TenantNavigation::groups($this->owner))->firstWhere('label', __('Invoices'));
    expect(collect($invoices['items'])->pluck('route')->all())
        ->toContain('tenant.sales-orders.create')->toContain('tenant.sales-orders');
    $this->get(route('tenant.sales-orders.create'))->assertOk()->assertSee('طلبية جديدة');
    $this->get(route('tenant.sales-orders'))->assertOk()->assertSee('الطلبيات');
});

test('an order taken for a customer waits for its goods, then becomes a sales invoice', function (): void {
    Livewire::test('pages::tenant.sales-orders.edit')
        ->set('customerSearch', 'النور')->assertSee('محل النور')
        ->call('pickCustomer', $this->party->id)
        ->set('productSearch', 'Kett')->assertSee('Kettle')
        ->call('addFirst')
        ->set('lines.0.quantity', 3)
        ->set('visitDate', '2026-12-20')
        ->assertSee('ناقص 2')
        ->call('save')->assertSet('errorMessage', null)->assertRedirect();

    $order = CustomerOrder::query()->sole();
    expect($order->status)->toBe('waiting')->and($order->source)->toBe('staff')
        ->and((float) $order->total)->toBe(60.0)
        ->and($order->visit_date->toDateString())->toBe('2026-12-20')
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(1.0)
        ->and((float) $this->party->fresh()->current_balance)->toBe(0.0);

    Livewire::test('pages::tenant.sales-orders.index')->assertSee($order->reference)->assertSee('بانتظار البضاعة')
        ->call('show', $order->id)->assertSee('ناقص 2');

    // The goods arrive: the order is ready, and is turned into the invoice.
    $this->stock->update(['stock_quantity' => 5]);
    Livewire::test('pages::tenant.sales-orders.index')->assertSee('1 جاهزة للتجهيز')->call('show', $order->id)->assertSee('حوّل لفاتورة مبيعات');
    expect($order->fresh()->status)->toBe('ready');

    Shift::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'opened_by' => $this->owner->id,
        'opened_at' => now(), 'status' => 'open', 'opening_cash' => 0]);
    $invoicePage = Livewire::withQueryParams(['customer_order' => $order->id])->test('pages::tenant.sales.invoices')
        ->assertSet('selectedCustomerId', $this->party->id)->assertSet('customerOrderId', $order->id);
    $line = collect($invoicePage->get('cart'))->sole();
    expect((float) $line['quantity'])->toBe(3.0)->and((float) $line['price'])->toBe(20.0);
    $invoicePage->call('saveInvoice')->assertSet('errorMessage', null);

    $invoice = Order::query()->where('customer_id', $this->party->id)->sole();
    expect($order->fresh()->status)->toBe('invoiced')->and((int) $order->fresh()->order_id)->toBe($invoice->id)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(2.0)
        ->and((float) $this->party->fresh()->current_balance)->toBe(60.0);
});

test('an open order is edited and cancelled from the orders page', function (): void {
    Livewire::test('pages::tenant.sales-orders.edit')->call('pickCustomer', $this->party->id)
        ->call('addProduct', $this->kettle->id)->call('save');
    $order = CustomerOrder::query()->sole();
    expect($order->status)->toBe('ready');

    Livewire::test('pages::tenant.sales-orders.edit', ['order' => $order->id])
        ->assertSet('customerId', $this->party->id)->set('lines.0.price', 18)->set('notes', 'Blue only')->call('save');
    expect((float) $order->fresh()->total)->toBe(18.0)->and($order->fresh()->notes)->toBe('Blue only');

    Livewire::test('pages::tenant.sales-orders.index')->call('setStatus', $order->id, 'cancelled');
    expect($order->fresh()->status)->toBe('cancelled');
    $this->get(route('tenant.sales-orders.edit', $order->id))->assertNotFound();
});

test('«فوترة المتوفر» invoices what is in stock and leaves the rest waiting', function (): void {
    Livewire::test('pages::tenant.sales-orders.edit')->call('pickCustomer', $this->party->id)
        ->call('addProduct', $this->kettle->id)->set('lines.0.quantity', 3)->call('save');
    $order = CustomerOrder::query()->sole();
    Livewire::test('pages::tenant.sales-orders.index')->call('show', $order->id)->assertSee('فوترة المتوفر فقط والباقي ينتظر');

    Shift::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'opened_by' => $this->owner->id,
        'opened_at' => now(), 'status' => 'open', 'opening_cash' => 0]);
    $page = Livewire::withQueryParams(['customer_order' => $order->id, 'available_only' => 1])->test('pages::tenant.sales.invoices');
    expect((float) collect($page->get('cart'))->sole()['quantity'])->toBe(1.0);
    $page->call('saveInvoice')->assertSet('errorMessage', null);

    expect($order->fresh()->status)->toBe('waiting')->and($order->fresh()->order_id)->toBeNull()
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(0.0);
    Livewire::test('pages::tenant.sales-orders.index')->call('show', $order->id)->assertSee('فُوتر 1 — الباقي 2')
        ->assertSee(Order::query()->sole()->invoice_number);
});

test('«عرض سعر» in the POS saves the invoice as an order for its customer, not as a sale', function (): void {
    Shift::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'opened_by' => $this->owner->id,
        'opened_at' => now(), 'status' => 'open', 'opening_cash' => 0]);
    $pos = Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $this->kettle->id)
        ->call('selectInlineProduct', $this->kettle->id)->assertSee('عرض سعر');

    // Without a customer it says to pick one: the order is saved in their name.
    $pos->call('saveAsQuote')->assertSet('errorMessage', 'اختر الزبون أولاً: عرض السعر يُحفظ طلبيةً باسمه.');
    expect(CustomerOrder::query()->count())->toBe(0);

    $pos->set('selectedCustomerId', $this->party->id)->call('saveAsQuote')->assertSet('errorMessage', null)
        ->assertSet('cart', [])->assertSet('selectedCustomerId', null);

    $order = CustomerOrder::query()->sole();
    $line = $order->items()->sole();
    expect($order->source)->toBe('staff')->and((int) $order->party_id)->toBe($this->party->id)
        ->and((int) $order->branch_id)->toBe($this->branch->id)
        ->and((float) $line->quantity)->toBe(2.0)->and((float) $line->unit_price)->toBe(25.0)
        ->and((float) $order->total)->toBe(50.0)
        ->and(Order::query()->count())->toBe(0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(1.0)
        ->and((float) $this->party->fresh()->current_balance)->toBe(0.0);
    expect($pos->get('successMessage'))->toContain($order->reference);
});

test('a quotation saved from the POS is offered as a PDF and on WhatsApp', function (): void {
    Shift::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'opened_by' => $this->owner->id,
        'opened_at' => now(), 'status' => 'open', 'opening_cash' => 0]);
    $pos = Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $this->kettle->id)
        ->set('selectedCustomerId', $this->party->id)->call('saveAsQuote')->assertSet('errorMessage', null);
    $order = CustomerOrder::query()->sole();
    $pdfUrl = route('tenant.sales-orders.pdf', ['orderId' => $order->id]);
    $pos->assertSet('lastQuote.id', $order->id)->assertSee('عرض سعر '.$order->reference)->assertSee($pdfUrl, false)
        ->call('sendQuoteWhatsApp')->assertDispatched('whatsapp-invoice', fn (string $name, array $event): bool => $event['phone'] === '972598000000'
            && $event['pdfUrl'] === $pdfUrl && str_contains($event['message'], 'عرض سعر '.$order->reference)
            && str_contains($event['message'], 'الإجمالي: 25.00') && str_ends_with($event['filename'], '.pdf'));

    $response = $this->get($pdfUrl.'?paper=a4');
    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($response->streamedContent())->toStartWith('%PDF');

    // Another store's order is not found.
    $other = Tenant::create(['name' => 'Other', 'is_active' => true]);
    $order->forceFill(['tenant_id' => $other->id])->save();
    $this->get($pdfUrl)->assertNotFound();
});
