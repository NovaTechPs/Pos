<?php

use App\Models\AccountNote;
use App\Models\Party;
use App\Services\AccountNoteWriter;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public string $type = AccountNote::CREDIT;

    public ?int $partyId = null;

    public string $partySearch = '';

    public string $amount = '';

    public string $noteDate = '';

    public string $notes = '';

    public ?int $editingId = null;

    public ?int $deleteId = null;

    public string $search = '';

    public string $typeFilter = '';

    public ?string $successMessage = null;

    public function mount(): void
    {
        $this->noteDate = today()->toDateString();
        // Opened from an account statement: show that note, ready to edit for those who may.
        $noteId = request()->integer('note');
        if ($noteId > 0) {
            $note = $this->notesQuery()->findOrFail($noteId);
            $this->search = $note->note_number;
            if (Auth::user()->can('accounting.notes.edit')) {
                $this->edit($note->id);
            }
        }
    }

    private function tenantId(): int
    {
        return (int) (session('active_tenant_id') ?: Auth::user()->tenant_id);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<AccountNote> */
    private function notesQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return AccountNote::query()->visibleTo(Auth::user())->where('account_notes.tenant_id', $this->tenantId());
    }

    #[Computed]
    public function parties(): \Illuminate\Support\Collection
    {
        $search = trim($this->partySearch);
        if ($search === '' || $this->partyId) {
            return collect();
        }

        return Party::query()->where('tenant_id', $this->tenantId())->where('is_active', true)
            ->where(fn ($query) => $query->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"))
            ->orderBy('name')->limit(10)->get(['id', 'name', 'phone', 'type', 'current_balance']);
    }

    #[Computed]
    public function selectedParty(): ?Party
    {
        return $this->partyId ? Party::query()->where('tenant_id', $this->tenantId())->find($this->partyId) : null;
    }

    #[Computed]
    public function items(): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $search = trim($this->search);

        return $this->notesQuery()->with(['party', 'creator'])
            ->when($this->typeFilter !== '', fn ($query) => $query->where('type', $this->typeFilter))
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner->where('note_number', 'like', "%{$search}%")
                ->orWhere('notes', 'like', "%{$search}%")
                ->orWhereHas('party', fn ($party) => $party->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))))
            ->latest('note_date')->latest('id')->paginate(15);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedTypeFilter(): void
    {
        $this->resetPage();
    }

    public function selectParty(int $partyId): void
    {
        $party = Party::query()->where('tenant_id', $this->tenantId())->findOrFail($partyId);
        $this->partyId = $party->id;
        $this->partySearch = $party->name;
    }

    public function clearParty(): void
    {
        $this->partyId = null;
        $this->partySearch = '';
    }

    public function save(AccountNoteWriter $writer): void
    {
        $this->authorize($this->editingId ? 'accounting.notes.edit' : 'accounting.notes.create');
        $validated = $this->validate([
            'type' => ['required', Rule::in(array_keys(AccountNote::TYPES))],
            'partyId' => ['required', 'integer', Rule::exists('parties', 'id')->where('tenant_id', $this->tenantId())],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'noteDate' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [], ['type' => 'نوع الإشعار', 'partyId' => 'الزبون أو المورد', 'amount' => 'المبلغ', 'noteDate' => 'التاريخ', 'notes' => 'البيان']);

        $existing = $this->editingId ? $this->notesQuery()->findOrFail($this->editingId) : null;
        $note = $writer->save($this->tenantId(), [
            'type' => $validated['type'], 'party_id' => (int) $validated['partyId'], 'amount' => $validated['amount'],
            'note_date' => $validated['noteDate'], 'notes' => trim($validated['notes'] ?? '') ?: null, 'branch_id' => Auth::user()->activeBranchId(),
        ], Auth::id(), $existing);

        $this->successMessage = ($existing ? 'تم تعديل ' : 'تم حفظ ').$note->label().' رقم '.$note->note_number.'.';
        $this->resetForm();
    }

    public function edit(int $noteId): void
    {
        $this->authorize('accounting.notes.edit');
        $note = $this->notesQuery()->with('party')->findOrFail($noteId);
        $this->editingId = $note->id;
        $this->type = $note->type;
        $this->partyId = $note->party_id;
        $this->partySearch = (string) $note->party?->name;
        $this->amount = (string) $note->amount;
        $this->noteDate = $note->note_date->toDateString();
        $this->notes = (string) $note->notes;
        $this->successMessage = null;
    }

    public function cancelEdit(): void
    {
        $this->resetForm();
    }

    public function confirmDelete(int $noteId): void
    {
        $this->authorize('accounting.notes.delete');
        $this->deleteId = $this->notesQuery()->findOrFail($noteId)->id;
    }

    public function delete(AccountNoteWriter $writer): void
    {
        $this->authorize('accounting.notes.delete');
        $note = $this->notesQuery()->findOrFail($this->deleteId);
        $writer->delete($note);
        $this->deleteId = null;
        if ($this->editingId === $note->id) {
            $this->resetForm();
        }
        $this->successMessage = 'تم حذف '.$note->label().' رقم '.$note->note_number.' وأُعيد رصيد الحساب كما كان.';
    }

    private function resetForm(): void
    {
        $this->reset(['partyId', 'partySearch', 'amount', 'notes', 'editingId']);
        $this->noteDate = today()->toDateString();
        $this->resetValidation();
    }
};
?>

