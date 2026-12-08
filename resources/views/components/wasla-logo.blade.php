@props([
    'variant' => 'full',
    'tone' => 'color',
    'size' => 32,
    'tagline' => false,
])

@php
    /**
     * The WaslaPOS logo: a blue tile holding two joined links, the teal bar is the «وصلة» (connection).
     *
     * variant: full (mark and name), mark (the tile alone, for icons) or wordmark (the name alone).
     * tone:    color (light backgrounds), reversed (navy or dark backgrounds) or mono (one colour, follows currentColor).
     */
    $tile = match ($tone) {
        'mono' => 'currentColor',
        default => '#1F4FD6',
    };
    $link = $tone === 'mono' ? 'var(--ui-surface, #ffffff)' : '#ffffff';
    $connector = $tone === 'mono' ? 'var(--ui-surface, #ffffff)' : '#2FBFAC';
    $nameColor = match ($tone) {
        'reversed' => '#ffffff',
        'mono' => 'currentColor',
        default => 'var(--ui-text, #172033)',
    };
    $posColor = match ($tone) {
        'reversed' => '#5fd3c3',
        'mono' => 'currentColor',
        default => 'var(--ui-accent, #0e8079)',
    };
    $taglineColor = $tone === 'reversed' ? '#a7b4c8' : 'var(--ui-text-secondary, #4f5b6e)';
@endphp

<span {{ $attributes->merge(['class' => 'inline-flex items-center', 'style' => 'gap: '.round($size * 0.3).'px']) }} data-wasla-logo="{{ $variant }}-{{ $tone }}">
    @if ($variant !== 'wordmark')
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 250 250" width="{{ $size }}" height="{{ $size }}" role="img" aria-label="WaslaPOS" style="flex: none">
            <rect x="18" y="18" width="214" height="214" rx="56" fill="{{ $tile }}" />
            <path d="M111 84H91a33 33 0 0 0 0 66h31m17 16h20a33 33 0 0 0 0-66h-31" fill="none" stroke="{{ $link }}" stroke-width="19" stroke-linecap="round" />
            <path d="m105 145 40-40" fill="none" stroke="{{ $connector }}" stroke-width="20" stroke-linecap="round" />
        </svg>
    @endif

    @if ($variant !== 'mark')
        <span class="inline-flex flex-col" style="line-height: 1.05">
            <span dir="ltr" style="font-size: {{ round($size * 0.56) }}px; font-weight: 700; letter-spacing: -0.01em; color: {{ $nameColor }}">Wasla<span style="color: {{ $posColor }}">POS</span></span>
            @if ($tagline)
                <span style="font-size: {{ max(10, round($size * 0.3)) }}px; font-weight: 500; color: {{ $taglineColor }}">وصلة · الإدارة والمحاسبة ونقاط البيع</span>
            @endif
        </span>
    @endif
</span>
