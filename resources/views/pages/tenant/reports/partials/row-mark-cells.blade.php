{{-- The «✓» that colours a report row, then the icon that opens the row's invoice or voucher. --}}
<td class="reports-mark-col">
    <button type="button" data-report-mark x-on:click.stop="toggleMark(@js($markId))" x-on:keydown.enter.stop
        x-bind:aria-pressed="isMarked(@js($markId)) ? 'true' : 'false'" aria-label="تحديد الصف" title="تحديد الصف" class="reports-mark">
        <flux:icon.check class="size-4" />
    </button>
</td>
<td class="reports-open-col">
    @if ($openAction)
        <button type="button" data-report-open wire:click.stop="{{ $openAction }}" x-on:keydown.enter.stop aria-label="فتح المستند" title="فتح المستند" class="reports-open-document">
            <flux:icon.pencil-square variant="outline" class="size-5" />
        </button>
    @elseif ($openUrl)
        <a href="{{ $openUrl }}" data-report-open target="_blank" rel="noopener" x-on:click.stop aria-label="فتح الفاتورة" title="فتح الفاتورة" class="reports-open-document">
            <flux:icon.pencil-square variant="outline" class="size-5" />
        </a>
    @endif
</td>
