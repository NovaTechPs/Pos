<!DOCTYPE html>
<html dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark" data-theme="{{ $appTheme }}">
    <head>
        @include('layouts.partials.head')
    </head>
    <body class="app-responsive min-h-screen bg-(--ui-surface-alt) text-(--ui-text)" dir="rtl">

        <!-- هيدر المتجر المخصص للزبائن -->
        <header class="sticky top-0 z-40 bg-(--ui-surface) border-b border-(--ui-border)">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between">

                <!-- شعار / اسم المتجر -->
                <div class="flex items-center gap-3">
                    <div class="p-2 bg-(--ui-success)/10 rounded-lg text-(--ui-success-text)">
                        <flux:icon icon="building-storefront" class="size-6" />
                    </div>
                    <div>
                        <flux:heading size="lg" class="font-bold">
                            {{ $title ?? 'المتجر الإلكتروني' }}
                        </flux:heading>
                    </div>
                </div>

                <!-- زر العودة أو الدعم إذا لزم الأمر -->
                <div class="flex items-center gap-3">
                    <flux:badge variant="subtle" class="hidden sm:inline-flex">
                        تسوق آمن ومباشر
                    </flux:badge>
                </div>

            </div>
        </header>

        <!-- المحتوى الرئيسي للصفحة -->
        <main class="py-8">
            {{ $slot }}
        </main>

        <!-- فوتر بسيط للمتجر -->
        <footer class="border-t border-(--ui-border) bg-(--ui-surface) py-6 text-center text-xs text-(--ui-text-muted)">
            <div class="max-w-7xl mx-auto px-4">
                جميع الحقوق محفوظة © {{ date('Y') }} - {{ $title ?? 'المتجر' }}
            </div>
        </footer>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
