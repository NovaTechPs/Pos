@if (config('branch-sync.mode') === 'edge')
    <details data-pos-connection-status data-connection-state="{{ $connectionState }}" @if(config('app.desktop')) wire:poll.10s.visible="refreshLiveData" @endif class="relative" dir="rtl">
        <summary @class([
            'flex cursor-pointer items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-bold',
            'border-(--ui-success)/30 bg-(--ui-success-soft) text-(--ui-success-text)' => $connectionState === 'online',
            'border-(--ui-border-strong) bg-(--ui-surface-sunken) text-(--ui-text-secondary)' => $connectionState === 'manual_offline',
            'border-(--ui-warning)/30 bg-(--ui-warning-soft) text-(--ui-warning-text)' => ! in_array($connectionState, ['online', 'manual_offline'], true),
        ])>
            <span aria-hidden="true">●</span>
            <span>{{ match($connectionState) {
                'online' => 'متصل بالسيرفر',
                'pending' => 'بانتظار المزامنة',
                'manual_offline' => 'دون اتصال (يدوي)',
                'update_required' => 'يلزم تحديث الاتصال',
                'unauthorized' => 'يلزم تسجيل الدخول',
                default => 'دون اتصال',
            } }}</span>
            @if ($pendingSyncOperations > 0)
                <span>({{ $pendingSyncOperations }})</span>
            @endif
            @if ($conflictedSyncOperations > 0)
                <span class="text-(--ui-danger-text)"><flux:icon.exclamation-triangle class="inline size-4 align-text-bottom" aria-hidden="true" /> {{ $conflictedSyncOperations }}</span>
            @endif
            <span aria-hidden="true">⌄</span>
        </summary>
        <div class="absolute end-0 top-full z-[70] mt-2 w-80 max-w-[calc(100vw-2rem)] rounded-lg border border-(--ui-border) bg-(--ui-surface) p-3 text-xs text-(--ui-text-secondary) shadow-lg" role="status">
            <p>{{ match($connectionState) {
                'online' => 'بيانات مباشرة وحفظ فوري على السيرفر.',
                'pending' => 'توجد عمليات محلية بانتظار التأكيد أو المراجعة.',
                'manual_offline' => 'اخترت العمل دون اتصال. البيع مستمر من البيانات المحفوظة، وتُحفظ الفواتير محلياً حتى تعود للاتصال.',
                'update_required' => 'الوضع المحلي · يلزم تحديث الموقع لتفعيل البيانات المباشرة.',
                'unauthorized' => 'أعد تسجيل الدخول لتجديد الاتصال بالسيرفر.',
                'unavailable' => 'السيرفر غير متاح حاليًا؛ العمل على البيانات المحلية.',
                default => 'لا يوجد اتصال بالإنترنت؛ العمل على آخر بيانات محفوظة محليًا، وتُعاد المحاولة تلقائيًا.',
            } }}</p>
            <p class="mt-2">{{ $pendingSyncOperations }} بانتظار المزامنة</p>
            @if (app(\App\Services\DeviceRecords::class)->uploadsManually((int) $this->tenantId()))
                <p class="mt-2 font-bold" data-pos-manual-upload>لا تُرفع العمليات إلا من شاشة «ترحيل العمليات».</p>
            @endif
            @if ($conflictedSyncOperations > 0)
                <p class="mt-2 font-bold text-(--ui-danger-text)">{{ $conflictedSyncOperations }} تعارض للمراجعة</p>
            @endif
            <div class="mt-3 flex flex-wrap gap-2">
                <a href="{{ route('tenant.device-upload') }}" wire:navigate data-pos-upload-page class="rounded-lg border border-(--ui-border-strong) bg-(--ui-surface) px-3 py-1.5 font-bold text-(--ui-text)">ترحيل العمليات</a>
                @if ($connectionState === 'manual_offline')
                    <button type="button" data-pos-go-online wire:click="setManualOffline(false)" wire:loading.attr="disabled" wire:target="setManualOffline" class="rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft) px-3 py-1.5 font-bold text-(--ui-success-text)">العودة للاتصال والمزامنة</button>
                @else
                    <button type="button" wire:click="refreshLiveData" wire:loading.attr="disabled" wire:target="refreshLiveData" class="rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) px-3 py-1.5 font-bold text-(--ui-primary-text)">{{ app(\App\Services\DeviceRecords::class)->uploadsManually((int) $this->tenantId()) ? 'تحديث البيانات' : 'مزامنة الآن' }}</button>
                    @if (config('app.desktop'))
                        <button type="button" data-pos-go-offline wire:click="setManualOffline(true)" wire:loading.attr="disabled" wire:target="setManualOffline" class="rounded-lg border border-(--ui-border-strong) bg-(--ui-surface-alt) px-3 py-1.5 font-bold text-(--ui-text)">العمل دون اتصال</button>
                    @endif
                @endif
            </div>
        </div>
    </details>
@endif
