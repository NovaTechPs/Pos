<?php

use App\Models\Branch;
use App\Models\Party;
use App\Models\Purchase;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PurchaseInvoiceNumber;
use Livewire\Livewire;

test('purchase invoice summary spans the full entry grid width', function (): void {
    $tenant = Tenant::create(['name' => 'المتجر']);
    $branch = Branch::create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    Livewire::test('pages::tenant.purchases.invoices')
        ->assertSee('data-purchase-invoice-summary', false)
        ->assertSee('xl:col-span-12', false)
        ->assertSeeInOrder(['عدد الأصناف', 'إجمالي الكمية', 'إجمالي قبل الخصم', 'خصم الفاتورة', 'الخصم الإجمالي', 'ملاحظات', 'الإجمالي النهائي']);
});

test('a purchase invoice cannot be saved without selecting a supplier', function (): void {
    $tenant = Tenant::create(['name' => 'المتجر']);
    $branch = Branch::create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    Livewire::test('pages::tenant.purchases.invoices')
        ->set('cart', [['id' => 1, 'name' => 'الصنف', 'quantity' => 1, 'price' => 10, 'discount' => 0]])
        ->call('saveInvoice')
        ->assertSet('errorMessage', 'لا يمكن حفظ فاتورة المشتريات بدون اسم المورد.')
        ->assertDispatched('toast', type: 'error', message: 'لا يمكن حفظ فاتورة المشتريات بدون اسم المورد.');

    expect(Purchase::query()->count())->toBe(0);
});

test('purchase summary keeps discounts and payment totals reactive in the compact layout', function (): void {
    $tenant = Tenant::create(['name' => 'المتجر']);
    $branch = Branch::create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    Livewire::test('pages::tenant.purchases.invoices')
        ->assertSee('data-purchase-invoice-summary', false)
        ->assertSee('xl:col-span-12', false)
        // Payments are recorded as payment vouchers from the settlement window, not typed on the invoice.
        ->assertDontSee('wire:model.live.debounce.800ms="paidAmount"', false)
        ->assertDontSee('إجمالي بعد الخصم')
        ->set('cart', [['id' => 1, 'name' => 'الصنف', 'quantity' => 2, 'price' => 100, 'discount' => 0]])
        ->set('discountType', 'percentage')
        ->set('discount', 10)
        ->set('paidAmount', 50)
        ->assertViewHas('grandTotal', 180.0)
        ->assertViewHas('remainingTotal', 130.0)
        ->assertViewHas('paymentStatus', 'partial')
        ->set('paidAmount', '')
        ->assertSet('paidAmount', null)
        ->assertViewHas('paidTotal', 0.0)
        ->assertViewHas('remainingTotal', 180.0)
        ->set('paidAmount', null)
        ->assertViewHas('paymentStatus', 'unpaid')
        ->set('paidAmount', 180)
        ->assertViewHas('remainingTotal', 0.0)
        ->assertViewHas('paymentStatus', 'paid')
        ->set('paidAmount', 0)
        ->assertViewHas('remainingTotal', 180.0)
        ->assertViewHas('paymentStatus', 'unpaid');
});

test('balance after payment includes prior account balance without counting the saved purchase twice', function (string $type, float $balance, float $expected): void {
    $tenant = Tenant::create(['name' => 'المتجر']);
    $branch = Branch::create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);
    $party = Party::create(['tenant_id' => $tenant->id, 'name' => 'الحساب', 'type' => $type, 'current_balance' => $balance]);

    $component = Livewire::test('pages::tenant.purchases.invoices')
        ->set('selectedSupplierId', $party->id)
        ->set('cart', [['id' => 1, 'name' => 'الصنف', 'quantity' => 2, 'price' => 100, 'discount' => 0]])
        ->set('paidAmount', 50)
        ->assertViewHas('remainingTotal', 150.0)
        ->assertViewHas('accountBalanceAfterPayment', $expected);

    $purchase = Purchase::create([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'supplier_id' => $party->id,
        'reference_number' => 'BALANCE-1', 'total' => 200, 'paid_amount' => 50, 'payment_status' => 'partial',
    ]);
    $party->update(['current_balance' => $expected]);

    $component->set('currentPurchaseId', $purchase->id)
        ->assertViewHas('accountBalanceAfterPayment', $expected)
        ->set('paidAmount', 200)
        ->assertViewHas('accountBalanceAfterPayment', $balance);

    $otherParty = Party::create(['tenant_id' => $tenant->id, 'name' => 'حساب آخر', 'type' => 'supplier', 'current_balance' => 30]);
    $component->set('selectedSupplierId', $otherParty->id)
        ->set('paidAmount', 50)
        ->assertViewHas('accountBalanceAfterPayment', 180.0)
        ->set('selectedSupplierId', null)
        ->assertViewHas('accountBalanceAfterPayment', 150.0);
})->with([
    ['supplier', 100.0, 250.0],
    ['supplier', -200.0, -50.0],
    ['customer', 100.0, -50.0],
    ['both', 100.0, 250.0],
]);

