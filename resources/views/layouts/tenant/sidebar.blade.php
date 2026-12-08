<flux:sidebar
    sticky
    collapsible
    data-tenant-navigation-drawer
    class="w-72 gap-3 border-e border-(--ui-border) bg-(--ui-surface) p-3 shadow-(--ui-shadow-xs)"
>
    <flux:sidebar.header class="rounded-lg border border-(--ui-border) bg-(--ui-surface-alt) px-2">
        <x-app-logo
            :sidebar="true"
            href="{{ route('tenant.dashboard') }}"
            wire:navigate
        />

        <flux:sidebar.toggle class="lg:hidden" icon="x-mark" />
    </flux:sidebar.header>

    {{-- Store and branch identity --}}
    <div data-tenant-navigation-context>
        <livewire:tenant-switcher />
        <livewire:stock-alerts />
    </div>

    {{-- Main Navigation --}}
    <flux:sidebar.nav aria-label="التنقل الرئيسي">
        @include('layouts.tenant.navigation')
    </flux:sidebar.nav>

    <flux:spacer />

    {{-- Sidebar Footer --}}
    <div data-tenant-navigation-footer class="border-t border-(--ui-border) px-2 pt-3">
        <livewire:layouts::partials.language-switcher />
    </div>

    <div data-tenant-navigation-account>
        <x-desktop-user-menu
            class="hidden lg:block"
            :name="auth()->user()->name"
        />
    </div>
</flux:sidebar>

