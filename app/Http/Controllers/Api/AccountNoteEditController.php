<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountNote;
use App\Models\Party;
use App\Models\User;
use App\Services\AccountNoteWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A debit or credit note («إشعار مدين / دائن») opened from a report or an account statement in the
 * app, and changed there: its party, amount, date and notes, saved through the same writer the web
 * notes page uses (it moves the balances by the change). Its type stays as it is.
 */
class AccountNoteEditController extends Controller
{
    public function show(Request $request, int $note): JsonResponse
    {
        $user = $this->staffUser($request);
        abort_unless($user->can('accounting.notes.view'), 403);

        return response()->json(['note' => $this->present($user, $this->find($user, $note))]);
    }

    /** The customers and suppliers a note can be moved to, for whoever may change notes. */
    public function parties(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('accounting.notes.edit'), 403, 'لا تملك صلاحية تعديل الإشعارات.');

        return response()->json(['parties' => Party::query()->where('tenant_id', $user->tenant_id)->where('is_active', true)
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'code', 'phone', 'type', 'current_balance'])]);
    }

    public function update(Request $request, int $note, AccountNoteWriter $writer): JsonResponse
    {
        $user = $this->staffUser($request);
        abort_unless($user->can('accounting.notes.edit'), 403, 'لا تملك صلاحية تعديل الإشعارات.');
        $data = $request->validate([
            'party_id' => ['sometimes', 'integer'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'note_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $existing = $this->find($user, $note);
        $partyId = (int) ($data['party_id'] ?? $existing->party_id);
        // The note may stay on an account that was stopped or deleted since, but not move to one.
        if ($partyId !== (int) $existing->party_id
            && ! Party::query()->where('tenant_id', $user->tenant_id)->where('is_active', true)->whereKey($partyId)->exists()) {
            throw ValidationException::withMessages(['party_id' => 'اختر زبوناً أو مورداً من القائمة.']);
        }
        $saved = $writer->save((int) $user->tenant_id, [
            'type' => $existing->type,
            'party_id' => $partyId,
            'amount' => $data['amount'],
            'note_date' => $data['note_date'],
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
        ], (int) $user->id, $existing);

        return response()->json([
            'message' => 'تم تعديل '.$saved->label().' رقم '.$saved->note_number.'.',
            'note' => $this->present($user, $this->find($user, $note)),
        ]);
    }

    private function find(User $user, int $id): AccountNote
    {
        return AccountNote::query()->visibleTo($user)->where('account_notes.tenant_id', $user->tenant_id)
            ->with('party:id,name')->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function present(User $user, AccountNote $note): array
    {
        $editable = $user->can('accounting.notes.edit');

        return [
            'id' => (int) $note->id,
            'type' => $note->type,
            'title' => $note->label(),
            'note_number' => $note->note_number,
            'party_id' => (int) $note->party_id,
            'party' => $note->party?->name,
            'amount' => round((float) $note->amount, 2),
            'note_date' => $note->note_date->toDateString(),
            'notes' => $note->notes,
            'editable' => $editable,
            'refusal' => $editable ? null : 'لا تملك صلاحية تعديل الإشعارات.',
        ];
    }
}
