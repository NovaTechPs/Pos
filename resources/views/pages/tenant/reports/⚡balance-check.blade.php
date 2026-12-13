<?php

use App\Services\PartyBalanceCheck;
use App\Services\PartyBalanceDiagnosis;
use Livewire\Component;

/*
 * «مطابقة الأرصدة»: every customer and supplier whose stored balance (the accounts list) differs from
 * its statement, with the documents the stored balance seems to have missed, so the cause can be
 * found, and a button that sets the balance to the statement.
 */
new class extends Component
{
    public function mount(): void
    {
        abort_unless($this->tenantId() > 0, 403);
    }

    private function tenantId(): int
    {
        return (int) (session('active_tenant_id') ?? auth()->user()?->tenant_id ?? 0);
    }

    /** The store owner, a system admin, or an employee who may edit customers can correct a balance. */
    private function mayCorrect(): bool
    {
        $user = auth()->user();

        return (bool) ($user?->isTenantOwner() || $user?->isSaaSAdmin() || $user?->can('customers.edit'));
    }

    public function correct(int $partyId): void
    {
        abort_unless($this->mayCorrect(), 403);
        $balance = app(PartyBalanceDiagnosis::class)->correct($this->tenantId(), $partyId, auth()->user());
        $this->refreshWeeklyCheck();
        $this->dispatch('toast', type: 'success', message: 'تم تصحيح الرصيد حسب الكشف: '.number_format($balance, 2));
    }

    public function correctAll(): void
    {
        abort_unless($this->mayCorrect(), 403);
        $diagnosis = app(PartyBalanceDiagnosis::class);
        $rows = $diagnosis->mismatches($this->tenantId(), auth()->user());
        foreach ($rows as $row) {
            $diagnosis->correct($this->tenantId(), $row['id'], auth()->user());
        }
        $this->refreshWeeklyCheck();
        $this->dispatch('toast', type: 'success', message: 'تم تصحيح '.count($rows).' رصيد حسب كشوف الحساب.');
    }

    /** The dashboard warning reads the weekly check, so it is run again after a correction. */
    private function refreshWeeklyCheck(): void
    {
        app(PartyBalanceCheck::class)->run($this->tenantId());
    }

    public function render(): mixed
    {
        return $this->view([
            'rows' => app(PartyBalanceDiagnosis::class)->mismatches($this->tenantId(), auth()->user()),
            'mayCorrect' => $this->mayCorrect(),
        ])->layout('layouts::tenant');
    }
};
?>

