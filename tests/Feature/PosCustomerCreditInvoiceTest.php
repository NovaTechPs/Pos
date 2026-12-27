<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchSyncOperation;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ReportingService;
use Livewire\Livewire;

test('cost preview excludes delivery fees from expected profit', function (): void {
    $tenant = Tenant::query()->create(['name' => 'متجر عرض التكلفة']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    Shift::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'opening_cash' => 0, 'status' => 'open', 'opened_at' => now(), 'opened_by' => $user->id]);
    $product = Product::query()->create(['tenant_id' => $tenant->id, 'name' => 'صنف التكلفة', 'cost_price' => 4]);
    BranchProduct::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock_quantity' => 5, 'retail_price' => 10]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    Livewire::test('pages::tenant.pos.sales')
        ->call('selectInlineProduct', $product->id)
        ->call('openCostModal')
        ->assertSet('showCostModal', true)
        // Arrow keys move a row highlight inside the popup and stop there, so they never reach the cart behind it.
        ->assertSeeHtml('lineCount: 1,')
        ->assertSeeHtml('x-on:keydown.arrow-down.prevent.stop="moveLine(activeLine + 1)"')
        ->assertSeeHtml('x-on:keydown.arrow-up.prevent.stop="moveLine(activeLine - 1)"')
        ->assertSeeHtml('x-ref="costLines"')
        ->assertSeeHtml('data-pos-cost-modal-keys')
        // Explicit light colours and a card layout keep the popup readable on a phone in dark mode.
        ->assertSeeHtml('pos-cost-table')
        ->assertSeeHtml('data-label="الربح"')
        ->assertSeeHtml('[color-scheme:light]')
        ->assertSet('expected_profit', 6.0)
        ->set('delivery_fee', 5)
        ->assertSet('total', 15.0)
        ->assertSet('expected_profit', 6.0)
        ->set('discount_amount', 2)
        ->assertSet('total', 13.0)
        ->assertSet('expected_profit', 4.0)
        ->set('custom_final_total', 8)
        ->assertSet('expected_profit', -1.0)
        ->set('delivery_fee', 10)
        ->assertSet('total', 13.0)
        ->assertSet('expected_profit', -1.0)
        ->set('cart', [])
        ->assertSet('expected_profit', 0.0);
});

