<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر الأسعار']);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    Shift::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'opened_by' => $this->user->id, 'opened_at' => now(), 'status' => 'open', 'opening_cash' => 0]);

    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'تيرموس', 'product_number' => 'I00000022', 'cost_price' => 12]);
    BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $this->product->id, 'stock_quantity' => 50, 'retail_price' => 20, 'wholesale_price' => 17]);
    $this->customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'أبو أحمد', 'type' => 'customer', 'is_active' => true]);
    $this->otherCustomer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون آخر', 'type' => 'customer', 'is_active' => true]);

    foreach ([[$this->customer, 16.5, now()->subDays(2)], [$this->customer, 18.0, now()->subDay()], [$this->otherCustomer, 15.0, now()]] as $index => [$party, $price, $date]) {
        $order = Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_id' => $party->id, 'customer_name' => $party->name,
            'invoice_number' => 'OLD-'.$index, 'type' => 'pos', 'status' => 'completed', 'subtotal' => $price, 'total' => $price, 'paid_amount' => $price]);
        $order->forceFill(['created_at' => $date])->save();
        OrderItem::create(['tenant_id' => $this->tenant->id, 'order_id' => $order->id, 'product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => $price, 'total_price' => $price, 'cost_price' => 12, 'total_cost' => 12]);
    }
});

test('items added for a customer use the registered price, not the last price sold to them', function (): void {
    $component = Livewire::test('pages::tenant.pos.sales')
        ->call('selectCustomer', $this->customer->id)
        ->call('selectInlineProduct', $this->product->id);

    $line = collect($component->get('cart'))->first();
    expect((float) $line['price'])->toBe(20.0)
        ->and($line['customer_price'])->toBeFalse()
        ->and($line['price_manual'])->toBeFalse();
    $component->assertDontSee('data-pos-customer-price', false);
});

test('choosing a customer keeps the registered price on lines already in the cart', function (): void {
    $component = Livewire::test('pages::tenant.pos.sales')
        ->call('selectInlineProduct', $this->product->id)
        ->call('selectCustomer', $this->customer->id);

    expect((float) collect($component->get('cart'))->first()['price'])->toBe(20.0);
});

test('F8 puts the last price sold to the customer on the line', function (): void {
    $component = Livewire::test('pages::tenant.pos.sales')
        ->call('selectCustomer', $this->customer->id)
        ->call('selectInlineProduct', $this->product->id)
        ->assertSee('x-on:keydown.window.f8=', false)
        ->assertSee('x-on:keydown.window.f9=', false);
    $lineKey = (string) array_key_first($component->get('cart'));
    $component->call('updateCartField', $lineKey, 'quantity', 2)
        ->call('applyLastCustomerPrice', $lineKey)
        ->assertReturned(18.0)
        ->assertSee('data-pos-customer-price', false);

    $line = $component->get('cart')[$lineKey];
    expect((float) $line['price'])->toBe(18.0)
        ->and((float) $line['subtotal'])->toBe(36.0)
        ->and($line['customer_price'])->toBeTrue()
        ->and($line['price_manual'])->toBeTrue();
});

test('F8 explains a missing customer or a customer without previous sales and keeps the price', function (): void {
    $newCustomer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون جديد', 'type' => 'customer', 'is_active' => true]);
    $component = Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $this->product->id);
    $lineKey = (string) array_key_first($component->get('cart'));

    $component->call('applyLastCustomerPrice', $lineKey)
        ->assertSet('errorMessage', 'اختر الزبون أولاً لاستخدام آخر سعر بيع له.')
        ->call('selectCustomer', $newCustomer->id)
        ->call('applyLastCustomerPrice', $lineKey)
        ->assertSet('errorMessage', 'لا يوجد سعر بيع سابق لهذا الصنف عند هذا الزبون.');

    expect((float) $component->get('cart')[$lineKey]['price'])->toBe(20.0);
});

test('F8 is refused for a cashier who may not change prices', function (): void {
    $component = Livewire::test('pages::tenant.pos.sales')
        ->call('selectCustomer', $this->customer->id)
        ->call('selectInlineProduct', $this->product->id);
    $lineKey = (string) array_key_first($component->get('cart'));
    Gate::before(fn ($user, string $ability): ?bool => $ability === 'pos.price.edit' ? false : null);
    $this->user->forceFill(['is_owner' => false])->save();

    $component->call('applyLastCustomerPrice', $lineKey)->assertForbidden();
});

