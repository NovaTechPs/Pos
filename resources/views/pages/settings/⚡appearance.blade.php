<?php

use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Appearance settings')] class extends Component {
}; ?>

<section class="w-full">
    @include('pages.settings.partials.settings-heading')

    <flux:heading class="sr-only">{{ __('Appearance settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Appearance')" :subheading="__('Update the appearance settings for your account')">
        <div class="space-y-5">
            <flux:radio.group x-data variant="segmented" x-model="$flux.appearance">
                <flux:radio value="light" icon="sun">{{ __('Light') }}</flux:radio>
                <flux:radio value="dark" icon="moon">{{ __('Dark') }}</flux:radio>
                <flux:radio value="system" icon="computer-desktop">{{ __('System') }}</flux:radio>
            </flux:radio.group>

            <div class="rounded-lg border border-wp-border bg-(--ui-surface-alt) p-4 text-sm leading-6 text-(--ui-text-secondary)">
                ألوان النظام تُدار من إعدادات المتجر وتُطبّق على جميع مستخدميه وفروعه.
                @if (Auth::user()?->hasPermission('store.settings.manage'))
                    <a href="{{ route('store.settings') }}" wire:navigate class="ms-1 font-bold text-wp-primary underline">
                        إعدادات المتجر / Store settings
                    </a>
                @endif
            </div>
        </div>
    </x-pages::settings.layout>
</section>