test('customer checkout saves a sales invoice and only its actual payment enters the shift', function (float $paid, string $status, string $mode, string $paymentMethod = 'cash'): void {
    config(['branch-sync.mode' => $mode]);
    $tenant = Tenant::query()->create(['name' => 'متجر الآجل']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $customer = Party::query()->create(['tenant_id' => $tenant->id, 'name' => 'زبون آجل', 'type' => 'customer', 'is_active' => true]);
    $shift = Shift::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'opening_cash' => 50, 'status' => 'open', 'opened_at' => now(), 'opened_by' => $user->id]);
    $product = Product::query()->create(['tenant_id' => $tenant->id, 'name' => 'صنف الآجل', 'cost_price' => 4]);
    $stock = BranchProduct::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock_quantity' => 5, 'retail_price' => 10]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    $component = Livewire::test('pages::tenant.pos.sales')
        ->call('selectInlineProduct', $product->id)
        ->set('selectedCustomerId', $customer->id)
        ->set('payment_method', $paymentMethod)
        ->set('selectedCustomerId', $customer->id)
        ->call('checkout')
        ->assertSet('showCustomerPaymentModal', true)
        ->set('customerPaymentAmount', $paid)
        ->call('confirmCustomerPayment')
        ->assertSet('errorMessage', null)
        ->assertSet('invoiceEditMode', false)
        ->assertSet('currentInvoiceId', null)
        ->assertSet('cart', [])
        ->assertSet('selectedCustomerId', null)
        ->assertSee('وفتح فاتورة جديدة');

    $order = Order::query()->sole();
    $component->assertSet('currentInvoiceId', null)
        ->call('loadInvoice', $order->id)
        ->assertSet('currentInvoiceId', $order->id);

    expect($order->type)->toBe('pos')
        ->and((int) $order->shift_id)->toBe($shift->id)
        ->and((float) $order->paid_amount)->toBe($paid)
        ->and($order->payment_status)->toBe($status)
        ->and((float) $stock->fresh()->stock_quantity)->toBe(4.0)
        ->and(Payment::query()->count())->toBe($paid > 0 ? 1 : 0);

    if ($paid > 0) {
        $payment = Payment::query()->sole();
        expect((int) $payment->shift_id)->toBe($shift->id)
            ->and((float) $payment->amount)->toBe($paid)
            ->and((int) $payment->party_id)->toBe($customer->id);
    }

    $cashPaid = $paymentMethod === 'cash' ? $paid : 0.0;
    Livewire::test('pages::tenant.pos.sales')
        ->set('cart', [])
        ->set('currentInvoiceId', null)
        ->set('editingInvoiceId', null)
        ->set('invoiceEditMode', false)
        ->set('selectedCustomerId', null)
        ->call('prepareCloseShift')
        ->assertSet('shift_total_sales', 10.0)
        ->assertSet('shift_cash_receipts', $cashPaid)
        ->assertSet('shift_expected_cash', 50 + $cashPaid);

    $component
        ->call('editLoadedInvoice')
        ->assertSet('invoiceEditMode', true);

    Livewire::test('pages::tenant.customers.index')->call('openStatementModal', $customer->id)
        ->assertSee('فاتورة مبيعات #'.$order->invoice_number);

    Livewire::test('pages::tenant.customers.index')
        ->call('openStatementModal', $customer->id)
        ->call('openStatementDocument', 'order', $order->id)
        ->assertDispatched('open-statement-document', url: route('tenant.sale-invoices', ['invoice' => $order->id]));

    expect((float) $order->fresh()->paid_amount)->toBe($paid)
        ->and($order->fresh()->payment_status)->toBe($status);

    if ($mode === 'edge') {
        $operation = BranchSyncOperation::query()->where('operation_type', 'sale.upsert')->sole();
        expect($operation->payload['order']['type'])->toBe('pos')
            ->and((float) $operation->payload['order']['paid_amount'])->toBe($paid);
        if ($paid === 0.0) {
            expect($operation->payload['payment'])->toBeNull();
        }
    }
})->with([
    'unpaid on server' => [0.0, 'unpaid', 'central'],
    'partial on server' => [4.0, 'partial', 'central'],
    'paid on server' => [10.0, 'paid', 'central'],
    'unpaid offline' => [0.0, 'unpaid', 'edge'],
    'partial offline' => [4.0, 'partial', 'edge'],
    'partial card payment' => [4.0, 'partial', 'central', 'card'],
]);