test('changing or clearing the customer drops the previous customer price but keeps a typed price', function (): void {
    $component = Livewire::test('pages::tenant.pos.sales')
        ->call('selectCustomer', $this->customer->id)
        ->call('selectInlineProduct', $this->product->id);
    $lineKey = (string) array_key_first($component->get('cart'));

    $component->call('applyLastCustomerPrice', $lineKey)->call('selectCustomer', $this->customer->id);
    expect((float) $component->get('cart')[$lineKey]['price'])->toBe(18.0);

    $component->call('selectCustomer', $this->otherCustomer->id);
    expect((float) $component->get('cart')[$lineKey]['price'])->toBe(20.0)
        ->and($component->get('cart')[$lineKey]['customer_price'])->toBeFalse();

    $component->call('applyLastCustomerPrice', $lineKey)->call('clearCustomer');
    expect((float) $component->get('cart')[$lineKey]['price'])->toBe(20.0);

    $component->call('updateCartField', $lineKey, 'price', 19.25)->call('selectCustomer', $this->customer->id);
    expect((float) $component->get('cart')[$lineKey]['price'])->toBe(19.25);
});

test('the last customer price is kept when the invoice is saved', function (): void {
    $component = Livewire::test('pages::tenant.pos.sales')
        ->call('selectCustomer', $this->customer->id)
        ->call('selectInlineProduct', $this->product->id);
    $component->call('applyLastCustomerPrice', (string) array_key_first($component->get('cart')))
        ->call('checkout')
        ->assertSet('showCustomerPaymentModal', true)
        ->set('customerPaymentAmount', 18)
        ->call('confirmCustomerPayment')
        ->assertSet('errorMessage', null);

    $order = Order::query()->where('invoice_number', 'not like', 'OLD-%')->sole();
    expect((float) $order->items()->sole()->unit_price)->toBe(18.0)
        ->and((float) $order->total)->toBe(18.0);
});

test('pos cart lines open the price history with the customer, branch prices and costs', function (): void {
    Livewire::test('pages::tenant.pos.sales')
        ->call('selectCustomer', $this->customer->id)
        ->call('selectInlineProduct', $this->product->id)
        ->assertSee('data-pos-price-history', false)
        ->assertSee("open-product-price-history', { productId: {$this->product->id}, customerId: {$this->customer->id}, tab: 'customerSales' }", false);

    Livewire::test('product-price-history-modal')
        ->dispatch('open-product-price-history', productId: $this->product->id, customerId: $this->customer->id)
        ->assertSee('data-price-history-branch-prices', false)
        ->assertSee('سعر البيع (مفرق)')
        ->assertSee('20.00')
        ->assertSee('17.00')
        ->assertSee('أسعار البيع لهذا الزبون')
        ->assertSee('18.00')
        ->assertSee('16.50')
        ->assertSee('أسعار البيع لكل الزبائن')
        ->assertSee('15.00')
        ->assertSee('التكلفة الحالية: 12.00');
});

test('the customer picker focuses its search and supports arrow keys, enter and escape', function (): void {
    Livewire::test('pages::tenant.pos.sales')
        ->call('openCustomerModal')
        ->assertSet('showCustomerModal', true)
        ->assertSee('data-pos-customer-picker', false)
        ->assertSee('x-init="$nextTick(() => requestAnimationFrame(() => { $el.focus({ preventScroll: true }); $el.select(); }))"', false)
        ->assertSee('x-on:keydown.arrow-down.prevent.stop="move(1)"', false)
        ->assertSee('x-on:keydown.arrow-up.prevent.stop="move(-1)"', false)
        ->assertSee('x-on:keydown.enter.prevent.stop="$root.querySelector(\'[data-pos-customer-result]\')?.click()"', false)
        ->assertSee('x-on:keydown.escape.stop="$wire.set(\'showCustomerModal\', false)"', false)
        ->assertSee('data-pos-customer-result', false)
        ->assertSee('أبو أحمد');
});
