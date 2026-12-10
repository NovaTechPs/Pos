<?php

use App\Models\Branch;
use App\Models\TenantSetting;
use App\Services\HomeDashboard;
use App\Services\ReportingService;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component
{
    #[Url(as: 'period')]
    public string $period = 'month';

    public ?int $branchId = null;

    public static function canSee(): bool
    {
        $user = auth()->user();

        return (bool) ($user?->tenant_id && $user->can('reports.analytics') && $user->can('reports.profit')
            && TenantSetting::getBool((int) $user->tenant_id, 'show_home_dashboard'));
    }

    public function mount(): void
    {
        abort_unless(self::canSee(), 403);
        $user = auth()->user();
        $this->period = array_key_exists($this->period, HomeDashboard::PERIODS) ? $this->period : 'month';
        $this->branchId = $user->isTenantOwner() || $user->isSaaSAdmin() ? null : $user->activeBranchId();
    }

    public function updatedBranchId(mixed $value): void
    {
        $user = auth()->user();
        if (! $user->isTenantOwner() && ! $user->isSaaSAdmin()) {
            $this->branchId = $user->activeBranchId();

            return;
        }
        $branchId = (int) $value;
        $this->branchId = $branchId > 0 && Branch::query()->where('tenant_id', $user->tenant_id)->whereKey($branchId)->exists() ? $branchId : null;
    }

    /** Opens a report on the dashboard's period and branch, for users who may see it. */
    public function reportUrl(string $report, string $from, string $to, array $extra = []): ?string
    {
        if (! ReportingService::canSeeReport(auth()->user(), $report)) {
            return null;
        }

        return route('tenant.reports', ['report' => $report, 'from' => $from, 'to' => $to] + ($this->branchId ? ['branch_id' => $this->branchId] : []) + $extra);
    }

    public function render(): mixed
    {
        abort_unless(self::canSee(), 403);
        $user = auth()->user();
        // A short cache keeps the home page fast; figures are at most two minutes old.
        $data = Cache::remember(
            'home-dashboard:'.$user->id.':'.$this->period.':'.($this->branchId ?? 'all').':'.today()->toDateString(),
            now()->addMinutes(2),
            fn (): array => (new HomeDashboard($user, $this->branchId))->build($this->period),
        );

        return $this->view([
            'data' => $data,
            'periods' => HomeDashboard::PERIODS,
            'branches' => $user->isTenantOwner() || $user->isSaaSAdmin()
                ? Branch::query()->where('tenant_id', $user->tenant_id)->orderBy('name')->get(['id', 'name'])
                : collect(),
        ]);
    }
};
?>