@php
    $selectedParty = $this->selectedParty;
    $isSupplier = $selectedParty?->type === 'supplier';
    $amountValue = is_numeric($amount) ? (float) $amount : 0.0;
    // How the note moves the stored balance: a debit note adds to what a customer owes, a credit note takes from it; a supplier's balance moves the other way.
    $balanceChange = ($type === 'debit' ? 1 : -1) * ($isSupplier ? -1 : 1) * $amountValue;
@endphp

<flux:main dir="rtl" class="space-y-5 bg-wp-bg">
    <div class="flex flex-wrap items-center justify-between gap-4 rounded-lg bg-wp-navy p-5 text-white shadow-lg">
        <div>
            <flux:heading size="xl" class="text-white">إشعار دائن وإشعار مدين</flux:heading>
            <flux:text class="mt-1 text-slate-300">تسوية حساب زبون أو مورد بلا حركة نقدية: خصم لاحق، فرق سعر، تعويض أو رسوم.</flux:text>
        </div>
        <a href="#account-notes-list" class="inline-flex items-center justify-center rounded-xl border border-white/15 bg-white/10 px-4 py-2.5 text-sm font-black text-white transition hover:bg-white/15">سجل الإشعارات</a>
    </div>

    @if ($successMessage)
        <div role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 font-bold text-emerald-800">{{ $successMessage }}</div>
    @endif

    @canany(['accounting.notes.create', 'accounting.notes.edit'])
        <form wire:submit="save" data-account-note-form class="space-y-5 rounded-lg border border-wp-border bg-white p-4 shadow-sm sm:p-6 dark:border-slate-700 dark:bg-slate-900">
            @if ($editingId)
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-wp-primary/40 bg-wp-primary-soft px-4 py-3">
                    <p class="text-sm font-black text-wp-navy">تعديل إشعار سابق؛ يُعكس أثره القديم على الرصيد ثم يُطبّق الجديد.</p>
                    <button type="button" wire:click="cancelEdit" class="rounded-lg border border-wp-primary/40 bg-white px-3 py-2 text-xs font-black text-wp-primary">إلغاء التعديل</button>
                </div>
            @endif

            <fieldset class="grid gap-3 sm:grid-cols-2" @disabled($editingId)>
                <legend class="mb-2 text-sm font-black text-slate-800 dark:text-slate-100">نوع الإشعار</legend>
                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-4 has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50 dark:border-slate-700">
                    <input type="radio" wire:model.live="type" value="credit" class="mt-1 size-4 text-emerald-600">
                    <span><strong class="block text-slate-900 dark:text-white">إشعار دائن / Credit note</strong><span class="mt-1 block text-sm leading-6 text-slate-600 dark:text-slate-300">يُقيَّد في جانب الدائن: يُنقص ما على الزبون (خصم لاحق، تعويض)، ويزيد ما علينا للمورد.</span></span>
                </label>
                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-4 has-[:checked]:border-rose-500 has-[:checked]:bg-rose-50 dark:border-slate-700">
                    <input type="radio" wire:model.live="type" value="debit" class="mt-1 size-4 text-rose-600">
                    <span><strong class="block text-slate-900 dark:text-white">إشعار مدين / Debit note</strong><span class="mt-1 block text-sm leading-6 text-slate-600 dark:text-slate-300">يُقيَّد في جانب المدين: يزيد ما على الزبون (رسوم، فرق سعر)، ويُنقص ما علينا للمورد (خصم من المورد).</span></span>
                </label>
            </fieldset>

            <div class="grid gap-4 md:grid-cols-3">
                <div class="relative space-y-1 md:col-span-2">
                    <label for="account-note-party" class="text-sm font-bold text-slate-800 dark:text-slate-100">الزبون أو المورد</label>
                    <div class="flex gap-2">
                        <input id="account-note-party" wire:model.live.debounce.300ms="partySearch" @readonly($partyId) autocomplete="off" placeholder="ابحث بالاسم أو الهاتف أو الرمز" class="w-full rounded-xl border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                        @if ($partyId)
                            <button type="button" wire:click="clearParty" class="shrink-0 rounded-xl border border-slate-300 px-3 text-sm font-bold text-slate-700 hover:bg-slate-50">تغيير</button>
                        @endif
                    </div>
                    @if ($this->parties->isNotEmpty())
                        <ul role="listbox" class="absolute inset-x-0 top-full z-20 mt-1 max-h-64 overflow-auto rounded-xl border border-slate-200 bg-white shadow-lg dark:border-slate-700 dark:bg-slate-900">
                            @foreach ($this->parties as $party)
                                <li>
                                    <button type="button" role="option" wire:click="selectParty({{ $party->id }})" class="flex w-full items-center justify-between gap-3 px-3 py-2 text-right text-sm hover:bg-slate-50 dark:hover:bg-slate-800">
                                        <span><strong>{{ $party->name }}</strong> <span class="text-xs text-slate-500">{{ $party->type === 'supplier' ? 'مورد' : ($party->type === 'both' ? 'زبون ومورد' : 'زبون') }}</span></span>
                                        <span dir="ltr" class="font-mono text-xs text-slate-600">{{ number_format((float) $party->current_balance, 2) }}</span>
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @error('partyId') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                </div>
                <label class="space-y-1 text-sm font-bold text-slate-800 dark:text-slate-100">التاريخ
                    <input type="date" wire:model="noteDate" class="w-full rounded-xl border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                    @error('noteDate') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                </label>
                <label class="space-y-1 text-sm font-bold text-slate-800 dark:text-slate-100">المبلغ
                    <input type="number" step="0.01" min="0.01" inputmode="decimal" dir="ltr" wire:model.live.debounce.300ms="amount" class="w-full rounded-xl border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                    @error('amount') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                </label>
                <label class="space-y-1 text-sm font-bold text-slate-800 md:col-span-2 dark:text-slate-100">البيان / السبب
                    <input wire:model="notes" maxlength="1000" placeholder="مثال: خصم كمية على فواتير الشهر" class="w-full rounded-xl border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                    @error('notes') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                </label>
            </div>

            @if ($selectedParty)
                <div data-account-note-preview class="grid gap-3 rounded-xl bg-slate-50 p-4 text-sm sm:grid-cols-3 dark:bg-slate-800">
                    <div><span class="block text-xs font-bold text-slate-600 dark:text-slate-300">الرصيد الحالي</span><span dir="ltr" class="font-mono text-lg font-black">{{ number_format((float) $selectedParty->current_balance, 2) }}</span></div>
                    @unless ($editingId)
                        <div><span class="block text-xs font-bold text-slate-600 dark:text-slate-300">أثر الإشعار</span><span dir="ltr" class="font-mono text-lg font-black {{ $balanceChange >= 0 ? 'text-rose-700' : 'text-emerald-700' }}">{{ $balanceChange >= 0 ? '+' : '' }}{{ number_format($balanceChange, 2) }}</span></div>
                        <div><span class="block text-xs font-bold text-slate-600 dark:text-slate-300">الرصيد بعد الحفظ</span><span dir="ltr" class="font-mono text-lg font-black">{{ number_format((float) $selectedParty->current_balance + $balanceChange, 2) }}</span></div>
                    @endunless
                </div>
            @endif

            <div class="flex justify-end">
                <flux:button type="submit" variant="primary">{{ $editingId ? 'حفظ التعديل' : 'حفظ '.AccountNote::TYPES[$type] }}</flux:button>
            </div>
        </form>
    @endcanany

    <section id="account-notes-list" class="scroll-mt-6 space-y-4 rounded-lg border border-wp-border bg-white p-4 shadow-sm sm:p-6 dark:border-slate-700 dark:bg-slate-900">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <h2 class="font-black text-slate-900 dark:text-white">سجل الإشعارات</h2>
            <div class="flex flex-wrap gap-2">
                <input wire:model.live.debounce.300ms="search" aria-label="بحث في الإشعارات" placeholder="رقم الإشعار أو اسم الطرف" class="rounded-xl border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                <select wire:model.live="typeFilter" aria-label="نوع الإشعار" class="rounded-xl border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                    <option value="">كل الأنواع</option>
                    @foreach (AccountNote::TYPES as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-right text-sm">
                <thead class="bg-slate-100 text-xs text-slate-700 dark:bg-slate-800 dark:text-slate-200">
                    <tr>
                        <th class="p-3">الرقم</th><th class="p-3">النوع</th><th class="p-3">التاريخ</th><th class="p-3">الطرف</th>
                        <th class="p-3">المبلغ</th><th class="p-3">البيان</th><th class="p-3">أضافه</th><th class="p-3"><span class="sr-only">إجراءات</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    @forelse ($this->items as $note)
                        <tr wire:key="account-note-{{ $note->id }}" data-account-note-row>
                            <td class="p-3 font-mono" dir="ltr">{{ $note->note_number }}</td>
                            <td class="p-3"><span @class(['rounded-full px-2 py-1 text-xs font-black', 'bg-emerald-50 text-emerald-800' => $note->type === 'credit', 'bg-rose-50 text-rose-800' => $note->type === 'debit'])>{{ $note->label() }}</span></td>
                            <td class="p-3 font-mono" dir="ltr">{{ $note->note_date->format('Y-m-d') }}</td>
                            <td class="p-3 font-bold">{{ $note->party?->name ?? '—' }}</td>
                            <td class="p-3 font-mono font-black" dir="ltr">{{ number_format((float) $note->amount, 2) }}</td>
                            <td class="p-3 text-slate-600 dark:text-slate-300">{{ $note->notes }}</td>
                            <td class="p-3 text-slate-600 dark:text-slate-300">{{ $note->creator?->name }}</td>
                            <td class="p-3">
                                <div class="flex justify-end gap-1">
                                    <a href="{{ route('tenant.account-notes.pdf', ['noteId' => $note->id, 'inline' => 1]) }}" target="_blank" rel="noopener" class="rounded-lg border border-slate-300 px-2 py-1 text-xs font-bold text-slate-700 hover:bg-slate-50">طباعة</a>
                                    @can('accounting.notes.edit')
                                        <button type="button" wire:click="edit({{ $note->id }})" class="rounded-lg border border-slate-300 px-2 py-1 text-xs font-bold text-slate-700 hover:bg-slate-50">تعديل</button>
                                    @endcan
                                    @can('accounting.notes.delete')
                                        <button type="button" wire:click="confirmDelete({{ $note->id }})" class="rounded-lg border border-rose-300 px-2 py-1 text-xs font-bold text-rose-700 hover:bg-rose-50">حذف</button>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="p-6 text-center text-slate-500">لا توجد إشعارات بعد.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $this->items->links() }}
    </section>

    @if ($deleteId)
        <div class="app-modal-overlay fixed inset-0 z-[120] flex items-center justify-center bg-black/50 p-4" x-data x-on:keydown.escape.window="$wire.set('deleteId', null)" wire:click.self="$set('deleteId', null)">
            <div role="alertdialog" aria-modal="true" aria-labelledby="account-note-delete-title" class="w-full max-w-md rounded-2xl bg-white p-6 text-slate-900 shadow-2xl">
                <h2 id="account-note-delete-title" class="text-lg font-black">حذف الإشعار؟</h2>
                <p class="mt-2 text-sm leading-6 text-slate-600">يُحذف الإشعار ويعود رصيد الزبون أو المورد كما كان قبله.</p>
                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="$set('deleteId', null)" class="rounded-xl border border-slate-300 px-4 py-2 text-sm font-bold">إلغاء</button>
                    <button type="button" wire:click="delete" class="rounded-xl bg-rose-600 px-4 py-2 text-sm font-black text-white hover:bg-rose-700">حذف</button>
                </div>
            </div>
        </div>
    @endif
</flux:main>
