<flux:sidebar
    sticky
    collapsible="mobile"
    class="border-e border-(--ui-border) bg-(--ui-surface-alt)"
>

    {{-- Header --}}
    <flux:sidebar.header>

        <x-app-logo
            :sidebar="true"
            href="{{ route('admin.dashboard') }}"
            wire:navigate
        />

        <flux:sidebar.collapse class="lg:hidden" />

    </flux:sidebar.header>


    {{-- Navigation --}}
    <flux:sidebar.nav>
        @include('layouts.admin.navigation')
    </flux:sidebar.nav>


    {{-- Push Footer Down --}}
    <flux:spacer />


    {{-- User --}}
    <x-desktop-user-menu
        class="hidden lg:block"
        :name="auth()->user()->name"
    />

</flux:sidebar>
