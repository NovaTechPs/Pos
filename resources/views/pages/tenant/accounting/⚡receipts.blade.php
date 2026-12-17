<?php

use App\Models\Party;

use App\Models\Payment;
use App\Models\Order;

use Illuminate\Support\Facades\Auth;

use Illuminate\Support\Facades\DB;

use Livewire\Attributes\Computed;

use Livewire\Attributes\Layout;

use Livewire\Component;

use Livewire\WithPagination;

new class extends Component {

    use WithPagination;
    use \App\Traits\FiltersVouchers;
    use \App\Concerns\NavigatesVoucherArchive;

    protected function voucherArchiveType(): string
    {
        return 'receipt';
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
    public ?int $orderId = null;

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
        } elseif (request()->integer('order_id') > 0) {
            $order = Order::query()->where('tenant_id', $this->getTenantId())->findOrFail(request()->integer('order_id'));
            abort_unless($order->customer_id, 404);
            $this->resetForm();
            $this->orderId = $order->id;
            $this->partyId = $order->customer_id;
            $this->paymentDate = ($order->invoice_date ?? $order->created_at)->format('Y-m-d');
            $this->amount = (string) request()->input('amount', max(0, (float) $order->total - (float) $order->paid_amount));
            $this->notes = (string) request()->input('notes', 'سند قبض لفاتورة '.$order->invoice_number);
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

        $paginator = Payment::query()->visibleTo(auth()->user())

            /*
             * سندات القبض القادمة من مبيعات الجملة لها order_id،
             * لذلك لا نستبعدها هنا. نعرض السند المستقل وسند الفاتورة معًا.
             */
            ->with(['party', 'order:id,type,customer_id'])

            ->where('tenant_id', $tenantId)

            ->where('type', 'receipt')
            ->where(function ($query): void {
                $query->whereNull('order_id')
                    ->orWhereHas('order', fn ($orderQuery) => $orderQuery->where('type', '!=', 'pos')->orWhereNotNull('customer_id'));
            })
            ->tap(fn ($query) => $this->applyVoucherFilters($query))

            ->when(trim($this->tableSearch) !== '', function ($query) {

                $search = trim($this->tableSearch);

                $query->where(function ($q) use ($search) {

                    $q->where(

                        'voucher_number',

                        'like',

                        "%{$search}%"

                    )->orWhereHas('party', function ($partyQuery) use ($search) {

                        $partyQuery

                            ->where('name', 'like', "%{$search}%")

                            ->orWhere('phone', 'like', "%{$search}%")

                            ->orWhere('tax_number', 'like', "%{$search}%");

                    })->orWhere('notes', 'like', "%{$search}%");

                });

            })

            ->latest('payment_date')

            ->latest('id')

            ->paginate(15);

        /*
         * نضيف رقم الفاتورة المرتبطة بالسند بدون الاعتماد على
         * علاقة order داخل موديل Payment.
         */
        $orderIds = $paginator->getCollection()
            ->pluck('order_id')
            ->filter()
            ->unique()
            ->values();

        $invoiceNumbers = $orderIds->isEmpty()
            ? collect()
            : Order::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $orderIds)
                ->pluck('invoice_number', 'id');

        $paginator->getCollection()->transform(function ($item) use ($invoiceNumbers) {
            $item->linked_invoice_number = $item->order_id
                ? ($invoiceNumbers->get($item->order_id) ?? ('#' . $item->order_id))
                : null;

            return $item;
        });

        return $paginator;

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

            ->where('type', 'receipt')
            ->where(function ($query): void {
                $query->whereNull('order_id')
                    ->orWhereHas('order', fn ($orderQuery) => $orderQuery->where('type', '!=', 'pos')->orWhereNotNull('customer_id'));
            })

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

            ->where('type', 'receipt')
            ->where(function ($query): void {
                $query->whereNull('order_id')
                    ->orWhereHas('order', fn ($orderQuery) => $orderQuery->where('type', '!=', 'pos')->orWhereNotNull('customer_id'));
            })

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
            && Payment::query()->where('tenant_id', $tenantId)->find($this->paymentId)?->accountPartyId() === $partyId;
    }

    public function updatedTableSearch(): void

    {

        $this->resetPage();

    }

    public function updatedPartySearch(): void

    {

        // Livewire updates computed partyResults.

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

        return true;
    }

    private function canDeleteVoucher(?int $id): bool
    {
        if (!$id) {
            return true;
        }

        if (!$this->canChangeVoucher($id) || $this->refuseVoucherOutOfScope($id)) {
            return false;
        }

        $payment = Payment::query()->visibleTo(auth()->user())->with('order')->where('tenant_id', $this->getTenantId())->findOrFail($id);
        if ($payment->order?->type === 'pos' && !$payment->order?->customer_id) {
            $this->dispatch('toast', type: 'error', message: 'عدّل أو احذف حركة هذه الفاتورة من الفاتورة نفسها.');

            return false;
        }

        return true;
    }

    private function syncLinkedOrderPaymentStatus(int $tenantId, ?int $orderId): void
    {
        if (!$orderId) {
            return;
        }

        $order = Order::query()
            ->where('tenant_id', $tenantId)
            ->withTrashed()
            ->lockForUpdate()
            ->find($orderId);

        if (!$order || $order->trashed()) {
            return;
        }

        abort_unless($order->type !== 'return', 404);

        $receiptTotal = (float) Payment::query()
            ->where('tenant_id', $tenantId)
            ->where('order_id', $order->id)
            ->where('type', 'receipt')
            ->sum('amount');
        $paidAmount = min(max(0, (float) $order->total), $receiptTotal + (float) $order->delivery_fee);

        $order->update([
            'paid_amount' => $paidAmount,
            'payment_status' => $paidAmount >= (float) $order->total
                ? 'paid'
                : ($paidAmount > 0 ? 'partial' : 'unpaid'),
        ]);
    }

    public function edit(int $id): void

    {
        if (!$this->canChangeVoucher($id)) {
            return;
        }


        $tenantId = $this->getTenantId();

        $receipt = Payment::query()->visibleTo(auth()->user())

            ->where('tenant_id', $tenantId)

            ->where('type', 'receipt')

            ->findOrFail($id);

        $this->paymentId = $receipt->id;

        $this->partyId = $receipt->accountPartyId();

        $this->voucherNumber = $receipt->voucher_number;

        $this->paymentDate =

            optional($receipt->payment_date)->format('Y-m-d')

            ?? now()->format('Y-m-d');

        $this->paymentMethod = $receipt->payment_method ?? 'cash';

        $this->amount = (string) $receipt->amount;

        $this->notes = $receipt->notes ?? '';

        $this->partySearch = '';

        $this->voucherLocked = true;
        $this->showForm = true;

    }

    public function clearParty(): void

    {

        $this->partyId = null;

        $this->partySearch = '';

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

    public function saveReceipt(): void

    {
        if ($this->refuseLockedVoucher()) {
            return;
        }

        if (!$this->canChangeVoucher($this->paymentId)) {
            return;
        }

        $this->authorize($this->paymentId ? 'accounting.receipt.edit' : 'accounting.receipt.create');

        $tenantId = $this->getTenantId();

        if (!$tenantId) {

            $this->dispatch(

                'toast',

                type: 'error',

                message: 'لا يوجد مستأجر نشط.'

            );

            return;

        }

        $validated = $this->validate([

            'partyId' => ['required', 'integer'],

            'voucherNumber' => ['required', 'string', 'max:50'],

            'paymentDate' => ['required', 'date'],

            'paymentMethod' => ['required', 'in:cash,card,bank_transfer,cheque'],

            'amount' => ['required', 'numeric', 'gt:0'],

            'notes' => ['nullable', 'string', 'max:5000'],

        ]);

        DB::transaction(function () use ($tenantId, $validated) {

            $newParty = Party::query()

                ->where('tenant_id', $tenantId)

                ->when(
                    $this->keepsVoucherParty($tenantId, (int) $validated['partyId']),
                    fn ($query) => $query->withTrashed(),
                    fn ($query) => $query->where('is_active', true)->whereIn('type', ['customer', 'supplier', 'both']),
                )

                ->lockForUpdate()

                ->findOrFail($validated['partyId']);

            $newAmount = (float) $validated['amount'];

            /*

             * تعديل سند موجود

             */

            if ($this->paymentId) {

                $receipt = Payment::query()->visibleTo(auth()->user())

                    ->where('tenant_id', $tenantId)

                    ->where('type', 'receipt')

                    ->lockForUpdate()

                    ->findOrFail($this->paymentId);

                $oldPartyId = $receipt->accountPartyId();

                $oldAmount = (float) $receipt->amount;

                if ($receipt->order_id) {
                    $linkedOrder = Order::query()
                        ->where('tenant_id', $tenantId)
                        ->withTrashed()
                        ->lockForUpdate()
                        ->find($receipt->order_id);

                    $partyDoesNotMatchInvoice = $linkedOrder?->trashed()
                        ? false
                        : ($linkedOrder?->customer_id
                            ? (int) $linkedOrder->customer_id !== (int) $newParty->id
                            : ($linkedOrder?->type === 'pos'
                                ? ($oldPartyId !== null && (int) $oldPartyId !== (int) $newParty->id)
                                : $linkedOrder !== null));

                    if ($linkedOrder?->type === 'return' || $partyDoesNotMatchInvoice) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'partyId' => 'لا يمكن تغيير الزبون في سند قبض مرتبط بفاتورة.',
                        ]);
                    }
                }

                /*

                 * نفس الزبون

                 */

                if ($oldPartyId === $newParty->id) {

                    app(\App\Services\PartyBalance::class)->applySale($newParty, $oldAmount - $newAmount);

                /*

                 * تغيير الزبون

                 */

                } elseif ($oldPartyId !== null) {

                    $oldParty = Party::query()

                        ->withTrashed()

                        ->where('tenant_id', $tenantId)

                        ->lockForUpdate()

                        ->findOrFail($oldPartyId);

                    /*

                     * إعادة تأثير السند القديم للزبون القديم

                     */

                    app(\App\Services\PartyBalance::class)->applySale($oldParty, $oldAmount);

                    /*

                     * تطبيق السند الجديد على الزبون الجديد

                     */

                    app(\App\Services\PartyBalance::class)->applySale($newParty, -($newAmount));

                }

                if ($oldPartyId === null) {
                    app(\App\Services\PartyBalance::class)->applySale($newParty, -($newAmount));
                }

                $receipt->update([

                    'party_id' => $newParty->id,

                    'voucher_number' => $receipt->voucher_number,

                    'payment_date' => $validated['paymentDate'],

                    'payment_method' => $validated['paymentMethod'],

                    'amount' => $newAmount,

                    'notes' => $validated['notes'] ?? null,

                ]);

                $this->syncLinkedOrderPaymentStatus($tenantId, $receipt->order_id);

            /*

             * إنشاء سند جديد

             */

            } else {

                $receipt = Payment::create([

                    'tenant_id' => $tenantId,

                    'party_id' => $newParty->id,

                    'order_id' => $this->orderId,

                    'branch_id' => $this->orderId ? Order::query()->where('tenant_id', $tenantId)->whereKey($this->orderId)->value('branch_id') : null,

                    'created_by' => Auth::id(),

                    'type' => 'receipt',

                    'voucher_number' => $this->voucherNumber = $this->freeVoucherNumber($validated['voucherNumber']),

                    'payment_date' => $validated['paymentDate'],

                    'payment_method' => $validated['paymentMethod'],

                    'amount' => $newAmount,

                    'notes' => $validated['notes'] ?? null,

                ]);

                if ($this->orderId) {
                    $order = Order::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($this->orderId);
                    if ($order->type === 'return' || (int) $order->customer_id !== (int) $newParty->id) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'partyId' => 'اختر الزبون المسجل على الفاتورة المرتبطة بسند القبض.',
                        ]);
                    }
                    $paidAmount = min((float) $order->total, (float) Payment::query()->where('tenant_id', $tenantId)->where('order_id', $order->id)->where('type', 'receipt')->sum('amount') + (float) $order->delivery_fee);
                    $order->update(['paid_amount' => $paidAmount, 'payment_status' => $paidAmount >= (float) $order->total ? 'paid' : ($paidAmount > 0 ? 'partial' : 'unpaid')]);
                }

                /*

                 * سند القبض يقلل رصيد الزبون

                 */

                app(\App\Services\PartyBalance::class)->applySale($newParty, -($newAmount));

            }

            app(\App\Services\DeviceRecords::class)->queueVoucher($receipt->refresh(), $this->deviceBranchId());

        });
        $message = $this->paymentId

            ? 'تم تحديث سند القبض بنجاح.'

            : 'تم إنشاء سند القبض بنجاح.';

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
        if (!$this->canDeleteVoucher($id)) {
            return;
        }


        $tenantId = $this->getTenantId();

        Payment::query()->visibleTo(auth()->user())

            ->where('tenant_id', $tenantId)

            ->where('type', 'receipt')

            ->findOrFail($id);

        $this->deleteId = $id;

        $this->showDeleteModal = true;

    }

    public function delete(): void

    {
        if (!$this->canDeleteVoucher($this->deleteId)) {
            return;
        }

        $this->authorize('accounting.receipt.delete');

        $tenantId = $this->getTenantId();

        if (!$this->deleteId || !$tenantId) {

            return;

        }

        DB::transaction(function () use ($tenantId) {

            $receipt = Payment::query()->visibleTo(auth()->user())

                ->where('tenant_id', $tenantId)

                ->where('type', 'receipt')

                ->lockForUpdate()

                ->findOrFail($this->deleteId);

            // A receipt of no account at all (an old cash sale) has no balance to give back.
            if ($accountPartyId = $receipt->accountPartyId()) {
                $party = Party::query()
                    ->withTrashed()
                    ->where('tenant_id', $tenantId)
                    ->lockForUpdate()
                    ->findOrFail($accountPartyId);

                /*
                 * إعادة قيمة سند القبض إلى رصيد الزبون
                 */
                app(\App\Services\PartyBalance::class)->applySale($party, (float) $receipt->amount);
            }

            app(\App\Services\DeviceRecords::class)->forgetVoucher($receipt);
            $receipt->delete();

            $this->syncLinkedOrderPaymentStatus($tenantId, $receipt->order_id);

        });

        $this->showDeleteModal = false;

        if ($this->paymentId === $this->deleteId) {
            $this->openCreate();
        }

        $this->deleteId = null;

        $this->dispatch(

            'toast',

            type: 'success',

            message: 'تم حذف سند القبض وتحديث الرصيد.'

        );

        $this->resetPage();

    }

    public function print(int $id): void

    {
        $this->authorize('accounting.receipt.view');

        $tenantId = $this->getTenantId();

        $this->printVoucher = Payment::query()->visibleTo(auth()->user())

            ->with(['party', 'creator'])

            ->where('tenant_id', $tenantId)

            ->where('type', 'receipt')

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

        $receipt = Payment::query()->visibleTo(auth()->user())

            ->with('party')

            ->where('tenant_id', $tenantId)

            ->where('type', 'receipt')

            ->findOrFail($id);

        /*

         * تنظيف رقم الهاتف من أي أحرف أو رموز

         */

        $phone = preg_replace(

            '/\D+/',

            '',

            (string) $receipt->party?->phone

        );

        if (!$phone) {

            $this->dispatch(

                'toast',

                type: 'error',

                message: 'لا يوجد رقم هاتف لهذا الزبون.'

            );

            return;

        }

        $message = implode("\n", [

            'سند قبض',

            'رقم السند: ' . $receipt->voucher_number,

            'الزبون: ' . ($receipt->party?->name ?? '-'),

            'المبلغ: ' . number_format((float) $receipt->amount, 2),

            'التاريخ: ' . (

                optional($receipt->payment_date)->format('Y-m-d')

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
            return app(\App\Services\DeviceRecords::class)->nextVoucherNumber((int) $tenantId, 'receipt');
        }

        $lastId = Payment::query()

            ->where('tenant_id', $tenantId)

            ->where('type', 'receipt')

            ->max('id');

        return 'REC-' . str_pad(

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

            'tableSearch',

            'amount',

            'notes',

            'voucherNumber',

            'paymentId',

            'partyId',
            'orderId',

        ]);

        $this->paymentDate = now()->format('Y-m-d');

        $this->paymentMethod = 'cash';

        $this->showForm = false;

    }

    public function render()

    {

        return $this->view([

            'receipts' => $this->items,

        ])->layout('layouts::tenant');

    }

};

