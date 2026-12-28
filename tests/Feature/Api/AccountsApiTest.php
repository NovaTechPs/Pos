<?php

use App\Models\AccountNote;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\DailySettlement;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\PurchaseReturn;
use App\Models\Role;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'Accounts tenant', 'is_active' => true]);
    $this->main = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->second = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Second']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_owner' => true, 'is_active' => true]);
    $this->supplier = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'مورد', 'type' => 'supplier', 'is_active' => true, 'current_balance' => 100]);
    $this->sugar = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'سكر', 'cost_price' => 4]);
    BranchProduct::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->main->id, 'product_id' => $this->sugar->id,
        'stock_quantity' => 10, 'retail_price' => 10]);
    $purchase = DB::table('purchases')->insertGetId(['tenant_id' => $this->tenant->id, 'branch_id' => $this->main->id, 'supplier_id' => $this->supplier->id,
        'reference_number' => 'P-1', 'total' => 30, 'paid_amount' => 0, 'payment_status' => 'unpaid', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('purchase_items')->insert(['purchase_id' => $purchase, 'product_id' => $this->sugar->id, 'quantity' => 6, 'unit_cost' => 5,
        'subtotal' => 30, 'created_at' => now(), 'updated_at' => now()]);
    $this->actingAs($this->owner);
});

function accountsStaff(array $permissions): User
{
    $role = Role::create(['tenant_id' => test()->tenant->id, 'name' => 'Staff '.uniqid()]);
    foreach ($permissions as $name) {
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'Accounts']));
    }

    return User::factory()->create(['tenant_id' => test()->tenant->id, 'branch_id' => test()->main->id,
        'role_id' => $role->id, 'is_owner' => false, 'is_active' => true]);
}

function returnBody(float $quantity, array $changes = []): array
{
    return $changes + ['branch_id' => test()->main->id, 'party_id' => test()->supplier->id, 'date' => '2026-12-20', 'notes' => 'تالف',
        'items' => [['product_id' => test()->sugar->id, 'quantity' => $quantity, 'bonus' => 0, 'price' => 5]],
        'discount_type' => 'fixed', 'discount_rate' => 0, 'tax_percent' => 0, 'paid' => 0, 'payment_method' => 'cash'];
}

function accountsState(): array
{
    return ['stock' => (float) BranchProduct::where('branch_id', test()->main->id)->value('stock_quantity'),
        'balance' => (float) test()->supplier->fresh()->current_balance,
        'received' => (float) Payment::query()->where('type', 'receipt')->sum('amount')];
}

test('a purchase return is saved once, edited and deleted with its stock, balance and money', function (): void {
    $this->getJson("/api/purchase-returns/returnable?branch_id={$this->main->id}&party_id={$this->supplier->id}")->assertOk()
        ->assertJsonPath('unlimited', false)->assertJsonPath("remaining.{$this->sugar->id}", 6)->assertJsonPath("costs.{$this->sugar->id}", 5);

    $body = returnBody(4, ['paid' => 5, 'operation_uuid' => (string) Str::uuid()]);
    $id = $this->postJson('/api/purchase-returns', $body)->assertCreated()->assertJsonPath('return.total', 20)
        ->assertJsonPath('return.reference_number', 'PR1')->json('return.id');
    $this->postJson('/api/purchase-returns', $body)->assertCreated()->assertJsonPath('return.id', $id);
    expect(PurchaseReturn::count())->toBe(1)->and(accountsState())->toBe(['stock' => 6.0, 'balance' => 85.0, 'received' => 5.0]);

    $this->getJson("/api/purchase-returns?branch_id={$this->main->id}&search=".urlencode('مورد'))->assertOk()
        ->assertJsonPath('returns.data.0.items.0.name', 'سكر')->assertJsonPath('returns.data.0.date', '2026-12-20')
        ->assertJsonPath('returns.data.0.can_change', true);
    $this->getJson("/api/purchase-returns/returnable?branch_id={$this->main->id}&party_id={$this->supplier->id}")->assertJsonPath("remaining.{$this->sugar->id}", 2);
    $this->getJson("/api/purchase-returns/returnable?branch_id={$this->main->id}&party_id={$this->supplier->id}&except={$id}")->assertJsonPath("remaining.{$this->sugar->id}", 6);

    $this->putJson("/api/purchase-returns/{$id}", returnBody(6, ['paid' => 10]))->assertOk()->assertJsonPath('return.reference_number', 'PR1');
    expect(accountsState())->toBe(['stock' => 4.0, 'balance' => 80.0, 'received' => 10.0])->and(Payment::count())->toBe(1);

    $this->deleteJson("/api/purchase-returns/{$id}?branch_id={$this->main->id}")->assertOk();
    expect(accountsState())->toBe(['stock' => 10.0, 'balance' => 100.0, 'received' => 0.0])
        ->and(PurchaseReturn::count())->toBe(0)->and(DB::table('deleted_purchase_returns')->value('reference_number'))->toBe('PR1');
});

