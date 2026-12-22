<?php

use App\Services\StandaloneLicense;
use App\Services\StandaloneStore;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Standalone desktop mode: the subscription of this computer. Shows the machine code the owner sends to the
 * WaslaPOS team and takes the activation code they send back; it works without internet.
 */
new #[Layout('layouts::auth')] #[Title('تفعيل الاشتراك')] class extends Component
{
    public string $code = '';

    public ?string $successMessage = null;

    /** Runs before every action too: only the main device itself may use this page. */
    public function boot(): void
    {
        abort_unless(app(StandaloneStore::class)->onMainDevice(request()), 403);
    }

    public function mount(): void
    {
        abort_unless(app(StandaloneStore::class)->enabled(), 404);
    }

    public function activate(): void
    {
        $this->validate(['code' => ['required', 'string', 'max:500']], attributes: ['code' => 'كود التفعيل']);
        try {
            $expiresOn = app(StandaloneLicense::class)->activate($this->code);
        } catch (RuntimeException $exception) {
            $this->addError('code', $exception->getMessage());

            return;
        }
        $this->reset('code');
        $this->successMessage = 'تم التفعيل. الاشتراك يعمل حتى '.$expiresOn->format('Y-m-d').'.';
    }

    public function with(): array
    {
        $license = app(StandaloneLicense::class);

        return ['status' => $license->status(), 'machineCode' => $license->machineCode()];
    }
};
?>

<div class="flex flex-col gap-6" dir="rtl" data-standalone-license>
    <x-auth-header title="تفعيل الاشتراك" description="أرسل رمز الجهاز لفريق WaslaPOS، وأدخل كود التفعيل الذي يصلك. لا يلزم إنترنت." />

    @if ($status['state'] === 'expired')
        <flux:callout variant="danger" icon="lock-closed" data-license-expired>
            انتهى الاشتراك في {{ $status['expires_on']->format('Y-m-d') }}. بياناتك محفوظة على الجهاز، وتعود الصفحات بعد التفعيل.
        </flux:callout>
    @elseif ($status['state'] === 'trial')
        <flux:callout variant="warning" icon="clock">
            فترة تجريبية: باقٍ {{ $status['days_left'] }} يوم (حتى {{ $status['expires_on']->format('Y-m-d') }}).
        </flux:callout>
    @else
        <flux:callout variant="success" icon="check-circle">
            الاشتراك فعّال حتى {{ $status['expires_on']->format('Y-m-d') }} (باقٍ {{ $status['days_left'] }} يوم).
        </flux:callout>
    @endif

    <div class="flex flex-col gap-2">
        <flux:label>رمز الجهاز</flux:label>
        <div class="flex items-center gap-2">
            <code class="flex-1 rounded-lg border border-zinc-200 bg-zinc-50 px-3 py-2 text-center font-mono text-lg tracking-widest dark:border-zinc-700 dark:bg-zinc-800" dir="ltr" data-machine-code>{{ $machineCode }}</code>
            <flux:button icon="clipboard" x-data x-on:click="navigator.clipboard.writeText('{{ $machineCode }}'); $el.blur()" aria-label="نسخ" />
        </div>
    </div>

    <form wire:submit="activate" class="flex flex-col gap-4">
        <flux:textarea wire:model="code" label="كود التفعيل" rows="3" dir="ltr" class="font-mono" required />
        @if ($successMessage)
            <p class="text-sm font-bold text-green-700 dark:text-green-400" role="status">{{ $successMessage }}</p>
        @endif
        <flux:button variant="primary" type="submit" class="w-full">تفعيل</flux:button>
    </form>

    @if ($status['state'] !== 'expired')
        <flux:link :href="route('tenant.dashboard')" class="text-center text-sm">العودة إلى البرنامج</flux:link>
    @endif
</div>
