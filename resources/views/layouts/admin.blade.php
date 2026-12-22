<!DOCTYPE html>
<html dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark" data-theme="{{ $appTheme }}">

<head>
    @include('layouts.partials.head')
</head>

<body data-workspace-context="{{ session('active_tenant_id') }}:{{ session('active_branch_id') }}" class="{{ (request()->header('Sec-Fetch-Dest') === 'iframe') ? 'workspace-frame-body' : '' }} app-responsive min-h-screen bg-(--ui-surface) text-(--ui-text)">

    {{-- Desktop Sidebar --}}
    @include('layouts.admin.sidebar')


    {{-- Mobile Header --}}
    <flux:header class="lg:hidden border-b border-(--ui-border) bg-(--ui-surface)">

        <flux:sidebar.toggle
            class="lg:hidden"
            icon="bars-2"
            inset="left"
        />

        <a href="{{ route('admin.dashboard') }}" class="ms-2 inline-flex items-center gap-2 font-extrabold text-(--ui-text)" wire:navigate aria-label="WaslaPOS">
            <img src="{{ asset('wasla-mark.svg') }}" class="size-8" alt="">
            <span>WaslaPOS</span>
        </a>

        <flux:spacer />

        <flux:dropdown position="top" align="end">

            <flux:profile
                :initials="auth()->user()->initials()"
                icon-trailing="chevron-down"
            />

            <flux:menu>

                {{-- User Information --}}
                <flux:menu.radio.group>
                    <div class="p-0 text-sm font-normal">
                        <div class="flex items-center gap-2 px-1 py-1.5 text-start">

                            <flux:avatar
                                :name="auth()->user()->name"
                                :initials="auth()->user()->initials()"
                            />

                            <div class="grid flex-1 text-start text-sm leading-tight">
                                <flux:heading class="truncate">
                                    {{ auth()->user()->name }}
                                </flux:heading>

                                <flux:text class="truncate">
                                    {{ auth()->user()->email }}
                                </flux:text>
                            </div>

                        </div>
                    </div>
                </flux:menu.radio.group>


                <flux:menu.separator />


                {{-- Settings --}}
                <flux:menu.item
                    :href="route('profile.edit')"
                    icon="cog"
                    wire:navigate
                >
                    {{ __('Settings') }}
                </flux:menu.item>


                <flux:menu.separator />


                {{-- Logout --}}
                <form
                    method="POST"
                    action="{{ route('logout') }}"
                    class="w-full"
                >
                    @csrf

                    <flux:menu.item
                        as="button"
                        type="submit"
                        icon="arrow-right-start-on-rectangle"
                        class="w-full cursor-pointer"
                        data-test="logout-button"
                    >
                        {{ __('Log out') }}
                    </flux:menu.item>
                </form>

            </flux:menu>

        </flux:dropdown>

    </flux:header>


    {{-- Main Content --}}
    <main class="app-shell-main min-w-0 min-h-[calc(100vh-4rem)]">
        <x-workspace-tabs :title="$pageTitle ?? null">
        {{ $slot }}
    </x-workspace-tabs>
    </main>



    @persist('toast')
        <flux:toast.group>
            <flux:toast />
        </flux:toast.group>
    @endpersist


    @fluxScripts

</body>
</html>
