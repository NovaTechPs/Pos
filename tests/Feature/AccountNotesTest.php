<?php

use App\Models\AccountNote;
use App\Models\Branch;
use App\Models\Party;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ReportingService;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر الإشعارات']);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true, 'type' => 'tenant_user']);
    $this->actingAs($this->owner)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
    $this->customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون الإشعار', 'type' => 'customer', 'opening_balance' => 100, 'current_balance' => 100]);
    $this->supplier = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'مورد الإشعار', 'type' => 'supplier', 'opening_balance' => 300, 'current_balance' => 300]);
    $this->saveNote = fn (string $type, Party $party, float $amount, string $notes = '') => Livewire::test('pages::tenant.accounting.notes')
        ->set('type', $type)->call('selectParty', $party->id)->set('amount', (string) $amount)->set('notes', $notes)->call('save')->assertHasNoErrors();
});

test('a credit note lowers what a customer owes and a debit note raises it, each with its own numbering', function (): void {
    ($this->saveNote)('credit', $this->customer, 30, 'خصم كمية')->assertSee('CN-000001');
    expect((float) $this->customer->fresh()->current_balance)->toBe(70.0);

    ($this->saveNote)('debit', $this->customer, 12.5)->assertSee('DN-000001');
    expect((float) $this->customer->fresh()->current_balance)->toBe(82.5);

    ($this->saveNote)('credit', $this->customer, 2.5)->assertSee('CN-000002');
    expect(AccountNote::query()->where('tenant_id', $this->tenant->id)->orderBy('id')->pluck('note_number')->all())->toBe(['CN-000001', 'DN-000001', 'CN-000002'])
        ->and(AccountNote::query()->where('note_number', 'CN-000001')->value('created_by'))->toBe($this->owner->id);
});

test('for a supplier a debit note lowers what we owe and a credit note raises it', function (): void {
    ($this->saveNote)('debit', $this->supplier, 50);
    expect((float) $this->supplier->fresh()->current_balance)->toBe(250.0);

    ($this->saveNote)('credit', $this->supplier, 20);
    expect((float) $this->supplier->fresh()->current_balance)->toBe(270.0);
});

test('notes appear on the account statement and keep it matching the stored balance', function (): void {
    ($this->saveNote)('credit', $this->customer, 30, 'خصم كمية');
    ($this->saveNote)('debit', $this->customer, 10);
    ($this->saveNote)('debit', $this->supplier, 40);

    $ledger = new ReportingService($this->owner, null, false);
    expect($ledger->partyLedgerBalance($this->customer->id))->toBe(80.0)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(80.0)
        ->and($ledger->partyLedgerBalance($this->supplier->id))->toBe(260.0)
        ->and((float) $this->supplier->fresh()->current_balance)->toBe(260.0);

    $statement = (new ReportingService($this->owner, null, false, 'statement'))->prepare('statement', [
        'from' => today()->subDay()->toDateString(), 'to' => today()->toDateString(), 'party_id' => $this->customer->id,
        'party_type' => 'all', 'balance_side' => 'all', 'stock_filter' => 'all',
    ]);
    $rows = $statement['query']->get();
    expect($rows->pluck('description')->all())->toBe(['إشعار دائن', 'إشعار مدين'])
        ->and((float) $rows[0]->credit)->toBe(30.0)
        ->and((float) $rows[1]->debit)->toBe(10.0)
        ->and($rows[0]->notes)->toBe('خصم كمية');
});

test('editing a note moves the balance by the difference and deleting it restores the balance', function (): void {
    ($this->saveNote)('credit', $this->customer, 30);
    $note = AccountNote::query()->firstOrFail();

    Livewire::test('pages::tenant.accounting.notes')
        ->call('edit', $note->id)->assertSet('type', 'credit')->assertSet('partyId', $this->customer->id)
        ->set('type', 'debit')->set('amount', '45')->call('save')->assertHasNoErrors();
    expect((float) $this->customer->fresh()->current_balance)->toBe(55.0)
        ->and($note->fresh()->type)->toBe('credit')
        ->and((float) $note->fresh()->amount)->toBe(45.0);

    Livewire::test('pages::tenant.accounting.notes')->call('confirmDelete', $note->id)->call('delete')->assertSee('أُعيد رصيد الحساب');
    expect((float) $this->customer->fresh()->current_balance)->toBe(100.0)
        ->and(AccountNote::withTrashed()->find($note->id)->trashed())->toBeTrue()
        ->and((new ReportingService($this->owner, null, false))->partyLedgerBalance($this->customer->id))->toBe(100.0);
});

