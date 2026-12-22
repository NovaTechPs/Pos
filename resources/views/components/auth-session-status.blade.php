@props([
    'status',
])

@if ($status)
    <div {{ $attributes->merge(['class' => 'rounded-lg bg-(--ui-success-soft) px-3 py-2 text-sm font-medium text-(--ui-success-text)']) }}>
        {{ $status }}
    </div>
@endif