test('delivery notes are saved on the invoice while the delivery fee stays out of the shift', function (): void {
    config(['branch-sync.mode' => 'central']);
    $tenant = Tenant::query()->create(['name' => 'متجر التوصيل']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $customer = Party::query()->create(['tenant_id' => $tenant->id, 'name' => 'زبون التوصيل', 'type' => 'customer', 'is_active' => true]);
    $deliveryCompany = Party::query()->create(['tenant_id' => $tenant->id, 'name' => 'شركة التوصيل', 'type' => 'supplier', 'is_active' => true]);
    $shift = Shift::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'opening_cash' => 50, 'status' => 'open', 'opened_at' => now(), 'opened_by' => $user->id]);
    $product = Product::query()->create(['tenant_id' => $tenant->id, 'name' => 'صنف توصيل', 'cost_price' => 4]);
    BranchProduct::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock_quantity' => 5, 'retail_price' => 10]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    Livewire::test('pages::tenant.pos.sales')
        ->call('selectInlineProduct', $product->id)
        ->set('selectedCustomerId', $customer->id)
        ->set('deliveryCompanyId', $deliveryCompany->id)
        ->set('delivery_fee', 5)
        ->set('deliveryCustomerName', 'زبون التوصيل')
        ->set('deliveryCustomerPhone', '0599999999')
        ->set('deliveryCustomerAddress', 'عنوان التوصيل')
        ->set('deliveryNotes', 'اتصل قبل الوصول')
        ->set('paid_amount', 15)
        ->call('checkout')
        ->set('customerPaymentAmount', 15)
        ->call('confirmCustomerPayment')
        ->assertSet('errorMessage', null);

    $order = Order::query()->sole();
    $payment = Payment::query()->sole();

    expect((float) $order->total)->toBe(15.0)
        ->and((int) $order->customer_id)->toBe($customer->id)
        ->and((float) $order->delivery_fee)->toBe(5.0)
        ->and((float) $order->paid_amount)->toBe(15.0)
        ->and($order->notes)->toContain('ملاحظة التوصيل: اتصل قبل الوصول')
        ->and((float) $payment->amount)->toBe(10.0)
        ->and($payment->notes)->toContain('لا يشمل رسوم التوصيل: 5.00');

    $statement = (new ReportingService($user))->prepare('statement', [
        'from' => now()->subYear()->toDateString(),
        'to' => now()->addYear()->toDateString(),
        'party_id' => $customer->id,
        'product_id' => null,
        'search' => '',
        'party_type' => 'all',
        'balance_side' => 'all',
        'stock_filter' => 'all',
        'source' => '',
        'sale_kind' => '',
    ]);
    expect((float) $statement['summary']['إجمالي المدين'])->toBe(10.0);

    $deliveryStatement = (new ReportingService($user))->prepare('statement', [
        'from' => now()->subYear()->toDateString(),
        'to' => now()->addYear()->toDateString(),
        'party_id' => $deliveryCompany->id,
        'product_id' => null,
        'search' => '',
        'party_type' => 'all',
        'balance_side' => 'all',
        'stock_filter' => 'all',
        'source' => '',
        'sale_kind' => '',
    ]);
    // The delivery fee is only a note on the invoice: it never enters the delivery company's account.
    expect((float) $deliveryStatement['summary']['إجمالي الدائن'])->toBe(0.0)
        ->and($deliveryStatement['query']->count())->toBe(0);

    $customerCopy = Livewire::withQueryParams(['customer_copy' => 1])
        ->test('pages::tenant.pos.sales')
        ->call('loadInvoice', $order->id)
        ->call('printReceipt')
        ->assertDispatched('print-receipt')
        ->get('receipt');
    expect($customerCopy['delivery_fee'])->toBe('0.00')
        ->and($customerCopy['total_amount'])->toBe('10.00');

    Livewire::test('pages::tenant.pos.sales')
        ->set('cart', [])
        ->call('prepareCloseShift')
        ->assertSet('shift_cash_receipts', 10.0)
        ->assertSet('shift_expected_cash', 60.0);

    expect((int) $payment->shift_id)->toBe($shift->id);
});

test('a customer picked by mistake can be removed from the payment prompt and the sale saved as cash', function (): void {
    $tenant = Tenant::query()->create(['name' => 'متجر إزالة الزبون']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $customer = Party::query()->create(['tenant_id' => $tenant->id, 'name' => 'زبون بالخطأ', 'type' => 'customer', 'is_active' => true]);
    Shift::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'opening_cash' => 0, 'status' => 'open', 'opened_at' => now(), 'opened_by' => $user->id]);
    $product = Product::query()->create(['tenant_id' => $tenant->id, 'name' => 'صنف نقدي', 'cost_price' => 4]);
    BranchProduct::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock_quantity' => 5, 'retail_price' => 10]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    Livewire::test('pages::tenant.pos.sales')
        ->call('selectInlineProduct', $product->id)
        ->call('selectCustomer', $customer->id)
        ->assertSee('إزالة الزبون')
        ->set('paid_amount', 3)
        ->call('checkout')
        ->assertSet('showCustomerPaymentModal', true)
        ->assertSee('إزالة الزبون وحفظ كفاتورة نقدية')
        ->call('removeCustomerAndCheckout')
        ->assertSet('errorMessage', null)
        ->assertSet('showCustomerPaymentModal', false)
        ->assertSet('selectedCustomerId', null)
        ->assertSet('cart', []);

    $order = Order::query()->sole();
    expect($order->customer_id)->toBeNull()
        ->and((float) $order->paid_amount)->toBe(10.0)
        ->and($order->payment_status)->toBe('paid')
        ->and((float) $customer->fresh()->current_balance)->toBe(0.0);
});

