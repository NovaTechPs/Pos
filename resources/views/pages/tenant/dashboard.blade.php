<x-layouts::tenant :title="__('Dashboard')">
    <flux:main>
        <div class="min-h-[calc(100vh-5rem)] overflow-hidden bg-(--ui-bg) px-4 py-5 sm:px-6 lg:px-8">
            <div class="mx-auto flex w-full max-w-7xl flex-col gap-4">
                @php
                    $balanceCheck = auth()->user()?->isTenantOwner()
                        ? app(\App\Services\PartyBalanceCheck::class)->lastResult((int) auth()->user()->tenant_id)
                        : null;
                @endphp
                @if ($balanceCheck && $balanceCheck['count'] > 0)
                    <section data-party-balance-alert role="alert" class="rounded-lg border border-(--ui-warning)/40 bg-(--ui-warning-soft) p-4 text-(--ui-text) shadow-(--ui-shadow-xs)" dir="rtl">
                        <h2 class="text-sm font-black">⚠ {{ $balanceCheck['count'] }} {{ $balanceCheck['count'] === 1 ? 'طرف رصيده' : 'أطراف أرصدتها' }} لا {{ $balanceCheck['count'] === 1 ? 'يطابق' : 'تطابق' }} كشف الحساب</h2>
                        <p class="mt-1 text-xs leading-6">
                            الفحص الأسبوعي · آخر فحص {{ \Illuminate\Support\Carbon::parse($balanceCheck['checked_at'])->locale('ar')->diffForHumans() }}.
                            لم يُعدَّل أي رصيد تلقائياً: افتح كشف الحساب لكل طرف وراجعه، ثم استخدم «تسوية الرصيد» من صفحة الزباين إن كان الكشف صحيحاً.
                        </p>
                        <ul class="mt-3 grid gap-1.5 text-xs sm:grid-cols-2">
                            @foreach (array_slice($balanceCheck['differences'], 0, 10) as $difference)
                                <li class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-(--ui-surface)/70 px-3 py-2">
                                    <a href="{{ route('tenant.reports', ['report' => 'statement', 'party_id' => $difference['id'], 'party_type' => 'all']) }}" class="font-bold text-(--ui-primary-text) underline-offset-2 hover:underline">{{ $difference['name'] }}</a>
                                    <span class="font-mono">المسجل {{ number_format($difference['stored'], 2) }} · الكشف {{ number_format($difference['statement'], 2) }}</span>
                                </li>
                            @endforeach
                        </ul>
                        @if ($balanceCheck['count'] > 10)
                            <p class="mt-2 text-xs font-bold">و{{ $balanceCheck['count'] - 10 }} أطراف أخرى.</p>
                        @endif
                        <a href="{{ route('tenant.balance-check') }}" wire:navigate data-party-balance-check-link class="mt-3 inline-flex rounded-lg bg-(--ui-surface) px-3 py-1.5 text-xs font-black text-(--ui-primary-text) hover:underline">افتح «مطابقة الأرصدة» لمعرفة السبب والتصحيح ←</a>
                    </section>
                @endif
                {{-- Managers get the live dashboard; everyone else keeps the welcome page. --}}
                @if (auth()->user()?->tenant_id && auth()->user()->can('reports.analytics') && auth()->user()->can('reports.profit') && \App\Models\TenantSetting::getBool((int) auth()->user()->tenant_id, 'show_home_dashboard'))
                    <livewire:pages::tenant.home-dashboard />
                @else
                {{-- Wasla UI: a flat navy banner and three flat cards, the same KPI card as the managers' dashboard. --}}
                <section data-welcome-hero class="relative isolate overflow-hidden rounded-lg bg-(--ui-nav-bg) px-6 py-6 text-white sm:px-8 dark:ring-1 dark:ring-(--ui-border)">
                    <div aria-hidden="true" class="pointer-events-none absolute -end-24 -top-24 -z-10 size-72 rounded-full bg-(--ui-primary)/25 blur-3xl"></div>

                    <span class="inline-flex items-center gap-2 rounded-full border border-white/15 px-2.5 py-1 text-xs font-semibold text-(--ui-nav-text)">
                        <span class="size-1.5 rounded-full bg-(--ui-teal-400)"></span>
                        {{ __('Your store at a glance') }}
                    </span>
                    <h1 class="mt-3 text-2xl font-bold sm:text-3xl">{{ __('Welcome to your dashboard') }}</h1>
                    <p class="mt-2 max-w-xl text-sm leading-6 text-(--ui-nav-text)">{{ __('A clear view of today’s activity, with your most important tools close at hand.') }}</p>

                    <div class="mt-5 flex flex-wrap gap-2">
                        @can('pos.view')
                            <a href="{{ route('tenant.pos') }}" wire:navigate class="ui-btn ui-btn-lg border-white bg-white text-(--ui-blue-900) hover:bg-(--ui-blue-50)">
                                <flux:icon.calculator />
                                {{ __('Open point of sale') }}
                            </a>
                        @endcan

                        @can('sales_invoices.view')
                            <a href="{{ route('tenant.sale-invoices') }}" wire:navigate class="ui-btn ui-btn-lg border-white/25 bg-white/10 text-white hover:bg-white/15">
                                <flux:icon.receipt-percent />
                                {{ __('Browse invoices') }}
                            </a>
                        @endcan
                    </div>
                </section>

                <section aria-label="{{ __('Today at a glance') }}" class="grid gap-3 md:grid-cols-3" data-welcome-cards>
                    <article class="ui-card ui-kpi">
                        <div class="ui-kpi-top">
                            <span class="ui-kpi-label">{{ __('Total sales today') }}</span>
                            <span class="ui-icon-tile"><flux:icon.banknotes /></span>
                        </div>
                        <div class="ui-kpi-value ui-num" dir="ltr">₪0.00</div>
                    </article>

                    <article class="ui-card ui-kpi">
                        <div class="ui-kpi-top">
                            <span class="ui-kpi-label">{{ __('Invoices today') }}</span>
                            <span class="ui-icon-tile ui-icon-tile-success"><flux:icon.receipt-percent /></span>
                        </div>
                        <div class="ui-kpi-value ui-num" dir="ltr">0</div>
                    </article>

                    <article class="ui-card ui-kpi">
                        <div class="ui-kpi-top">
                            <span class="ui-kpi-label">{{ __('Register status') }}</span>
                            <span class="ui-icon-tile ui-icon-tile-accent"><flux:icon.check-circle /></span>
                        </div>
                        <div class="ui-kpi-value flex items-center gap-2">
                            <span class="size-2.5 rounded-full bg-(--ui-success)"></span>
                            {{ __('Ready for sales') }}
                        </div>
                        <span class="ui-badge ui-badge-success self-start">{{ __('System active') }}</span>
                    </article>
                </section>

                <section class="ui-card px-5 py-4">
                    <p class="ui-overline text-(--ui-primary-text)">{{ __('Your workspace') }}</p>
                    <h2 class="ui-h2 mt-1">{{ __('Everything in one place') }}</h2>
                    <p class="ui-small mt-1">{{ __('Use the navigation to manage your store, inventory, team, and reports.') }}</p>
                </section>
                @endif
            </div>
        </div>
    </flux:main>
</x-layouts::tenant>
