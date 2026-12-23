<?php

use App\Services\DeletedInvoiceBin;
use App\Services\SalesReturnDeletion;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component
{
    #[Url(as: 'kind')]
    public string $kind = '';

    public string $search = '';

    public ?string $dateFrom = null;

    public ?string $dateTo = null;

    public ?string $errorMessage = null;

    public ?string $successMessage = null;

    public function mount(): void
    {
        abort_if(app(DeletedInvoiceBin::class)->kindsFor(auth()->user()) === [], 403);
        if ($this->kind !== '' && ! array_key_exists($this->kind, DeletedInvoiceBin::KINDS)) {
            $this->kind = '';
        }
    }

    public function clearFilters(): void
    {
        $this->reset('kind', 'search', 'dateFrom', 'dateTo');
    }

    /**
     * Brings a deleted POS return (or any return no screen re-enters) back as it was, under its number and
     * date, with its stock, the customer's credit and its cash refund.
     */
    public function restoreReturn(int $id): void
    {
        $this->authorize(DeletedInvoiceBin::PERMISSIONS['pos_return']);
        $this->errorMessage = null;
        $this->successMessage = null;
        if (config('branch-sync.mode') === 'edge') {
            $this->errorMessage = 'استرجاع المحذوفات متاح من النظام المركزي فقط.';

            return;
        }
        $return = app(DeletedInvoiceBin::class)->trashedOrder(auth()->user(), $this->tenantId(), $id, 'pos_return');
        if (! $return) {
            $this->errorMessage = 'المرتجع المحذوف غير موجود أو ليس ضمن نطاقك.';

            return;
        }
        try {
            app(SalesReturnDeletion::class)->restore($return);
        } catch (\DomainException $exception) {
            $this->errorMessage = $exception->getMessage();

            return;
        }
        $this->successMessage = 'تم استرجاع المرتجع '.$return->invoice_number.' برقمه وتاريخه، وعاد أثره على المخزون والرصيد والصندوق.';
    }

    private function tenantId(): int
    {
        return (int) (session('active_tenant_id') ?? auth()->user()?->tenant_id ?? 0);
    }

    public function render(): mixed
    {
        $kinds = app(DeletedInvoiceBin::class)->kindsFor(auth()->user());

        return $this->view(['invoices' => app(DeletedInvoiceBin::class)->list(auth()->user(), $this->tenantId(),
            ['kind' => $this->kind, 'search' => $this->search, 'from' => $this->dateFrom, 'to' => $this->dateTo]), 'kinds' => $kinds])->layout('layouts::tenant');
    }
};
?>

