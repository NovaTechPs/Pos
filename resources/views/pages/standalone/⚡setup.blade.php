<?php

use App\Concerns\PasswordValidationRules;
use App\Services\StandaloneStore;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Standalone desktop mode: the first screen of a new device. Creates the store, its first branch and its
 * owner on this computer, without internet, then signs the owner in.
 */
new #[Layout('layouts::auth')] #[Title('إعداد المحل')] class extends Component
{
    use PasswordValidationRules;

    public string $store_name = '';

    public string $branch_name = 'الفرع الرئيسي';

    public string $owner_name = '';

    public string $email = '';

    public string $password = '';

    public string $password_confirmation = '';

    /** Runs before every action too: only the main device itself may use this page. */
    public function boot(): void
    {
        abort_unless(app(StandaloneStore::class)->onMainDevice(request()), 403);
    }

    public function mount(): void
    {
        abort_unless(app(StandaloneStore::class)->needsSetup(), 404);
    }

    public function create(): void
    {
        $store = app(StandaloneStore::class);
        abort_unless($store->needsSetup(), 404);
        $data = $this->validate([
            'store_name' => ['required', 'string', 'max:191'],
            'branch_name' => ['required', 'string', 'max:191'],
            'owner_name' => ['required', 'string', 'max:191'],
            'email' => ['required', 'email', 'max:191'],
            'password' => $this->passwordRules(),
        ], attributes: [
            'store_name' => 'اسم المحل', 'branch_name' => 'اسم الفرع', 'owner_name' => 'اسم المالك',
            'email' => 'البريد الإلكتروني', 'password' => 'كلمة المرور',
        ]);

        Auth::login($store->create($data), true);
        session()->regenerate();

        $this->redirectRoute('tenant.dashboard');
    }
};
?>

<div class="flex flex-col gap-6" dir="rtl" data-standalone-setup>
    <x-auth-header title="إعداد المحل" description="هذه نسخة مستقلة تعمل على هذا الجهاز بدون إنترنت. أنشئ محلك وحساب المالك للبدء." />

    <form wire:submit="create" class="flex flex-col gap-5">
        <flux:input wire:model="store_name" label="اسم المحل" required autofocus />
        <flux:input wire:model="branch_name" label="اسم الفرع" required />
        <flux:input wire:model="owner_name" label="اسم المالك" required autocomplete="name" />
        <flux:input wire:model="email" label="البريد الإلكتروني (للدخول)" type="email" required autocomplete="email" placeholder="email@example.com" />
        <flux:input wire:model="password" label="كلمة المرور" type="password" required autocomplete="new-password" viewable />
        <flux:input wire:model="password_confirmation" label="تأكيد كلمة المرور" type="password" required autocomplete="new-password" viewable />

        <flux:callout variant="warning" icon="exclamation-triangle" class="text-sm">
            البيانات تُحفظ على هذا الجهاز فقط. خذ نسخة احتياطية إلى فلاشة بانتظام من قائمة WaslaPOS.
        </flux:callout>

        <flux:button variant="primary" type="submit" class="w-full">
            <span wire:loading.remove wire:target="create">إنشاء المحل والدخول</span>
            <span wire:loading wire:target="create">جارٍ الإنشاء…</span>
        </flux:button>
    </form>
</div>
