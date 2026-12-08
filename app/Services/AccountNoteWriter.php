<?php

namespace App\Services;

use App\Models\AccountNote;
use App\Models\Party;
use Illuminate\Support\Facades\DB;

/**
 * Saves and deletes credit and debit notes, moving the party's stored balance with them.
 *
 * The balance moves the way the note shows on the account statement: a debit note adds to
 * what the party owes us, a credit note takes from it (for a supplier, the other way round).
 */
class AccountNoteWriter
{
    public function __construct(private PartyBalance $balances) {}

    /**
     * Creates a note, or changes an existing one's account, amount, date and notes.
     *
     * @param  array{type: string, party_id: int, amount: float|string, note_date: string, notes?: ?string, branch_id?: ?int}  $data
     */
    public function save(int $tenantId, array $data, ?int $createdBy, ?AccountNote $existing = null): AccountNote
    {
        return DB::transaction(function () use ($tenantId, $data, $createdBy, $existing): AccountNote {
            $note = $existing
                ? AccountNote::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($existing->id)
                : new AccountNote(['tenant_id' => $tenantId, 'created_by' => $createdBy, 'branch_id' => $data['branch_id'] ?? null]);

            if ($note->exists) {
                $this->reverse($note);
            } else {
                $note->type = $data['type'];
                $note->note_number = $this->nextNumber($tenantId, $data['type']);
            }

            // A note keeps its type once saved, so its number always matches it.
            $note->fill([
                'party_id' => $data['party_id'],
                'amount' => round((float) $data['amount'], 2),
                'note_date' => $data['note_date'],
                'notes' => $data['notes'] ?? null,
            ])->save();

            $this->apply($note, 1);

            return $note;
        });
    }

    public function delete(AccountNote $note): void
    {
        DB::transaction(function () use ($note): void {
            $locked = AccountNote::query()->where('tenant_id', $note->tenant_id)->lockForUpdate()->findOrFail($note->id);
            $this->reverse($locked);
            $locked->delete();
        });
    }

    /** The next free number of this type in the store: CN-000001 for credit notes, DN-000001 for debit notes. */
    public function nextNumber(int $tenantId, string $type): string
    {
        $prefix = AccountNote::PREFIXES[$type];
        $last = AccountNote::withTrashed()->where('tenant_id', $tenantId)->where('note_number', 'like', $prefix.'%')
            ->pluck('note_number')->map(fn (string $number): int => (int) substr($number, strlen($prefix)))->max() ?? 0;

        return $prefix.str_pad((string) ($last + 1), 6, '0', STR_PAD_LEFT);
    }

    private function reverse(AccountNote $note): void
    {
        $this->apply($note, -1);
    }

    private function apply(AccountNote $note, int $direction): void
    {
        $party = Party::withTrashed()->where('tenant_id', $note->tenant_id)->lockForUpdate()->findOrFail($note->party_id);
        $this->balances->applySale($party, $direction * $note->ledgerAmount());
    }
}
