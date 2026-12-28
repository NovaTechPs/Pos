<?php

use App\Models\AccountNote;
use App\Models\Branch;
use App\Models\Party;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AccountNoteWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::create(['name' => 'متجر الإشعارات', 'is_active' => true]);
    $this->branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'الرئيسي']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => true, 'is_active' => true, 'branch_id' => null]);
    $this->customer = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'محل النور', 'code' => 'C-1', 'type' => 'customer',
        'opening_balance' => 0, 'current_balance' => 0]);
    $this->note = fn (string $type, float $amount) => app(AccountNoteWriter::class)->save($this->tenant->id, [
        'type' => $type, 'party_id' => $this->customer->id, 'amount' => $amount, 'note_date' => '2026-12-01', 'notes' => 'فرق سعر',
    ], $this->owner->id);
    $this->actingAs($this->owner);
});

test('a debit note opens with its details and saves a new amount, moving the balance by the change', function (): void {
    $note = ($this->note)(AccountNote::DEBIT, 40);
    expect((float) $this->customer->fresh()->current_balance)->toBe(40.0);

    $this->getJson("/api/account-notes/{$note->id}")->assertOk()
        ->assertJsonPath('note.title', 'إشعار مدين')->assertJsonPath('note.party', 'محل النور')
        ->assertJsonPath('note.amount', 40)->assertJsonPath('note.note_date', '2026-12-01')->assertJsonPath('note.editable', true);

    $this->putJson("/api/account-notes/{$note->id}", ['amount' => 25, 'note_date' => '2026-12-05', 'notes' => 'بعد المراجعة'])
        ->assertOk()->assertJsonPath('note.amount', 25)->assertJsonPath('message', 'تم تعديل إشعار مدين رقم '.$note->note_number.'.');

    expect((float) $this->customer->fresh()->current_balance)->toBe(25.0)
        ->and($note->fresh()->notes)->toBe('بعد المراجعة')->and($note->fresh()->note_date->toDateString())->toBe('2026-12-05')
        ->and($note->fresh()->type)->toBe(AccountNote::DEBIT);
});

test('a credit note change lowers what the customer owes by the new amount', function (): void {
    $note = ($this->note)(AccountNote::CREDIT, 10);
    $this->putJson("/api/account-notes/{$note->id}", ['amount' => 30, 'note_date' => '2026-12-01'])->assertOk();

    expect((float) $this->customer->fresh()->current_balance)->toBe(-30.0);
});

test('a note moves to another account, returning the first balance and charging the new one', function (): void {
    $note = ($this->note)(AccountNote::DEBIT, 40);
    $supplier = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'مورد البدر', 'type' => 'supplier', 'opening_balance' => 100, 'current_balance' => 100]);
    Party::create(['tenant_id' => $this->tenant->id, 'name' => 'حساب موقوف', 'type' => 'customer', 'is_active' => false]);

    $this->getJson('/api/account-notes/parties')->assertOk()->assertJsonCount(2, 'parties')->assertJsonFragment(['name' => 'مورد البدر']);
    $this->getJson("/api/account-notes/{$note->id}")->assertOk()->assertJsonPath('note.party_id', $this->customer->id);
    $this->putJson("/api/account-notes/{$note->id}", ['party_id' => $supplier->id, 'amount' => 25, 'note_date' => '2026-12-01'])
        ->assertOk()->assertJsonPath('note.party', 'مورد البدر')->assertJsonPath('note.party_id', $supplier->id);

    expect((float) $this->customer->fresh()->current_balance)->toBe(0.0)
        ->and((float) $supplier->fresh()->current_balance)->toBe(75.0)
        ->and($note->fresh()->note_number)->toBe($note->note_number);
});

test('a note cannot move to a stopped account or one of another store', function (): void {
    $note = ($this->note)(AccountNote::DEBIT, 40);
    $stopped = Party::create(['tenant_id' => $this->tenant->id, 'name' => 'حساب موقوف', 'type' => 'customer', 'is_active' => false]);
    $other = Tenant::create(['name' => 'متجر آخر', 'is_active' => true]);
    $foreign = Party::create(['tenant_id' => $other->id, 'name' => 'زبون غريب', 'type' => 'customer']);

    foreach ([$stopped, $foreign] as $party) {
        $this->putJson("/api/account-notes/{$note->id}", ['party_id' => $party->id, 'amount' => 25, 'note_date' => '2026-12-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('party_id');
    }
    expect($note->fresh()->party_id)->toBe($this->customer->id)
        ->and((float) $this->customer->fresh()->current_balance)->toBe(40.0);

    // A note already on an account stopped since keeps it.
    $this->customer->update(['is_active' => false]);
    $this->putJson("/api/account-notes/{$note->id}", ['party_id' => $this->customer->id, 'amount' => 25, 'note_date' => '2026-12-01'])->assertOk();
});

test('notes of another store, and users without the permission, are refused', function (): void {
    $note = ($this->note)(AccountNote::DEBIT, 40);
    $other = Tenant::create(['name' => 'متجر آخر', 'is_active' => true]);
    $foreign = AccountNote::withoutEvents(fn () => AccountNote::create(['tenant_id' => $other->id, 'party_id' => $this->customer->id,
        'type' => AccountNote::DEBIT, 'note_number' => 'DN-000009', 'amount' => 5, 'note_date' => '2026-12-01']));
    $this->getJson("/api/account-notes/{$foreign->id}")->assertNotFound();

    $cashier = User::factory()->create(['tenant_id' => $this->tenant->id, 'type' => 'tenant_user', 'is_owner' => false, 'is_active' => true, 'branch_id' => $this->branch->id]);
    $this->actingAs($cashier)->putJson("/api/account-notes/{$note->id}", ['amount' => 1, 'note_date' => '2026-12-01'])->assertForbidden();
    $this->actingAs($cashier)->getJson('/api/account-notes/parties')->assertForbidden();
    expect((float) $note->fresh()->amount)->toBe(40.0);
});
