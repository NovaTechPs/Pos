<?php

use App\Models\Branch;
use App\Models\Order;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserBranchRole;
use App\Services\DataScope;
use App\Services\ReportingService;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'متجر النطاق', 'is_active' => true]);
    $this->home = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'طوباس']);
    $this->second = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'نابلس']);
    $this->third = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'جنين']);
    $this->role = Role::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'بائع']);
    $permissions = collect(['sales_invoices.view', 'sales_invoices.create', 'sales_invoices.edit', 'sales_invoices.delete', 'reports.analytics', 'reports.sales'])
        ->map(fn (string $name): Permission => Permission::query()->firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'Sales']));
    $this->role->permissions()->attach($permissions->pluck('id')->all());
    $this->employee = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->home->id, 'role_id' => $this->role->id, 'type' => 'tenant_user', 'is_owner' => false]);
    $this->colleague = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->home->id, 'type' => 'tenant_user', 'is_owner' => false]);
    $this->customer = Party::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'زبون', 'type' => 'customer']);
    $this->invoice = fn (Branch $branch, User $creator, string $number): Order => Order::query()->create([
        'tenant_id' => $this->tenant->id, 'branch_id' => $branch->id, 'customer_id' => $this->customer->id, 'created_by' => $creator->id,
        'invoice_number' => $number, 'type' => 'wholesale', 'status' => 'completed', 'subtotal' => 10, 'total' => 10, 'paid_amount' => 10,
    ]);
    $this->visible = fn (User $user): array => app(DataScope::class)->apply(Order::query(), $user, 'sales')->orderBy('invoice_number')->pluck('invoice_number')->all();
    $this->grant = function (string ...$names): void {
        foreach ($names as $name) {
            $this->role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'Admin'])->id]);
        }
    };
});
test('without the two permissions an employee keeps the usual rules: own sales, branch returns, branch reports, every statement', function (): void {
    ($this->invoice)($this->home, $this->employee, 'A-MINE');
    ($this->invoice)($this->home, $this->colleague, 'B-COLLEAGUE');
    ($this->invoice)($this->second, $this->employee, 'C-OTHER-BRANCH');
    $scope = app(DataScope::class);

    expect(($this->visible)($this->employee))->toBe(['A-MINE'])
        ->and($scope->level($this->employee, 'returns', $this->home->id))->toBe(DataScope::FULL)
        ->and($scope->level($this->employee, 'returns', $this->second->id))->toBe(DataScope::NONE)
        ->and($scope->visibleBranchIds($this->employee, 'reports'))->toBe([$this->home->id])
        ->and($scope->visibleBranchIds($this->employee, 'statement'))->toBeNull();
});

test('«other employees» opens every record of his branch and «other branches» opens the rest', function (): void {
    ($this->invoice)($this->home, $this->colleague, 'A-HOME');
    ($this->invoice)($this->second, $this->colleague, 'B-SECOND');
    ($this->invoice)($this->second, $this->employee, 'C-MINE-ELSEWHERE');
    $scope = app(DataScope::class);

    // Other branches alone: only the records he created there.
    ($this->grant)(DataScope::VIEW_OTHER_BRANCHES);
    expect(($this->visible)($this->employee->fresh()))->toBe(['C-MINE-ELSEWHERE'])
        ->and($scope->visibleBranchIds($this->employee->fresh(), 'reports'))->toBeNull();

    // Both: everything everywhere.
    ($this->grant)(DataScope::VIEW_OTHER_EMPLOYEES);
    $employee = $this->employee->fresh();
    expect(($this->visible)($employee))->toBe(['A-HOME', 'B-SECOND', 'C-MINE-ELSEWHERE'])
        ->and($scope->canChange($employee, 'sales', $this->home->id, $this->colleague->id))->toBeTrue()
        ->and($scope->creatableBranchIds($employee, 'sales'))->toBe([$this->home->id, $this->second->id, $this->third->id])
        // The owner always sees every branch.
        ->and(($this->visible)(User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => true])))->toBe(['A-HOME', 'B-SECOND', 'C-MINE-ELSEWHERE']);
});

test('in another branch he works in, the role he has there decides', function (): void {
    ($this->invoice)($this->second, $this->colleague, 'B-SECOND');
    $viewer = Role::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'مراقب']);
    $viewer->permissions()->attach(Permission::query()->firstOrCreate(['name' => DataScope::VIEW_OTHER_EMPLOYEES], ['display_name' => 'x', 'group' => 'x'])->id);
    UserBranchRole::query()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->employee->id, 'branch_id' => $this->second->id, 'role_id' => $viewer->id]);
    $employee = $this->employee->fresh();
    $scope = app(DataScope::class);

    // His own role does not open other employees' records, the role in the second branch does.
    expect($scope->level($employee, 'sales', $this->home->id))->toBe(DataScope::OWN)
        ->and($scope->level($employee, 'sales', $this->second->id))->toBe(DataScope::FULL)
        ->and($scope->level($employee, 'sales', $this->third->id))->toBe(DataScope::NONE)
        ->and(($this->visible)($employee))->toBe(['B-SECOND']);
});