<flux:main dir="rtl" class="space-y-4 bg-wp-bg">
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-wp-navy px-4 py-3 text-white shadow">
        <div class="flex items-center gap-3">
            <div class="flex size-10 items-center justify-center rounded-lg bg-white/10 text-xl">⚖️</div>
            <div>
                <h1 class="text-lg font-black leading-tight">مطابقة الأرصدة</h1>
                <p class="mt-0.5 text-xs text-slate-300">الزبائن والموردون الذين يختلف رصيدهم في قائمة الحسابات عن كشف حسابهم، والمستندات التي لم تدخل الرصيد على الأغلب.</p>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <span data-balance-check-count class="rounded-lg bg-white/10 px-3 py-1.5 text-xs font-black">{{ count($rows) }} حساب</span>
            @if ($mayCorrect && count($rows) > 0)
                <button type="button" data-balance-check-correct-all wire:click="correctAll" wire:loading.attr="disabled"
                    wire:confirm="سيصبح رصيد كل الحسابات في القائمة مثل كشف حسابها، ويُحفظ الرصيد القديم في سجل التصحيحات. هل تريد المتابعة؟"
                    class="rounded-lg bg-amber-500 px-3 py-1.5 text-xs font-black text-white transition hover:bg-amber-600 disabled:opacity-60">تصحيح الكل حسب الكشف</button>
            @endif
        </div>
    </div>

    @if ($rows === [])
        <section data-balance-check-clean class="rounded-lg border border-emerald-200 bg-emerald-50 p-8 text-center text-sm font-bold text-emerald-800 dark:border-emerald-800 dark:bg-emerald-900/20 dark:text-emerald-200">
            ✓ كل الأرصدة مطابقة لكشوف الحساب.
        </section>
    @endif

    @foreach ($rows as $row)
        <section data-balance-check-party wire:key="party-{{ $row['id'] }}" class="overflow-hidden rounded-lg border border-wp-border bg-white shadow-sm dark:border-slate-700 dark:bg-slate-900">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 p-4 dark:border-slate-800">
                <div>
                    <a href="{{ route('tenant.reports', ['report' => 'statement', 'party_id' => $row['id'], 'party_type' => 'all']) }}" wire:navigate class="text-base font-black text-wp-primary hover:underline">{{ $row['name'] }}</a>
                    <span class="ms-2 text-xs font-bold text-slate-500">{{ ['customer' => 'زبون', 'supplier' => 'مورد', 'both' => 'زبون ومورد'][$row['type']] ?? $row['type'] }}</span>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-xs font-bold">
                    <span class="rounded-lg bg-slate-100 px-3 py-1.5 dark:bg-slate-800">في القائمة <b dir="ltr" class="font-mono">{{ number_format($row['stored'], 2) }}</b></span>
                    <span class="rounded-lg bg-emerald-50 px-3 py-1.5 text-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-200">في الكشف <b dir="ltr" class="font-mono">{{ number_format($row['statement'], 2) }}</b></span>
                    <span class="rounded-lg bg-amber-50 px-3 py-1.5 text-amber-800 dark:bg-amber-900/30 dark:text-amber-200">الفرق <b dir="ltr" class="font-mono">{{ number_format($row['difference'], 2) }}</b></span>
                    @if ($mayCorrect)
                        <button type="button" data-balance-check-correct wire:click="correct({{ $row['id'] }})" wire:loading.attr="disabled"
                            wire:confirm="سيصبح رصيد {{ $row['name'] }} {{ number_format($row['statement'], 2) }} مثل الكشف. هل تريد المتابعة؟"
                            class="rounded-lg bg-wp-primary px-3 py-1.5 text-white transition hover:bg-wp-primary-hover disabled:opacity-60">تصحيح حسب الكشف</button>
                    @endif
                </div>
            </div>
            <p class="px-4 pt-3 text-xs font-bold text-slate-600 dark:text-slate-300">
                @if ($row['matched'])
                    الرصيد في القائمة يساوي رصيد الكشف قبل هذه المستندات، فهي على الأغلب لم تدخل الرصيد:
                @else
                    لم يتطابق الرصيد مع أي سطر في الكشف؛ هذه آخر المستندات:
                @endif
            </p>
            <div class="overflow-x-auto p-4 pt-2">
                <table class="w-full min-w-[900px] text-right text-sm">
                    <thead class="bg-slate-50 text-xs font-bold text-slate-600 dark:bg-slate-800 dark:text-slate-300"><tr>
                        <th class="px-3 py-2">التاريخ</th><th class="px-3 py-2">المستند</th><th class="px-3 py-2">البيان</th>
                        <th class="px-3 py-2 text-center">مدين</th><th class="px-3 py-2 text-center">دائن</th><th class="px-3 py-2 text-center">الرصيد بعده</th>
                        <th class="px-3 py-2">حُفظ في</th><th class="px-3 py-2">المستخدم</th><th class="px-3 py-2">الجهاز</th>
                    </tr></thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        @forelse ($row['suspects'] as $line)
                            <tr data-balance-check-suspect>
                                <td class="whitespace-nowrap px-3 py-2 font-mono text-xs">{{ $line['date'] }}</td>
                                <td class="px-3 py-2 font-mono text-xs font-black" dir="ltr">
                                    @if ($line['order_id'])
                                        <a href="{{ route(in_array($line['order_type'], ['pos', 'return'], true) ? 'tenant.pos' : 'tenant.sale-invoices', ['invoice' => $line['order_id']]) }}" target="_blank" rel="noopener" class="text-wp-primary hover:underline">{{ $line['reference'] ?: '—' }} ↗</a>
                                    @else
                                        {{ $line['reference'] ?: '—' }}
                                    @endif
                                </td>
                                <td class="px-3 py-2">{{ $line['description'] }} @if ($line['edited'])<span class="ms-1 rounded bg-sky-50 px-1.5 py-0.5 text-[11px] font-bold text-sky-700">عُدّل بعد الحفظ</span>@endif</td>
                                <td class="px-3 py-2 text-center font-mono tabular-nums">{{ $line['debit'] > 0 ? number_format($line['debit'], 2) : '—' }}</td>
                                <td class="px-3 py-2 text-center font-mono tabular-nums">{{ $line['credit'] > 0 ? number_format($line['credit'], 2) : '—' }}</td>
                                <td class="px-3 py-2 text-center font-mono font-black tabular-nums">{{ number_format($line['balance'], 2) }}</td>
                                <td class="whitespace-nowrap px-3 py-2 font-mono text-xs">{{ $line['saved_at'] ?? '—' }}</td>
                                <td class="px-3 py-2 text-xs">{{ $line['user'] ?? '—' }}</td>
                                <td class="px-3 py-2 text-xs">{{ $line['device'] ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="9" class="p-4 text-center text-xs text-slate-500">لا توجد حركات بعد آخر تطابق؛ قد يكون الفرق من تعديل مباشر على الرصيد.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endforeach
</flux:main>
