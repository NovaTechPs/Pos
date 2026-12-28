<?php

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Party;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * Opens the point of sale for an owner whose branch has an open shift.
 */
function accessiblePointOfSale(bool $withOpenShift = true): Testable
{
    $tenant = Tenant::query()->create(['name' => 'متجر إمكانية الوصول']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);

    if ($withOpenShift) {
        Shift::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'opening_cash' => 0, 'status' => 'open', 'opened_at' => now(), 'opened_by' => $user->id]);
    }

    test()->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    return Livewire::test('pages::tenant.pos.sales');
}

test('every point of sale dialog is announced as a named modal dialog', function (string $opener, ?string $argument, string $titleId): void {
    $component = accessiblePointOfSale($opener !== 'triggerOpenShiftModal');

    $argument === null ? $component->call($opener) : $component->set($opener, true);

    expect($component->html())
        ->toContain('role="dialog"', 'aria-modal="true"')
        ->toContain($titleId);
})->with([
    'expense' => ['openExpenseModal', null, 'aria-labelledby="pos-expense-title"'],
    'open shift' => ['triggerOpenShiftModal', null, 'aria-labelledby="pos-shift-open-title"'],
    'close shift' => ['prepareCloseShift', null, 'aria-labelledby="pos-shift-close-title"'],
    'held invoices' => ['showHeldModal', 'set', 'aria-labelledby="pos-held-title"'],
    'products list' => ['showProductsModal', 'set', 'aria-labelledby="pos-products-modal-title"'],
    'customer picker' => ['showCustomerModal', 'set', 'aria-label="اختيار الزبون"'],
    'customer phone' => ['showCustomerPhoneModal', 'set', 'aria-labelledby="pos-customer-phone-title"'],
]);

test('point of sale dialogs keep focus inside, start on their main field and close on escape', function (string $opener, ?string $argument, string $escapeAction, string $initialFocus): void {
    $component = accessiblePointOfSale($opener !== 'triggerOpenShiftModal');

    $argument === null ? $component->call($opener) : $component->set($opener, true);

    expect($component->html())
        ->toContain('x-trap.inert.noscroll.noautofocus="true"')
        ->toContain($escapeAction)
        ->toContain($initialFocus);
})->with([
    'expense' => ['openExpenseModal', null, 'x-on:keydown.escape.prevent.stop="$wire.set(\'showExpenseModal\', false)"', 'id="pos-expense-amount" data-pos-dialog-initial-focus'],
    'open shift' => ['triggerOpenShiftModal', null, 'x-on:keydown.escape.prevent.stop="$wire.cancelOpenShift()"', 'id="pos-opening-cash" data-pos-dialog-initial-focus'],
    'close shift' => ['prepareCloseShift', null, 'x-on:keydown.escape.prevent.stop="$wire.cancelCloseShift()"', 'id="pos-actual-cash" data-pos-dialog-initial-focus'],
    'held invoices' => ['showHeldModal', 'set', 'x-on:keydown.escape.prevent.stop="$wire.set(\'showHeldModal\', false)"', 'data-pos-held-close'],
    'customer phone' => ['showCustomerPhoneModal', 'set', 'x-on:keydown.escape.prevent.stop="$wire.set(\'showCustomerPhoneModal\', false)"', 'data-pos-dialog-initial-focus'],
    'customer picker' => ['showCustomerModal', 'set', 'x-on:keydown.escape.stop="$wire.set(\'showCustomerModal\', false)"', 'data-pos-customer-search'],
]);

test('the customer payment dialog keeps focus inside and starts on the amount', function (): void {
    $tenant = Tenant::query()->create(['name' => 'متجر حصر التركيز']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $customer = Party::query()->create(['tenant_id' => $tenant->id, 'name' => 'زبون', 'type' => 'customer', 'is_active' => true]);
    Shift::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'opening_cash' => 0, 'status' => 'open', 'opened_at' => now(), 'opened_by' => $user->id]);
    $product = Product::query()->create(['tenant_id' => $tenant->id, 'name' => 'صنف', 'cost_price' => 4]);
    BranchProduct::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock_quantity' => 5, 'retail_price' => 10]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    $html = Livewire::test('pages::tenant.pos.sales')
        ->call('selectInlineProduct', $product->id)
        ->call('selectCustomer', $customer->id)
        ->call('checkout')
        ->assertSet('showCustomerPaymentModal', true)
        ->html();

    expect($html)->toContain('wire:key="sales-customer-payment-modal" x-data x-trap.inert.noscroll.noautofocus="true"',
        'x-on:keydown.escape.prevent.stop="$wire.set(\'showCustomerPaymentModal\', false)"',
        'id="pos-customer-payment-amount" data-pos-dialog-initial-focus');
});

test('every point of sale keyboard shortcut is shown on screen and announced to screen readers', function (): void {
    $tenant = Tenant::query()->create(['name' => 'متجر الاختصارات الظاهرة']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الفرع']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    Shift::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'opening_cash' => 0, 'status' => 'open', 'opened_at' => now(), 'opened_by' => $user->id]);
    $product = Product::query()->create(['tenant_id' => $tenant->id, 'name' => 'صنف', 'cost_price' => 4]);
    BranchProduct::query()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock_quantity' => 5, 'retail_price' => 10]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);

    $html = Livewire::test('pages::tenant.pos.sales')->call('selectInlineProduct', $product->id)->html();

    foreach (['F1', 'F2', 'F3', 'F4', 'F6', 'F7'] as $key) {
        expect($html)->toContain('aria-keyshortcuts="'.$key.'"');
    }

    expect($html)->toContain('data-pos-remove-column')
        ->and($html)->not->toContain('📄', '📋', '🟢');
});

test('point of sale dialog fields are tied to their visible labels', function (): void {
    $expense = accessiblePointOfSale()->call('openExpenseModal')->html();

    expect($expense)->toContain('for="pos-expense-category"', 'id="pos-expense-category"',
        'for="pos-expense-amount"', 'id="pos-expense-amount"', 'for="pos-expense-notes"', 'id="pos-expense-notes"', 'data-expense-category-search',
        'data-expense-option="رسوم بنكية"', "\$wire['expense_category'] = name");

    $closeShift = accessiblePointOfSale()->call('prepareCloseShift')->html();

    expect($closeShift)->toContain('for="pos-actual-cash"', 'id="pos-actual-cash"',
        'for="pos-shift-close-notes"', 'id="pos-shift-close-notes"');
});

test('the point of sale uses labelled svg icons instead of emoji and text glyphs, and no text below 12px', function (): void {
    $html = accessiblePointOfSale()->set('showCustomerModal', true)->html();

    expect($html)->not->toContain('🧾', '💵', '💳', '🏦', '🔓', '🔒', '↻', 'pos-method-emoji')
        ->and($html)->toContain('aria-label="تحديث قائمة الأصناف"', 'aria-label="إغلاق اختيار الزبون"',
            'aria-label="البحث عن زبون بالاسم أو الهاتف"')
        ->and(preg_match('/text-\[(?:[0-9]|1[01])px\]/', $html))->toBe(0);
});
