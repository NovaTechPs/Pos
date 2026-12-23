@props(['message', 'kind' => null])

{{-- Says that the number typed in a search belongs to a deleted document, with a link to the deleted invoices when the user may open them. --}}
<div {{ $attributes->class('flex flex-wrap items-center justify-between gap-2 rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-4 py-3 text-sm font-bold text-(--ui-danger-text)') }} data-deleted-number-notice role="status">
    <span>{{ $message }}</span>
    @if ($kind && in_array($kind, app(\App\Services\DeletedInvoiceBin::class)->kindsFor(auth()->user()), true))
        <a href="{{ route('tenant.deleted-invoices', ['kind' => $kind]) }}" wire:navigate class="underline">فتح الفواتير المحذوفة</a>
    @endif
</div>
