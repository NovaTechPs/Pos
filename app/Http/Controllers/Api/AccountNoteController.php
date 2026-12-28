<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountNote;
use App\Models\User;
use App\Services\AccountNoteWriter;
use App\Services\DeviceRecords;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The debit and credit notes page («إشعارات دائن ومدين») for the apps; a saved note is changed by AccountNoteEditController. */
class AccountNoteController extends Controller
{
    public function __construct(private AccountNoteWriter $writer) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['type' => ['nullable', Rule::in(array_keys(AccountNote::TYPES))],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $user = $this->staffUser($request);
        $search = trim($data['search'] ?? '');
        $notes = AccountNote::query()->visibleTo($user)->where('account_notes.tenant_id', $user->tenant_id)
            ->with(['party:id,name', 'creator:id,name'])
            ->when($data['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($data['from'] ?? null, fn ($query, $from) => $query->whereDate('note_date', '>=', $from))
            ->when($data['to'] ?? null, fn ($query, $to) => $query->whereDate('note_date', '<=', $to))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match->whereLike('note_number', "%{$search}%")
                ->orWhereLike('notes', "%{$search}%")
                ->orWhereHas('party', fn ($party) => $party->whereLike('name', "%{$search}%")->orWhereLike('phone', "%{$search}%"))))
            ->latest('note_date')->latest('id')->paginate((int) ($data['per_page'] ?? 50))
            ->through(fn (AccountNote $note): array => $this->present($note));

        return response()->json(['notes' => $notes, 'can' => $this->permissions($user)]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->refuseOnDevice();
        $user = $this->staffUser($request);
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(AccountNote::TYPES))],
            'party_id' => ['required', 'integer', Rule::exists('parties', 'id')->where('tenant_id', $user->tenant_id)->whereNull('deleted_at')],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'note_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'branch_id' => ['nullable', 'integer'],
        ], [], ['party_id' => 'الزبون أو المورد', 'amount' => 'المبلغ']);
        $note = $this->writer->save((int) $user->tenant_id, [
            'type' => $data['type'], 'party_id' => (int) $data['party_id'], 'amount' => $data['amount'], 'note_date' => $data['note_date'],
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null, 'branch_id' => $data['branch_id'] ?? $user->activeBranchId(),
        ], (int) $user->id);

        return response()->json(['message' => 'تم حفظ '.$note->label().' رقم '.$note->note_number.'.',
            'note' => $this->present($note->load(['party:id,name', 'creator:id,name']))], 201);
    }

    public function destroy(Request $request, int $note): JsonResponse
    {
        $this->refuseOnDevice();
        $saved = AccountNote::query()->visibleTo($this->staffUser($request))->where('account_notes.tenant_id', $this->staffUser($request)->tenant_id)->findOrFail($note);
        $this->writer->delete($saved);

        return response()->json(['message' => 'تم حذف '.$saved->label().' رقم '.$saved->note_number.' وأُعيد رصيد الحساب كما كان.']);
    }

    /** @return array{create: bool, edit: bool, delete: bool} */
    private function permissions(User $user): array
    {
        return ['create' => $user->can('accounting.notes.create'), 'edit' => $user->can('accounting.notes.edit'), 'delete' => $user->can('accounting.notes.delete')];
    }

    /** A desktop device does not upload notes, so one saved there would never reach the server. */
    private function refuseOnDevice(): void
    {
        abort_if(app(DeviceRecords::class)->enabled(), 422, 'الإشعارات تُسجَّل وتُحذف من النظام المركزي.');
    }

    /** @return array<string, mixed> */
    private function present(AccountNote $note): array
    {
        return ['id' => (int) $note->id, 'type' => $note->type, 'note_number' => $note->note_number, 'party_id' => (int) $note->party_id,
            'party_name' => $note->party?->name, 'amount' => (float) $note->amount, 'note_date' => $note->note_date->toDateString(),
            'notes' => $note->notes, 'creator' => $note->creator?->name];
    }
}
