<?php

use App\Models\AccountNote;
use App\Models\Branch;
use App\Models\CustomerOrder;
use App\Models\Order;
use App\Models\Permission;
use App\Models\PurchaseReturn;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DataScope;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

// A document's PDF is refused (403) without its permission, and not found (404) outside what the employee may see.
beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر الطباعة', 'is_active' => true]);
    $this->home = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع الأول']);
    $this->second = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع الثاني']);
    $this->role = Role::create(['tenant_id' => $this->tenant->id, 'name' => 'موظف']);
    $staff = ['tenant_id' => $this->tenant->id, 'branch_id' => $this->home->id, 'role_id' => $this->role->id, 'type' => 'tenant_user', 'is_owner' => false];
    $this->employee = User::factory()->create($staff);
    $this->colleague = User::factory()->create($staff);
    $this->grant = function (string $name): void {
        $this->role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'test'])->id);
    };
    $this->open = fn (string $url): TestResponse => $this->actingAs($this->employee->fresh())
        ->withSession(['active_tenant_id' => $this->tenant->id])->get($url);
});

test('an employee prints only the price quotations they may see', function (): void {
    $quote = fn (string $reference, string $source, ?User $creator): string => route('tenant.sales-orders.pdf', ['orderId' => CustomerOrder::create([
        'tenant_id' => $this->tenant->id, 'branch_id' => $this->home->id, 'reference' => $reference, 'tracking_token' => Str::random(40),
        'customer_name' => 'زبون العرض', 'customer_phone' => '0590000000', 'total' => 50, 'source' => $source, 'created_by' => $creator?->id,
    ])->id]);
    $own = $quote('Q-OWN', 'staff', $this->employee);
    $colleagues = $quote('Q-COLLEAGUE', 'staff', $this->colleague);
    $online = $quote('Q-ONLINE', 'store', null);

    ($this->open)($own)->assertForbidden();

    ($this->grant)('sales_invoices.view');
    ($this->open)($own)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    ($this->open)($colleagues)->assertNotFound();

    // Seeing the other employees' records does not open the online shop's orders: they need their own permission.
    ($this->grant)(DataScope::VIEW_OTHER_EMPLOYEES);
    ($this->open)($colleagues)->assertOk();
    ($this->open)($online)->assertNotFound();

    ($this->grant)('store.orders.view');
    ($this->open)($online)->assertOk();
});

test('an employee prints only the account notes they wrote', function (): void {
    $note = fn (User $creator): string => route('tenant.account-notes.pdf', ['noteId' => AccountNote::factory()->create([
        'tenant_id' => $this->tenant->id, 'branch_id' => $this->home->id, 'created_by' => $creator->id,
    ])->id]);
    $own = $note($this->employee);
    $colleagues = $note($this->colleague);

    ($this->open)($own)->assertForbidden();

    ($this->grant)('accounting.notes.view');
    ($this->open)($own)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    ($this->open)($colleagues)->assertNotFound();
});

test('an employee prints only the returns of their branch', function (string $kind): void {
    $return = function (Branch $branch, string $number) use ($kind): string {
        $values = ['tenant_id' => $this->tenant->id, 'branch_id' => $branch->id, 'subtotal' => 30, 'total' => 30, 'paid_amount' => 0];
        $document = $kind === 'sale'
            ? Order::create($values + ['invoice_number' => $number, 'type' => 'return', 'status' => 'completed', 'source' => 'web'])
            : PurchaseReturn::create($values + ['reference_number' => $number]);

        return route('tenant.returns.pdf', ['kind' => $kind, 'returnId' => $document->id]);
    };
    $home = $return($this->home, 'RET-HOME');
    $second = $return($this->second, 'RET-SECOND');

    ($this->open)($home)->assertForbidden();

    ($this->grant)('returns.view');
    ($this->open)($home)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    ($this->open)($second)->assertNotFound();
    ($this->open)(route('tenant.returns.pdf', ['kind' => $kind, 'returnId' => 999999]))->assertNotFound();
})->with(['sale', 'purchase']);

test('the app opens a sales invoice PDF with its sign-in token, within the same limits', function (): void {
    $invoice = fn (User $creator, string $number): string => '/api/pos/sales-invoices/'.Order::create([
        'tenant_id' => $this->tenant->id, 'branch_id' => $this->home->id, 'created_by' => $creator->id, 'customer_name' => 'زبون التطبيق',
        'invoice_number' => $number, 'type' => 'wholesale', 'status' => 'completed', 'subtotal' => 10, 'total' => 10, 'paid_amount' => 0,
    ])->id.'/pdf';
    $own = $invoice($this->employee, 'APP-OWN');
    $colleagues = $invoice($this->colleague, 'APP-COLLEAGUE');
    // A real token and no web session, as the app signs in.
    $this->withToken($this->employee->createToken('mobile-app')->plainTextToken);

    $this->get($own)->assertForbidden();

    ($this->grant)('sales_invoices.view');
    $response = $this->get($own)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Print-Paper', 'a4');
    expect($response->streamedContent())->toStartWith('%PDF');
    $this->get($colleagues)->assertNotFound();
});
