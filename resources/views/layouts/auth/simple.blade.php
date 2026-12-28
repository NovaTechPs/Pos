<!DOCTYPE html>
<html dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark" data-theme="{{ $appTheme }}">
    <head>
        @include('layouts.partials.head')
    </head>
    <body class="app-responsive min-h-screen bg-(--ui-bg) text-(--ui-text) antialiased">
        <div class="flex min-h-svh flex-col items-center justify-center p-4 sm:p-6 md:p-10">
            <div class="flex w-full max-w-md flex-col gap-6">
                <a href="{{ route('home') }}" class="flex justify-center rounded-lg" wire:navigate>
                    <x-wasla-logo :size="44" :tagline="app()->getLocale() === 'ar'" />
                </a>
                <x-ios-install-hint />
                <main class="flex flex-col gap-6 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-5 shadow-(--ui-shadow-sm) sm:p-8" data-auth-card>
                    {{ $slot }}
                </main>
            </div>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