test('a typed purchase invoice number already used is refused instead of being replaced silently', function (): void {
    $tenant = Tenant::create(['name' => 'المتجر']);
    $branch = Branch::create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);
    foreach (['SUP-77', 'PUR-20261111000000-123'] as $number) {
        Purchase::query()->forceCreate(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'reference_number' => $number, 'total' => 10, 'paid_amount' => 0, 'payment_status' => 'unpaid']);
    }
    $cart = [['id' => 1, 'name' => 'الصنف', 'quantity' => 2, 'price' => 100, 'discount' => 0]];

    Livewire::test('pages::tenant.purchases.invoices')->set('cart', $cart)->set('invoiceNumber', ' SUP-77 ')->call('saveInvoice')
        ->assertSet('errorMessage', 'رقم فاتورة المشتريات «SUP-77» مستخدم في فاتورة أخرى. غيّر الرقم ثم احفظ.');
    expect(Purchase::query()->count())->toBe(2);

    $component = Livewire::test('pages::tenant.purchases.invoices')->set('cart', $cart)->set('invoiceNumber', 'PUR-20261111000000-123')->call('saveInvoice');
    expect($component->get('invoiceNumber'))->not->toBe('PUR-20261111000000-123')->toMatch('/^P\d+$/');
});

test('new purchase invoices get short running numbers that skip typed and old numbers', function (): void {
    $tenant = Tenant::create(['name' => 'المتجر']);
    $branch = Branch::create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    Livewire::test('pages::tenant.purchases.invoices')->assertSet('invoiceNumber', 'P1');
    foreach (['PUR-20261111000000-123', 'P9', 'P-12', 'P12abc', 'SUP-77'] as $number) {
        Purchase::query()->forceCreate(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'reference_number' => $number, 'total' => 10, 'paid_amount' => 0, 'payment_status' => 'unpaid']);
    }

    expect(PurchaseInvoiceNumber::next($tenant->id))->toBe('P10')
        ->and(PurchaseInvoiceNumber::isGenerated('P10'))->toBeTrue()
        ->and(PurchaseInvoiceNumber::isGenerated('PUR-20261111000000-123'))->toBeTrue()
        ->and(PurchaseInvoiceNumber::isGenerated('SUP-77'))->toBeFalse();
    Livewire::test('pages::tenant.purchases.invoices')->assertSet('invoiceNumber', 'P10');
});

test('the purchase invoice discount accepts a decimal comma and Arabic digits', function (): void {
    $tenant = Tenant::create(['name' => 'متجر خصم المشتريات']);
    $branch = Branch::create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    Livewire::test('pages::tenant.purchases.invoices')
        ->set('cart', [['id' => 1, 'name' => 'الصنف', 'quantity' => 2, 'price' => 100, 'discount' => 0]])
        ->assertSeeHtml('data-invoice-discount')
        ->call('setInvoiceDiscount', '12,5')
        ->assertSet('discount', 12.5)
        ->assertViewHas('grandTotal', 187.5)
        ->call('setInvoiceDiscount', '٣٫٥')
        ->assertSet('discount', 3.5)
        ->call('setInvoiceDiscount', '-4')
        ->assertSet('discount', 3.5)
        ->assertSet('errorMessage', 'أدخل قيمة خصم صحيحة.');
});
