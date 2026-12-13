<?php

use App\Models\Tenant;
use App\Models\TenantSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Exchange Rates')] class extends Component
{
    #[Locked]
    public int $tenantId = 0;

    public string $jodToIlsRate = '';

    public string $usdToIlsRate = '';

    public string $amountToConvert = '100';

    public string $sourceCurrency = 'JOD';

    public string $ratesUpdatedAt = '';

    public function mount(): void
    {
        $tenant = $this->authorizedTenant();

        $this->tenantId = (int) $tenant->id;
        $this->jodToIlsRate = (string) TenantSetting::get($tenant->id, 'currency_rate_jod_to_ils', '');
        $this->usdToIlsRate = (string) TenantSetting::get($tenant->id, 'currency_rate_usd_to_ils', '');
        $this->ratesUpdatedAt = (string) TenantSetting::get($tenant->id, 'currency_rates_updated_at', '');
    }

    public function saveRates(): void
    {
        $tenant = $this->authorizedTenant();
        $validated = $this->validate([
            'jodToIlsRate' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'usdToIlsRate' => ['required', 'numeric', 'gt:0', 'max:100000'],
        ]);

        DB::transaction(function () use ($tenant, $validated): void {
            TenantSetting::set($tenant->id, 'currency_rate_jod_to_ils', number_format((float) $validated['jodToIlsRate'], 4, '.', ''));
            TenantSetting::set($tenant->id, 'currency_rate_usd_to_ils', number_format((float) $validated['usdToIlsRate'], 4, '.', ''));
        });

        session()->flash('message', 'تم حفظ أسعار الصرف / Exchange rates saved.');
    }

    public function updateRatesFromApi(): void
    {
        $tenant = $this->authorizedTenant();
        $appId = config('services.open_exchange_rates.app_id');

        if (! is_string($appId) || trim($appId) === '') {
            session()->flash('error', 'أضف OPEN_EXCHANGE_RATES_APP_ID إلى إعدادات الخادم أولًا / Configure the API key on the server first.');

            return;
        }

        try {
            $response = Http::acceptJson()
                ->connectTimeout(5)
                ->timeout(10)
                ->get(rtrim((string) config('services.open_exchange_rates.base_url'), '/').'/latest.json', [
                    'app_id' => $appId,
                    'symbols' => 'ILS,JOD',
                ])
                ->throw()
                ->json();
        } catch (\Throwable) {
            session()->flash('error', 'تعذر جلب أسعار الصرف الآن. بقيت الأسعار المحفوظة كما هي / Could not fetch rates. Saved rates are unchanged.');

            return;
        }

        $usdToIls = data_get($response, 'rates.ILS');
        $usdToJod = data_get($response, 'rates.JOD');
        $timestamp = data_get($response, 'timestamp');

        if (! is_numeric($usdToIls) || (float) $usdToIls <= 0 || ! is_numeric($usdToJod) || (float) $usdToJod <= 0 || ! is_numeric($timestamp)) {
            session()->flash('error', 'استجابة مزود الأسعار غير صالحة. بقيت الأسعار المحفوظة كما هي / Invalid API response. Saved rates are unchanged.');

            return;
        }

        $this->usdToIlsRate = number_format((float) $usdToIls, 4, '.', '');
        $this->jodToIlsRate = number_format((float) $usdToIls / (float) $usdToJod, 4, '.', '');
        $this->ratesUpdatedAt = now()->setTimestamp((int) $timestamp)->toIso8601String();

        DB::transaction(function () use ($tenant): void {
            TenantSetting::set($tenant->id, 'currency_rate_jod_to_ils', $this->jodToIlsRate);
            TenantSetting::set($tenant->id, 'currency_rate_usd_to_ils', $this->usdToIlsRate);
            TenantSetting::set($tenant->id, 'currency_rates_updated_at', $this->ratesUpdatedAt);
            TenantSetting::set($tenant->id, 'currency_rates_provider', 'open_exchange_rates');
        });

        session()->flash('message', 'تم تحديث الأسعار من Open Exchange Rates / Rates updated from Open Exchange Rates.');
    }

    private function authorizedTenant(): Tenant
    {
        $user = auth()->user();
        abort_unless($user?->hasPermission('currency_rates.manage'), 403);

        return Tenant::query()
            ->whereKey($this->tenantId ?: session('active_tenant_id'))
            ->where(function ($query) use ($user): void {
                $query->where('owner_id', $user->id)
                    ->orWhere('id', $user->tenant_id);
            })
            ->firstOrFail();
    }
};
?>

