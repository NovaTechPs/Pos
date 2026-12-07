<?php

use App\Models\Branch;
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

test('point of sale dialog fields are tied to their visible labels', function (): void {
    $expense = accessiblePointOfSale()->call('openExpenseModal')->html();

    expect($expense)->toContain('for="pos-expense-category"', 'id="pos-expense-category"',
        'for="pos-expense-amount"', 'id="pos-expense-amount"', 'for="pos-expense-notes"', 'id="pos-expense-notes"');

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