test('the customer payment dialog renders once, is labelled, and closes on escape without saving', function (): void {
    $tenant = Tenant::query()->create(['name' => 'متجر نافذة الدفع']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $customer = Party::query()->create(['tenant_id' => $tenant->id, 'name' => 'زبون النافذة', 'type' => 'customer', 'is_active' => true]);
    Shift::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'opening_cash' => 0, 'status' => 'open', 'opened_at' => now(), 'opened_by' => $user->id]);
    $product = Product::query()->create(['tenant_id' => $tenant->id, 'name' => 'صنف النافذة', 'cost_price' => 4]);
    BranchProduct::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock_quantity' => 5, 'retail_price' => 10]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    $component = Livewire::test('pages::tenant.pos.sales')
        ->call('selectInlineProduct', $product->id)
        ->call('selectCustomer', $customer->id)
        ->call('checkout')
        ->assertSet('showCustomerPaymentModal', true);

    $html = $component->html();

    expect(substr_count($html, 'كم دفع الزبون؟'))->toBe(1)
        ->and(substr_count($html, 'wire:model.live.debounce.300ms="customerPaymentAmount"'))->toBe(1)
        ->and($html)->toContain('role="dialog"', 'aria-labelledby="pos-customer-payment-title"',
            'aria-label="إغلاق نافذة الدفع"', 'for="pos-customer-payment-amount"', 'id="pos-customer-payment-amount"');

    // Enter in the amount moves to the save button; holding the key down must not save by itself.
    expect($html)->toContain('x-on:keydown.enter.prevent.stop="$refs.confirmCustomerPayment.focus()"',
        'x-ref="confirmCustomerPayment" wire:click="confirmCustomerPayment"',
        'x-on:keydown.enter="if ($event.repeat) $event.preventDefault()"');

    // Escape on the point of sale calls cancelInvoiceDialogs, which must also dismiss the payment dialog.
    $component->call('cancelInvoiceDialogs')
        ->assertSet('showCustomerPaymentModal', false)
        ->assertCount('cart', 1);

    expect(Order::query()->count())->toBe(0);
});

test('F2 holds the invoice only, while F10 is the shortcut that focuses product search', function (): void {
    $tenant = Tenant::query()->create(['name' => 'متجر الاختصارات']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    Shift::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'opening_cash' => 0, 'status' => 'open', 'opened_at' => now(), 'opened_by' => $user->id]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    $html = Livewire::test('pages::tenant.pos.sales')->html();

    expect(substr_count(strtolower($html), '.f2.'))->toBe(1)
        ->and($html)->toContain('x-on:keydown.window.f2.prevent', '$wire.holdInvoice()', 'F10 بحث')
        ->and($html)->not->toContain('F2 بحث');
});

test('the remove button clears the customer before checkout', function (): void {
    $tenant = Tenant::query()->create(['name' => 'متجر مسح الزبون']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $customer = Party::query()->create(['tenant_id' => $tenant->id, 'name' => 'زبون مؤقت', 'type' => 'customer', 'is_active' => true]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    Livewire::test('pages::tenant.pos.sales')
        ->call('selectCustomer', $customer->id)
        ->assertSet('selectedCustomerId', $customer->id)
        ->call('clearCustomer')
        ->assertSet('selectedCustomerId', null)
        ->assertDontSee('إزالة الزبون');
});

test('the cost window and the below-cost warning count fractional quantities', function (): void {
    $tenant = Tenant::query()->create(['name' => 'متجر الكميات العشرية']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    Shift::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'opening_cash' => 0, 'status' => 'open', 'opened_at' => now(), 'opened_by' => $user->id]);
    $product = Product::query()->create(['tenant_id' => $tenant->id, 'name' => 'جبنة بالكيلو', 'cost_price' => 4]);
    BranchProduct::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock_quantity' => 50, 'retail_price' => 10]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    $component = Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $product->id);
    $lineKey = array_key_first($component->get('cart'));

    // 2.5 kg × 4 = 10.00 cost and 25.00 − 10.00 = 15.00 profit, not 2 kg × 4 = 8.00 and 17.00.
    $component->call('updateCartField', $lineKey, 'quantity', '2.5')
        ->call('openCostModal')
        ->assertSeeHtml('data-label="إ. التكلفة" class="p-2 text-center font-mono text-(--ui-danger-text)')
        ->assertSeeHtml('max-sm:before:content-[attr(data-label)]">10.00</td>')
        ->assertSeeHtml('max-sm:before:content-[attr(data-label)]" dir="ltr">15.00</td>')
        ->assertSet('expected_profit', 15.0);

    // Half a kilo sold below cost is still below cost.
    $component->call('updateCartField', $lineKey, 'quantity', '0.5')
        ->call('updateCartField', $lineKey, 'price', '3')
        ->assertSet('has_below_cost_item', true);
});