<div class="mx-auto max-w-6xl space-y-6" dir="rtl">
    <header class="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-6 shadow-sm">
        <div class="flex items-start gap-4">
            <span class="flex size-12 shrink-0 items-center justify-center rounded-lg bg-(--ui-success-soft) text-(--ui-success-text)">
                <flux:icon name="currency-dollar" class="size-6" />
            </span>
            <div>
                <flux:heading size="xl">أسعار الصرف / Exchange Rates</flux:heading>
                <flux:subheading class="mt-1">احفظ سعر التحويل الذي تعتمده، واستخدم المحوّل لحساب المبلغ بالشيكل بسرعة.</flux:subheading>
            </div>
        </div>
        @if (auth()->user()?->hasPermission('store.settings.manage'))
            <a href="{{ route('store.settings') }}" wire:navigate class="text-sm font-bold text-(--ui-primary-text) underline">إعدادات المتجر / Store settings</a>
        @endif
    </header>

    @if (session('message'))
        <div role="status" class="rounded-xl border border-(--ui-success)/30 bg-(--ui-success-soft) px-4 py-3 text-sm font-bold text-(--ui-success-text)">
            {{ session('message') }}
        </div>
    @endif

    @if (session('error'))
        <div role="alert" class="rounded-xl border border-(--ui-warning)/30 bg-(--ui-warning-soft) px-4 py-3 text-sm font-bold text-(--ui-warning-text)">
            {{ session('error') }}
        </div>
    @endif

    <div class="grid items-start gap-6 lg:grid-cols-5">
        <form wire:submit="saveRates" class="space-y-5 rounded-lg border border-(--ui-border) bg-(--ui-surface) p-6 shadow-sm lg:col-span-3">
            <div>
                <h2 class="text-lg font-black text-(--ui-text) dark:text-white">أسعار التحويل إلى الشيكل / Rates to ILS</h2>
                <p class="mt-1 text-sm text-(--ui-text-muted)">حدّث السعر من المصدر أو أدخل السعر المعتمد في المحل يدويًا. آخر سعر محفوظ يعمل دون اتصال.</p>
            </div>

            <label class="block space-y-2 text-sm font-bold text-(--ui-text-secondary)">
                <span class="flex items-center justify-between gap-3"><span>1 دينار أردني (JOD) يساوي</span><span class="text-xs text-(--ui-text-muted)">شيكل (ILS)</span></span>
                <div class="relative">
                    <input type="number" min="0.0001" max="100000" step="0.0001" inputmode="decimal" dir="ltr" wire:model.live.debounce.200ms="jodToIlsRate" class="w-full rounded-xl border-(--ui-border-strong) py-3 pe-16 text-left font-mono text-lg font-black" placeholder="مثال: 5.10">
                    <span class="pointer-events-none absolute inset-y-0 end-4 flex items-center text-sm font-black text-(--ui-text-muted)">₪ / JD</span>
                </div>
                @error('jodToIlsRate') <span class="block text-xs font-semibold text-(--ui-danger-text)">أدخل سعرًا أكبر من صفر / Enter a rate greater than zero.</span> @enderror
            </label>

            <label class="block space-y-2 text-sm font-bold text-(--ui-text-secondary)">
                <span class="flex items-center justify-between gap-3"><span>1 دولار أمريكي (USD) يساوي</span><span class="text-xs text-(--ui-text-muted)">شيكل (ILS)</span></span>
                <div class="relative">
                    <input type="number" min="0.0001" max="100000" step="0.0001" inputmode="decimal" dir="ltr" wire:model.live.debounce.200ms="usdToIlsRate" class="w-full rounded-xl border-(--ui-border-strong) py-3 pe-16 text-left font-mono text-lg font-black" placeholder="مثال: 3.70">
                    <span class="pointer-events-none absolute inset-y-0 end-4 flex items-center text-sm font-black text-(--ui-text-muted)">₪ / USD</span>
                </div>
                @error('usdToIlsRate') <span class="block text-xs font-semibold text-(--ui-danger-text)">أدخل سعرًا أكبر من صفر / Enter a rate greater than zero.</span> @enderror
            </label>

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-(--ui-border) pt-4">
                <p class="max-w-md text-xs leading-5 text-(--ui-text-muted)">هذه الأسعار مرجعية للمحوّل. حفظها لا يغيّر أسعار المنتجات أو أرصدة الفواتير السابقة.</p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" wire:click="updateRatesFromApi" wire:loading.attr="disabled" class="inline-flex items-center gap-2 rounded-xl border border-(--ui-primary)/30 px-4 py-3 text-sm font-black text-(--ui-primary-text) hover:bg-(--ui-primary-soft) disabled:opacity-60">
                        <flux:icon name="arrow-path" class="size-4" />
                        <span wire:loading.remove wire:target="updateRatesFromApi">تحديث من الإنترنت / Update online</span>
                        <span wire:loading wire:target="updateRatesFromApi">جارٍ التحديث… / Updating…</span>
                    </button>
                    <button type="submit" wire:loading.attr="disabled" class="inline-flex items-center gap-2 rounded-xl bg-(--ui-primary) px-5 py-3 text-sm font-black text-white hover:bg-(--ui-primary-hover) disabled:opacity-60">
                    <flux:icon name="check" class="size-4" />
                    <span wire:loading.remove>حفظ الأسعار / Save rates</span>
                    <span wire:loading>جارٍ الحفظ… / Saving…</span>
                    </button>
                </div>
            </div>
            <p class="text-xs text-(--ui-text-muted)">@if ($ratesUpdatedAt) آخر تحديث من المصدر: {{ \Illuminate\Support\Carbon::parse($ratesUpdatedAt)->format('Y-m-d H:i') }} @else الأسعار لم تُحدّث من المصدر بعد @endif / Last provider update: {{ $ratesUpdatedAt ?: 'Never' }}</p>
        </form>

        <section class="overflow-hidden rounded-lg border border-(--ui-primary)/30 bg-(--ui-primary-soft) shadow-sm lg:col-span-2">
            <div class="border-b border-(--ui-primary)/30 p-6">
                <span class="text-xs font-black uppercase tracking-wider text-(--ui-primary-text)">محول سريع / Quick converter</span>
                <h2 class="mt-2 text-lg font-black text-(--ui-text) dark:text-white">كم يساوي المبلغ بالشيكل؟</h2>
            </div>
            <div class="space-y-4 p-6">
                <label class="block space-y-2 text-sm font-bold text-(--ui-text-secondary)">
                    المبلغ / Amount
                    <input type="number" min="0" step="0.01" inputmode="decimal" dir="ltr" wire:model.live.debounce.150ms="amountToConvert" class="w-full rounded-xl border-(--ui-primary)/30 bg-(--ui-surface) py-3 text-left font-mono text-xl font-black">
                </label>
                <label class="block space-y-2 text-sm font-bold text-(--ui-text-secondary)">
                    العملة / Currency
                    <select wire:model.live="sourceCurrency" class="w-full rounded-xl border-(--ui-primary)/30 bg-(--ui-surface) py-3 text-sm font-bold">
                        <option value="JOD">دينار أردني (JOD)</option>
                        <option value="USD">دولار أمريكي (USD)</option>
                    </select>
                </label>
                @php
                    $conversionRate = (float) ($sourceCurrency === 'JOD' ? $jodToIlsRate : $usdToIlsRate);
                    $convertedAmount = is_numeric($amountToConvert) && (float) $amountToConvert >= 0 && $conversionRate > 0
                        ? (float) $amountToConvert * $conversionRate
                        : null;
                @endphp
                <div class="rounded-lg bg-(--ui-surface) p-5">
                    <p class="text-xs font-bold text-(--ui-text-muted)">المبلغ بالشيكل / Amount in ILS</p>
                    @if ($convertedAmount !== null)
                        <p class="mt-2 font-mono text-3xl font-black text-(--ui-primary-text)" dir="ltr">₪ {{ number_format($convertedAmount, 2) }}</p>
                        <p class="mt-2 text-xs text-(--ui-text-muted)">على سعر {{ number_format($conversionRate, 4) }} شيكل لكل {{ $sourceCurrency }}.</p>
                    @else
                        <p class="mt-2 text-sm font-bold text-(--ui-warning-text)">احفظ سعر هذه العملة أولًا لعرض التحويل.</p>
                    @endif
                </div>
            </div>
        </section>
    </div>
</div>