test('the sales screen and the invoice PDF follow the employee\'s branches', function (): void {
    $home = ($this->invoice)($this->home, $this->colleague, 'A-HOME');
    $second = ($this->invoice)($this->second, $this->colleague, 'B-SECOND');
    $third = ($this->invoice)($this->third, $this->colleague, 'C-THIRD');
    ($this->grant)(DataScope::VIEW_OTHER_EMPLOYEES);
    UserBranchRole::query()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->employee->id, 'branch_id' => $this->second->id, 'role_id' => $this->role->id]);
    $this->actingAs($this->employee)->withSession(['active_tenant_id' => $this->tenant->id]);

    // His branch: opens and edits any invoice, even a colleague's.
    Livewire::test('pages::tenant.sales.invoices')->call('loadOrder', $home)->assertSet('currentOrderId', $home->id)
        ->call('editLoadedInvoice')->assertSet('invoiceEditMode', true);

    // The second branch he works in: opens it, and the invoice search filters by his branches.
    Livewire::test('pages::tenant.sales.invoices')->call('loadOrder', $second)->assertSet('currentOrderId', $second->id)
        ->set('showInvoiceSearch', true)->assertSee('كل فروعي')
        ->assertViewHas('invoiceBranches', fn ($branches): bool => $branches->pluck('id')->sort()->values()->all() === [$this->home->id, $this->second->id]);
    $this->get(route('tenant.sale-invoices.pdf', $second->id))->assertOk();

    // Third branch: nothing.
    Livewire::test('pages::tenant.sales.invoices')->call('loadOrder', $third)->assertSet('currentOrderId', null)
        ->assertSet('errorMessage', DataScope::refusal('sales'));
    $this->get(route('tenant.sale-invoices.pdf', $third->id))->assertNotFound();
});

test('reports offer only his branches, without «كل الفروع» unless every branch is allowed', function (): void {
    UserBranchRole::query()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->employee->id, 'branch_id' => $this->second->id, 'role_id' => $this->role->id]);

    expect(ReportingService::allowedBranchIds($this->employee, 'sales'))->toBe([$this->home->id, $this->second->id])
        ->and(ReportingService::choosesBranch($this->employee, 'sales'))->toBeTrue()
        ->and((new ReportingService($this->employee, null, false, 'sales'))->branchId)->toBe($this->home->id)
        ->and((new ReportingService($this->employee, $this->second->id, false, 'sales'))->branchId)->toBe($this->second->id)
        // A branch out of scope falls back to his own.
        ->and((new ReportingService($this->employee, $this->third->id, false, 'sales'))->branchId)->toBe($this->home->id);

    $this->actingAs($this->employee)->withSession(['active_tenant_id' => $this->tenant->id]);
    Livewire::withQueryParams(['report' => 'sales'])->test('pages::tenant.reports.center')
        ->assertSet('branchId', $this->home->id)
        ->assertSee('نابلس')->assertDontSee('جنين')->assertDontSee('كل الفروع')
        ->set('branchId', '')->assertSet('branchId', $this->home->id)
        ->set('branchId', $this->third->id)->assertSet('branchId', $this->home->id);
});

test('receipt and payment vouchers follow the two permissions', function (): void {
    $voucher = fn (Branch $branch, User $creator, string $type, string $number): Payment => Payment::query()->create([
        'tenant_id' => $this->tenant->id, 'branch_id' => $branch->id, 'party_id' => $this->customer->id, 'created_by' => $creator->id,
        'type' => $type, 'voucher_number' => $number, 'amount' => 5, 'payment_method' => 'cash', 'payment_date' => now(),
    ]);
    $mine = $voucher($this->home, $this->employee, 'receipt', 'R-MINE');
    $colleagues = $voucher($this->home, $this->colleague, 'receipt', 'R-COLLEAGUE');
    $voucher($this->second, $this->colleague, 'receipt', 'R-SECOND');
    $numbers = fn (): array => Payment::query()->visibleTo($this->employee->fresh())->orderBy('voucher_number')->pluck('voucher_number')->all();

    // By default: only the vouchers he wrote.
    expect($numbers())->toBe(['R-MINE'])
        ->and($mine->mayBeChangedBy($this->employee))->toBeTrue()
        ->and($colleagues->mayBeChangedBy($this->employee))->toBeFalse();

    ($this->grant)(DataScope::VIEW_OTHER_EMPLOYEES);
    expect($numbers())->toBe(['R-COLLEAGUE', 'R-MINE'])
        ->and($colleagues->mayBeChangedBy($this->employee->fresh()))->toBeTrue();

    ($this->grant)(DataScope::VIEW_OTHER_BRANCHES);
    expect($numbers())->toBe(['R-COLLEAGUE', 'R-MINE', 'R-SECOND']);
});

test('the app shows only the point of sale invoices the employee may see', function (): void {
    $order = fn (Branch $branch, User $creator, string $number): Order => Order::query()->create([
        'tenant_id' => $this->tenant->id, 'branch_id' => $branch->id, 'created_by' => $creator->id,
        'invoice_number' => $number, 'type' => 'pos', 'status' => 'completed', 'subtotal' => 10, 'total' => 10, 'paid_amount' => 10,
    ]);
    $order($this->home, $this->colleague, 'POS-COLLEAGUE');
    $order($this->home, $this->employee, 'POS-MINE');
    ($this->grant)('pos.invoice.search', 'sales_invoices.view');
    $this->actingAs($this->employee);

    // By default an employee reaches only the invoices they created.
    $this->getJson('/api/pos/invoices?branch_id='.$this->home->id)->assertOk()->assertJsonPath('order.invoice_number', 'POS-MINE');
    $this->getJson('/api/pos/invoices?branch_id='.$this->home->id.'&search=POS-COLLEAGUE')->assertNotFound();

    ($this->grant)(DataScope::VIEW_OTHER_EMPLOYEES);
    $this->getJson('/api/pos/invoices?branch_id='.$this->home->id.'&search=POS-COLLEAGUE')->assertOk()
        ->assertJsonPath('order.invoice_number', 'POS-COLLEAGUE');
});
