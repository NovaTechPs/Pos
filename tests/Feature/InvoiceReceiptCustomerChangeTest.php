<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ReportingService;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر السندات']);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    Shift::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'opening_cash' => 0,
        'status' => 'open', 'opened_at' => now(), 'opened_by' => $this->user->id]);
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'صنف', 'cost_price' => 4]);
    BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $this->product->id,
        'stock_quantity' => 50, 'retail_price' => 100, 'wholesale_price' => 100]);
    $this->old = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'الزبون القديم', 'type' => 'customer', 'is_active' => true, 'current_balance' => 0]);
    $this->new = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'الزبون الجديد', 'type' => 'customer', 'is_active' => true, 'current_balance' => 0]);
});

/** Opens a saved 100 invoice with a 30 receipt on the screen, with the new customer chosen, and saves it. */
function saveInvoiceWithNewCustomer(object $test, string $screen): Testable
{
    if ($screen === 'pos') {
        $page = Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $test->product->id)
            ->call('selectCustomer', $test->old->id)->call('checkout')
            ->call('setCustomerPaymentAmount', 30)->call('confirmCustomerPayment')->assertSet('errorMessage', null);

        return $page->call('loadInvoice', Order::query()->sole()->id)->call('editLoadedInvoice')
            ->call('selectCustomer', $test->new->id)->call('checkout')
            ->call('setCustomerPaymentAmount', 30)->call('confirmCustomerPayment');
    }
    if ($screen === 'wholesale') {
        $page = Livewire::test('pages::tenant.wholesale.sales')->call('addToCart', $test->product->id)
            ->call('selectCustomer', $test->old->id)->set('paidAmount', 30)->call('completeSale');

        return $page->call('loadOldInvoice', Order::query()->sole()->id)->call('editOldInvoice')
            ->call('selectCustomer', $test->new->id)->set('paidAmount', 30)->call('completeSale');
    }
    Livewire::test('pages::tenant.sales.invoices')->call('selectCustomer', $test->old->id)->call('selectProduct', $test->product->id)
        ->set('selectedQuantity', 1)->call('commitRowToCart')->set('paidAmount', 30)->call('saveInvoice');

    return Livewire::test('pages::tenant.sales.invoices')->call('loadOrder', Order::query()->sole())->call('editLoadedInvoice')
        ->call('selectCustomer', $test->new->id)->call('saveInvoice');
}

function expectBalance(object $test, Party $party, float $balance): void
{
    expect((float) $party->fresh()->current_balance)->toBe($balance)
        ->and((new ReportingService($test->user, null, false))->partyLedgerBalance($party->id))->toBe($balance);
}

test('changing the customer of an invoice asks about its receipt before saving anything', function (string $screen): void {
    saveInvoiceWithNewCustomer($this, $screen)->assertSet('showReceiptCustomerModal', true)
        ->assertSeeHtml('data-receipt-customer-modal')->assertSee('الزبون القديم')->assertSee('الزبون الجديد')
        ->set('showReceiptCustomerModal', false);

    expect((int) Order::query()->sole()->customer_id)->toBe($this->old->id)
        ->and((int) Payment::query()->sole()->party_id)->toBe($this->old->id);
    expectBalance($this, $this->old, 70.0);
    expectBalance($this, $this->new, 0.0);
})->with(['sales', 'pos', 'wholesale']);

test('the receipt can take the name of the new customer', function (string $screen): void {
    saveInvoiceWithNewCustomer($this, $screen)->call('answerReceiptCustomer', false)->assertSet('showReceiptCustomerModal', false);

    $order = Order::query()->sole();
    expect((int) $order->customer_id)->toBe($this->new->id)
        ->and((float) $order->paid_amount)->toBe(30.0)
        ->and((int) Payment::query()->sole()->party_id)->toBe($this->new->id);
    expectBalance($this, $this->old, 0.0);
    expectBalance($this, $this->new, 70.0);
})->with(['sales', 'pos', 'wholesale']);

test('the receipt can be deleted, leaving the invoice unpaid on the new customer', function (string $screen): void {
    saveInvoiceWithNewCustomer($this, $screen)->call('answerReceiptCustomer', true)->assertSet('showReceiptCustomerModal', false);

    $order = Order::query()->sole();
    expect((int) $order->customer_id)->toBe($this->new->id)
        ->and((float) $order->paid_amount)->toBe(0.0)
        ->and($order->payment_status)->toBe('unpaid')
        ->and(Payment::query()->count())->toBe(0);
    expectBalance($this, $this->old, 0.0);
    expectBalance($this, $this->new, 100.0);
})->with(['sales', 'pos', 'wholesale']);

test('a POS invoice whose receipt was deleted can be paid again', function (): void {
    $page = saveInvoiceWithNewCustomer($this, 'pos')->call('answerReceiptCustomer', true);

    $page->call('loadInvoice', Order::query()->sole()->id)->call('editLoadedInvoice')->call('checkout')
        ->call('setCustomerPaymentAmount', 40)->call('confirmCustomerPayment')
        ->assertSet('showReceiptCustomerModal', false)->assertSet('errorMessage', null);

    expect((float) Payment::query()->sole()->amount)->toBe(40.0);
    expectBalance($this, $this->new, 60.0);
});

test('saving and settling continues with the typed receipt after the answer', function (): void {
    Livewire::test('pages::tenant.sales.invoices')->call('selectCustomer', $this->old->id)->call('selectProduct', $this->product->id)
        ->set('selectedQuantity', 1)->call('commitRowToCart')->set('paidAmount', 30)->call('saveInvoice');

    Livewire::test('pages::tenant.sales.invoices')->call('loadOrder', Order::query()->sole())->call('editLoadedInvoice')
        ->call('selectCustomer', $this->new->id)->call('openSaveAndSettle')->set('settlementAmount', '50')
        ->call('saveSettlementVoucher')->assertSet('showReceiptCustomerModal', true)
        ->call('answerReceiptCustomer', false)->assertHasNoErrors();

    expect(Payment::query()->where('party_id', $this->new->id)->pluck('amount')->map(fn ($amount): float => (float) $amount)->all())->toBe([30.0, 50.0]);
    expectBalance($this, $this->new, 20.0);
});
