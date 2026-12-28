<x-layouts::auth :title="$needsSetup ? 'إعداد المحل' : 'تفعيل الاشتراك'">
    <div class="flex flex-col gap-6" dir="rtl" data-standalone-main-device>
        @if ($needsSetup)
            <x-auth-header title="المحل غير جاهز بعد" description="أكمل إعداد المحل على الجهاز الرئيسي نفسه، ثم اضغط «إعادة المحاولة» هنا." />
        @else
            <x-auth-header title="التفعيل من الجهاز الرئيسي" description="الاشتراك يُفعَّل على الجهاز الرئيسي نفسه من قائمة WaslaPOS ← تفعيل الاشتراك، ثم اضغط «إعادة المحاولة» هنا." />
        @endif

        <flux:button variant="primary" class="w-full" :href="route('login')">إعادة المحاولة</flux:button>
    </div>
</x-layouts::auth>
