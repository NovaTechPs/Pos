@php
    $summary = $definition['summary'];
    $hasParty = array_key_exists('رصيد أول الفترة', $summary);
    $money = fn ($value): string => number_format((float) $value, 2);
@endphp
<div class="reports-table-wrap" data-statement-scroll wire:key="statement-marks-{{ $partyId ?? 'all' }}" x-data="reportRowMarks(@js('report-marks:statement:'.($partyId ?? 'all')))">
    <table class="reports-statement-table">
        <thead>@include('pages.tenant.reports.partials.column-filters')</thead>
        <tbody>
            @if ($hasParty && $rows->onFirstPage())
                <tr data-statement-opening><td class="reports-mark-col"></td><td class="reports-open-col"></td><td><span class="reports-date"><flux:icon.calendar variant="outline" />{{ $from }}</span></td><td>—</td><td>@if ($partyId)<button type="button" data-statement-opening-edit wire:click="openPartyDetails({{ (int) $partyId }})" title="عرض الرصيد الافتتاحي وتعديله" class="font-bold text-(--ui-primary-text) hover:underline">رصيد افتتاحي</button>@else رصيد افتتاحي @endif</td><td>—</td><td>—</td><td>{{ $money(0) }}</td><td>{{ $money(0) }}</td><td class="reports-balance">{{ $money($summary['رصيد أول الفترة']) }}</td></tr>
            @endif
            @forelse ($rows as $row)
                @php
                    $hasDocument = isset($row->source_order, $row->source_id);
                    $markId = $hasDocument ? $row->source_order.'-'.$row->source_id : 'row-'.$rows->currentPage().'-'.$loop->index;
                @endphp
                <tr wire:key="statement-row-{{ $rows->currentPage() }}-{{ $loop->index }}" data-statement-row tabindex="0" x-on:click="selectedRow = @js($rows->currentPage().'-'.$loop->index)" x-bind:class="{ 'is-selected': selectedRow === @js($rows->currentPage().'-'.$loop->index), 'is-marked': isMarked(@js($markId)) }" @if($hasDocument) x-on:keydown.enter.prevent="$el.click()" @endif class="{{ $hasDocument ? 'cursor-pointer' : '' }}">
                    @include('pages.tenant.reports.partials.row-mark-cells', ['openAction' => $hasDocument ? 'openStatementDocument('.(int) $row->source_order.', '.(int) $row->source_id.')' : null, 'openUrl' => null])
                    @foreach ($definition['columns'] as $key => $label)
                        @if ($key === 'event_date')
                            <td><span class="reports-date"><flux:icon.calendar variant="outline" />{{ substr((string) $row->event_date, 0, 10) }}</span></td>
                        @elseif ($key === 'reference')
                            <td><button type="button" x-on:keydown.enter.stop class="reports-document-link" @if(isset($row->source_order, $row->source_id)) wire:click.stop="openStatementDocument({{ $row->source_order }}, {{ $row->source_id }})" @endif><flux:icon.arrow-top-right-on-square variant="outline" />{{ $row->reference ?: '—' }}</button></td>
                        @elseif ($key === 'balance')
                            <td class="reports-balance">{{ \App\Services\ReportingService::formatCell($key, $row->{$key} ?? null) }}</td>
                        @elseif ($key === 'description' && (isset($invoicePaid[($row->source_order ?? '').':'.($row->source_id ?? '')]) || ((int) ($row->source_order ?? 0) === 1 && isset($invoiceDelivery[(int) ($row->source_id ?? 0)]))))
                            <td>{{ $row->description }}@isset($invoicePaid[$row->source_order.':'.$row->source_id]) <span class="reports-invoice-paid" data-statement-invoice-paid>(مدفوع {{ $money($invoicePaid[$row->source_order.':'.$row->source_id]) }})</span>@endisset @if ((int) $row->source_order === 1 && isset($invoiceDelivery[(int) $row->source_id]))<span class="reports-invoice-delivery" data-statement-invoice-delivery>🚚 {{ $invoiceDelivery[(int) $row->source_id] }}</span>@endif</td>
                        @elseif ($key === 'linked_invoice')
                            <td>@if (filled($row->linked_invoice ?? null) && isset($row->linked_source, $row->linked_id))<button type="button" data-statement-linked-invoice x-on:keydown.enter.stop class="reports-document-link" title="فتح الفاتورة المرتبطة" wire:click.stop="openStatementDocument({{ (int) $row->linked_source }}, {{ (int) $row->linked_id }})"><flux:icon.arrow-top-right-on-square variant="outline" />{{ $row->linked_invoice }}</button>@else — @endif</td>
                        @elseif ($key === 'notes')
                            <td class="reports-statement-notes">{{ \App\Services\ReportingService::formatCell($key, $row->{$key} ?? null) }}</td>
                        @else
                            <td>{{ \App\Services\ReportingService::formatCell($key, $row->{$key} ?? null) }}</td>
                        @endif
                    @endforeach
                </tr>
            @empty
                @if ($hasParty)
                    <tr><td colspan="{{ count($definition['columns']) + 2 }}" class="reports-empty">لا توجد حركات مطابقة للبحث.</td></tr>
                @else
                    <tr><td colspan="{{ max(1, count($definition['columns'])) + 2 }}" class="reports-empty">اختر زبوناً أو مورداً من القائمة لعرض كشف الحساب.</td></tr>
                @endif
            @endforelse
        </tbody>
        @if ($hasParty)
            <tfoot><tr data-statement-total><th colspan="{{ count($definition['columns']) - 1 }}">الإجمالي</th><td>{{ $money($summary['إجمالي المدين']) }}</td><td>{{ $money($summary['إجمالي الدائن']) }}</td><td class="reports-balance">{{ $money($summary['رصيد آخر الفترة']) }}</td></tr></tfoot>
        @endif
    </table>
