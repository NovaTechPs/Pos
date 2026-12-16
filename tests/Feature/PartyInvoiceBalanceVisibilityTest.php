<?php

use App\Models\Branch;
use App\Models\Order;
use App\Models\Party;
use App\Models\Purchase;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InvoiceBalanceSummary;
use ArPHP\I18N\Arabic;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'المتجر']);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true, 'type' => 'tenant_user']);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $this->glyphs = fn (string $text): string => (new Arabic)->utf8Glyphs($text, 150, false, true);
    $this->party = fn (string $type, bool $shows): Party => Party::create(['tenant_id' => $this->tenant->id, 'name' => 'الحساب', 'type' => $type,
        'current_balance' => 150, 'show_balance_on_invoices' => $shows]);
    $this->order = fn (Party $party): Order => Order::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'customer_id' => $party->id,
        'customer_name' => $party->name, 'invoice_number' => 'SAL-1', 'type' => 'wholesale', 'status' => 'completed', 'subtotal' => 100, 'total' => 100, 'paid_amount' => 40]);
});

test('the customer window saves whether the invoices show the balance, shown by default', function (): void {
    Livewire::test('pages::tenant.customers.index')->call('openCreateModal')
        ->assertSeeHtml('data-party-show-balance')->assertSet('show_balance_on_invoices', true)
        ->set('name', 'زبون ظاهر')->call('save')->assertHasNoErrors()
        ->call('openCreateModal')->set('name', 'زبون مخفي')->set('show_balance_on_invoices', false)->call('save')->assertHasNoErrors()
        ->assertSet('show_balance_on_invoices', true);

    $hidden = Party::query()->where('name', 'زبون مخفي')->sole();
    expect(Party::query()->where('name', 'زبون ظاهر')->sole()->show_balance_on_invoices)->toBeTrue()
        ->and($hidden->show_balance_on_invoices)->toBeFalse();

    Livewire::test('pages::tenant.customers.index')->call('editParty', $hidden->id)->assertSet('show_balance_on_invoices', false)
        ->set('show_balance_on_invoices', true)->call('save')->assertHasNoErrors();
    expect($hidden->fresh()->show_balance_on_invoices)->toBeTrue();
});

test('the sales invoice shows the balance only for a customer set to show it', function (bool $shows): void {
    $order = ($this->order)(($this->party)('customer', $shows));

    expect(InvoiceBalanceSummary::forOrder($order))->toBe(['total' => 100.0, 'discount' => 0.0, 'payment' => 40.0,
        'previous_balance' => $shows ? 90.0 : null, 'new_balance' => $shows ? 150.0 : null]);

    $html = view('pages.tenant.pos.partials.invoice-pdf', ['order' => $order->load('items.product'), 'storeName' => 'متجر'])->render();
    foreach (['رصيد سابق', 'رصيد جديد', 'الرصيد الحالي'] as $label) {
        expect(str_contains($html, ($this->glyphs)($label)))->toBe($shows);
    }
    expect($html)->toContain(($this->glyphs)('دفعة'));

    Livewire::test('pages::tenant.sales.invoices')->set('currentOrderId', $order->id)->call('printCurrentInvoice')
        ->assertDispatched('print-sales-invoice', fn (string $event, array $params): bool => ($params['invoice']['account_balance'] !== null) === $shows
            && ($params['invoice']['summary']['new_balance'] !== null) === $shows);
})->with(['shown' => true, 'hidden' => false]);

test('the thermal receipt keeps the payment and hides only the balances', function (): void {
    $order = ($this->order)(($this->party)('customer', false));
    $html = view('pages.tenant.pos.partials.thermal-receipt', ['receipt' => ['invoice_no' => 'SAL-1', 'customer_name' => 'الحساب', 'items' => [],
        'total_amount' => '100.00', 'paid' => '40.00', 'account_balance' => null, 'summary' => InvoiceBalanceSummary::forOrder($order)]])->render();

    expect($html)->toContain('دفعة')->not->toContain('رصيد سابق')->not->toContain('رصيد جديد');
});

test('purchase and return invoices follow the choice of the account', function (bool $shows): void {
    $supplier = ($this->party)('supplier', $shows);
    $purchase = Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'supplier_id' => $supplier->id,
        'reference_number' => 'PUR-1', 'total' => 100, 'paid_amount' => 0]);
    Livewire::test('pages::tenant.purchases.invoices')->set('currentPurchaseId', $purchase->id)->call('printCurrentInvoice')
        ->assertDispatched('print-purchase-invoice', fn (string $event, array $params): bool => ($params['invoice']['account_balance'] !== null) === $shows);
    foreach ([[], ['paper' => '80mm']] as $query) {
        $this->get(route('tenant.purchase-invoices.pdf', ['purchaseId' => $purchase->id] + $query))->assertOk();
    }

    $return = (object) ['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'reference_number' => 'PRT-1', 'created_at' => now(),
        'discount' => 0, 'tax_amount' => 0, 'total' => 35, 'paid_amount' => 10, 'notes' => null];
    $html = view('pages.tenant.returns.partials.invoice-pdf', ['return' => $return, 'items' => collect(), 'party' => $supplier, 'branchName' => 'الفرع', 'kind' => 'purchase', 'showTax' => true])->render();
    expect(str_contains($html, ($this->glyphs)('رصيد سابق')))->toBe($shows)
        ->and(str_contains($html, ($this->glyphs)('الرصيد الحالي')))->toBe($shows);
})->with(['shown' => true, 'hidden' => false]);

test('the wholesale WhatsApp message leaves out a hidden balance', function (bool $shows): void {
    $order = ($this->order)(($this->party)('customer', $shows));
    $page = Livewire::test('pages::tenant.wholesale.sales')->instance();
    $text = urldecode((new ReflectionMethod($page, 'whatsappUrl'))->invoke($page, $order, [], 90.0, 150.0));

    expect($text)->toContain('دفعة: 40')
        ->and(str_contains($text, 'الرصيد السابق: 90'))->toBe($shows)
        ->and(str_contains($text, 'رصيد جديد: 150'))->toBe($shows);
})->with(['shown' => true, 'hidden' => false]);
