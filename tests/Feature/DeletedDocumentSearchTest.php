<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر البحث']);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'صنف البحث', 'cost_price' => 4]);
    $this->stock = BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'product_id' => $this->product->id, 'stock_quantity' => 50, 'retail_price' => 10, 'wholesale_price' => 10]);
    $this->customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون البحث', 'type' => 'customer', 'current_balance' => 0]);
    $this->supplier = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'مورد البحث', 'type' => 'supplier', 'current_balance' => 0]);
});

function searchablePurchase(object $test, string $number): Purchase
{
    return Purchase::create(['tenant_id' => $test->tenant->id, 'branch_id' => $test->branch->id, 'supplier_id' => $test->supplier->id,
        'created_by' => $test->user->id, 'reference_number' => $number, 'invoice_date' => now(), 'total' => 60, 'paid_amount' => 0, 'payment_status' => 'unpaid']);
}

function searchableOrder(object $test, string $number, string $type = 'wholesale'): Order
{
    return Order::create(['tenant_id' => $test->tenant->id, 'branch_id' => $test->branch->id, 'customer_id' => $test->customer->id,
        'customer_name' => $test->customer->name, 'created_by' => $test->user->id, 'invoice_number' => $number, 'invoice_date' => now(),
        'type' => $type, 'source' => 'web', 'status' => 'completed', 'subtotal' => 50, 'total' => 50, 'paid_amount' => 0]);
}

test('a deleted purchase invoice leaves the search, browsing and direct opening', function (): void {
    $older = searchablePurchase($this, 'PX-1');
    $deleted = searchablePurchase($this, 'PX-2');
    $newer = searchablePurchase($this, 'PX-3');
    $deleted->delete();

    Livewire::test('pages::tenant.purchases.invoices')
        ->set('showPurchaseSearch', true)
        ->assertViewHas('purchaseSearchResults', fn ($results): bool => $results->pluck('id')->all() === [$newer->id, $older->id])
        ->set('searchPurchaseQuery', 'مورد البحث')
        ->assertViewHas('purchaseSearchResults', fn ($results): bool => $results->count() === 2)
        ->assertDontSeeHtml('data-deleted-number-notice')
        ->call('openPurchaseFromSearch', $deleted->id)->assertSet('currentPurchaseId', null)
        ->call('loadPurchase', $deleted->id)->assertSet('currentPurchaseId', null)
        ->call('loadPurchase', $newer->id)->call('previousInvoice')->assertSet('currentPurchaseId', $older->id)
        ->call('nextInvoice')->assertSet('currentPurchaseId', $newer->id);

    $this->get(route('tenant.purchase-invoices.pdf', $deleted->id))->assertNotFound();
});

test('searching the number of a deleted purchase says it was deleted instead of opening a similar one', function (string $typed): void {
    searchablePurchase($this, 'PX-1')->delete();
    $similar = searchablePurchase($this, 'PX-12');

    Livewire::test('pages::tenant.purchases.invoices')
        ->set('showPurchaseSearch', true)->set('searchPurchaseQuery', $typed)
        ->assertSeeHtml('data-deleted-number-notice')->assertSee('الفاتورة PX-1 محذوفة.')
        ->call('searchPurchase')
        ->assertSet('currentPurchaseId', null)->assertSet('errorMessage', 'الفاتورة PX-1 محذوفة.')
        ->set('searchPurchaseQuery', 'PX-12')->call('searchPurchase')->assertSet('currentPurchaseId', $similar->id);
})->with(['PX-1', 'px-1']);

test('a purchase deleted in another window cannot be edited or paid from a page still showing it', function (): void {
    $purchase = searchablePurchase($this, 'PX-1');
    $page = Livewire::test('pages::tenant.purchases.invoices')->call('loadPurchase', $purchase->id);
    $purchase->delete();

    $page->call('editLoadedInvoice')->assertSet('invoiceEditMode', false);
    expect(Purchase::withTrashed()->findOrFail($purchase->id)->trashed())->toBeTrue();
});

test('searching the number of a deleted sales invoice says it was deleted', function (string $type, string $typed): void {
    searchableOrder($this, 'AX-1', $type)->delete();
    $similar = searchableOrder($this, 'AX-12', $type);

    Livewire::test('pages::tenant.sales.invoices')
        ->set('showInvoiceSearch', true)->set('searchInvoiceQuery', $typed)
        ->assertViewHas('invoiceSearchResults', fn ($results): bool => $results->pluck('id')->all() === [$similar->id])
        ->assertSee('الفاتورة AX-1 محذوفة.')
        ->call('searchInvoice')
        ->assertSet('currentOrderId', null)->assertSet('errorMessage', 'الفاتورة AX-1 محذوفة.')
        ->set('searchInvoiceQuery', 'AX-12')->assertDontSeeHtml('data-deleted-number-notice')
        ->call('searchInvoice')->assertSet('currentOrderId', $similar->id);
})->with(['wholesale', 'pos'])->with(['AX-1', 'ax-1']);

