<?php

use App\Models\Branch;
use App\Models\Party;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InvoicePrintOptions;
use ArPHP\I18N\Arabic;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر الطباعة']);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true, 'type' => 'tenant_user']);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $this->glyphs = fn (string $text): string => (new Arabic)->utf8Glyphs($text, 150, false, true);

    $this->purchase = (object) ['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'reference_number' => 'PUR-1', 'invoice_date' => '2026-12-01', 'created_at' => now(),
        'total' => 80, 'paid_amount' => 30, 'tax_amount' => 0, 'notes' => 'ملاحظة الشراء'];
    $this->purchaseItems = collect([(object) ['product_id' => 1, 'quantity' => 2, 'bonus_quantity' => 1, 'unit_cost' => 50, 'subtotal' => 90, 'expiry_date' => null,
        'product_name' => 'صنف مشترى', 'product_number' => 'P-1', 'category_name' => 'ادوية']]);
    $this->renderPurchase = fn (): string => view('pages.tenant.purchases.partials.invoice-pdf', [
        'purchase' => $this->purchase, 'items' => $this->purchaseItems, 'supplierName' => 'المورد', 'storeName' => 'متجر', 'accountBalance' => 200,
    ])->render();
});

test('store settings save which fields the printed invoices show, all shown by default', function (): void {
    expect(InvoicePrintOptions::forTenant($this->tenant->id))->each->toBeTrue();

    Livewire::test('pages::settings.store')
        ->assertSee('ما يظهر في طباعة الفواتير')
        ->assertSeeHtml('data-print-option="discount"')
        ->assertSeeHtml('data-print-option="bonus"')
        ->set('printOptions.discount', false)
        ->set('printOptions.bonus', false)
        ->call('save')
        ->assertHasNoErrors();

    $options = InvoicePrintOptions::forTenant($this->tenant->id);
    expect($options['discount'])->toBeFalse()
        ->and($options['bonus'])->toBeFalse()
        ->and($options['balance'])->toBeTrue();

    Livewire::test('pages::settings.store')->assertSet('printOptions.discount', false)->assertSet('printOptions.notes', true);
});

test('purchase and return invoices print the same columns and totals as the sales invoice', function (): void {
    $supplier = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'المورد', 'type' => 'supplier', 'current_balance' => 200, 'phone' => '0599000000']);
    $return = (object) ['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'invoice_number' => null, 'reference_number' => 'PRT-1', 'created_at' => now(),
        'subtotal' => 40, 'discount' => 5, 'tax_amount' => 0, 'total' => 35, 'paid_amount' => 10, 'notes' => null];
    $returnItems = collect([(object) ['product_id' => 1, 'quantity' => 1, 'bonus_quantity' => 0, 'unit_cost' => 40, 'subtotal' => 40, 'name' => 'صنف مردود', 'product_number' => 'P-1', 'category_name' => null]]);

    $documents = [
        'purchase' => ($this->renderPurchase)(),
        'return' => view('pages.tenant.returns.partials.invoice-pdf', ['return' => $return, 'items' => $returnItems, 'party' => $supplier, 'branchName' => 'الفرع', 'kind' => 'purchase', 'showTax' => true])->render(),
    ];

    foreach ($documents as $html) {
        foreach (['الخصم%', 'الخصم', 'دفعة', 'رصيد سابق', 'رصيد جديد', 'الرصيد الحالي', 'مجموع الكميات', 'العملة'] as $label) {
            expect($html)->toContain(($this->glyphs)($label));
        }
        expect($html)->toContain('data-invoice-a4-info')->toContain('data-invoice-balance-summary')->toContain('data-pdf-discount-column')
            ->not->toContain(($this->glyphs)('الإجمالي النهائي'))->not->toContain(($this->glyphs)('المتبقي'));
    }

    // Purchase: lines of 90 less a 10 invoice discount make 80; previous balance = 200 - (80 - 30).
    expect(substr($documents['purchase'], strpos($documents['purchase'], 'data-invoice-balance-summary')))->toContain('90.00', '10.00', '30.00', '150.00', '200.00')
        ->and($documents['purchase'])->toContain('<td class="num">10.00</td>')
        // Return: the supplier's balance went down by 35 - 10, so it was 225 before.
        ->and(substr($documents['return'], strpos($documents['return'], 'data-invoice-balance-summary')))->toContain('40.00', '5.00', '10.00', '225.00', '200.00')
        ->and($documents['return'])->toContain('0599000000');
});

test('turning off the discount, bonus and balances hides them from the printed invoices', function (): void {
    InvoicePrintOptions::save($this->tenant->id, ['discount' => false, 'bonus' => false, 'balance' => false, 'notes' => false]);

    $html = ($this->renderPurchase)();

    expect($html)->not->toContain('data-pdf-discount-column')
        ->not->toContain(($this->glyphs)('الخصم'))
        ->not->toContain('data-pdf-bonus')
        ->not->toContain(($this->glyphs)('بونص'))
        ->not->toContain(($this->glyphs)('رصيد سابق'))
        ->not->toContain(($this->glyphs)('الرصيد الحالي'))
        ->not->toContain(($this->glyphs)('ملاحظة الشراء'))
        ->toContain(($this->glyphs)('مجموع الكميات'))
        // With the discount hidden the total is printed after it.
        ->and(substr($html, strpos($html, 'data-invoice-balance-summary')))->toContain('80.00');
});

test('the thermal purchase print follows the same print settings', function (): void {
    InvoicePrintOptions::save($this->tenant->id, ['discount' => false, 'bonus' => false]);
    $purchase = Purchase::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'reference_number' => 'PUR-T', 'total' => 90, 'paid_amount' => 0]);
    $product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'صنف حراري']);
    DB::table('purchase_items')->insert(['purchase_id' => $purchase->id, 'product_id' => $product->id, 'quantity' => 2, 'bonus_quantity' => 1, 'unit_cost' => 45, 'subtotal' => 90, 'created_at' => now(), 'updated_at' => now()]);

    $response = $this->get(route('tenant.purchase-invoices.pdf', ['purchaseId' => $purchase->id, 'paper' => '80mm']))->assertOk();

    // The thermal PDF is binary, so its totals are checked through the shared builder it uses.
    expect($response->streamedContent())->toStartWith('%PDF')->and(collect(InvoicePrintOptions::totals(InvoicePrintOptions::forTenant($this->tenant->id), 90, 0, 0))->pluck('label')->all())->toBe(['المجموع', 'دفعة']);
});