@php
    $money = fn (float $value): string => number_format($value, 2);
    $from = $data['from'];
    $to = $data['to'];
    // The Wasla UI chart palette: brand blue, teal, orange, red, then lighter steps; it reads on light and dark surfaces.
    $palette = ['#1f4fd6', '#0e8079', '#f08a1c', '#cc3b3b', '#93b4fb', '#18864f', '#5fd3c3', '#657286'];
    $cards = array_filter([
        ['key' => 'revenue', 'label' => 'صافي المبيعات', 'icon' => 'banknotes', 'tile' => '', 'report' => 'branches', 'hint' => 'دون الضريبة والتوصيل'],
        ['key' => 'gross', 'label' => 'مجمل الربح', 'icon' => 'arrow-trending-up', 'tile' => 'ui-icon-tile-success', 'report' => 'profit', 'hint' => 'المبيعات ناقص التكلفة'],
        ['key' => 'after_expenses', 'label' => 'الربح بعد المصروفات', 'icon' => 'chart-pie', 'tile' => 'ui-icon-tile-accent', 'report' => 'profit', 'hint' => 'قبل الرواتب'],
        $data['kpis']['net'] ? ['key' => 'net', 'label' => 'صافي الربح', 'icon' => 'trophy', 'tile' => 'ui-icon-tile-success', 'report' => 'profit', 'hint' => 'بعد الرواتب المصروفة'] : null,
        ['key' => 'invoices', 'label' => 'عدد الفواتير', 'icon' => 'document-text', 'tile' => 'ui-icon-tile-warning', 'report' => 'employees', 'hint' => 'متوسط الفاتورة '.$money($data['kpis']['average']), 'count' => true],
    ]);
    $trendConfig = [
        'type' => 'bar',
        'data' => [
            'labels' => array_column($data['trend'], 'label'),
            'datasets' => [
                ['type' => 'line', 'label' => 'صافي المبيعات', 'data' => array_column($data['trend'], 'revenue'), 'borderColor' => '#1f4fd6', 'backgroundColor' => 'rgba(31,79,214,0.10)', 'fill' => true, 'tension' => 0.35, 'yAxisID' => 'y'],
                ['type' => 'bar', 'label' => 'عدد الفواتير', 'data' => array_column($data['trend'], 'invoices'), 'backgroundColor' => 'rgba(14,128,121,0.35)', 'borderRadius' => 4, 'yAxisID' => 'invoices'],
            ],
        ],
        'options' => ['interaction' => ['mode' => 'index', 'intersect' => false], 'scales' => ['y' => ['position' => 'left', 'beginAtZero' => true], 'invoices' => ['position' => 'right', 'beginAtZero' => true, 'grid' => ['drawOnChartArea' => false]]]],
    ];
    $doughnut = fn (array $labels, array $values, array $links = []): array => [
        'type' => 'doughnut',
        'data' => ['labels' => $labels, 'datasets' => [['data' => $values, 'backgroundColor' => array_slice($palette, 0, max(1, count($values))), 'borderWidth' => 2]]],
        'options' => ['cutout' => '62%', 'plugins' => ['legend' => ['position' => 'bottom']]],
        'links' => $links,
    ];
    $branchConfig = $doughnut(array_column($data['branches'], 'name'), array_column($data['branches'], 'revenue'),
        array_map(fn (array $branch): ?string => $this->reportUrl('branches', $from, $to), $data['branches']));
    $productConfig = [
        'type' => 'bar',
        'data' => ['labels' => array_column($data['products'], 'name'), 'datasets' => [['label' => 'قيمة المبيعات', 'data' => array_column($data['products'], 'revenue'), 'backgroundColor' => '#1f4fd6', 'borderRadius' => 4]]],
        'options' => ['indexAxis' => 'y', 'plugins' => ['legend' => ['display' => false]], 'scales' => ['x' => ['beginAtZero' => true]]],
        'links' => array_map(fn (array $product): ?string => $this->reportUrl('product-history', $from, $to, ['product_id' => $product['id']]), $data['products']),
    ];
    $agingConfig = $doughnut(array_keys($data['aging']), array_values($data['aging']));
    $expenseConfig = $doughnut(array_keys($data['expenses']), array_values($data['expenses']));
    $charts = [
        ['id' => 'trend', 'title' => 'اتجاه المبيعات وعدد الفواتير', 'config' => $trendConfig, 'empty' => array_sum(array_column($data['trend'], 'invoices')) === 0, 'report' => 'branches', 'wide' => true],
        ['id' => 'branches', 'title' => 'المبيعات حسب الفرع', 'config' => $branchConfig, 'empty' => $data['branches'] === [], 'report' => 'branches'],
        ['id' => 'products', 'title' => 'أفضل 5 أصناف', 'config' => $productConfig, 'empty' => $data['products'] === [], 'report' => 'product-sales'],
        ['id' => 'aging', 'title' => 'أعمار ديون الزبائن', 'config' => $agingConfig, 'empty' => $data['aging'] === [], 'report' => 'aging'],
        ['id' => 'expenses', 'title' => 'التكاليف والمصروفات', 'config' => $expenseConfig, 'empty' => $data['expenses'] === [], 'report' => 'profit'],
    ];
@endphp