test('searching the number of a deleted return says it was deleted', function (string $kind, string $typed): void {
    if ($kind === 'sale') {
        searchableOrder($this, 'RX-1', 'return')->delete();
    } else {
        DB::table('deleted_purchase_returns')->insert(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id,
            'reference_number' => 'RX-1', 'total' => 10, 'payload' => '{}', 'created_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    Livewire::test('pages::tenant.returns.index')->set('kind', $kind)
        ->set('showReturnSearch', true)->set('returnSearch', $typed)->assertSee('المردود RX-1 محذوف.')
        ->call('searchReturn')->assertSet('currentReturnId', null)->assertSet('errorMessage', 'المردود RX-1 محذوف.');
})->with(['sale', 'purchase'])->with(['RX-1', 'rx-1']);

test('searching the number of a deleted voucher says it was deleted', function (string $page, string $type, string $typed): void {
    $voucher = fn (string $number): Payment => Payment::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'created_by' => $this->user->id,
        'party_id' => $type === 'receipt' ? $this->customer->id : $this->supplier->id, 'type' => $type, 'voucher_number' => $number,
        'payment_date' => now(), 'payment_method' => 'cash', 'amount' => 20]);
    $voucher('VX-1')->delete();
    $similar = $voucher('VX-12');

    Livewire::test('pages::tenant.accounting.'.$page)
        ->set('voucherArchiveSearch', $typed)->call('searchVoucherArchive')
        ->assertSet('paymentId', null)->assertDispatched('toast', type: 'error', message: 'السند VX-1 محذوف.')
        ->set('voucherArchiveSearch', '')->call('searchVoucherArchive')->assertSee('VX-12')->assertDontSeeHtml('data-deleted-number-notice')
        ->set('tableSearch', $typed)->assertSee('السند VX-1 محذوف.')
        ->set('voucherArchiveSearch', 'VX-12')->call('searchVoucherArchive')->assertSet('paymentId', $similar->id);
})->with([['receipts', 'receipt'], ['payment', 'payment']])->with(['VX-1', 'vx-1']);

test('the POS says a searched invoice was deleted instead of opening a similar one', function (string $type, string $typed): void {
    searchableOrder($this, 'AX-1', $type)->delete();
    $similar = searchableOrder($this, 'AX-12', $type);

    Livewire::test('pages::tenant.pos.sales')
        ->set('searchInvoiceQuery', $typed)->call('searchInvoice')
        ->assertSet('currentInvoiceId', null)->assertSet('errorMessage', 'الفاتورة AX-1 محذوفة.')
        ->set('searchInvoiceQuery', 'AX-12')->call('searchInvoice')->assertSet('currentInvoiceId', $similar->id);
})->with(['pos', 'return'])->with(['AX-1', 'ax-1']);

test('the wholesale screen says a searched invoice or receipt was deleted instead of opening a similar one', function (string $invoice, string $receipt): void {
    searchableOrder($this, 'AX-1')->delete();
    $similarInvoice = searchableOrder($this, 'AX-12');
    $voucher = fn (string $number): Payment => Payment::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id,
        'party_id' => $this->customer->id, 'type' => 'receipt', 'voucher_number' => $number, 'payment_date' => now(), 'payment_method' => 'cash', 'amount' => 20]);
    $voucher('VX-1')->delete();
    $similar = $voucher('VX-12');

    Livewire::test('pages::tenant.wholesale.sales')
        ->set('invoiceSearch', $invoice)->call('searchOldInvoice')->assertSee('الفاتورة AX-1 محذوفة.')->assertSet('currentInvoiceId', null)
        ->set('invoiceSearch', 'AX-12')->call('searchOldInvoice')->assertSet('currentInvoiceId', $similarInvoice->id)
        ->set('receiptSearch', $receipt)->call('searchOldReceipt')->assertSee('السند VX-1 محذوف.')->assertSet('editingReceiptId', null)
        ->set('receiptSearch', 'VX-12')->call('searchOldReceipt')->assertSet('editingReceiptId', $similar->id);
})->with([['AX-1', 'VX-1'], ['ax-1', 'vx-1']]);