test('a purchase return beyond what was bought, in stock or its value is refused and changes nothing', function (): void {
    $before = accountsState();
    $this->postJson('/api/purchase-returns', returnBody(7))->assertUnprocessable()->assertJsonValidationErrors('items');
    $this->postJson('/api/purchase-returns', returnBody(2, ['paid' => 11]))->assertUnprocessable();
    TenantSetting::setBool($this->tenant->id, 'returns_without_history', true);
    $this->getJson("/api/purchase-returns/returnable?branch_id={$this->main->id}&party_id={$this->supplier->id}")->assertJsonPath('unlimited', true);
    $this->postJson('/api/purchase-returns', returnBody(11))->assertUnprocessable();
    expect(accountsState())->toBe($before)->and(PurchaseReturn::count())->toBe(0);
    $this->postJson('/api/purchase-returns', returnBody(7))->assertCreated();

    $this->actingAs(accountsStaff(['returns.view']));
    $this->postJson('/api/purchase-returns', returnBody(1))->assertForbidden();
    $this->getJson("/api/purchase-returns?branch_id={$this->main->id}")->assertOk()->assertJsonPath('returns.data.0.can_change', false);
    $this->getJson("/api/purchase-returns?branch_id={$this->second->id}")->assertNotFound();
});

test('notes are saved once, listed by who may see them, and deleted with their effect', function (): void {
    $body = ['type' => 'credit', 'party_id' => $this->supplier->id, 'amount' => 20, 'note_date' => '2026-12-20', 'notes' => 'فرق سعر',
        'branch_id' => $this->main->id, 'operation_uuid' => (string) Str::uuid()];
    $id = $this->postJson('/api/account-notes', $body)->assertCreated()->assertJsonPath('note.note_number', 'CN-000001')->json('note.id');
    $this->postJson('/api/account-notes', $body)->assertCreated()->assertJsonPath('note.id', $id);
    expect(AccountNote::count())->toBe(1)->and((float) $this->supplier->fresh()->current_balance)->toBe(120.0);

    $this->getJson('/api/account-notes?type=credit&search='.urlencode('فرق'))->assertOk()->assertJsonPath('notes.data.0.party_name', 'مورد')->assertJsonPath('can.delete', true);
    $this->getJson('/api/account-notes?type=debit')->assertOk()->assertJsonCount(0, 'notes.data');

    $this->actingAs(accountsStaff(['accounting.notes.view', 'accounting.notes.delete']));
    $this->getJson('/api/account-notes')->assertOk()->assertJsonCount(0, 'notes.data')->assertJsonPath('can.create', false);
    $this->deleteJson("/api/account-notes/{$id}")->assertNotFound();
    $this->postJson('/api/account-notes', ['operation_uuid' => (string) Str::uuid()] + $body)->assertForbidden();

    $this->actingAs($this->owner);
    $this->deleteJson("/api/account-notes/{$id}")->assertOk();
    expect((float) $this->supplier->fresh()->current_balance)->toBe(100.0);

    $foreign = Party::create(['tenant_id' => Tenant::create(['name' => 'Other'])->id, 'name' => 'غريب', 'type' => 'customer']);
    $this->postJson('/api/account-notes', ['party_id' => $foreign->id, 'operation_uuid' => (string) Str::uuid()] + $body)->assertUnprocessable();
});

