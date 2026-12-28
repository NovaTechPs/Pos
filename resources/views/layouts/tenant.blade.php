@php
    $isWorkspaceFrame = request()->header('Sec-Fetch-Dest') === 'iframe';
@endphp

<!DOCTYPE html>
<html
    lang="{{ str_replace('_', '-', app()->getLocale()) }}"
    dir="{{ app()->getLocale() == 'ar' ? 'rtl' : 'ltr' }}"
    data-theme="{{ $appTheme }}"
    @if (! $isWorkspaceFrame) data-tenant-shell @endif
>
<head>
    @include('layouts.partials.head')

    <meta name="csrf-token" content="{{ csrf_token() }}">

    <style>
        /*
        |--------------------------------------------------------------------------
        | Mobile Header / Burger
        |--------------------------------------------------------------------------
        */

        @media (max-width: 1023px) {
            .pos-mobile-header {
                display: flex !important;
                position: relative;
                z-index: 10000;
            }
        }

        @media (min-width: 1024px) {
            .pos-mobile-header {
                display: none !important;
            }
        }
    </style>
</head>

<body
    @if (! $isWorkspaceFrame) data-tenant-shell @endif
    data-workspace-context="{{ session('active_tenant_id') }}:{{ session('active_branch_id') }}"
    class="{{ $isWorkspaceFrame ? 'workspace-frame-body' : '' }} app-responsive min-h-screen bg-(--ui-bg) text-(--ui-text)"
>

    {{-- Sidebar --}}
    @if (! $isWorkspaceFrame)
    @include('layouts.tenant.sidebar')

    {{-- Mobile Header / Burger --}}
    @include('layouts.tenant.mobile-header')
    @endif

    <x-workspace-tabs :title="$pageTitle ?? null" :shell-main="true">
        @isset($standaloneLicenseNotice)
            <div dir="rtl" data-standalone-license-notice class="flex flex-wrap items-center justify-between gap-2 border-b border-(--ui-warning)/30 bg-(--ui-warning-soft) px-3 py-2 text-sm font-bold text-(--ui-warning-text)">
                <span>
                    {{ $standaloneLicenseNotice['state'] === 'trial' ? 'فترة تجريبية' : 'الاشتراك' }}:
                    باقٍ {{ $standaloneLicenseNotice['days_left'] }} يوم (حتى {{ $standaloneLicenseNotice['expires_on']->format('Y-m-d') }}).
                </span>
                @if ($standaloneLicenseNotice['can_activate'])
                    <a href="{{ route('standalone.license') }}" class="underline">تفعيل الاشتراك</a>
                @else
                    <span>التفعيل من الجهاز الرئيسي.</span>
                @endif
            </div>
        @endisset
        @isset($deviceLocalPage)
            <div dir="rtl" data-device-local-notice class="flex flex-wrap items-center justify-between gap-2 border-b border-(--ui-warning)/30 bg-(--ui-warning-soft) px-3 py-2 text-sm font-bold text-(--ui-warning-text)">
                <span>تعمل هذه الصفحة على الجهاز. ما سُجل على الموقع أو على جهاز آخر قد لا يظهر هنا.</span>
                <span class="flex gap-3">
                    <a href="{{ route('tenant.device-upload') }}" wire:navigate class="underline">ترحيل العمليات</a>
                    <a href="{{ $deviceLocalPage }}" class="underline">فتحها من السيرفر</a>
                </span>
            </div>
        @endisset
        @if (! $isWorkspaceFrame && request()->routeIs('tenant.dashboard'))
            <x-ios-install-hint class="m-3 mb-0" />
        @endif
        {{ $slot }}
    </x-workspace-tabs>

    @include('layouts.partials.server-timing-badge')

    @persist('toast')
        <flux:toast.group>
            <flux:toast />
        </flux:toast.group>
    @endpersist

    @fluxScripts


</body>
</html>