<div class="space-y-4" dir="rtl" data-home-dashboard>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="ui-h1">أهلاً {{ auth()->user()->name }}</h1>
            <p class="ui-small mt-0.5">ملخص نشاط متجرك من {{ $from }} إلى {{ $to }}. اضغط أي رقم أو رسم لفتح تفاصيله.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if ($branches->isNotEmpty())
                <select wire:model.live="branchId" aria-label="الفرع" class="ui-select w-auto">
                    <option value="">كل الفروع</option>
                    @foreach ($branches as $branch)
                        <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                    @endforeach
                </select>
            @endif
            <div class="ui-segmented" role="group" aria-label="الفترة">
                @foreach ($periods as $key => $label)
                    <button type="button" wire:click="$set('period', '{{ $key }}')" aria-pressed="{{ $period === $key ? 'true' : 'false' }}">{{ $label }}</button>
                @endforeach
            </div>
        </div>
    </div>

    <section class="grid grid-cols-2 gap-3 lg:grid-cols-5" data-home-kpis>
        @foreach ($cards as $card)
            @php($kpi = $data['kpis'][$card['key']])
            @php($url = $this->reportUrl($card['report'], $from, $to))
            <div class="ui-card ui-kpi relative transition hover:border-(--ui-primary)" data-home-kpi="{{ $card['key'] }}">
                @if ($url)
                    <a href="{{ $url }}" wire:navigate class="absolute inset-0 rounded-(--ui-radius-md)" aria-label="تفاصيل: {{ $card['label'] }}"></a>
                @endif
                <div class="ui-kpi-top">
                    <span class="ui-kpi-label">{{ $card['label'] }}</span>
                    <span class="ui-icon-tile {{ $card['tile'] }}"><flux:icon :name="$card['icon']" /></span>
                </div>
                <div class="ui-kpi-value ui-num" dir="ltr">{{ ! empty($card['count']) ? number_format($kpi['value']) : $money($kpi['value']) }}</div>
                <div class="flex items-center justify-between gap-2">
                    @if ($kpi['change'] !== null)
                        <span @class(['ui-kpi-delta', 'ui-amount-positive' => $kpi['change'] >= 0, 'ui-amount-negative' => $kpi['change'] < 0]) dir="ltr">{{ $kpi['change'] >= 0 ? '▲' : '▼' }} {{ abs($kpi['change']) }}%</span>
                    @else
                        <span class="ui-caption">—</span>
                    @endif
                    <span class="ui-caption truncate">{{ $card['hint'] }}</span>
                </div>
            </div>
        @endforeach
    </section>

    @if ($data['alerts'] !== [])
        <section class="flex flex-wrap gap-2" data-home-alerts>
            @foreach ($data['alerts'] as $alert)
                <a @if ($alert['url']) href="{{ $alert['url'] }}" wire:navigate @endif
                    @class(['ui-badge h-7 gap-1.5 px-2.5',
                        'ui-badge-danger' => $alert['tone'] === 'rose',
                        'ui-badge-warning' => $alert['tone'] === 'amber',
                        'ui-badge-primary' => $alert['tone'] === 'indigo'])>
                    <span class="ui-num rounded-full bg-(--ui-surface) px-1.5">{{ $alert['count'] }}</span> {{ $alert['label'] }}
                </a>
            @endforeach
        </section>
    @endif

    <section class="grid gap-3 lg:grid-cols-3">
        @foreach ($charts as $chart)
            @php($chartUrl = $this->reportUrl($chart['report'], $from, $to))
            <div @class(['ui-card p-4', 'lg:col-span-2' => ! empty($chart['wide'])]) data-home-chart="{{ $chart['id'] }}">
                <div class="mb-3 flex items-center justify-between gap-2">
                    <h2 class="ui-h3">{{ $chart['title'] }}</h2>
                    @if ($chartUrl)
                        <a href="{{ $chartUrl }}" wire:navigate class="ui-btn ui-btn-link ui-btn-sm">التفاصيل ←</a>
                    @endif
                </div>
                @if ($chart['empty'])
                    <div class="ui-caption flex h-56 items-center justify-center rounded-(--ui-radius-sm) border border-dashed border-(--ui-border-strong)">لا توجد بيانات في هذه الفترة.</div>
                @else
                    <div class="relative h-56" wire:key="chart-{{ $chart['id'] }}-{{ $period }}-{{ $branchId ?? 'all' }}" wire:ignore x-data="dashboardChart(@js($chart['config']))">
                        <canvas x-ref="canvas" aria-label="{{ $chart['title'] }}" role="img"></canvas>
                    </div>
                @endif
            </div>
        @endforeach
    </section>

</div>