?>

<flux:main class="space-y-6">

    <div>

        {{-- The page is the voucher itself; the list of saved vouchers shows only from «استعلام». --}}
        @unless ($showForm)
        <div class="mx-auto w-full max-w-[1600px] p-4 sm:p-6 lg:p-8">

            @include(

                'pages.tenant.accounting.partials.voucher-table',

                [

                    'mode' => 'receipt',

                    'title' => 'سندات القبض',

                    'subtitle' => 'إدارة المقبوضات من الزباين وتحديث أرصدتهم.',

                    'items' => $receipts,

                    'todayTotal' => $this->todayTotal,

                    'voucherCount' => $this->voucherCount,

                    'createLabel' => 'سند قبض',

                ]

            )

        </div>
        @endunless

        @include(

            'pages.tenant.accounting.partials.voucher-form',

            [

                'mode' => 'receipt',

                'showForm' => $showForm,

                'selectedParty' => $this->selectedParty,

                'partyResults' => $this->partyResults,

                'partyLabel' => 'الزبون / المورد',

                'saveMethod' => 'saveReceipt',

                'paymentId' => $paymentId,

                'amount' => $amount,

            ]

        )

        @if ($showDeleteModal)

            <div class="app-modal-overlay fixed inset-0 z-[100] flex items-center justify-center bg-wp-navy/55 p-4">

                <div role="dialog" aria-modal="true" class="w-full max-w-md rounded-lg border border-wp-border bg-white p-5 shadow-2xl">

                    <h3 class="text-base font-bold text-wp-text">

                        حذف سند القبض

                    </h3>

                    <p class="mt-2 text-sm leading-6 text-wp-text-muted">

                        هل أنت متأكد من حذف هذا السند؟

                        سيتم إعادة قيمة السند إلى رصيد الزبون.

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

        @if ($showPrintModal && $printVoucher)

            @include(

                'pages.tenant.accounting.partials.voucher-print',

                [

                    'mode' => 'receipt',

                    'voucher' => $printVoucher,

                ]

            )

        @endif

    </div>

</flux:main>
