@php
    /**
     * Wasla UI design system: the proposed WaslaPOS identity and every shared component in one page.
     * Sample data only; nothing here reads or writes stored data.
     */
    $ramps = [
        'blue' => ['name' => 'الأزرق المؤسسي', 'en' => 'Corporate blue', 'role' => 'اللون الأساسي: الإجراء الرئيسي، التحديد، التركيز، الروابط', 'stops' => ['50' => '#EFF4FF', '100' => '#DBE6FE', '200' => '#BFD2FD', '300' => '#93B4FB', '400' => '#5F8DF5', '500' => '#3A6CEB', '600' => '#1F4FD6', '700' => '#1A40B0', '800' => '#1A378C', '900' => '#1B316F'], 'brand' => '600'],
        'teal' => ['name' => 'التركوازي الهادئ', 'en' => 'Calm teal', 'role' => 'اللون المساعد: الشعار، المؤشرات الثانوية، الأفاتار، الرسوم', 'stops' => ['50' => '#EBFAF7', '100' => '#CDF2EB', '200' => '#9EE4D8', '400' => '#2FBFAC', '500' => '#14A394', '600' => '#0E8079', '700' => '#0F6660'], 'brand' => '600'],
        'gray' => ['name' => 'الرمادي الكحلي', 'en' => 'Navy grey', 'role' => 'النصوص والحدود والخلفيات والقائمة الجانبية', 'stops' => ['0' => '#FFFFFF', '50' => '#F3F5F9', '100' => '#E9EDF3', '200' => '#DCE2EB', '300' => '#C5CEDB', '400' => '#96A3B6', '500' => '#657286', '600' => '#4F5B6E', '700' => '#39445A', '800' => '#243047', '900' => '#172033', '950' => '#0E1627'], 'brand' => '900'],
    ];

    $statuses = [
        ['key' => 'success', 'name' => 'النجاح', 'en' => 'Success', 'hex' => '#18864F', 'soft' => '#EAF7F0', 'text' => '#136B40', 'use' => 'الحفظ، مدفوعة، ربح، رصيد دائن'],
        ['key' => 'warning', 'name' => 'التحذير', 'en' => 'Warning', 'hex' => '#F08A1C', 'soft' => '#FFF4E6', 'text' => '#A5530A', 'use' => 'مخزون منخفض، مدفوعة جزئياً، تنتهي قريباً'],
        ['key' => 'danger', 'name' => 'الخطأ', 'en' => 'Danger', 'hex' => '#CC3B3B', 'soft' => '#FDEEEE', 'text' => '#A52E2E', 'use' => 'الحذف، غير مدفوعة، خسارة، رصيد مدين متأخر'],
        ['key' => 'info', 'name' => 'المعلومات', 'en' => 'Info', 'hex' => '#1F4FD6', 'soft' => '#EFF4FF', 'text' => '#1A40B0', 'use' => 'تنبيهات عامة، مسودة، قيد المراجعة'],
    ];

    $typeScale = [
        ['token' => '--ui-text-3xl', 'px' => 28, 'weight' => 700, 'use' => 'الإجمالي النهائي، مبلغ نقطة البيع', 'sample' => '12,480.50'],
        ['token' => '--ui-text-2xl', 'px' => 22, 'weight' => 700, 'use' => 'أرقام لوحة المؤشرات', 'sample' => 'مبيعات اليوم'],
        ['token' => '--ui-text-xl', 'px' => 18, 'weight' => 700, 'use' => 'عنوان الصفحة', 'sample' => 'فواتير المبيعات'],
        ['token' => '--ui-text-lg', 'px' => 16, 'weight' => 600, 'use' => 'عنوان قسم أو نافذة', 'sample' => 'معلومات الفاتورة'],
        ['token' => '--ui-text-md', 'px' => 14, 'weight' => 600, 'use' => 'عنوان بطاقة، نص بارز، حقول اللمس', 'sample' => 'آخر الحركات'],
        ['token' => '--ui-text-sm', 'px' => 13, 'weight' => 400, 'use' => 'النص الأساسي، الحقول، خلايا الجداول', 'sample' => 'مؤسسة النور للتجارة العامة'],
        ['token' => '--ui-text-xs', 'px' => 12, 'weight' => 600, 'use' => 'عناوين الحقول، رؤوس الجداول، الشارات', 'sample' => 'رقم الفاتورة'],
        ['token' => '--ui-text-2xs', 'px' => 11, 'weight' => 500, 'use' => 'اختصارات لوحة المفاتيح، تواريخ ثانوية', 'sample' => 'آخر تحديث 10:24'],
    ];

    $spacing = ['0.5' => 2, '1' => 4, '1.5' => 6, '2' => 8, '2.5' => 10, '3' => 12, '4' => 16, '5' => 20, '6' => 24, '8' => 32, '10' => 40];
    $controls = [['xs', 24, 'شارات، إجراءات داخل الصف'], ['sm', 28, 'خلايا الجداول، الفلاتر'], ['md', 32, 'كل زر وحقل وقائمة (الافتراضي)'], ['lg', 40, 'شاشات اللمس، إجراءات الصفحة'], ['xl', 48, 'أزرار نقطة البيع']];
    $radii = [['xs', 4, 'الشارات والاختصارات'], ['sm', 6, 'الأزرار والحقول'], ['md', 8, 'البطاقات والجداول والقوائم'], ['lg', 12, 'النوافذ المنبثقة'], ['full', 999, 'الأفاتار والعدادات']];
    $shadows = [['xs', 'البطاقات'], ['sm', 'العناصر الثابتة عند التمرير'], ['md', 'القوائم المنسدلة والتنبيهات'], ['lg', 'النوافذ المنبثقة']];

    $kpis = [
        ['label' => 'مبيعات اليوم', 'value' => '24,580.00', 'currency' => '₪', 'delta' => '+12%', 'up' => true, 'icon' => 'banknotes', 'tile' => ''],
        ['label' => 'الفواتير غير المسددة', 'value' => '18', 'currency' => '', 'delta' => '+2', 'up' => false, 'icon' => 'document-text', 'tile' => 'ui-icon-tile-warning'],
        ['label' => 'الزبائن النشطون', 'value' => '312', 'currency' => '', 'delta' => '+6%', 'up' => true, 'icon' => 'users', 'tile' => 'ui-icon-tile-accent'],
        ['label' => 'رصيد الصندوق', 'value' => '8,240.75', 'currency' => '₪', 'delta' => '-3%', 'up' => false, 'icon' => 'wallet', 'tile' => 'ui-icon-tile-success'],
    ];

    $invoices = [
        ['number' => 'INV-10421', 'customer' => 'مؤسسة النور للتجارة', 'date' => '2026-12-08', 'branch' => 'الرئيسي', 'total' => 1250.00, 'paid' => 1250.00, 'status' => ['مدفوعة', 'success']],
        ['number' => 'INV-10420', 'customer' => 'سوبرماركت الريّان', 'date' => '2026-12-08', 'branch' => 'الرئيسي', 'total' => 3480.50, 'paid' => 1000.00, 'status' => ['جزئية', 'warning']],
        ['number' => 'INV-10419', 'customer' => 'زبون نقدي', 'date' => '2026-12-07', 'branch' => 'فرع الخليل', 'total' => 86.25, 'paid' => 86.25, 'status' => ['مدفوعة', 'success']],
        ['number' => 'INV-10418', 'customer' => 'محلات الأمانة', 'date' => '2026-12-07', 'branch' => 'الرئيسي', 'total' => 920.00, 'paid' => 0.00, 'status' => ['غير مدفوعة', 'danger']],
        ['number' => 'INV-10417', 'customer' => 'شركة البركة للمواد الغذائية', 'date' => '2026-12-06', 'branch' => 'فرع الخليل', 'total' => 15400.00, 'paid' => 15400.00, 'status' => ['مدفوعة', 'success']],
        ['number' => 'INV-10416', 'customer' => 'مخبز الأصالة', 'date' => '2026-12-06', 'branch' => 'الرئيسي', 'total' => 640.00, 'paid' => 0.00, 'status' => ['مسودة', 'primary']],
    ];

    $lines = [
        ['code' => 'I00012', 'name' => 'زيت زيتون بكر 1 لتر', 'stock' => 48, 'qty' => 2, 'price' => 35.00],
        ['code' => 'I00031', 'name' => 'أرز بسمتي 5 كغ', 'stock' => 12, 'qty' => 1, 'price' => 62.00],
        ['code' => 'I00107', 'name' => 'سكر أبيض 2 كغ', 'stock' => 3, 'qty' => 4, 'price' => 9.50],
    ];

    $nav = [
        ['group' => null, 'items' => [['icon' => 'squares-2x2', 'label' => 'لوحة التحكم', 'current' => true]]],
        ['group' => 'المبيعات', 'items' => [['icon' => 'calculator', 'label' => 'نقطة البيع', 'kbd' => 'Alt+1'], ['icon' => 'document-text', 'label' => 'فواتير المبيعات'], ['icon' => 'arrow-uturn-left', 'label' => 'المردودات'], ['icon' => 'users', 'label' => 'الزبائن والموردون']]],
        ['group' => 'المخزون', 'items' => [['icon' => 'cube', 'label' => 'المنتجات'], ['icon' => 'arrows-right-left', 'label' => 'حركات المخزون', 'count' => 3]]],
        ['group' => 'الحسابات', 'items' => [['icon' => 'banknotes', 'label' => 'سندات القبض والصرف'], ['icon' => 'chart-bar', 'label' => 'التقارير']]],
        ['group' => 'الإدارة', 'items' => [['icon' => 'shield-check', 'label' => 'المستخدمون والصلاحيات'], ['icon' => 'cog-6-tooth', 'label' => 'الإعدادات']]],
    ];

    $posProducts = [['خبز عربي كبير', 4.00], ['حليب طازج 1 لتر', 6.50], ['جبنة بيضاء 500غ', 18.00], ['زيت زيتون 1 لتر', 35.00], ['أرز بسمتي 5 كغ', 62.00], ['سكر 2 كغ', 9.50], ['شاي أحمر 100 كيس', 14.00], ['مياه معدنية 6×1.5', 12.00]];

    $sections = [['identity', 'الهوية'], ['colors', 'الألوان'], ['type', 'الخطوط'], ['layout', 'المسافات والأبعاد'], ['buttons', 'الأزرار'], ['fields', 'الحقول'], ['feedback', 'الشارات والتنبيهات'], ['cards', 'البطاقات'], ['tables', 'الجداول والفلاتر'], ['overlays', 'القوائم والنوافذ'], ['shell', 'هيكل التطبيق'], ['pos', 'نقطة البيع'], ['login', 'تسجيل الدخول']];

    $money = fn (float $value): string => number_format($value, 2);
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    @include('layouts.partials.head', ['title' => 'نظام تصميم WaslaPOS'])
</head>
<body class="m-0">
<div
    class="ui-root min-h-screen"
    data-design-system
    x-data="{ mode: 'light', dir: 'rtl', dialog: false, confirm: false, menu: false, collapsed: false, saving: false, tab: 'all', view: 'list' }"
    x-bind:data-mode="mode"
    x-bind:dir="dir"
    data-mode="light"
    dir="rtl"