</div>
@if ($rows->hasPages())
    <div class="reports-statement-pages">{{ $rows->links() }}</div>
@endif
{{-- The accounts list shows the stored balance; when it differs from what the documents add up to, the owner can set it to the statement. --}}
@if ($hasParty && abs((float) ($summary['فرق المطابقة الحالي'] ?? 0)) > 0.009)
    <div data-statement-balance-difference role="status" class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-(--ui-warning)/30 bg-(--ui-warning-soft) p-3 text-sm text-(--ui-warning-text)">
        <div class="flex items-start gap-2">
            <flux:icon.exclamation-triangle class="size-5 shrink-0" aria-hidden="true" />
            <div>
                <div class="font-black">يوجد اختلاف في الرصيد</div>
                <div>الرصيد المسجل (في قائمة الحسابات) <b dir="ltr">{{ $money($summary['الرصيد المسجل حالياً']) }}</b> يختلف عن رصيد الكشف <b dir="ltr">{{ $money($summary['الرصيد المسجل حالياً'] + $summary['فرق المطابقة الحالي']) }}</b> بمقدار <b dir="ltr">{{ $money(abs($summary['فرق المطابقة الحالي'])) }}</b>.</div>
            </div>
        </div>
        @if (auth()->user()?->isTenantOwner() || auth()->user()?->isSaaSAdmin())
            <button type="button" data-statement-reconcile wire:click="reconcileStatementParty" wire:loading.attr="disabled" wire:target="reconcileStatementParty"
                wire:confirm="سيصبح الرصيد في قائمة الحسابات {{ $money($summary['الرصيد المسجل حالياً'] + $summary['فرق المطابقة الحالي']) }} مثل الكشف، ويُحفظ الرصيد القديم في سجل التصحيحات. هل تريد المتابعة؟"
                class="min-h-11 rounded-lg bg-(--ui-orange-700) px-4 py-2 font-bold text-white hover:bg-(--ui-orange-700)/90 disabled:opacity-60">تسوية الرصيد حسب الكشف</button>
        @endif
    </div>
@endif