test('a day is approved once its shifts are closed, and keeps its cash difference', function (): void {
    $shift = Shift::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->main->id, 'opened_by' => $this->owner->id,
        'opening_cash' => 0, 'actual_cash' => 150, 'status' => 'open', 'opened_at' => now()]);
    DB::table('orders')->insert(['tenant_id' => $this->tenant->id, 'branch_id' => $this->main->id, 'shift_id' => $shift->id, 'invoice_number' => 'S-1',
        'type' => 'pos', 'status' => 'completed', 'subtotal' => 150, 'total' => 150, 'created_at' => now(), 'updated_at' => now()]);
    $today = today()->toDateString();
    $url = "/api/daily-settlement?branch_id={$this->main->id}&date={$today}";
    $body = ['branch_id' => $this->main->id, 'date' => $today, 'actual_cash' => 140, 'expected_cash' => 150, 'notes' => 'عجز'];

    $this->getJson($url)->assertOk()->assertJsonPath('day.open_shifts', 1)->assertJsonPath('day.settled', false);
    $this->postJson('/api/daily-settlement', ['expected_cash' => 0] + $body)->assertUnprocessable()->assertJsonValidationErrors('date');
    $shift->update(['status' => 'closed', 'closed_at' => now()]);
    // The screen showed another amount than the shifts now add up to.
    $this->postJson('/api/daily-settlement', ['expected_cash' => 0] + $body)->assertUnprocessable();
    expect(DailySettlement::count())->toBe(0);

    $this->postJson('/api/daily-settlement', $body)->assertCreated()->assertJsonPath('day.settled', true);
    $this->postJson('/api/daily-settlement', $body)->assertUnprocessable();
    $this->getJson($url)->assertOk()->assertJsonPath('day.total_sales', 150)->assertJsonPath('day.expected_cash', 150)
        ->assertJsonPath('day.actual_cash', 140)->assertJsonPath('day.difference', -10)->assertJsonPath('day.shifts.0.status', 'closed')->assertJsonPath('day.shifts.0.user', $this->owner->name);
    expect(DailySettlement::count())->toBe(1)->and($shift->fresh()->daily_settlement_id)->toBe(DailySettlement::sole()->id);

    $this->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->main->id]);
    Livewire::test('pages::tenant.accounting.daily-settlement')->assertSet('is_settled', true)
        ->assertSet('expected_cash', 150.0)->assertSet('actual_cash', 140.0)->assertSet('difference', -10.0)->assertSet('notes', 'عجز');
    $this->actingAs(accountsStaff([]))->getJson($url)->assertForbidden();
});

test('the web page approves a day through the same rules', function (): void {
    $this->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->main->id]);
    $shift = Shift::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->main->id, 'opened_by' => $this->owner->id,
        'opening_cash' => 0, 'actual_cash' => 80, 'status' => 'open', 'opened_at' => now()]);
    $page = Livewire::test('pages::tenant.accounting.daily-settlement')->call('saveSettlement');
    expect($page->get('errorMessage'))->toContain('شيفت مفتوح')->and(DailySettlement::count())->toBe(0);
    $shift->update(['status' => 'closed']);
    Livewire::test('pages::tenant.accounting.daily-settlement')->assertSet('expected_cash', 80.0)->set('actual_cash', 85)
        ->call('saveSettlement')->assertSet('errorMessage', null)->assertSet('is_settled', true)->assertSet('difference', 5.0);
});

test('exchange rates are read, saved and fetched by who manages them', function (): void {
    $this->putJson('/api/exchange-rates', ['jod_to_ils' => 5.1, 'usd_to_ils' => 3.7])->assertOk()->assertJsonPath('rates.jod_to_ils', '5.1000');
    $this->putJson('/api/exchange-rates', ['jod_to_ils' => 0, 'usd_to_ils' => 3.7])->assertUnprocessable();
    config(['services.open_exchange_rates.app_id' => 'test', 'services.open_exchange_rates.base_url' => 'https://rates.test/api']);
    Http::fake(['rates.test/*' => Http::sequence()->push([], 500)->push(['timestamp' => 1790000000, 'rates' => ['ILS' => 3.55, 'JOD' => 0.71]])]);
    $this->postJson('/api/exchange-rates/refresh')->assertUnprocessable();
    $this->getJson('/api/exchange-rates')->assertJsonPath('rates.usd_to_ils', '3.7000');
    $this->postJson('/api/exchange-rates/refresh')->assertOk()->assertJsonPath('rates.usd_to_ils', '3.5500')->assertJsonPath('rates.jod_to_ils', '5.0000');
    $this->actingAs(accountsStaff([]))->getJson('/api/exchange-rates')->assertForbidden();
});
