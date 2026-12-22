<?php

use App\Console\Commands\PushBranchSyncOperations;
use App\Models\BranchSyncOperation;
use App\Models\TenantSetting;
use App\Services\DesktopPosConnection;
use App\Services\DeviceRecords;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * «ترحيل العمليات» (desktop app only): every operation saved on this device, whether it reached the server,
 * and the button that uploads what waits.
 */
new class extends Component
{
    use WithPagination;

    /** waiting | synced | conflict | all */
    #[Url]
    public string $filter = 'waiting';

    public bool $uploading = false;

    /** How many operations waited when the running upload started. */
    public int $uploadTotal = 0;

    public ?string $errorMessage = null;

    public ?string $successMessage = null;

    public function mount(): void
    {
        abort_unless(app(DeviceRecords::class)->enabled(), 404);
    }

    private function tenantId(): int
    {
        return (int) (session('active_tenant_id') ?: auth()->user()->tenant_id);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<BranchSyncOperation> */
    private function operations()
    {
        return BranchSyncOperation::query()->where('tenant_id', $this->tenantId());
    }

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    /** «ترحيل الكل»: uploads batch after batch, so the page shows the progress in between. */
    public function upload(): void
    {
        $this->reset('errorMessage', 'successMessage');
        $this->uploadTotal = $this->operations()->where('status', 'pending')->count();
        $this->uploading = $this->uploadTotal > 0;
        if (! $this->uploading) {
            $this->successMessage = 'لا توجد عمليات تنتظر الترحيل.';

            return;
        }
        $this->js('$wire.uploadNext()');
    }

    public function uploadNext(): void
    {
        if (! $this->uploading) {
            return;
        }
        $before = $this->operations()->where('status', 'pending')->count();
        $exitCode = Artisan::call('branch-sync:push', ['--tenant' => $this->tenantId(), '--force' => true, '--no-interaction' => true]);
        $left = $this->operations()->where('status', 'pending')->count();
        if ($left > 0 && $left < $before) {
            $this->js('$wire.uploadNext()');

            return;
        }
        $this->uploading = false;
        if ($left > 0) {
            $this->errorMessage = $exitCode !== 0
                ? 'يلزم تسجيل الدخول من جديد والإنترنت متصل قبل الترحيل.'
                : Cache::get(PushBranchSyncOperations::LAST_FAILURE, 'لم تكتمل عملية الترحيل. حاول مرة أخرى.');

            return;
        }
        $refused = $this->operations()->whereIn('status', ['conflict', 'failed'])->count();
        if ($refused > 0) {
            $this->errorMessage = 'انتهى الترحيل، ورفض السيرفر '.$refused.' عملية. راجع السبب ثم أعد المحاولة.';
            $this->filter = 'conflict';
            $this->resetPage();

            return;
        }
        $this->successMessage = 'رُفعت كل العمليات ('.$this->uploadTotal.').';
    }

    /** Puts a refused operation back in the queue after its cause was fixed. */
    public function retry(int $id): void
    {
        $this->reset('errorMessage', 'successMessage');
        $this->operations()->whereIn('status', ['conflict', 'failed'])->findOrFail($id)
            ->forceFill(['status' => 'pending', 'processed_at' => null, 'last_error' => null])->save();
        $this->upload();
    }

    public function setUploadMode(string $mode): void
    {
        abort_unless(in_array($mode, ['auto', 'manual'], true), 422);
        TenantSetting::set($this->tenantId(), DeviceRecords::UPLOAD_MODE, $mode);
        app(DesktopPosConnection::class)->retry($this->tenantId(), (int) auth()->user()->branch_id);
    }

    public function render(): mixed
    {
        $counts = $this->operations()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $statuses = match ($this->filter) {
            'synced' => ['synced'],
            'conflict' => ['conflict', 'failed'],
            'all' => ['pending', 'processing', 'synced', 'conflict', 'failed'],
            default => ['pending', 'processing'],
        };

        return $this->view([
            'waiting' => (int) ($counts['pending'] ?? 0) + (int) ($counts['processing'] ?? 0),
            'synced' => (int) ($counts['synced'] ?? 0),
            'refused' => (int) ($counts['conflict'] ?? 0) + (int) ($counts['failed'] ?? 0),
            'lastUpload' => $this->operations()->where('status', 'synced')->latest('processed_at')->first()?->processed_at,
            'manual' => app(DeviceRecords::class)->uploadsManually($this->tenantId()),
            'rows' => $this->operations()->whereIn('status', $statuses)->latest('id')->paginate(25),
        ])->layout('layouts::tenant');
    }
};
?>

<flux:main class="bg-wp-bg p-2! sm:p-3!" dir="rtl" data-device-upload-page>
    <div class="mx-auto max-w-[1200px] space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-wp-border bg-(--ui-surface) px-3 py-3 shadow-sm">
            <div>
                <h1 class="text-base font-black text-wp-text">ترحيل العمليات</h1>
                <p class="text-sm text-wp-text-muted">
                    @if ($waiting > 0)
                        {{ $waiting }} عملية محفوظة على هذا الجهاز ولم تصل إلى السيرفر بعد.
                    @else
                        كل العمليات المقبولة وصلت إلى السيرفر.
                    @endif
                    @if ($lastUpload) آخر رفع: <span dir="ltr">{{ $lastUpload->format('Y-m-d H:i') }}</span> @endif
                </p>
            </div>
            <button type="button" wire:click="upload" wire:loading.attr="disabled" wire:target="upload,uploadNext,retry" @disabled($uploading || $waiting === 0)
                data-upload-all class="wp-btn wp-btn-save px-5">
                <flux:icon.cloud-arrow-up class="size-4" />
                @if ($uploading) جارٍ الترحيل {{ $uploadTotal - $waiting }} / {{ $uploadTotal }} @else ترحيل الكل @endif
            </button>
        </div>

        @if ($errorMessage)
            <div role="alert" class="rounded-lg border border-(--ui-danger)/30 bg-(--ui-danger-soft) px-3 py-2 text-sm font-bold text-(--ui-danger-text)" data-upload-error>{{ $errorMessage }}</div>
        @endif
        @if ($successMessage)
            <div role="status" class="rounded-lg border border-(--ui-success)/30 bg-(--ui-success-soft) px-3 py-2 text-sm font-bold text-(--ui-success-text)" data-upload-success>{{ $successMessage }}</div>
        @endif

        <fieldset class="rounded-lg border border-wp-border bg-(--ui-surface) px-3 py-3 shadow-sm">
            <legend class="px-1 text-sm font-black text-wp-text">متى تُرفع العمليات؟</legend>
            <div class="grid gap-2 sm:grid-cols-2">
                @foreach (['auto' => ['تلقائياً', 'تُرفع خلال ثوانٍ كلما توفر الإنترنت.'], 'manual' => ['عند الضغط على «ترحيل الكل» فقط', 'تبقى على الجهاز حتى ترفعها، مثلاً آخر النهار.']] as $mode => [$label, $hint])
                    <label class="flex cursor-pointer items-start gap-2 rounded-md border border-wp-border px-3 py-2">
                        <input type="radio" name="upload-mode" class="mt-1" wire:click="setUploadMode('{{ $mode }}')" @checked(($mode === 'manual') === $manual) data-upload-mode="{{ $mode }}">
                        <span><span class="block text-sm font-bold text-wp-text">{{ $label }}</span><span class="block text-sm text-wp-text-muted">{{ $hint }}</span></span>
                    </label>
                @endforeach
            </div>
        </fieldset>

        <div class="flex flex-wrap items-center gap-2">
            @foreach (['waiting' => 'بانتظار الرفع ('.$waiting.')', 'conflict' => 'مرفوضة ('.$refused.')', 'synced' => 'رُفعت ('.$synced.')', 'all' => 'الكل'] as $key => $label)
                <button type="button" wire:click="$set('filter', '{{ $key }}')" aria-pressed="{{ $filter === $key ? 'true' : 'false' }}"
                    @class(['wp-btn wp-btn-sm', 'wp-btn-primary' => $filter === $key, 'wp-btn-secondary' => $filter !== $key])>{{ $label }}</button>
            @endforeach
        </div>

        <div class="overflow-x-auto rounded-lg border border-wp-border bg-(--ui-surface) shadow-sm">
            <table class="w-full text-right text-sm">
                <thead class="bg-(--ui-surface-alt) text-wp-text-muted">
                    <tr><th class="px-3 py-2">العملية</th><th class="px-3 py-2">الرقم / الاسم</th><th class="px-3 py-2">المبلغ</th><th class="px-3 py-2">وقت الحفظ</th><th class="px-3 py-2">الحالة</th></tr>
                </thead>
                <tbody>
                    @forelse ($rows as $operation)
                        @php $about = \App\Services\DeviceRecords::describe($operation); @endphp
                        <tr wire:key="operation-{{ $operation->id }}" class="border-t border-wp-border align-top" data-operation="{{ $operation->operation_uuid }}">
                            <td class="px-3 py-2 font-bold text-wp-text">{{ $about['type'] }}</td>
                            <td class="px-3 py-2">{{ $about['title'] ?: '—' }}</td>
                            <td class="px-3 py-2" dir="ltr">{{ $about['amount'] === null ? '—' : number_format($about['amount'], 2) }}</td>
                            <td class="whitespace-nowrap px-3 py-2" dir="ltr">{{ $operation->created_at->format('Y-m-d H:i') }}</td>
                            <td class="px-3 py-2">
                                @if ($operation->status === 'synced')
                                    <span class="font-bold text-(--ui-success-text)">رُفعت</span>
                                    <span class="text-wp-text-muted" dir="ltr">{{ $operation->processed_at?->format('m-d H:i') }}</span>
                                @elseif (in_array($operation->status, ['conflict', 'failed'], true))
                                    <span class="font-bold text-(--ui-danger-text)">مرفوضة</span>
                                    <p class="text-(--ui-danger-text)">{{ $operation->last_error }}</p>
                                    <button type="button" wire:click="retry({{ $operation->id }})" wire:loading.attr="disabled" @disabled($uploading) class="wp-btn wp-btn-sm wp-btn-secondary mt-1">إعادة المحاولة</button>
                                @else
                                    <span class="font-bold text-(--ui-warning-text)">بانتظار الرفع</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-3 py-8 text-center text-wp-text-muted">{{ $filter === 'waiting' ? 'لا شيء ينتظر الرفع.' : 'لا توجد عمليات هنا.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $rows->links() }}
    </div>
</flux:main>
