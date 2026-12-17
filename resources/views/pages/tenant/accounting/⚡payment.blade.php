<?php

use App\Models\Party;
use App\Models\Payment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;
    use \App\Traits\FiltersVouchers;
    use \App\Concerns\NavigatesVoucherArchive;

    protected function voucherArchiveType(): string
    {
        return 'payment';
    }

    /** Payment vouchers are hidden on Android devices; this also covers every action sent from the page. */
    public function boot(): void
    {
        abort_unless(app(\App\Services\PaymentVoucherAccess::class)->available(), 403);
    }

    public string $partySearch = '';
    public string $tableSearch = '';
    public string $paymentDate = '';
    public string $paymentMethod = 'cash';
    public string $amount = '';
    public string $notes = '';
    public string $voucherNumber = '';

    public ?int $paymentId = null;
    public ?int $partyId = null;
    public ?int $purchaseId = null;

    /** «مصروف»: the voucher pays no account (advertising, rent…) and shows in the operating expenses. */
    public bool $isExpense = false;
    public string $expenseCategory = '';

    public bool $showForm = false;
    public bool $showDeleteModal = false;
    public bool $showPrintModal = false;

    public ?int $deleteId = null;
    public ?Payment $printVoucher = null;

    public function mount(): void
    {
        $this->paymentDate = now()->format('Y-m-d');

        $voucherId = request()->integer('voucher');
        if ($voucherId > 0) {
            $this->edit($voucherId);
        } elseif (request()->integer('purchase_id') > 0) {
            $purchase = \App\Models\Purchase::query()->where('tenant_id', $this->getTenantId())->findOrFail(request()->integer('purchase_id'));
            abort_unless($purchase->supplier_id, 404);
            $this->resetForm();
            $this->purchaseId = $purchase->id;
            $this->partyId = $purchase->supplier_id;
            $this->paymentDate = ($purchase->invoice_date ?? $purchase->created_at)->format('Y-m-d');
            $this->amount = (string) request()->input('amount', max(0, (float) $purchase->total - (float) $purchase->paid_amount));
            $this->notes = (string) request()->input('notes', 'سند دفع لفاتورة '.$purchase->reference_number);
            $this->voucherNumber = $this->generateVoucherNumber();
            $this->showForm = true;
        } else {
            // The page opens on a new voucher; «استعلام» finds the old ones.
            $this->openCreate();
        }
    }

    protected function getTenantId(): ?int
    {
        $user = Auth::user();

        return session('active_tenant_id')
            ?: $user?->tenant_id
            ?: $user?->tenants?->first()?->id;
    }

    #[Computed]
    public function items()
    {
        $tenantId = $this->getTenantId();

        if (!$tenantId) {
            return Payment::query()
                ->whereRaw('1 = 0')
                ->paginate(15);
        }

        return Payment::query()->visibleTo(auth()->user())
            ->with(['party'])
            ->where('tenant_id', $tenantId)
            ->where('type', 'payment')
            ->tap(fn ($query) => $this->applyVoucherFilters($query))
            ->when(trim($this->tableSearch) !== '', function ($query) {
                $search = trim($this->tableSearch);

                $query->where(function ($q) use ($search) {
                    $q->where(
                        'voucher_number',
                        'like',
                        "%{$search}%"
                    )->orWhere('expense_category', 'like', "%{$search}%")
                    ->orWhereHas('party', function ($partyQuery) use ($search) {
                        $partyQuery
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%")
                            ->orWhere('tax_number', 'like', "%{$search}%");
                    });
                });
            })
            ->latest('payment_date')
            ->latest('id')
            ->paginate(15);
    }

    #[Computed]
    public function voucherCount(): int
    {
        $tenantId = $this->getTenantId();

        if (!$tenantId) {
            return 0;
        }

        return Payment::query()->visibleTo(auth()->user())
            ->where('tenant_id', $tenantId)
            ->where('type', 'payment')
            ->count();
    }

    #[Computed]
    public function todayTotal(): float
    {
        $tenantId = $this->getTenantId();

        if (!$tenantId) {
            return 0;
        }

        return (float) Payment::query()->visibleTo(auth()->user())
            ->where('tenant_id', $tenantId)
            ->where('type', 'payment')
            ->whereDate('payment_date', today())
            ->sum('amount');
    }

    #[Computed]
    public function partyResults()
    {
        $tenantId = $this->getTenantId();

        if (!$tenantId || !$this->showForm || $this->selectedParty) {
            return collect();
        }

        return Party::query()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereIn('type', ['customer', 'supplier', 'both'])
            ->when(trim($this->partySearch) !== '', function ($query) {
                $search = trim($this->partySearch);

                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('tax_number', 'like', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->limit(30)
            ->get();
    }

    #[Computed]
    public function selectedParty(): ?Party
    {
        if (!$this->partyId) {
            return null;
        }

        return Party::query()
            ->withTrashed()
            ->where('tenant_id', $this->getTenantId())
            ->find($this->partyId);
    }

    /**
     * Whether the voucher being edited keeps the account it was saved with,
     * which may since have been deleted or deactivated.
     */
    private function keepsVoucherParty(int $tenantId, int $partyId): bool
    {
        return $this->paymentId !== null
            && (int) Payment::query()->where('tenant_id', $tenantId)->whereKey($this->paymentId)->value('party_id') === $partyId;
    }

    public function updatedTableSearch(): void
    {
        $this->resetPage();
    }

    public function updatedPartySearch(): void
    {
        // Livewire updates the computed partyResults automatically.
    }

    public function openCreate(): void
    {
        $this->resetForm();
        $this->voucherNumber = $this->generateVoucherNumber();
        $this->voucherLocked = false;
        $this->showForm = true;
    }

    private function canChangeVoucher(?int $id): bool
    {
        if (!$id) {
            return true;
        }
        $payment = Payment::query()->visibleTo(auth()->user())->where('tenant_id', $this->getTenantId())->findOrFail($id);
        if ($payment->purchase_return_id || ($payment->order_id && $payment->order?->type === 'return')) {
            $this->dispatch('toast', type: 'error', message: 'عدّل أو احذف الدفعة من فاتورة المردود المرتبطة بها.');

            return false;
        }
        if ($payment->employee_payment_id || \App\Models\CasualJob::query()->where('payment_id', $payment->id)->exists()) {
            $this->dispatch('toast', type: 'error', message: 'دفعات الرواتب والسلف وأجور الأعمال المؤقتة تُدار من شاشة الرواتب ولا تُعدَّل من السندات.');

            return false;
        }

        return true;
    }

    public function edit(int $id): void
    {
        if (!$this->canChangeVoucher($id)) {
            return;
        }

        $tenantId = $this->getTenantId();

        $payment = Payment::query()->visibleTo(auth()->user())
            ->where('tenant_id', $tenantId)
            ->where('type', 'payment')
            ->findOrFail($id);

        $this->paymentId = $payment->id;
        $this->partyId = $payment->party_id;
        $this->isExpense = $payment->isExpense();
        $this->expenseCategory = (string) ($payment->expense_category ?? '');
        $this->voucherNumber = $payment->voucher_number;
        $this->paymentDate =
            optional($payment->payment_date)->format('Y-m-d')
            ?? now()->format('Y-m-d');
        $this->paymentMethod = $payment->payment_method ?? 'cash';
        $this->amount = (string) $payment->amount;
        $this->notes = $payment->notes ?? '';
        $this->partySearch = '';
        $this->voucherLocked = true;
        $this->showForm = true;
    }

    public function clearParty(): void
    {
        $this->partyId = null;
        $this->partySearch = '';
    }

    /** Switches the voucher between paying an account and recording an expense. */
    public function setExpenseMode(bool $isExpense): void
    {
        if ($this->purchaseId) {
            return; // A payment for a purchase invoice always goes to its supplier.
        }
        $this->isExpense = $isExpense;
        $this->resetValidation(['partyId', 'expenseCategory']);
        if ($isExpense) {
            $this->clearParty();
        } else {
            $this->expenseCategory = '';
        }
    }

    public function selectParty(int $partyId): void
    {
        $tenantId = $this->getTenantId();

        $party = Party::query()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereIn('type', ['customer', 'supplier', 'both'])
            ->findOrFail($partyId);

        $this->partyId = $party->id;
        $this->refreshPartyFromCentral($party->id);
        $this->partySearch = '';
    }

    public function savePayment(): void
    {
        if ($this->refuseLockedVoucher()) {
            return;
        }

        if (!$this->canChangeVoucher($this->paymentId)) {
            return;
        }

        $this->authorize($this->paymentId ? 'accounting.voucher.edit' : 'accounting.voucher.create');
        $tenantId = $this->getTenantId();

        if (!$tenantId) {
            $this->dispatch(
                'toast',
                type: 'error',
                message: 'لا يوجد مستأجر نشط.'
            );

            return;
        }

        $isExpense = $this->isExpense && ! $this->purchaseId;
        $validated = $this->validate([
            'partyId' => $isExpense ? ['nullable'] : ['required', 'integer'],
            'expenseCategory' => $isExpense ? ['required', 'string', \Illuminate\Validation\Rule::in(Payment::EXPENSE_CATEGORIES)] : ['nullable'],
            'voucherNumber' => ['required', 'string', 'max:50'],
            'paymentDate' => ['required', 'date'],
            'paymentMethod' => ['required', 'in:cash,card,bank_transfer,cheque'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ], attributes: ['partyId' => 'المورد / الجهة', 'expenseCategory' => 'نوع المصروف']);

        DB::transaction(function () use ($tenantId, $validated, $isExpense) {
            $balances = app(\App\Services\PartyBalance::class);
            $newParty = $isExpense ? null : Party::query()
                ->where('tenant_id', $tenantId)
                ->when(
                    $this->keepsVoucherParty($tenantId, (int) $validated['partyId']),
                    fn ($query) => $query->withTrashed(),
                    fn ($query) => $query->where('is_active', true)->whereIn('type', ['customer', 'supplier', 'both']),
                )
                ->lockForUpdate()
                ->findOrFail($validated['partyId']);

            $newAmount = (float) $validated['amount'];
            $account = [
                'party_id' => $newParty?->id,
                // An expense belongs to the branch it was paid for, so branch reports include it.
                'expense_category' => $isExpense ? $validated['expenseCategory'] : null,
            ];

            // تعديل سند صرف موجود
            if ($this->paymentId) {
                $payment = Payment::query()->visibleTo(auth()->user())
                    ->where('tenant_id', $tenantId)
                    ->where('type', 'payment')
                    ->lockForUpdate()
                    ->findOrFail($this->paymentId);

                $oldPartyId = $payment->party_id;
                $oldAmount = (float) $payment->amount;

                if ($newParty && $oldPartyId === $newParty->id) {
                    // نفس المورد: فرق المبلغ فقط
                    $balances->applyPurchase($newParty, $oldAmount - $newAmount);
                } else {
                    // إعادة تأثير السند القديم لمورده (إن وُجد) ثم تطبيقه على المورد الجديد (إن وُجد)
                    if ($oldPartyId) {
                        $balances->applyPurchase(Party::query()->withTrashed()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($oldPartyId), $oldAmount);
                    }
                    if ($newParty) {
                        $balances->applyPurchase($newParty, -($newAmount));
                    }
                }

                $payment->update($account + [
                    'branch_id' => $payment->branch_id ?? ($isExpense ? auth()->user()?->activeBranchId() : null),
                    'voucher_number' => $payment->voucher_number,
                    'payment_date' => $validated['paymentDate'],
                    'payment_method' => $validated['paymentMethod'],
                    'amount' => $newAmount,
                    'notes' => $validated['notes'] ?? null,
                ]);
            // إنشاء سند صرف جديد
            } else {
                $payment = Payment::create($account + [
                    'tenant_id' => $tenantId,
                    'purchase_id' => $this->purchaseId,
                    'branch_id' => $this->purchaseId
                        ? \App\Models\Purchase::query()->where('tenant_id', $tenantId)->whereKey($this->purchaseId)->value('branch_id')
                        : ($isExpense ? auth()->user()?->activeBranchId() : null),
                    'created_by' => Auth::id(),
                    'type' => 'payment',
                    'voucher_number' => $this->voucherNumber = $this->freeVoucherNumber($validated['voucherNumber']),
                    'payment_date' => $validated['paymentDate'],
                    'payment_method' => $validated['paymentMethod'],
                    'amount' => $newAmount,
                    'notes' => $validated['notes'] ?? null,
                ]);

                if ($this->purchaseId) {
                    $purchase = \App\Models\Purchase::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($this->purchaseId);
                    abort_unless((int) $purchase->supplier_id === (int) $newParty->id, 404);
                    $linkedPaid = (float) Payment::query()->where('tenant_id', $tenantId)->where('purchase_id', $purchase->id)->where('type', 'payment')->sum('amount');
                    $paidAmount = min((float) $purchase->total, max((float) $purchase->paid_amount + $newAmount, $linkedPaid));
                    $purchase->update(['paid_amount' => $paidAmount, 'payment_status' => $paidAmount >= (float) $purchase->total ? 'paid' : ($paidAmount > 0 ? 'partial' : 'unpaid')]);
                }

                // سند الصرف يقلل رصيد المورد؛ المصروف لا يمس أي رصيد
                if ($newParty) {
                    $balances->applyPurchase($newParty, -($newAmount));
                }
            }
            app(\App\Services\DeviceRecords::class)->queueVoucher($payment->refresh(), $this->deviceBranchId());
        });

        $message = match (true) {
            $isExpense && (bool) $this->paymentId => 'تم تحديث سند المصروف بنجاح.',
            $isExpense => 'تم تسجيل المصروف بنجاح.',
            (bool) $this->paymentId => 'تم تحديث سند الصرف بنجاح.',
            default => 'تم إنشاء سند الصرف بنجاح.',
        };

        $this->dispatch(
            'toast',
            type: 'success',
            message: $message
        );

        // Like a sales invoice: after saving, a new voucher is ready.
        $this->openCreate();
        $this->resetPage();
    }

    public function confirmDelete(int $id): void
    {
        if (!$this->canChangeVoucher($id) || $this->refuseVoucherOutOfScope($id)) {
            return;
        }

        $tenantId = $this->getTenantId();

        Payment::query()->visibleTo(auth()->user())
            ->where('tenant_id', $tenantId)
            ->where('type', 'payment')
            ->findOrFail($id);

        $this->deleteId = $id;
        $this->showDeleteModal = true;
    }

    public function delete(): void
    {
        if (!$this->canChangeVoucher($this->deleteId) || $this->refuseVoucherOutOfScope($this->deleteId)) {
            return;
        }

        $this->authorize('accounting.voucher.delete');
        $tenantId = $this->getTenantId();

        if (!$this->deleteId || !$tenantId) {
            return;
        }

        DB::transaction(function () use ($tenantId) {
            $payment = Payment::query()->visibleTo(auth()->user())
                ->where('tenant_id', $tenantId)
                ->where('type', 'payment')
                ->lockForUpdate()
                ->findOrFail($this->deleteId);

            // إعادة قيمة سند الصرف إلى رصيد المورد؛ سند المصروف بلا مورد فلا رصيد يتغير
            if ($payment->party_id) {
                $party = Party::query()
                    ->withTrashed()
                    ->where('tenant_id', $tenantId)
                    ->lockForUpdate()
                    ->findOrFail($payment->party_id);
                app(\App\Services\PartyBalance::class)->applyPurchase($party, (float) $payment->amount);
            }

            app(\App\Services\DeviceRecords::class)->forgetVoucher($payment);
            $payment->delete();
        });

        $this->showDeleteModal = false;
        if ($this->paymentId === $this->deleteId) {
            $this->openCreate();
        }
        $this->deleteId = null;

        $this->dispatch(
            'toast',
            type: 'success',
            message: 'تم حذف سند الصرف وتحديث الرصيد.'
        );

        $this->resetPage();
    }

    public function print(int $id): void
    {
        $this->authorize('accounting.voucher.view');

        $tenantId = $this->getTenantId();

        $this->printVoucher = Payment::query()->visibleTo(auth()->user())
            ->with(['party', 'creator'])
            ->where('tenant_id', $tenantId)
            ->where('type', 'payment')
            ->findOrFail($id);

        $this->showPrintModal = true;
    }

    public function closePrint(): void
    {
        $this->showPrintModal = false;
        $this->printVoucher = null;
    }

    public function sendWhatsapp(int $id): void
    {
        $tenantId = $this->getTenantId();

        $payment = Payment::query()->visibleTo(auth()->user())
            ->with('party')
            ->where('tenant_id', $tenantId)
            ->where('type', 'payment')
            ->findOrFail($id);

        // تنظيف رقم الهاتف
        $phone = preg_replace(
            '/\D+/',
            '',
            (string) $payment->party?->phone
        );

        if (!$phone) {
            $this->dispatch(
                'toast',
                type: 'error',
                message: 'لا يوجد رقم هاتف لهذا المورد.'
            );

            return;
        }

        $message = implode("\n", [
            'سند صرف',
            'رقم السند: ' . $payment->voucher_number,
            'المورد: ' . ($payment->party?->name ?? '-'),
            'المبلغ: ' . number_format((float) $payment->amount, 2),
            'التاريخ: ' . (
                optional($payment->payment_date)->format('Y-m-d')
                ?? '-'
            ),
        ]);

        $url =
            'https://wa.me/'
            . $phone
            . '?text='
            . rawurlencode($message);

        $this->dispatch(
            'open-url',
            url: $url
        );
    }

    protected function generateVoucherNumber(): string
    {
        $tenantId = $this->getTenantId();
        if (app(\App\Services\DeviceRecords::class)->enabled()) {
            return app(\App\Services\DeviceRecords::class)->nextVoucherNumber((int) $tenantId, 'payment');
        }

        $lastId = Payment::query()
            ->where('tenant_id', $tenantId)
            ->where('type', 'payment')
            ->max('id');

        return 'PAY-' . str_pad(
            (string) (($lastId ?? 0) + 1),
            6,
            '0',
            STR_PAD_LEFT
        );
    }

    protected function resetForm(): void
    {
        $this->reset([
            'partySearch',
            'amount',
            'notes',
            'voucherNumber',
            'paymentId',
            'partyId',
            'purchaseId',
            'isExpense',
            'expenseCategory',
        ]);

        $this->paymentDate = now()->format('Y-m-d');
        $this->paymentMethod = 'cash';
        $this->showForm = false;
    }

    public function render()
    {
        return $this->view([
            'payments' => $this->items,
        ])->layout('layouts::tenant');
    }
};
?>

<flux:main class="space-y-6">
    <div>
        {{-- The page is the voucher itself; the list of saved vouchers shows only from «استعلام». --}}
        @unless ($showForm)
        <div class="mx-auto w-full max-w-[1600px] p-4 sm:p-6 lg:p-8">
            @include('pages.tenant.accounting.partials.voucher-table', [
                'mode' => 'payment',
                'title' => 'سندات الصرف',
                'subtitle' => 'إدارة دفعات الموردين وتحديث أرصدتهم.',
                'items' => $payments,
                'todayTotal' => $this->todayTotal,
                'voucherCount' => $this->voucherCount,
                'createLabel' => 'سند صرف',
            ])
        </div>
        @endunless

        @include('pages.tenant.accounting.partials.voucher-form', [
            'mode' => 'payment',
            'showForm' => $showForm,
            'selectedParty' => $this->selectedParty,
            'partyResults' => $this->partyResults,
            'partyLabel' => 'الزبون / المورد',
            'saveMethod' => 'savePayment',
            'paymentId' => $paymentId,
            'amount' => $amount,
        ])

        @if($showDeleteModal)
            <div class="app-modal-overlay fixed inset-0 z-[100] flex items-center justify-center bg-wp-navy/55 p-4">
                <div role="dialog" aria-modal="true" class="w-full max-w-md rounded-lg border border-wp-border bg-white p-5 shadow-2xl">
                    <h3 class="text-base font-bold text-wp-text">
                        حذف سند الصرف
                    </h3>

                    <p class="mt-2 text-sm leading-6 text-wp-text-muted">
                        هل أنت متأكد من حذف هذا السند؟
                        سيتم إعادة قيمة السند إلى رصيد المورد.
                    </p>

                    <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <button
                            type="button"
                            wire:click="$set('showDeleteModal', false)"
                            class="wp-btn wp-btn-secondary"
                        >
                            إلغاء
                        </button>

                        <button
                            type="button"
                            wire:click="delete"
                            wire:loading.attr="disabled"
                            class="wp-btn wp-btn-danger"
                        >
                            حذف السند
                        </button>
                    </div>
                </div>
            </div>
        @endif

        @if($showPrintModal && $printVoucher)
            @include('pages.tenant.accounting.partials.voucher-print', [
                'mode' => 'payment',
                'voucher' => $printVoucher,
            ])
        @endif
    </div>
</flux:main>