test('editing a note changes its amount and its account by typing another name', function (): void {
    ($this->saveNote)('debit', $this->customer, 30);
    $note = AccountNote::query()->firstOrFail();
    $other = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'زبون بديل', 'type' => 'customer', 'opening_balance' => 0, 'current_balance' => 0]);

    $page = Livewire::test('pages::tenant.accounting.notes')
        ->call('edit', $note->id)->assertDispatched('account-note-editing')
        ->set('partySearch', 'بديل')->assertSet('partyId', null)->assertSee('زبون بديل')
        ->set('amount', '45')->call('save')->assertHasErrors('partyId');
    expect((float) $this->customer->fresh()->current_balance)->toBe(130.0);

    $page->call('selectParty', $other->id)->assertHasNoErrors()->call('save')->assertHasNoErrors();
    $ledger = new ReportingService($this->owner, null, false);
    expect((float) $this->customer->fresh()->current_balance)->toBe(100.0)
        ->and((float) $other->fresh()->current_balance)->toBe(45.0)
        ->and($ledger->partyLedgerBalance($this->customer->id))->toBe(100.0)
        ->and($ledger->partyLedgerBalance($other->id))->toBe(45.0)
        ->and($note->fresh()->party_id)->toBe($other->id)
        ->and($note->fresh()->note_number)->toBe('DN-000001');
});

test('a note needs an account and a positive amount', function (): void {
    Livewire::test('pages::tenant.accounting.notes')->set('amount', '0')->call('save')->assertHasErrors(['partyId', 'amount']);
    expect(AccountNote::query()->count())->toBe(0);
});

test('a note prints as a PDF and opens from the account statement', function (): void {
    ($this->saveNote)('debit', $this->customer, 15);
    $note = AccountNote::query()->firstOrFail();

    $response = $this->get(route('tenant.account-notes.pdf', ['noteId' => $note->id]))->assertOk();
    expect($response->streamedContent())->toStartWith('%PDF')
        ->and($response->headers->get('content-disposition'))->toContain(rawurlencode('زبون الإشعار - DN-000001.pdf'));

    Livewire::test('pages::tenant.reports.center')->call('openStatementDocument', 8, $note->id)
        ->assertDispatched('open-statement-document', url: route('tenant.account-notes', ['note' => $note->id]), title: 'إشعار مدين DN-000001');
});

test('notes follow their own permissions and stay inside the store', function (): void {
    $role = Role::create(['tenant_id' => $this->tenant->id, 'name' => 'قراءة الإشعارات']);
    $role->permissions()->attach(Permission::create(['name' => 'accounting.notes.view', 'display_name' => 'عرض', 'group' => 'المحاسبة'])->id);
    $staff = User::factory()->create(['tenant_id' => $this->tenant->id, 'role_id' => $role->id, 'branch_id' => $this->branch->id, 'is_owner' => false, 'type' => 'tenant_user']);
    $stranger = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => false, 'type' => 'tenant_user']);

    $this->actingAs($stranger)->get(route('tenant.account-notes'))->assertForbidden();
    $this->actingAs($staff)->get(route('tenant.account-notes'))->assertOk()->assertDontSee('data-account-note-form', false);
    Livewire::actingAs($staff)->test('pages::tenant.accounting.notes')
        ->call('selectParty', $this->customer->id)->set('amount', '5')->call('save')->assertForbidden();

    $other = Tenant::create(['name' => 'متجر آخر']);
    $otherNote = AccountNote::factory()->create(['tenant_id' => $other->id]);
    $this->actingAs($this->owner)->get(route('tenant.account-notes.pdf', ['noteId' => $otherNote->id]))->assertNotFound();
});