>
    {{-- Page bar: the identity under review, and the two switches that preview dark mode and left to right. --}}
    <header class="sticky top-0 z-40 border-b" style="border-color: var(--ui-border); background: var(--ui-surface)">
        <div class="mx-auto flex max-w-7xl flex-wrap items-center gap-3 px-4 py-2.5">
            <x-wasla-logo :size="30" />
            <div class="ui-divider-v"></div>
            <div>
                <div class="ui-h3">Wasla UI — نظام التصميم</div>
                <div class="ui-caption">الإصدار 2 · مقترح للاعتماد</div>
            </div>
            <div class="ui-toolbar-spacer"></div>
            <div class="ui-segmented" role="group" aria-label="وضع الألوان">
                <button type="button" x-on:click="mode = 'light'" x-bind:aria-pressed="(mode === 'light').toString()" aria-pressed="true">فاتح</button>
                <button type="button" x-on:click="mode = 'dark'" x-bind:aria-pressed="(mode === 'dark').toString()" aria-pressed="false">داكن</button>
            </div>
            <div class="ui-segmented" role="group" aria-label="اتجاه الواجهة">
                <button type="button" x-on:click="dir = 'rtl'" x-bind:aria-pressed="(dir === 'rtl').toString()" aria-pressed="true">عربي RTL</button>
                <button type="button" x-on:click="dir = 'ltr'" x-bind:aria-pressed="(dir === 'ltr').toString()" aria-pressed="false">English LTR</button>
            </div>
        </div>
        <nav aria-label="أقسام نظام التصميم" class="mx-auto flex max-w-7xl gap-1 overflow-x-auto px-3">
            @foreach ($sections as [$id, $label])
                <a href="#{{ $id }}" class="ui-tab whitespace-nowrap no-underline">{{ $label }}</a>
            @endforeach
        </nav>
    </header>

    <main class="mx-auto max-w-7xl space-y-10 px-4 py-6">

        {{-- 1. Identity --}}
        <section id="identity" class="scroll-mt-28 space-y-4" data-ds-section="identity">
            <div>
                <h2 class="ui-h1">الهوية</h2>
                <p class="ui-muted mt-1 max-w-3xl">«وصلة» تعني الصلة بين البيع والمخزون والحسابات. الشعار حلقتان متصلتان داخل مربع أزرق، والخط التركوازي هو نقطة الوصل. الهوية: أزرق مؤسسي للثقة، تركوازي هادئ للتميز، ورماديات كحلية للبيانات.</p>
            </div>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <figure class="ui-card m-0 flex flex-col">
                    <div class="grid min-h-32 place-items-center p-4"><x-wasla-logo :size="40" :tagline="true" /></div>
                    <figcaption class="ui-card-footer justify-between"><span class="ui-small">الأساسي · خلفية فاتحة</span><span class="ui-badge ui-badge-primary">full · color</span></figcaption>
                </figure>
                <figure class="ui-card m-0 flex flex-col overflow-hidden">
                    <div class="grid min-h-32 place-items-center p-4" style="background: #0E1627"><x-wasla-logo :size="40" tone="reversed" :tagline="true" /></div>
                    <figcaption class="ui-card-footer justify-between"><span class="ui-small">معكوس · خلفية كحلية</span><span class="ui-badge">full · reversed</span></figcaption>
                </figure>
                <figure class="ui-card m-0 flex flex-col">
                    <div class="grid min-h-32 place-items-center p-4" style="color: var(--ui-text)"><x-wasla-logo :size="40" tone="mono" /></div>
                    <figcaption class="ui-card-footer justify-between"><span class="ui-small">لون واحد · الطباعة والفواتير</span><span class="ui-badge">full · mono</span></figcaption>
                </figure>
                <figure class="ui-card m-0 flex flex-col">
                    <div class="flex min-h-32 items-end justify-center gap-4 p-4">
                        @foreach ([16, 24, 32, 48] as $iconSize)
                            <span class="flex flex-col items-center gap-1"><x-wasla-logo variant="mark" :size="$iconSize" /><span class="ui-caption ui-num">{{ $iconSize }}</span></span>
                        @endforeach
                    </div>
                    <figcaption class="ui-card-footer justify-between"><span class="ui-small">أيقونة التطبيق والمتصفح</span><span class="ui-badge">mark</span></figcaption>
                </figure>
            </div>
            <div class="grid gap-3 md:grid-cols-3">
                @foreach ([['shield-check', 'موثوق', 'ألوان قليلة ثابتة المعنى. الأخضر للحفظ والنجاح فقط، والأحمر للحذف والخطأ فقط.'], ['bolt', 'سريع', 'واجهة مدمجة بارتفاع 32px، صفوف 32px، واختصارات لوحة مفاتيح ظاهرة في كل شاشة عمل.'], ['scale', 'محاسبي', 'أرقام بخانات ثابتة العرض ومحاذاة واحدة، والمبالغ السالبة بالأحمر مع الإشارة، والعملة بخط أخف.']] as [$icon, $title, $text])
                    <div class="ui-card ui-card-body flex gap-3">
                        <span class="ui-icon-tile"><flux:icon :icon="$icon" /></span>
                        <div><div class="ui-h3">{{ $title }}</div><p class="ui-small mt-0.5">{{ $text }}</p></div>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- 2. Colours --}}
        <section id="colors" class="scroll-mt-28 space-y-4" data-ds-section="colors">
            <div><h2 class="ui-h1">الألوان</h2><p class="ui-muted mt-1">كل لون متغير CSS واحد. الصفحات لا تكتب ألواناً مباشرة، بل تستخدم أدوار الألوان مثل <code dir="ltr">--ui-primary</code> و<code dir="ltr">--ui-text</code>، فيتغير الوضع الداكن تلقائياً.</p></div>
            @foreach ($ramps as $rampKey => $ramp)
                <div class="ui-card overflow-hidden" data-ds-ramp="{{ $rampKey }}">
                    <div class="ui-card-header"><div><span class="ui-card-title">{{ $ramp['name'] }}</span> <span class="ui-caption" dir="ltr">· {{ $ramp['en'] }}</span></div><span class="ui-small">{{ $ramp['role'] }}</span></div>
                    <div class="grid" style="grid-template-columns: repeat({{ count($ramp['stops']) }}, minmax(0, 1fr))">
                        @foreach ($ramp['stops'] as $stop => $hex)
                            <div class="min-w-0" data-ds-color="{{ $rampKey }}-{{ $stop }}">
                                <div class="h-12" style="background: {{ $hex }}; {{ $stop === $ramp['brand'] ? 'box-shadow: inset 0 -4px 0 rgb(0 0 0 / .25)' : '' }}"></div>
                                <div class="px-1.5 py-1.5 text-center"><div class="ui-caption ui-num" style="color: var(--ui-text)">{{ $stop }}</div><div class="ui-caption ui-num truncate">{{ $hex }}</div></div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endforeach
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ($statuses as $status)
                    <div class="ui-card overflow-hidden" data-ds-color="{{ $status['key'] }}">
                        <div class="flex h-14">
                            <div class="flex-1" style="background: {{ $status['hex'] }}"></div>
                            <div class="flex flex-1 items-center justify-center text-xs font-semibold" style="background: {{ $status['soft'] }}; color: {{ $status['text'] }}">{{ $status['name'] }}</div>
                        </div>
                        <div class="ui-card-body py-2.5">
                            <div class="flex items-center justify-between"><span class="ui-h3">{{ $status['name'] }}</span><span class="ui-caption ui-num">{{ $status['hex'] }}</span></div>
                            <p class="ui-small mt-0.5">{{ $status['use'] }}</p>
                        </div>
                    </div>
                @endforeach
            </div>
            <div class="ui-table-wrap">
                <table class="ui-table" data-ds-roles>
                    <thead><tr><th>الدور</th><th>المتغير</th><th>الاستخدام</th><th class="ui-col-center">معاينة</th></tr></thead>
                    <tbody>
                        @foreach ([['الخلفية', '--ui-bg', 'خلفية التطبيق خلف البطاقات'], ['السطح', '--ui-surface', 'البطاقات والجداول والنوافذ'], ['السطح البديل', '--ui-surface-alt', 'رؤوس وتذييلات البطاقات، الحقول للقراءة فقط'], ['الحدود', '--ui-border', 'الفواصل وحدود البطاقات'], ['الحدود القوية', '--ui-border-strong', 'حدود الحقول والأزرار الثانوية'], ['النص', '--ui-text', 'العناوين والنص الأساسي والأرقام'], ['النص الثانوي', '--ui-text-secondary', 'عناوين الحقول ورؤوس الجداول'], ['الأساسي', '--ui-primary', 'زر واحد رئيسي في الشاشة، التحديد، التركيز'], ['المساعد', '--ui-accent', 'العناصر المميزة الثانوية'], ['القائمة', '--ui-nav-bg', 'خلفية القائمة الجانبية']] as [$role, $var, $use])
                            <tr><td class="ui-col-strong">{{ $role }}</td><td><code dir="ltr" class="ui-small">{{ $var }}</code></td><td class="ui-muted">{{ $use }}</td><td class="ui-col-center"><span class="inline-block h-5 w-10 rounded" style="background: var({{ $var }}); border: 1px solid var(--ui-border)"></span></td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        {{-- 3. Typography --}}
        <section id="type" class="scroll-mt-28 space-y-4" data-ds-section="type">
            <div><h2 class="ui-h1">الخطوط</h2><p class="ui-muted mt-1">خط واحد للعربية والإنجليزية: <b>IBM Plex Sans Arabic</b> (حروفه اللاتينية من عائلة IBM Plex Sans)، مضمّن في البرنامج ويعمل بلا إنترنت. أربعة أوزان فقط: 400 و500 و600 و700.</p></div>
            <div class="ui-card">
                @foreach ($typeScale as $type)
                    <div class="grid items-center gap-3 px-4 py-3 md:grid-cols-[10rem_1fr_16rem]" style="border-color: var(--ui-border)">
                        <div><code dir="ltr" class="ui-small">{{ $type['token'] }}</code><div class="ui-caption ui-num">{{ $type['px'] }}px · {{ $type['weight'] }}</div></div>
                        <div class="truncate {{ $type['px'] >= 22 ? 'ui-num' : '' }}" style="font-size: {{ $type['px'] }}px; font-weight: {{ $type['weight'] }}; line-height: 1.3">{{ $type['sample'] }}</div>
                        <div class="ui-small">{{ $type['use'] }}</div>
                    </div>
                @endforeach
            </div>
            <div class="grid gap-3 md:grid-cols-2">
                <div class="ui-card ui-card-body space-y-2">
                    <div class="ui-overline">الأوزان</div>
                    @foreach ([400 => 'Regular · نص الجداول والفقرات', 500 => 'Medium · عناصر القائمة والتبويبات', 600 => 'Semibold · العناوين والأزرار والقيم', 700 => 'Bold · عناوين الصفحات والإجماليات'] as $weight => $label)
                        <div class="flex items-baseline justify-between gap-3"><span style="font-weight: {{ $weight }}; font-size: 15px">فاتورة مبيعات — Sales invoice</span><span class="ui-caption">{{ $label }}</span></div>
                    @endforeach
                </div>
                <div class="ui-card ui-card-body space-y-2">
                    <div class="ui-overline">الأرقام والمبالغ</div>
                    <p class="ui-small">الأرقام بخانات ثابتة العرض <code dir="ltr">tabular-nums</code> وتُكتب دائماً من اليسار لليمين، وتُحاذى إلى نهاية العمود لتتطابق الفواصل العشرية.</p>
                    <div class="space-y-1 rounded-md p-3" style="background: var(--ui-surface-alt)">
                        @foreach ([1250.00, 15400.00, 86.25, -920.00] as $amount)
                            <div class="flex justify-between"><span class="ui-small">{{ $amount < 0 ? 'مرتجع' : 'فاتورة' }}</span><span class="ui-amount {{ $amount < 0 ? 'ui-amount-negative' : '' }}">{{ $money($amount) }}<span class="ui-amount-currency">₪</span></span></div>
                        @endforeach
                    </div>
                </div>
            </div>
        </section>

        {{-- 4. Spacing, sizes, radius, shadows, icons --}}
        <section id="layout" class="scroll-mt-28 space-y-4" data-ds-section="layout">
            <div><h2 class="ui-h1">المسافات والأبعاد</h2><p class="ui-muted mt-1">شبكة 4px. داخل البطاقة 16px، بين البطاقات 12px، بين الحقول 8–12px، وهامش الصفحة 16px (12px على الموبايل).</p></div>
            <div class="grid gap-3 lg:grid-cols-2">
                <div class="ui-card ui-card-body space-y-1.5">
                    <div class="ui-overline mb-2">سلّم المسافات <code dir="ltr">--ui-space-*</code></div>
                    @foreach ($spacing as $step => $px)
                        <div class="flex items-center gap-3"><code dir="ltr" class="ui-caption w-10">{{ $step }}</code><span class="h-3 rounded-sm" style="width: {{ $px * 3 }}px; background: var(--ui-primary)"></span><span class="ui-caption ui-num">{{ $px }}px</span></div>
                    @endforeach
                </div>
                <div class="ui-card ui-card-body space-y-2" data-ds-controls>
                    <div class="ui-overline mb-1">ارتفاع العناصر <code dir="ltr">--ui-control-*</code></div>
                    @foreach ($controls as [$name, $px, $use])
                        <div class="flex items-center gap-3"><code dir="ltr" class="ui-caption w-10">{{ $name }}</code><span class="ui-btn shrink-0" style="height: {{ $px }}px; width: 7rem">{{ $px }}px</span><span class="ui-small">{{ $use }}</span></div>
                    @endforeach
                    <p class="ui-caption">على شاشات اللمس يصبح الارتفاع الافتراضي 40px تلقائياً.</p>
                </div>
                <div class="ui-card ui-card-body">
                    <div class="ui-overline mb-3">الزوايا <code dir="ltr">--ui-radius-*</code></div>
                    <div class="flex flex-wrap gap-4">
                        @foreach ($radii as [$name, $px, $use])
                            <div class="flex w-24 flex-col items-center gap-1.5 text-center"><span class="h-12 w-16 border-2" style="border-color: var(--ui-primary); background: var(--ui-primary-soft); border-radius: {{ min($px, 24) }}px"></span><code dir="ltr" class="ui-caption">{{ $name }} · {{ $px === 999 ? 'full' : $px.'px' }}</code><span class="ui-caption">{{ $use }}</span></div>
                        @endforeach
                    </div>
                </div>
                <div class="ui-card ui-card-body">
                    <div class="ui-overline mb-3">الظلال والحدود</div>
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        @foreach ($shadows as [$name, $use])
                            <div class="flex h-20 flex-col items-center justify-center rounded-lg text-center" style="background: var(--ui-surface); box-shadow: var(--ui-shadow-{{ $name }}); border: 1px solid var(--ui-border)"><code dir="ltr" class="ui-caption">{{ $name }}</code><span class="ui-caption">{{ $use }}</span></div>
                        @endforeach
                    </div>
                    <p class="ui-caption mt-3">حد واحد بسماكة 1px في كل مكان. لا ظلال داخل الصفحة إلا خفيفة جداً على البطاقات.</p>
                </div>
            </div>
            <div class="ui-card ui-card-body">
                <div class="ui-overline mb-3">الأيقونات · Heroicons Outline بسماكة 1.5</div>
                <div class="flex flex-wrap items-end gap-6">
                    @foreach ([['ui-icon-xs', 14, 'التبويبات والشارات'], ['ui-icon', 16, 'الأزرار والجداول والقوائم'], ['ui-icon-md', 20, 'القائمة الجانبية والتنبيهات'], ['ui-icon-lg', 24, 'الحالات الفارغة']] as [$class, $px, $use])
                        <div class="flex flex-col items-center gap-1"><flux:icon.document-text :class="$class" /><span class="ui-caption ui-num">{{ $px }}px</span><span class="ui-caption">{{ $use }}</span></div>
                    @endforeach
                    <div class="ui-divider-v"></div>
                    <div class="flex flex-wrap gap-3" style="color: var(--ui-text-secondary)">
                        @foreach (['shopping-cart', 'cube', 'users', 'banknotes', 'document-text', 'chart-bar', 'printer', 'arrow-down-tray', 'magnifying-glass', 'funnel', 'pencil-square', 'trash', 'cog-6-tooth', 'bell'] as $icon)
                            <flux:icon :icon="$icon" class="ui-icon-md" />
                        @endforeach
                    </div>
                </div>
                <p class="ui-caption mt-3">الأيقونة قبل النص دائماً وبنفس لونه، والأسهم تنعكس تلقائياً مع اتجاه الواجهة. لا رموز تعبيرية (Emoji) في الواجهة.</p>
            </div>
        </section>

        {{-- 5. Buttons --}}
        <section id="buttons" class="scroll-mt-28 space-y-4" data-ds-section="buttons">
            <div><h2 class="ui-h1">الأزرار</h2><p class="ui-muted mt-1">شكل واحد بستة أنواع وثلاثة أحجام. زر أساسي واحد فقط في كل شاشة، والحفظ وحده أخضر.</p></div>
            <div class="ui-card">
                <div class="ui-card-body space-y-5">
                    <div class="space-y-2">
                        <div class="ui-overline">الأنواع</div>
                        <div class="ui-toolbar">
                            <button type="button" class="ui-btn ui-btn-primary"><flux:icon.plus /> فاتورة جديدة</button>
                            <button type="button" class="ui-btn ui-btn-save"><flux:icon.check /> حفظ <kbd class="ui-kbd">F3</kbd></button>
                            <button type="button" class="ui-btn ui-btn-secondary"><flux:icon.printer /> طباعة <kbd class="ui-kbd">F6</kbd></button>
                            <button type="button" class="ui-btn ui-btn-soft"><flux:icon.chart-bar /> التكلفة والربح</button>
                            <button type="button" class="ui-btn ui-btn-ghost"><flux:icon.x-mark /> إلغاء</button>
                            <button type="button" class="ui-btn ui-btn-danger"><flux:icon.trash /> حذف</button>
                            <button type="button" class="ui-btn ui-btn-danger-ghost"><flux:icon.trash /> إزالة السطر</button>
                            <button type="button" class="ui-btn ui-btn-link">عرض كشف الحساب</button>
                        </div>
                    </div>
                    <div class="grid gap-5 md:grid-cols-2">
                        <div class="space-y-2">
                            <div class="ui-overline">الأحجام</div>
                            <div class="ui-toolbar items-end">
                                <button type="button" class="ui-btn ui-btn-primary ui-btn-sm">صغير 28</button>
                                <button type="button" class="ui-btn ui-btn-primary">عادي 32</button>
                                <button type="button" class="ui-btn ui-btn-primary ui-btn-lg">كبير 40</button>
                                <button type="button" class="ui-btn ui-btn-save ui-btn-xl">دفع 48</button>
                            </div>
                        </div>
                        <div class="space-y-2">
                            <div class="ui-overline">الحالات</div>
                            <div class="ui-toolbar">
                                <button type="button" class="ui-btn ui-btn-primary">عادي</button>
                                <button type="button" class="ui-btn ui-btn-primary" style="background: var(--ui-primary-hover)">مرور</button>
                                <button type="button" class="ui-btn ui-btn-primary" style="box-shadow: var(--ui-focus-ring)">تركيز</button>
                                <button type="button" class="ui-btn ui-btn-save" aria-busy="true" x-on:click="saving = ! saving"><span class="ui-spinner" x-show="saving" aria-hidden="true"></span><flux:icon.check x-show="! saving" /> <span x-text="saving ? 'جارٍ الحفظ' : 'حفظ'">حفظ</span></button>
                                <button type="button" class="ui-btn ui-btn-primary" disabled>معطّل</button>
                            </div>
                        </div>
                        <div class="space-y-2">
                            <div class="ui-overline">أيقونة فقط</div>
                            <div class="ui-toolbar">
                                <button type="button" class="ui-btn ui-btn-icon" aria-label="تعديل"><flux:icon.pencil-square /></button>
                                <button type="button" class="ui-btn ui-btn-icon ui-btn-ghost" aria-label="طباعة"><flux:icon.printer /></button>
                                <button type="button" class="ui-btn ui-btn-icon ui-btn-danger-ghost" aria-label="حذف"><flux:icon.trash /></button>
                                <button type="button" class="ui-btn ui-btn-icon ui-btn-primary" aria-label="إضافة سطر"><flux:icon.plus /></button>
                                <button type="button" class="ui-btn ui-btn-icon ui-btn-sm ui-btn-ghost" aria-label="المزيد"><flux:icon.ellipsis-vertical /></button>
                            </div>
                        </div>
                        <div class="space-y-2">
                            <div class="ui-overline">مجموعة أزرار</div>
                            <div class="ui-btn-group" role="group" aria-label="طريقة العرض">
                                <button type="button" class="ui-btn" x-on:click="view = 'list'" x-bind:aria-pressed="(view === 'list').toString()" aria-pressed="true"><flux:icon.list-bullet /> قائمة</button>
                                <button type="button" class="ui-btn" x-on:click="view = 'grid'" x-bind:aria-pressed="(view === 'grid').toString()" aria-pressed="false"><flux:icon.squares-2x2 /> بطاقات</button>
                                <button type="button" class="ui-btn" x-on:click="view = 'chart'" x-bind:aria-pressed="(view === 'chart').toString()" aria-pressed="false"><flux:icon.chart-bar /> رسم</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        {{-- 6. Fields --}}
        <section id="fields" class="scroll-mt-28 space-y-4" data-ds-section="fields">
            <div><h2 class="ui-h1">الحقول والقوائم</h2><p class="ui-muted mt-1">كل الحقول والقوائم بنفس الارتفاع والحدود والتركيز. العنوان فوق الحقل دائماً، والخطأ تحته بالأحمر.</p></div>
            <div class="ui-card">
                <div class="ui-card-header"><span class="ui-card-title">نموذج زبون</span><span class="ui-small">الحقول المطلوبة عليها *</span></div>
                <div class="ui-card-body grid gap-x-3 gap-y-4 sm:grid-cols-2 lg:grid-cols-4">
                    <label class="ui-field"><span class="ui-label ui-label-required">اسم الزبون</span><input class="ui-input" value="مؤسسة النور للتجارة" /></label>
                    <label class="ui-field"><span class="ui-label">الهاتف</span><input class="ui-input" dir="ltr" placeholder="059 000 0000" /></label>
                    <label class="ui-field"><span class="ui-label">النوع</span><select class="ui-select"><option>زبون</option><option>مورد</option><option>زبون ومورد</option></select></label>
                    <label class="ui-field"><span class="ui-label">تاريخ الفتح</span><input type="date" class="ui-input" value="2026-12-08" /></label>
                    <label class="ui-field"><span class="ui-label">بحث</span><span class="ui-input-group"><span class="ui-input-icon"><flux:icon.magnifying-glass /></span><input class="ui-input" placeholder="الاسم أو الهاتف أو الرقم" /></span></label>
                    <label class="ui-field"><span class="ui-label">حد الائتمان</span><span class="ui-input-group"><input class="ui-input ui-input-num" value="5,000.00" /><span class="ui-addon">₪</span></span></label>
                    <label class="ui-field"><span class="ui-label ui-label-required">الرصيد الافتتاحي</span><input class="ui-input ui-input-num" value="-120" aria-invalid="true" aria-describedby="ds-balance-error" /><span id="ds-balance-error" class="ui-error">الرصيد الافتتاحي لا يكون سالباً لزبون جديد.</span></label>
                    <label class="ui-field"><span class="ui-label">رقم الزبون</span><input class="ui-input ui-num" value="C-000318" readonly /><span class="ui-help">يُنشأ تلقائياً.</span></label>
                    <label class="ui-field"><span class="ui-label">الفرع</span><select class="ui-select" disabled><option>الفرع الرئيسي</option></select></label>
                    <label class="ui-field sm:col-span-2 lg:col-span-3"><span class="ui-label">ملاحظات</span><textarea class="ui-textarea" rows="2" placeholder="أي معلومات إضافية عن الزبون"></textarea></label>
                    <div class="ui-field justify-center gap-2.5">
                        <label class="ui-check"><input type="checkbox" checked /> زبون نشط</label>
                        <label class="ui-check"><input type="radio" name="ds-price" checked /> سعر التجزئة</label>
                        <label class="ui-check"><input type="radio" name="ds-price" /> سعر الجملة</label>
                        <label class="ui-switch"><input type="checkbox" checked /><span class="ui-switch-track"></span> إرسال الفاتورة عبر واتساب</label>
                    </div>
                </div>
                <div class="ui-card-footer"><button type="button" class="ui-btn ui-btn-ghost">إلغاء</button><button type="button" class="ui-btn ui-btn-save"><flux:icon.check /> حفظ الزبون</button></div>
            </div>
        </section>

        {{-- 7. Badges and feedback --}}
        <section id="feedback" class="scroll-mt-28 space-y-4" data-ds-section="feedback">
            <h2 class="ui-h1">الشارات والتنبيهات</h2>
            <div class="grid gap-3 lg:grid-cols-2">
                <div class="ui-card ui-card-body space-y-3">
                    <div class="ui-overline">الشارات</div>
                    <div class="flex flex-wrap gap-2">
                        <span class="ui-badge ui-badge-success ui-badge-dot">مدفوعة</span>
                        <span class="ui-badge ui-badge-warning ui-badge-dot">جزئية</span>
                        <span class="ui-badge ui-badge-danger ui-badge-dot">غير مدفوعة</span>
                        <span class="ui-badge ui-badge-primary ui-badge-dot">مسودة</span>
                        <span class="ui-badge ui-badge-dot">ملغاة</span>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <span class="ui-badge ui-badge-primary">نقطة بيع</span>
                        <span class="ui-badge ui-badge-accent">أونلاين</span>
                        <span class="ui-badge">جملة</span>
                        <span class="ui-badge ui-badge-warning">مخزون منخفض</span>
                        <span class="ui-badge ui-badge-danger">نفد</span>
                        <span class="ui-chip">الفرع: الرئيسي <button type="button" aria-label="إزالة الفلتر"><flux:icon.x-mark class="size-3" /></button></span>
                        <span class="flex items-center gap-1 ui-small">التنبيهات <span class="ui-count">3</span></span>
                    </div>
                    <div class="flex justify-start"><div class="ui-toast" role="status"><span class="ui-icon-tile ui-icon-tile-success"><flux:icon.check /></span><div class="flex-1"><div class="ui-h3">تم حفظ الفاتورة</div><div class="ui-small">INV-10422 · 1,250.00 ₪</div></div><button type="button" class="ui-btn ui-btn-ghost ui-btn-sm">طباعة</button></div></div>
                </div>
                <div class="space-y-2">
                    <div class="ui-alert" role="status"><flux:icon.information-circle /><div><div class="ui-alert-title">الفاتورة مسودة</div><div>لن تؤثر على المخزون أو الحسابات حتى تحفظها.</div></div></div>
                    <div class="ui-alert ui-alert-success" role="status"><flux:icon.check-circle /><div><div class="ui-alert-title">تم ترحيل القيد</div><div>سند القبض RC-2210 رُحّل إلى حساب الصندوق.</div></div></div>
                    <div class="ui-alert ui-alert-warning" role="status"><flux:icon.exclamation-triangle /><div><div class="ui-alert-title">الكمية أكبر من المخزون</div><div>المتوفر 3 فقط من «سكر أبيض 2 كغ».</div></div></div>
                    <div class="ui-alert ui-alert-danger" role="alert"><flux:icon.x-circle /><div><div class="ui-alert-title">تجاوز حد الائتمان</div><div>رصيد الزبون بعد الفاتورة 5,420.00 ₪ والحد 5,000.00 ₪.</div></div></div>
                </div>
            </div>
        </section>

        {{-- 8. Cards --}}
        <section id="cards" class="scroll-mt-28 space-y-4" data-ds-section="cards">
            <div><h2 class="ui-h1">البطاقات ولوحة المؤشرات</h2><p class="ui-muted mt-1">بطاقة مؤشر واحدة لكل البرنامج: عنوان صغير، رقم كبير، تغيّر ملوّن، وأيقونة بخلفية فاتحة. لا بطاقات داخل بطاقات.</p></div>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ($kpis as $kpi)
                    <div class="ui-card ui-kpi" data-ds-kpi>
                        <div class="ui-kpi-top"><span class="ui-kpi-label">{{ $kpi['label'] }}</span><span class="ui-icon-tile {{ $kpi['tile'] }}"><flux:icon :icon="$kpi['icon']" /></span></div>
                        <div class="ui-kpi-value ui-amount" style="font-weight: 700">{{ $kpi['value'] }}@if ($kpi['currency'])<span class="ui-amount-currency">{{ $kpi['currency'] }}</span>@endif</div>
                        <div class="flex items-center gap-1.5"><span class="ui-kpi-delta {{ $kpi['up'] ? 'ui-amount-positive' : 'ui-amount-negative' }}">@if ($kpi['up'])<flux:icon.arrow-trending-up />@else<flux:icon.arrow-trending-down />@endif<span class="ui-num">{{ $kpi['delta'] }}</span></span><span class="ui-caption">عن الأمس</span></div>
                    </div>
                @endforeach
            </div>
            <div class="grid gap-3 lg:grid-cols-3">
                <div class="ui-card lg:col-span-2">
                    <div class="ui-card-header"><span class="ui-card-title">المبيعات خلال 6 أشهر</span><select class="ui-select ui-input-sm w-auto"><option>آخر 6 أشهر</option><option>هذه السنة</option></select></div>
                    <div class="ui-card-body">
                        <svg viewBox="0 0 600 160" class="h-40 w-full" role="img" aria-label="مبيعات متزايدة من 12 ألفاً إلى 25 ألفاً">
                            @foreach ([0, 40, 80, 120] as $gridY)<line x1="0" x2="600" y1="{{ $gridY + 10 }}" y2="{{ $gridY + 10 }}" style="stroke: var(--ui-border)" stroke-dasharray="3 4" />@endforeach
                            <path d="M0 110 C60 100 90 80 140 84 S220 104 260 92 S340 60 380 58 S460 40 500 30 S570 22 600 14 L600 150 L0 150 Z" style="fill: var(--ui-primary-soft)" />
                            <path d="M0 110 C60 100 90 80 140 84 S220 104 260 92 S340 60 380 58 S460 40 500 30 S570 22 600 14" fill="none" style="stroke: var(--ui-primary)" stroke-width="2.5" />
                        </svg>
                    </div>
                </div>
                <div class="ui-card">
                    <div class="ui-card-header"><span class="ui-card-title">آخر الحركات</span><button type="button" class="ui-btn ui-btn-link ui-small">عرض الكل</button></div>
                    <ul class="m-0 list-none p-0">
                        @foreach ([['document-text', '', 'فاتورة INV-10421', 'مؤسسة النور', '1,250.00', '10:24'], ['banknotes', 'ui-icon-tile-success', 'سند قبض RC-2210', 'سوبرماركت الريّان', '1,000.00', '09:48'], ['arrow-uturn-left', 'ui-icon-tile-danger', 'مردود RT-0087', 'محلات الأمانة', '-120.00', 'أمس']] as [$icon, $tile, $title, $party, $amount, $time])
                            <li class="flex items-center gap-3 px-4 py-2.5" style="border-bottom: 1px solid var(--ui-border)"><span class="ui-icon-tile {{ $tile }}"><flux:icon :icon="$icon" /></span><div class="min-w-0 flex-1"><div class="truncate font-semibold">{{ $title }}</div><div class="ui-caption">{{ $party }} · {{ $time }}</div></div><span class="ui-amount {{ str_starts_with($amount, '-') ? 'ui-amount-negative' : '' }}">{{ $amount }}</span></li>
                        @endforeach
                    </ul>
                </div>
            </div>
        </section>

        {{-- 9. Tables, filters and the invoice table --}}
        <section id="tables" class="scroll-mt-28 space-y-4" data-ds-section="tables">
            <div><h2 class="ui-h1">الجداول والفلاتر</h2><p class="ui-muted mt-1">رأس فاتح ثابت عند التمرير، صفوف 32px، الأرقام بمحاذاة نهاية العمود، والإجراءات في آخر عمود. الفلاتر في شريط واحد فوق الجدول.</p></div>
            <div class="ui-table-wrap" data-ds-table>
                <div class="ui-filter-bar">
                    <label class="ui-field ui-field-wide"><span class="ui-label">بحث</span><span class="ui-input-group"><span class="ui-input-icon"><flux:icon.magnifying-glass /></span><input class="ui-input ui-input-sm" placeholder="رقم الفاتورة أو اسم الزبون" /></span></label>
                    <label class="ui-field"><span class="ui-label">الفرع</span><select class="ui-select ui-input-sm"><option>كل الفروع</option><option>الرئيسي</option></select></label>
                    <label class="ui-field"><span class="ui-label">الحالة</span><select class="ui-select ui-input-sm"><option>الكل</option><option>مدفوعة</option><option>غير مدفوعة</option></select></label>
                    <label class="ui-field"><span class="ui-label">من تاريخ</span><input type="date" class="ui-input ui-input-sm" value="2026-12-01" /></label>
                    <div class="ui-toolbar-spacer"></div>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost"><flux:icon.funnel /> مسح الفلاتر</button>
                    <button type="button" class="ui-btn ui-btn-sm"><flux:icon.arrow-down-tray /> Excel</button>
                </div>
                <div class="flex items-center gap-1 px-3" style="border-bottom: 1px solid var(--ui-border)">
                    <div class="ui-tabs border-0" role="tablist" aria-label="حالة الفواتير">
                        @foreach ([['all', 'الكل', 128], ['unpaid', 'غير مدفوعة', 18], ['draft', 'مسودات', 4]] as [$key, $label, $count])
                            <button type="button" role="tab" class="ui-tab" x-on:click="tab = '{{ $key }}'" x-bind:aria-selected="(tab === '{{ $key }}').toString()" aria-selected="{{ $key === 'all' ? 'true' : 'false' }}">{{ $label }} <span class="ui-badge ui-num">{{ $count }}</span></button>
                        @endforeach
                    </div>
                </div>
                <table class="ui-table">
                    <thead>
                        <tr><th class="w-8"><input type="checkbox" aria-label="تحديد الكل" style="accent-color: var(--ui-primary)" /></th><th>رقم الفاتورة</th><th>الزبون</th><th>التاريخ</th><th>الفرع</th><th class="ui-col-num">الإجمالي</th><th class="ui-col-num">المدفوع</th><th class="ui-col-num">المتبقي</th><th>الحالة</th><th class="ui-col-actions"><span class="sr-only">إجراءات</span></th></tr>
                    </thead>
                    <tbody>
                        @foreach ($invoices as $index => $invoice)
                            @php $remaining = $invoice['total'] - $invoice['paid']; @endphp
                            <tr @if ($index === 1) aria-selected="true" @endif>
                                <td><input type="checkbox" aria-label="تحديد {{ $invoice['number'] }}" @checked($index === 1) style="accent-color: var(--ui-primary)" /></td>
                                <td class="ui-num ui-col-strong" style="color: var(--ui-primary-text)">{{ $invoice['number'] }}</td>
                                <td>{{ $invoice['customer'] }}</td>
                                <td class="ui-num ui-muted">{{ $invoice['date'] }}</td>
                                <td class="ui-muted">{{ $invoice['branch'] }}</td>
                                <td class="ui-col-num ui-col-strong">{{ $money($invoice['total']) }}</td>
                                <td class="ui-col-num">{{ $money($invoice['paid']) }}</td>
                                <td class="ui-col-num {{ $remaining > 0 ? 'ui-amount-negative' : 'ui-muted' }}">{{ $money($remaining) }}</td>
                                <td><span class="ui-badge ui-badge-{{ $invoice['status'][1] }} ui-badge-dot">{{ $invoice['status'][0] }}</span></td>
                                <td class="ui-col-actions"><span class="inline-flex"><button type="button" class="ui-btn ui-btn-icon ui-btn-sm ui-btn-ghost" aria-label="طباعة {{ $invoice['number'] }}"><flux:icon.printer /></button><button type="button" class="ui-btn ui-btn-icon ui-btn-sm ui-btn-ghost" aria-label="تعديل {{ $invoice['number'] }}"><flux:icon.pencil-square /></button></span></td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr><td colspan="5">الإجمالي · 6 فواتير</td><td class="ui-col-num">{{ $money(array_sum(array_column($invoices, 'total'))) }}</td><td class="ui-col-num">{{ $money(array_sum(array_column($invoices, 'paid'))) }}</td><td class="ui-col-num ui-amount-negative">{{ $money(array_sum(array_column($invoices, 'total')) - array_sum(array_column($invoices, 'paid'))) }}</td><td colspan="2"></td></tr>
                    </tfoot>
                </table>
                <div class="ui-pagination"><span>عرض 1–6 من 128</span><span class="inline-flex gap-1"><button type="button" class="ui-btn ui-btn-sm" disabled>السابق</button><button type="button" class="ui-btn ui-btn-sm ui-btn-soft" aria-current="page">1</button><button type="button" class="ui-btn ui-btn-sm">2</button><button type="button" class="ui-btn ui-btn-sm">التالي</button></span></div>
            </div>

            <div class="ui-card" data-ds-invoice>
                <div class="ui-card-header">
                    <div class="flex items-center gap-2"><span class="ui-page-title">فاتورة مبيعات</span><span class="ui-badge ui-badge-success">جديدة</span><span class="ui-caption ui-num">INV-10422</span></div>
                    <div class="ui-toolbar"><button type="button" class="ui-btn ui-btn-ghost"><flux:icon.chart-bar /> التكلفة</button><button type="button" class="ui-btn">أدوات <flux:icon.chevron-down /></button><button type="button" class="ui-btn"><kbd class="ui-kbd">F6</kbd> حفظ وطباعة</button><button type="button" class="ui-btn ui-btn-save"><kbd class="ui-kbd">F3</kbd> حفظ</button></div>
                </div>
                <div class="grid gap-3 p-3 sm:grid-cols-2 lg:grid-cols-[8rem_9rem_minmax(0,1fr)_10rem_10rem]" style="border-bottom: 1px solid var(--ui-border)">
                    <label class="ui-field"><span class="ui-label">رقم الفاتورة</span><input class="ui-input ui-num" value="INV-10422" readonly /></label>
                    <label class="ui-field"><span class="ui-label">التاريخ</span><input type="date" class="ui-input" value="2026-12-08" /></label>
                    <label class="ui-field"><span class="ui-label">الزبون</span><span class="ui-input-group"><span class="ui-input-icon"><flux:icon.user /></span><input class="ui-input" value="مؤسسة النور للتجارة" /></span></label>
                    <label class="ui-field"><span class="ui-label">الفرع</span><select class="ui-select"><option>الرئيسي</option></select></label>
                    <div class="ui-field"><span class="ui-label">الرصيد الحالي</span><span class="ui-input ui-input-num flex items-center justify-end ui-amount-negative" style="background: var(--ui-surface-alt)">1,250.00</span></div>
                </div>
                <div class="overflow-x-auto">
                    <table class="ui-table">
                        <thead><tr><th class="ui-col-center w-10">#</th><th class="w-28">رقم الصنف</th><th>اسم الصنف</th><th class="ui-col-num w-20">المخزون</th><th class="ui-col-num w-24">الكمية</th><th class="ui-col-num w-28">سعر الوحدة</th><th class="ui-col-num w-28">المجموع</th><th class="ui-col-actions"><span class="sr-only">حذف</span></th></tr></thead>
                        <tbody>
                            @foreach ($lines as $index => $line)
                                <tr>
                                    <td class="ui-col-center ui-muted ui-num">{{ $index + 1 }}</td>
                                    <td class="ui-num ui-muted">{{ $line['code'] }}</td>
                                    <td class="ui-col-strong">{{ $line['name'] }}</td>
                                    <td class="ui-col-num {{ $line['stock'] < $line['qty'] ? 'ui-amount-negative' : 'ui-muted' }}">{{ $line['stock'] }}</td>
                                    <td class="ui-col-num"><input class="ui-input ui-input-num ui-input-sm w-20" value="{{ $line['qty'] }}" aria-label="الكمية" /></td>
                                    <td class="ui-col-num"><input class="ui-input ui-input-num ui-input-sm w-24" value="{{ $money($line['price']) }}" aria-label="السعر" /></td>
                                    <td class="ui-col-num ui-col-strong">{{ $money($line['qty'] * $line['price']) }}</td>
                                    <td class="ui-col-actions"><button type="button" class="ui-btn ui-btn-icon ui-btn-sm ui-btn-danger-ghost" aria-label="حذف {{ $line['name'] }}"><flux:icon.trash /></button></td>
                                </tr>
                            @endforeach
                            <tr class="ui-row-entry">
                                <td class="ui-col-center" style="color: var(--ui-primary-text)"><flux:icon.plus class="ui-icon-xs inline" /></td>
                                <td colspan="3"><span class="ui-input-group"><span class="ui-input-icon"><flux:icon.qr-code /></span><input class="ui-input ui-input-sm" placeholder="ابحث بالاسم أو الباركود (F9)" /></span></td>
                                <td class="ui-col-num"><input class="ui-input ui-input-num ui-input-sm w-20" value="1" aria-label="كمية الصنف الجديد" /></td>
                                <td class="ui-col-num"><input class="ui-input ui-input-num ui-input-sm w-24" value="0.00" aria-label="سعر الصنف الجديد" /></td>
                                <td></td>
                                <td class="ui-col-actions"><button type="button" class="ui-btn ui-btn-icon ui-btn-sm ui-btn-primary" aria-label="إضافة السطر"><flux:icon.plus /></button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="space-y-2 p-3">
                    @php $gross = array_sum(array_map(fn ($line) => $line['qty'] * $line['price'], $lines)); @endphp
                    <div class="ui-totals" data-ds-totals>
                        <div class="ui-totals-cell"><span class="ui-totals-label">عدد الأصناف</span><span class="ui-totals-value ui-num">{{ count($lines) }}</span></div>
                        <div class="ui-totals-cell"><span class="ui-totals-label">قبل الخصم</span><span class="ui-totals-value ui-amount">{{ $money($gross) }}</span></div>
                        <label class="ui-totals-cell"><span class="ui-totals-label">خصم إضافي</span><input class="ui-input ui-input-num ui-input-sm" value="0.00" /></label>
                        <div class="ui-totals-cell"><span class="ui-totals-label" style="color: var(--ui-danger-text)">الخصم الإجمالي</span><span class="ui-totals-value ui-amount ui-amount-negative">0.00</span></div>
                        <label class="ui-totals-cell" style="flex-grow: 2"><span class="ui-totals-label">ملاحظات</span><input class="ui-input ui-input-sm" placeholder="اختياري" /></label>
                        <div class="ui-totals-cell ui-totals-grand"><span class="ui-totals-label">الإجمالي النهائي</span><span class="ui-totals-value ui-amount">{{ $money($gross) }}<span class="ui-amount-currency">₪</span></span></div>
                    </div>
                    <div class="ui-shortcuts" data-ds-shortcuts>
                        @foreach ([['Enter', 'التالي'], ['F3', 'حفظ'], ['F6', 'حفظ وطباعة'], ['Shift+F2', 'جديد'], ['F2', 'الأسعار'], ['F7', 'استعلام'], ['F8', 'الزبون'], ['F9', 'الصنف'], ['Esc', 'إغلاق']] as [$key, $label])
                            <span><kbd class="ui-kbd">{{ $key }}</kbd> {{ $label }}</span>
                        @endforeach
                    </div>
                </div>
            </div>
        </section>

        {{-- 10. Menus, tabs and dialogs --}}
        <section id="overlays" class="scroll-mt-28 space-y-4" data-ds-section="overlays">
            <div><h2 class="ui-h1">القوائم والنوافذ المنبثقة</h2><p class="ui-muted mt-1">نافذة واحدة بثلاثة أجزاء: عنوان، محتوى، وتذييل للأزرار. الإجراء الأساسي في نهاية التذييل، و Esc يغلق دائماً. على الموبايل تظهر من الأسفل.</p></div>
            <div class="grid gap-3 lg:grid-cols-3">
                <div class="ui-card ui-card-body space-y-3">
                    <div class="ui-overline">قائمة منسدلة</div>
                    <div class="relative inline-block" x-on:click.outside="menu = false" x-on:keydown.escape="menu = false">
                        <button type="button" class="ui-btn" x-on:click="menu = ! menu" x-bind:aria-expanded="menu.toString()" aria-expanded="false" aria-haspopup="menu">أدوات <flux:icon.chevron-down /></button>
                        <div x-cloak x-show="menu" x-transition.origin.top class="ui-menu absolute z-30 mt-1" style="inset-inline-start: 0" role="menu">
                            <button type="button" role="menuitem" class="ui-menu-item"><flux:icon.chat-bubble-left-ellipsis /> ملاحظات الفاتورة</button>
                            <button type="button" role="menuitem" class="ui-menu-item"><flux:icon.document-arrow-down /> تحميل PDF</button>
                            <button type="button" role="menuitem" class="ui-menu-item"><flux:icon.printer /> طباعة حرارية <kbd class="ui-kbd">F6</kbd></button>
                            <div class="ui-menu-sep" role="separator"></div>
                            <button type="button" role="menuitem" class="ui-menu-item ui-menu-item-danger"><flux:icon.trash /> حذف الفاتورة</button>
                        </div>
                    </div>
                    <div class="ui-menu static w-full shadow-none" role="menu" aria-label="معاينة القائمة">
                        <button type="button" role="menuitem" class="ui-menu-item"><flux:icon.document-text /> كشف الحساب</button>
                        <button type="button" role="menuitem" class="ui-menu-item"><flux:icon.share /> مشاركة عبر واتساب</button>
                        <div class="ui-menu-sep" role="separator"></div>
                        <button type="button" role="menuitem" class="ui-menu-item ui-menu-item-danger"><flux:icon.trash /> حذف</button>
                    </div>
                </div>
                <div class="ui-card ui-card-body space-y-3">
                    <div class="ui-overline">التبويبات والمفاتيح</div>
                    <div class="ui-tabs" role="tablist" aria-label="أقسام المنتج">
                        <button type="button" role="tab" class="ui-tab" aria-selected="true">البيانات</button>
                        <button type="button" role="tab" class="ui-tab" aria-selected="false">الأسعار <span class="ui-badge">3</span></button>
                        <button type="button" role="tab" class="ui-tab" aria-selected="false">الحركات</button>
                    </div>
                    <div class="ui-segmented" role="group" aria-label="الفترة"><button type="button" aria-pressed="true">اليوم</button><button type="button" aria-pressed="false">الأسبوع</button><button type="button" aria-pressed="false">الشهر</button></div>
                </div>
                <div class="ui-card ui-card-body space-y-3">
                    <div class="ui-overline">النوافذ</div>
                    <div class="ui-toolbar">
                        <button type="button" class="ui-btn ui-btn-primary" x-on:click="dialog = true">نافذة نموذج</button>
                        <button type="button" class="ui-btn ui-btn-danger" x-on:click="confirm = true">نافذة تأكيد حذف</button>
                    </div>
                    <p class="ui-small">تُغلق بـ Esc أو بالنقر خارجها، ويبقى التركيز داخلها حتى تُغلق.</p>
                </div>
            </div>

            <div x-cloak x-show="dialog" class="ui-overlay" x-on:keydown.escape.window="dialog = false" x-on:click.self="dialog = false">
                <div class="ui-dialog" role="dialog" aria-modal="true" aria-labelledby="ds-dialog-title" x-trap.inert.noscroll="dialog">
                    <div class="ui-dialog-header"><div><div id="ds-dialog-title" class="ui-dialog-title">سند قبض جديد</div><div class="ui-small mt-0.5">يُرحّل إلى حساب الصندوق عند الحفظ.</div></div><button type="button" class="ui-btn ui-btn-icon ui-btn-ghost ui-btn-sm" aria-label="إغلاق" x-on:click="dialog = false"><flux:icon.x-mark /></button></div>
                    <div class="ui-dialog-body grid gap-3 sm:grid-cols-2">
                        <label class="ui-field sm:col-span-2"><span class="ui-label ui-label-required">الزبون</span><input class="ui-input" value="سوبرماركت الريّان" /></label>
                        <label class="ui-field"><span class="ui-label ui-label-required">المبلغ</span><span class="ui-input-group"><input class="ui-input ui-input-num" value="1,000.00" /><span class="ui-addon">₪</span></span></label>
                        <label class="ui-field"><span class="ui-label">طريقة الدفع</span><select class="ui-select"><option>نقدي</option><option>تحويل بنكي</option><option>شيك</option></select></label>
                        <label class="ui-field sm:col-span-2"><span class="ui-label">البيان</span><input class="ui-input" placeholder="دفعة من حساب فاتورة INV-10420" /></label>
                    </div>
                    <div class="ui-dialog-footer"><button type="button" class="ui-btn ui-btn-ghost" x-on:click="dialog = false">إلغاء</button><button type="button" class="ui-btn ui-btn-save" x-on:click="dialog = false"><flux:icon.check /> حفظ السند <kbd class="ui-kbd">F3</kbd></button></div>
                </div>
            </div>
            <div x-cloak x-show="confirm" class="ui-overlay" x-on:keydown.escape.window="confirm = false" x-on:click.self="confirm = false">
                <div class="ui-dialog ui-dialog-sm" role="alertdialog" aria-modal="true" aria-labelledby="ds-confirm-title" aria-describedby="ds-confirm-text" x-trap.inert.noscroll="confirm">
                    <div class="ui-dialog-header"><div class="flex gap-3"><span class="ui-icon-tile ui-icon-tile-danger"><flux:icon.exclamation-triangle /></span><div><div id="ds-confirm-title" class="ui-dialog-title">حذف الفاتورة INV-10418؟</div><p id="ds-confirm-text" class="ui-small mt-1">سيُعاد المخزون ويُعكس القيد المحاسبي. لا يمكن التراجع عن الحذف.</p></div></div></div>
                    <div class="ui-dialog-footer"><button type="button" class="ui-btn ui-btn-ghost" x-on:click="confirm = false">إلغاء</button><button type="button" class="ui-btn ui-btn-danger" x-on:click="confirm = false"><flux:icon.trash /> حذف نهائياً</button></div>
                </div>
            </div>
        </section>

        {{-- 11. Application shell --}}
        <section id="shell" class="scroll-mt-28 space-y-4" data-ds-section="shell">
            <div><h2 class="ui-h1">هيكل التطبيق</h2><p class="ui-muted mt-1">قائمة جانبية كحلية قابلة للطي مجمّعة حسب العمل، وشريط علوي فيه البحث والإضافة السريعة والفرع والمستخدم، ثم الصفحات المفتوحة كتبويبات. على الموبايل تتحول القائمة إلى درج.</p></div>
            <div class="ui-card overflow-hidden" style="height: 34rem">
                <div class="ui-shell h-full" x-bind:data-collapsed="collapsed.toString()" data-collapsed="false" data-ds-shell>
                    <aside class="ui-sidebar" aria-label="القائمة الرئيسية">
                        <div class="ui-sidebar-brand"><x-wasla-logo variant="mark" :size="28" /><span class="ui-sidebar-brand-text" dir="ltr">Wasla<span style="color: #5fd3c3">POS</span></span></div>
                        <nav class="flex flex-col gap-0.5 overflow-y-auto">
                            @foreach ($nav as $group)
                                @if ($group['group'])<div class="ui-nav-group">{{ $group['group'] }}</div>@endif
                                @foreach ($group['items'] as $item)
                                    <a href="#shell" class="ui-nav-item" @if (! empty($item['current'])) aria-current="page" @endif title="{{ $item['label'] }}"><flux:icon :icon="$item['icon']" /><span class="ui-nav-label">{{ $item['label'] }}</span>@if (! empty($item['kbd']))<kbd class="ui-kbd">{{ $item['kbd'] }}</kbd>@endif @if (! empty($item['count']))<span class="ui-count">{{ $item['count'] }}</span>@endif</a>
                                @endforeach
                            @endforeach
                        </nav>
                        <div class="mt-auto"><button type="button" class="ui-nav-item w-full border-0 bg-transparent" x-on:click="collapsed = ! collapsed" x-bind:aria-expanded="(! collapsed).toString()"><flux:icon.chevron-double-right class="ui-icon-directional" /><span class="ui-nav-label">طي القائمة</span></button></div>
                    </aside>
                    <div class="flex min-w-0 flex-col">
                        <header class="ui-header">
                            <div class="ui-header-search"><span class="ui-input-group"><span class="ui-input-icon"><flux:icon.magnifying-glass /></span><input class="ui-input" placeholder="ابحث عن فاتورة، زبون، صنف…" /></span></div>
                            <kbd class="ui-kbd hidden sm:inline-flex">Ctrl K</kbd>
                            <div class="ui-toolbar-spacer"></div>
                            <button type="button" class="ui-btn ui-btn-primary ui-btn-icon" aria-label="إضافة سريعة"><flux:icon.plus /></button>
                            <button type="button" class="ui-btn ui-btn-ghost hidden sm:inline-flex"><flux:icon.building-storefront /> الفرع الرئيسي <flux:icon.chevron-down /></button>
                            <button type="button" class="ui-btn ui-btn-ghost ui-btn-icon relative" aria-label="التنبيهات، 3 جديدة"><flux:icon.bell /><span class="ui-count absolute -top-0.5" style="inset-inline-end: -2px">3</span></button>
                            <span class="ui-avatar" aria-label="المستخدم: زياد">ز</span>
                        </header>
                        <div class="ui-worktabs" role="tablist" aria-label="الصفحات المفتوحة">
                            @foreach (['لوحة التحكم', 'فاتورة مبيعات جديدة', 'كشف حساب: مؤسسة النور'] as $index => $openTab)
                                <div class="ui-worktab" role="tab" aria-selected="{{ $index === 0 ? 'true' : 'false' }}" tabindex="0"><span class="ui-worktab-label">{{ $openTab }}</span><button type="button" class="ui-worktab-close" aria-label="إغلاق {{ $openTab }}"><flux:icon.x-mark /></button></div>
                            @endforeach
                        </div>
                        <div class="ui-content min-h-0 flex-1 space-y-3 overflow-auto">
                            <div class="ui-page-header"><div><div class="ui-page-title">لوحة التحكم</div><div class="ui-page-subtitle">الفرع الرئيسي · الثلاثاء 8 كانون الأول</div></div><div class="ui-toolbar"><div class="ui-segmented"><button type="button" aria-pressed="true">اليوم</button><button type="button" aria-pressed="false">الشهر</button></div><button type="button" class="ui-btn ui-btn-primary"><flux:icon.plus /> فاتورة جديدة</button></div></div>
                            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                                @foreach ($kpis as $kpi)
                                    <div class="ui-card ui-kpi"><div class="ui-kpi-top"><span class="ui-kpi-label">{{ $kpi['label'] }}</span><span class="ui-icon-tile {{ $kpi['tile'] }}"><flux:icon :icon="$kpi['icon']" /></span></div><div class="ui-kpi-value ui-amount">{{ $kpi['value'] }}</div></div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        {{-- 12. Point of sale --}}
        <section id="pos" class="scroll-mt-28 space-y-4" data-ds-section="pos">
            <div><h2 class="ui-h1">نقطة البيع</h2><p class="ui-muted mt-1">نفس الهوية بأحجام لمس: أزرار 48px، بطاقات أصناف كبيرة، والإجمالي ظاهر دائماً بخط 28px.</p></div>
            <div class="ui-pos grid gap-3 lg:grid-cols-[minmax(0,1fr)_22rem]">
                <div class="ui-card ui-card-body space-y-3">
                    <span class="ui-input-group"><span class="ui-input-icon"><flux:icon.qr-code /></span><input class="ui-input" placeholder="امسح الباركود أو ابحث عن صنف" /></span>
                    <div class="flex gap-2 overflow-x-auto"><button type="button" class="ui-btn ui-btn-soft">الكل</button><button type="button" class="ui-btn">مخبوزات</button><button type="button" class="ui-btn">ألبان</button><button type="button" class="ui-btn">مواد غذائية</button><button type="button" class="ui-btn">مشروبات</button></div>
                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        @foreach ($posProducts as [$name, $price])
                            <button type="button" class="ui-pos-tile"><span class="ui-pos-tile-name">{{ $name }}</span><span class="ui-pos-tile-price ui-amount">{{ $money($price) }}</span></button>
                        @endforeach
                    </div>
                </div>
                <div class="ui-card flex flex-col">
                    <div class="ui-card-header"><span class="ui-card-title">السلة · 3 أصناف</span><button type="button" class="ui-btn ui-btn-sm ui-btn-danger-ghost" style="height: var(--ui-control-sm)"><flux:icon.trash /> تفريغ</button></div>
                    <ul class="m-0 flex-1 list-none p-0">
                        @foreach ([['خبز عربي كبير', 2, 4.00], ['حليب طازج 1 لتر', 1, 6.50], ['جبنة بيضاء 500غ', 1, 18.00]] as [$name, $qty, $price])
                            <li class="flex items-center gap-2 px-4 py-2" style="border-bottom: 1px solid var(--ui-border)"><div class="min-w-0 flex-1"><div class="truncate font-semibold">{{ $name }}</div><div class="ui-caption ui-num">{{ $qty }} × {{ $money($price) }}</div></div><span class="ui-amount">{{ $money($qty * $price) }}</span></li>
                        @endforeach
                    </ul>
                    <div class="space-y-2 p-3">
                        <div class="ui-pos-total"><span>الإجمالي</span><span class="ui-amount">32.50</span></div>
                        <div class="grid grid-cols-2 gap-2"><button type="button" class="ui-btn ui-btn-xl">تعليق</button><button type="button" class="ui-btn ui-btn-save ui-btn-xl"><flux:icon.banknotes /> دفع</button></div>
                    </div>
                </div>
            </div>
            <div class="ui-card ui-card-body max-w-xs">
                <div class="ui-overline mb-2">لوحة الأرقام</div>
                <div class="ui-keypad">
                    @foreach (['7', '8', '9', '4', '5', '6', '1', '2', '3', '.', '0', '⌫'] as $key)
                        <button type="button" class="ui-btn ui-num" @if ($key === '⌫') aria-label="حذف رقم" @endif>{{ $key }}</button>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- 13. Sign in --}}
        <section id="login" class="scroll-mt-28 space-y-4" data-ds-section="login">
            <div><h2 class="ui-h1">تسجيل الدخول</h2><p class="ui-muted mt-1">صفحة هادئة: الشعار، النموذج، ولوحة جانبية كحلية بمعلومة واحدة. على الموبايل يبقى النموذج وحده.</p></div>
            <div class="ui-card grid overflow-hidden md:grid-cols-2">
                <div class="flex flex-col justify-center gap-5 p-8">
                    <x-wasla-logo :size="34" />
                    <div><div class="ui-h1">مرحباً بعودتك</div><p class="ui-small mt-1">سجّل الدخول لإدارة متجرك وفروعك.</p></div>
                    <div class="space-y-3">
                        <label class="ui-field"><span class="ui-label">البريد الإلكتروني</span><input class="ui-input" style="height: var(--ui-control-lg)" type="email" dir="ltr" placeholder="name@company.com" /></label>
                        <label class="ui-field"><span class="flex justify-between"><span class="ui-label">كلمة المرور</span><a href="#login" class="ui-btn ui-btn-link ui-small">نسيت كلمة المرور؟</a></span><input class="ui-input" style="height: var(--ui-control-lg)" type="password" value="password" /></label>
                        <label class="ui-check"><input type="checkbox" checked /> تذكرني على هذا الجهاز</label>
                        <button type="button" class="ui-btn ui-btn-primary ui-btn-lg ui-btn-block">تسجيل الدخول</button>
                        <button type="button" class="ui-btn ui-btn-lg ui-btn-block"><flux:icon.finger-print /> الدخول بمفتاح المرور</button>
                    </div>
                </div>
                <div class="hidden flex-col justify-between gap-6 p-8 md:flex" style="background: #0E1627; color: #c3cde0">
                    <x-wasla-logo variant="mark" :size="40" />
                    <div class="space-y-3">
                        <div class="text-xl font-bold text-white">المبيعات والمخزون والحسابات في مكان واحد.</div>
                        <p class="text-sm">كل فاتورة تُحدّث المخزون وحساب الزبون والقيود في نفس اللحظة، في كل الفروع.</p>
                    </div>
                    <div class="flex gap-4 text-xs"><span class="inline-flex items-center gap-1"><flux:icon.shield-check class="size-4" /> اتصال آمن</span><span class="inline-flex items-center gap-1"><flux:icon.signal-slash class="size-4" /> يعمل بلا إنترنت</span></div>
                </div>
            </div>
        </section>
    </main>

    <footer class="border-t py-4 text-center ui-caption" style="border-color: var(--ui-border)">Wasla UI · <code dir="ltr">resources/css/wasla-ui.css</code> · <code dir="ltr">&lt;x-wasla-logo&gt;</code></footer>
</div>
@fluxScripts
</body>
</html>
