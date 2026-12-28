{{-- Shown only by an iPhone or iPad browser where the app is not installed yet (resources/js/ios-install-hint.js). --}}
<section
    data-ios-install-hint
    x-data="iosInstallHint()"
    x-show="visible"
    style="display: none"
    aria-label="{{ __('Install WaslaPOS on your iPhone') }}"
    {{ $attributes->class('flex items-start gap-3 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-3 text-(--ui-text) shadow-(--ui-shadow-sm)') }}
>
    <img src="{{ asset('app-icon-192.png') }}" class="size-11 shrink-0 rounded-lg" alt="">
    <div class="min-w-0 flex-1 text-sm">
        <h2 class="font-bold">{{ __('Install WaslaPOS on your iPhone') }}</h2>
        <ol class="mt-1 list-decimal space-y-1 ps-5 text-(--ui-text-secondary)">
            <li>{{ __('Tap the browser share button') }} <flux:icon.arrow-up-on-square variant="mini" class="inline size-5 align-text-bottom text-(--ui-primary-text)" aria-hidden="true" /></li>
            <li>{{ __('Choose “Add to Home Screen”') }}</li>
            <li>{{ __('Open WaslaPOS from its new icon') }}</li>
        </ol>
        <button type="button" x-on:click="dismiss()" class="mt-2 rounded-lg border border-(--ui-border-strong) px-4 py-2 font-bold text-(--ui-text)">{{ __('Got it') }}</button>
    </div>
</section>
