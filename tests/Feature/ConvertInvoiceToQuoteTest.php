<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\CustomerOrder;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Quote store', 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true, 'is_active' => true]);
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Kettle', 'product_number' => 'K1', 'cost_price' => 5]);
    $this->stock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'product_id' => $this->product->id, 'stock_quantity' => 10, 'retail_price' => 25, 'wholesale_price' => 20]);
    $this->party = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'محل النور', 'phone' => '0598000000',
        'type' => 'customer', 'is_active' => true, 'opening_balance' => 0, 'current_balance' => 0]);
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    Shift::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'opened_by' => $this->owner->id,
        'opened_at' => now(), 'status' => 'open', 'opening_cash' => 0]);
});

/** Saves a wholesale invoice of 4 kettles at 20 and opens it on the sales page. */
function openSavedSale(object $context, float $paid = 0): Testable
{
    Livewire::test('pages::tenant.sales.invoices')->call('selectCustomer', $context->party->id)
        ->call('selectProduct', $context->product->id)->set('selectedQuantity', 4)->set('selectedPrice', 20)
        ->call('commitRowToCart')->set('paidAmount', $paid)->call('saveInvoice')->assertSet('errorMessage', null);

    return Livewire::test('pages::tenant.sales.invoices')->call('loadOrder', Order::query()->sole());
}

/** Saves a cash POS sale of one kettle, without a customer, and opens it in the POS. */
function openSavedPosSale(object $context): Testable
{
    $pos = Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $context->product->id)
        ->set('paid_amount', 25)->call('checkoutAndPrint');

    return $pos->call('loadInvoice', Order::query()->sole()->id);
}

test('a saved sales invoice is converted to a quotation and stays as it is', function (): void {
    openSavedSale($this)->assertSeeHtml('data-convert-to-quote')->call('openConvertToQuote')
        ->assertSeeHtml('data-convert-to-quote-modal')->assertSeeHtml('data-quote-cancel-invoice')
        ->call('convertToQuote', false)->assertSet('errorMessage', null)->assertSet('showConvertToQuoteModal', false)
        ->assertSet('currentOrderId', Order::query()->sole()->id)->assertSeeHtml('data-sales-quote-notice')
        ->call('shareQuotePdf')->assertDispatched('share-invoice-pdf');

    $quote = CustomerOrder::query()->sole();
    $line = $quote->items()->sole();
    expect((int) $quote->party_id)->toBe($this->party->id)->and((float) $line->quantity)->toBe(4.0)
        ->and((float) $line->unit_price)->toBe(20.0)->and((float) $quote->total)->toBe(80.0)
        ->and($quote->order_id)->toBeNull()
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(6.0)
        ->and((float) $this->party->fresh()->current_balance)->toBe(80.0);
});

test('converting a sales invoice can cancel it, after asking about its receipts', function (): void {
    $page = openSavedSale($this, 30)->call('openConvertToQuote')->call('convertToQuote', true)
        ->assertSet('showDeleteReceiptsModal', true);
    expect(CustomerOrder::query()->count())->toBe(0)->and(Order::query()->count())->toBe(1);

    $page->call('deleteInvoice', true)->assertSet('errorMessage', null)->assertSet('currentOrderId', null);
    $quote = CustomerOrder::query()->sole();
    expect($page->get('successMessage'))->toContain($quote->reference)
        ->and($quote->status)->toBe('ready')->and((float) $quote->total)->toBe(80.0)
        ->and(Order::query()->count())->toBe(0)->and(Payment::query()->count())->toBe(0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(10.0)
        ->and((float) $this->party->fresh()->current_balance)->toBe(0.0);
});

test('giving the conversion up at the receipts question leaves a later deletion a plain one', function (): void {
    openSavedSale($this, 30)->call('openConvertToQuote')->call('convertToQuote', true)
        ->set('showDeleteReceiptsModal', false)
        ->call('deleteInvoice')->call('deleteInvoice', true)->assertSet('errorMessage', null);
    expect(Order::query()->count())->toBe(0)->and(CustomerOrder::query()->count())->toBe(0);
});

test('a quotation that cannot be saved leaves the invoice in place', function (): void {
    $page = openSavedSale($this)->call('openConvertToQuote');
    $this->party->update(['is_active' => false]);
    $page->call('convertToQuote', true)->assertSet('errorMessage', 'اختر زبون الطلبية.');
    expect(Order::query()->count())->toBe(1)->and(CustomerOrder::query()->count())->toBe(0)
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(6.0)
        ->and((float) $this->party->fresh()->current_balance)->toBe(80.0);
});

test('an invoice made from an order is not cancelled into a second quotation', function (): void {
    $page = openSavedSale($this);
    $source = CustomerOrder::query()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'party_id' => $this->party->id,
        'reference' => 'SO-77', 'tracking_token' => 'token-77', 'customer_name' => 'محل النور', 'customer_phone' => '', 'price_list' => 'wholesale',
        'status' => 'invoiced', 'total' => 80, 'source' => 'staff', 'order_id' => Order::query()->sole()->id]);
    $page->call('openConvertToQuote')->call('convertToQuote', true);
    expect($page->get('errorMessage'))->toContain($source->reference)
        ->and(Order::query()->count())->toBe(1)->and(CustomerOrder::query()->count())->toBe(1);
});

test('a saved POS invoice without a customer asks for one, then is converted and kept', function (): void {
    $pos = openSavedPosSale($this)->assertSeeHtml('wire:click="openConvertToQuote"')->call('openConvertToQuote')
        ->assertSet('quoteCustomerId', null)->assertDontSeeHtml('data-quote-keep-invoice')
        ->call('convertToQuote', false);
    expect(CustomerOrder::query()->count())->toBe(0);

    $pos->set('quoteCustomerSearch', 'النور')->assertSee('محل النور')->call('pickQuoteCustomer', $this->party->id)
        ->assertSeeHtml('data-quote-keep-invoice')->call('convertToQuote', false)->assertSet('errorMessage', null)
        ->assertSeeHtml('data-pos-quote-notice');
    expect((float) CustomerOrder::query()->sole()->total)->toBe(25.0)->and(Order::query()->sole()->customer_id)->toBeNull()
        ->and((float) $this->stock->fresh()->stock_quantity)->toBe(9.0);
});

test('converting a saved POS invoice can cancel it and give its stock back', function (): void {
    openSavedPosSale($this)->call('openConvertToQuote')->call('pickQuoteCustomer', $this->party->id)
        ->call('convertToQuote', true)->assertSet('errorMessage', null)->assertSet('currentInvoiceId', null)
        ->assertSet('lastQuote.id', CustomerOrder::query()->sole()->id);
    expect(Order::query()->count())->toBe(0)->and((float) $this->stock->fresh()->stock_quantity)->toBe(10.0);
});

test('an invoice of a closed shift is not cancelled by converting it in the POS', function (): void {
    $pos = openSavedPosSale($this)->call('openConvertToQuote')->call('pickQuoteCustomer', $this->party->id);
    Shift::query()->update(['status' => 'closed']);
    $pos->call('convertToQuote', true)->assertSet('errorMessage', 'لا يمكن حذف فاتورة من شفت مغلق.');
    expect(CustomerOrder::query()->count())->toBe(0)->and(Order::query()->count())->toBe(1);
});