<flux:main dir="rtl" class="space-y-4 bg-wp-bg">
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-wp-navy px-4 py-3 text-white shadow">
        <div class="flex items-center gap-3">
            <div class="flex size-10 items-center justify-center rounded-lg bg-white/10 text-xl">🗑️</div>
            <div>
                <h1 class="text-lg font-black leading-tight">سلة الفواتير المحذوفة</h1>
                <p class="mt-0.5 text-xs text-slate-300">«استرجاع» يعيد الفاتورة برقمها بعد حفظها، و«نسخ» ينشئ فاتورة جديدة منها. يمكنك تغيير التاريخ قبل الحفظ.</p>
            </div>
        </div>
        <span class="rounded-lg bg-white/10 px-3 py-1.5 text-xs font-black">{{ number_format($invoices->count()) }} فاتورة</span>
    </div>

    @if ($errorMessage)
        <div role="alert" data-bin-error class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-bold text-rose-800">{{ $errorMessage }}</div>
    @endif
    @if ($successMessage)
        <div role="status" data-bin-success class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-bold text-emerald-800">{{ $successMessage }}</div>
    @endif

    <section data-deleted-invoices class="overflow-hidden rounded-lg border border-wp-border bg-white shadow-sm dark:border-slate-700 dark:bg-slate-900">
        <div class="grid gap-3 border-b border-slate-100 p-4 md:grid-cols-2 xl:grid-cols-[minmax(14rem,1.5fr)_minmax(10rem,0.8fr)_minmax(9rem,0.7fr)_minmax(9rem,0.7fr)_auto] dark:border-slate-800">
            <label class="block"><span class="mb-1 block text-xs font-bold text-slate-600 dark:text-slate-300">بحث</span><input type="search" wire:model.live.debounce.300ms="search" placeholder="رقم الفاتورة أو اسم الزبون/المورد..." class="h-10 w-full rounded-lg border border-wp-border bg-white px-3 text-sm font-semibold text-slate-800 outline-none focus:border-wp-primary dark:border-slate-700 dark:bg-slate-800 dark:text-white" /></label>
            <label class="block"><span class="mb-1 block text-xs font-bold text-slate-600 dark:text-slate-300">النوع</span><select wire:model.live="kind" class="h-10 w-full rounded-lg border border-wp-border bg-white px-3 text-sm font-semibold text-slate-800 outline-none focus:border-wp-primary dark:border-slate-700 dark:bg-slate-800 dark:text-white"><option value="">الكل</option>@foreach ($kinds as $kindKey)<option value="{{ $kindKey }}">{{ \App\Services\DeletedInvoiceBin::KINDS[$kindKey] }}</option>@endforeach</select></label>
            <label class="block"><span class="mb-1 block text-xs font-bold text-slate-600 dark:text-slate-300">حُذفت من</span><input type="date" wire:model.live="dateFrom" class="h-10 w-full rounded-lg border border-wp-border bg-white px-3 text-sm font-semibold text-slate-800 outline-none focus:border-wp-primary dark:border-slate-700 dark:bg-slate-800 dark:text-white" /></label>
            <label class="block"><span class="mb-1 block text-xs font-bold text-slate-600 dark:text-slate-300">إلى</span><input type="date" wire:model.live="dateTo" class="h-10 w-full rounded-lg border border-wp-border bg-white px-3 text-sm font-semibold text-slate-800 outline-none focus:border-wp-primary dark:border-slate-700 dark:bg-slate-800 dark:text-white" /></label>
            <button type="button" wire:click="clearFilters" class="h-10 self-end rounded-lg border border-wp-border bg-white px-4 text-sm font-bold text-slate-700 transition hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200">إعادة التعيين</button>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[900px] text-right text-sm">
                <thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white"><tr><th class="px-3 py-2">تاريخ الحذف</th><th class="px-3 py-2">النوع</th><th class="px-3 py-2">رقم الفاتورة</th><th class="px-3 py-2">الزبون / المورد</th><th class="px-3 py-2">الفرع</th><th class="px-3 py-2">تاريخ الفاتورة</th><th class="px-3 py-2 text-center">الإجمالي</th><th class="px-3 py-2 text-center">الإجراءات</th></tr></thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    @forelse ($invoices as $invoice)
                        <tr data-deleted-invoice wire:key="deleted-{{ $invoice['kind'] }}-{{ $invoice['id'] }}" class="transition hover:bg-wp-primary-soft/60 dark:hover:bg-slate-800/60">
                            <td class="whitespace-nowrap px-3 py-2 font-mono text-xs tabular-nums">{{ $invoice['deleted_at']?->format('Y-m-d H:i') }}</td>
                            <td class="px-3 py-2"><span @class(['rounded-lg px-2 py-1 text-xs font-black', 'bg-sky-50 text-sky-700' => in_array($invoice['kind'], ['sale', 'pos'], true), 'bg-orange-50 text-orange-700' => $invoice['kind'] === 'purchase', 'bg-amber-50 text-amber-700' => str_ends_with($invoice['kind'], 'return')])>{{ \App\Services\DeletedInvoiceBin::KINDS[$invoice['kind']] }}</span></td>
                            <td class="px-3 py-2 font-mono text-xs font-black" dir="ltr">{{ $invoice['number'] }}</td>
                            <td class="px-3 py-2 font-semibold">{{ $invoice['party'] ?: '—' }}</td>
                            <td class="px-3 py-2">{{ $invoice['branch'] ?: '—' }}</td>
                            <td class="whitespace-nowrap px-3 py-2 font-mono text-xs tabular-nums">{{ $invoice['date'] ?: '—' }}</td>
                            <td class="px-3 py-2 text-center font-mono font-black tabular-nums">{{ number_format($invoice['total'], 2) }}</td>
                            <td class="px-3 py-2"><div class="flex justify-center gap-2">
                                @if (\App\Services\DeletedInvoiceBin::restoresInPlace($invoice['kind']))
                                    <button type="button" wire:click="restoreReturn({{ $invoice['id'] }})" wire:confirm="استرجاع المرتجع {{ $invoice['number'] }} كما كان؟ ستعود كمياته للمخزون ويعود أثره على رصيد الزبون والصندوق." wire:loading.attr="disabled" wire:target="restoreReturn" data-restore-return class="rounded-lg bg-wp-primary px-3 py-1.5 text-xs font-black text-white transition hover:bg-wp-primary-hover">استرجاع</button>
                                @else
                                    <a href="{{ \App\Services\DeletedInvoiceBin::screenUrl($invoice['kind'], $invoice['id'], 'restore') }}" wire:navigate data-restore-invoice class="rounded-lg bg-wp-primary px-3 py-1.5 text-xs font-black text-white transition hover:bg-wp-primary-hover">استرجاع</a>
                                @endif
                                <a href="{{ \App\Services\DeletedInvoiceBin::screenUrl($invoice['kind'], $invoice['id'], 'copy') }}" wire:navigate data-copy-invoice class="rounded-lg border border-wp-primary/40 bg-wp-primary-soft px-3 py-1.5 text-xs font-black text-wp-primary transition hover:bg-white">نسخ</a>
                            </div></td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="p-10 text-center text-sm font-semibold text-slate-500">لا توجد فواتير محذوفة مطابقة.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</flux:main>
