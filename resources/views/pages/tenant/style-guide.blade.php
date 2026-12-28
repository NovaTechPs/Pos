@php
    /** Sample rows for the table demo; nothing here touches stored data. */
    $sampleInvoices = [
        ['number' => 'INV-10421', 'customer' => 'مؤسسة النور للتجارة', 'date' => '2026-12-07', 'method' => 'نقدي', 'total' => 1250.00, 'paid' => 1250.00, 'status' => 'success', 'statusLabel' => 'مدفوعة'],
        ['number' => 'INV-10420', 'customer' => 'سوبرماركت الريّان', 'date' => '2026-12-07', 'method' => 'آجل', 'total' => 3480.50, 'paid' => 1000.00, 'status' => 'warning', 'statusLabel' => 'جزئية'],
        ['number' => 'INV-10419', 'customer' => 'زبون نقدي', 'date' => '2026-12-06', 'method' => 'بطاقة', 'total' => 86.25, 'paid' => 86.25, 'status' => 'success', 'statusLabel' => 'مدفوعة'],
        ['number' => 'INV-10418', 'customer' => 'محلات الأمانة', 'date' => '2026-12-06', 'method' => 'آجل', 'total' => 920.00, 'paid' => 0.00, 'status' => 'danger', 'statusLabel' => 'غير مدفوعة'],
        ['number' => 'INV-10417', 'customer' => 'شركة البركة للمواد الغذائية', 'date' => '2026-12-05', 'method' => 'تحويل', 'total' => 15400.00, 'paid' => 15400.00, 'status' => 'success', 'statusLabel' => 'مدفوعة'],
    ];

    $colors = [
        ['name' => 'Primary Blue', 'ar' => 'الأزرق الأساسي', 'hex' => '#1F4FD6', 'token' => 'wp-primary', 'use' => 'الإجراءات الأساسية، الروابط، التبويب النشط', 'dark' => true],
        ['name' => 'Dark Navy', 'ar' => 'الكحلي', 'hex' => '#172033', 'token' => 'wp-navy', 'use' => 'القائمة العلوية، رؤوس الجداول والنوافذ، النص الأساسي', 'dark' => true],
        ['name' => 'Success Green', 'ar' => 'الأخضر', 'hex' => '#18864F', 'token' => 'wp-success', 'use' => 'الأيقونات والمؤشرات الإيجابية', 'dark' => true],
        ['name' => 'Save Green', 'ar' => 'أخضر الحفظ', 'hex' => '#18864F', 'token' => 'wp-success-strong', 'use' => 'أزرار الحفظ (تباين 4.6 مع الأبيض)', 'dark' => true],
        ['name' => 'Background', 'ar' => 'الخلفية', 'hex' => '#F3F5F9', 'token' => 'wp-bg', 'use' => 'خلفية الصفحات', 'dark' => false],
        ['name' => 'Surface', 'ar' => 'السطح', 'hex' => '#FFFFFF', 'token' => 'wp-surface', 'use' => 'البطاقات والجداول والنوافذ', 'dark' => false],
        ['name' => 'Border', 'ar' => 'الحدود', 'hex' => '#DCE2EB', 'token' => 'wp-border', 'use' => 'حدود البطاقات والفواصل', 'dark' => false],
        ['name' => 'Secondary Text', 'ar' => 'النص الثانوي', 'hex' => '#4F5B6E', 'token' => 'wp-text-secondary', 'use' => 'النص المساعد على الأبيض فقط', 'dark' => true],
        ['name' => 'Light Blue', 'ar' => 'الأزرق الفاتح', 'hex' => '#EFF4FF', 'token' => 'wp-primary-soft', 'use' => 'التحديد، المرور، خلفية الأيقونات', 'dark' => false],
    ];

    $menuGroups = [
        ['label' => 'المبيعات', 'icon' => 'shopping-cart', 'items' => [
            ['icon' => 'calculator', 'title' => 'نقطة البيع', 'text' => 'بيع سريع بالباركود', 'key' => 'Alt+1'],
            ['icon' => 'document-text', 'title' => 'فواتير المبيعات', 'text' => 'بحث وتعديل وطباعة', 'key' => 'Alt+2'],
            ['icon' => 'truck', 'title' => 'مبيعات الجملة', 'text' => 'فواتير الزبائن والتجار', 'key' => null],
            ['icon' => 'arrow-uturn-left', 'title' => 'مردود المبيعات', 'text' => 'إرجاع الأصناف للمخزون', 'key' => null],
        ]],
        ['label' => 'المشتريات', 'icon' => 'inbox-arrow-down', 'items' => []],
        ['label' => 'المخزون', 'icon' => 'cube', 'items' => []],
        ['label' => 'المحاسبة', 'icon' => 'banknotes', 'items' => []],
        ['label' => 'التقارير', 'icon' => 'chart-bar', 'items' => []],
    ];

    $shortcuts = [
        ['F1', 'الفواتير المعلقة'], ['F2', 'تعليق الفاتورة'], ['F3', 'حفظ'], ['F4', 'فاتورة جديدة'],
        ['F6', 'حفظ وطباعة'], ['F7', 'حذف الصنف المحدد'], ['F8', 'آخر سعر للزبون'], ['F9', 'سجل الأسعار'], ['F10', 'البحث عن صنف'], ['Ctrl+K', 'البحث في الصفحات'], ['Esc', 'إغلاق النافذة'],
    ];
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl" data-theme="blue">
<head>
    @include('layouts.partials.head', ['title' => 'دليل الهوية البصرية'])
</head>
<body class="wp-app min-h-screen" data-style-guide>

    {{-- ===== Top menu ===== --}}
    <header x-data="{ open: null }" x-on:keydown.escape.window="open = null" class="relative">
        <nav class="wp-topnav" aria-label="التنقل الرئيسي (عرض توضيحي)">
            <div class="wp-topnav-brand">
                <span class="grid size-7 place-items-center rounded-md bg-wp-primary"><flux:icon.bolt class="size-4" aria-hidden="true" /></span>
                WaslaPOS
            </div>
            <div class="hidden items-center gap-1 md:flex">
                <a href="#" class="wp-topnav-item" aria-current="page"><flux:icon.home aria-hidden="true" /> الرئيسية</a>
                @foreach ($menuGroups as $index => $group)
                    <div class="relative">
                        <button type="button" class="wp-topnav-item" x-on:click="open = open === {{ $index }} ? null : {{ $index }}"
                            x-bind:aria-expanded="open === {{ $index }} ? 'true' : 'false'" aria-controls="wp-menu-{{ $index }}">
                            <flux:icon :name="$group['icon']" aria-hidden="true" /> {{ $group['label'] }}
                            <flux:icon.chevron-down class="!size-3" aria-hidden="true" />
                        </button>
                        @if (count($group['items']))
                            <div id="wp-menu-{{ $index }}" class="wp-menu" x-cloak x-show="open === {{ $index }}" x-on:click.outside="open = null" x-transition.opacity.duration.150ms>
                                @foreach ($group['items'] as $item)
                                    <a href="#" class="wp-menu-item">
                                        <span class="wp-menu-icon"><flux:icon :name="$item['icon']" aria-hidden="true" /></span>
                                        <span class="min-w-0 flex-1">
                                            <span class="wp-menu-title">{{ $item['title'] }}</span>
                                            <span class="wp-menu-text">{{ $item['text'] }}</span>
                                        </span>
                                        @if ($item['key'])<span class="wp-kbd" dir="ltr">{{ $item['key'] }}</span>@endif
                                    </a>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
            <div class="ms-auto flex items-center gap-1">
                <button type="button" class="wp-topnav-item" aria-label="البحث في الصفحات"><flux:icon.magnifying-glass aria-hidden="true" /> <span class="hidden lg:inline">بحث</span> <span class="wp-kbd hidden !border-white/25 !bg-white/10 lg:inline-flex" dir="ltr">Ctrl+K</span></button>
                <button type="button" class="wp-topnav-item" aria-label="الإشعارات"><flux:icon.bell aria-hidden="true" /></button>
                <button type="button" class="wp-topnav-item"><flux:icon.user-circle aria-hidden="true" /> <span class="hidden sm:inline">المدير</span></button>
                <button type="button" class="wp-topnav-item md:hidden" aria-label="فتح القائمة"><flux:icon.bars-3 aria-hidden="true" /></button>
            </div>
        </nav>

        {{-- ===== Open page tabs ===== --}}
        <div x-data="{ tabs: ['دليل الهوية البصرية', 'فواتير المبيعات', 'نقطة البيع', 'كشف حساب زبون'], active: 0 }" class="wp-tabs" role="tablist" aria-label="الصفحات المفتوحة">
            <template x-for="(tab, index) in tabs" :key="tab">
                <div class="wp-tab" :aria-selected="active === index ? 'true' : 'false'">
                    <button type="button" role="tab" class="wp-tab-label" :aria-selected="active === index ? 'true' : 'false'" x-on:click="active = index">
                        <flux:icon.document aria-hidden="true" /> <span x-text="tab"></span>
                    </button>
                    <button type="button" class="wp-tab-close" :aria-label="'إغلاق ' + tab" x-on:click="tabs.splice(index, 1); active = Math.max(0, Math.min(active, tabs.length - 1))" x-show="tabs.length > 1">
                        <flux:icon.x-mark aria-hidden="true" />
                    </button>
                </div>
            </template>
        </div>
    </header>

    <main class="mx-auto max-w-7xl space-y-4 p-3 sm:p-4" x-data="{ dialog: false, saving: false, merge: true }">

        <div class="wp-page-header">
            <div>
                <h1 class="wp-page-title">WaslaPOS Professional ERP Theme</h1>
                <p class="wp-page-subtitle">دليل الهوية البصرية الموحّدة: الألوان والخطوط والمكونات المشتركة لكل صفحات النظام.</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <span class="wp-badge wp-badge-primary">الإصدار 1.0 — للمراجعة</span>
                <span class="wp-badge wp-badge-neutral">IBM Plex Sans Arabic</span>
            </div>
        </div>

        {{-- ===== Colours ===== --}}
        <section class="wp-card" aria-labelledby="sg-colors">
            <div class="wp-card-header"><h2 id="sg-colors" class="wp-section-title">لوحة الألوان</h2><span class="wp-help">كل لون له اسم ثابت (Token) يُستخدم بدل الأكواد المباشرة</span></div>
            <div class="wp-card-body grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                @foreach ($colors as $color)
                    <div class="overflow-hidden rounded-lg border border-wp-border" data-style-guide-color="{{ $color['token'] }}">
                        <div class="flex h-16 items-end p-2 text-xs font-bold {{ $color['dark'] ? 'text-white' : 'text-wp-text' }}" style="background: {{ $color['hex'] }}">{{ $color['name'] }}</div>
                        <div class="space-y-0.5 p-2">
                            <div class="text-xs font-bold">{{ $color['ar'] }}</div>
                            <div class="font-mono text-xs text-wp-text-secondary" dir="ltr">{{ $color['hex'] }} · {{ $color['token'] }}</div>
                            <div class="text-xs text-wp-text-secondary">{{ $color['use'] }}</div>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        <div class="grid gap-4 lg:grid-cols-2">
            {{-- ===== Typography ===== --}}
            <section class="wp-card" aria-labelledby="sg-type">
                <div class="wp-card-header"><h2 id="sg-type" class="wp-section-title">الخطوط والأحجام</h2></div>
                <div class="wp-card-body space-y-2">
                    <div class="flex items-baseline justify-between gap-3 border-b border-wp-border pb-2"><span class="text-lg font-bold">عنوان الصفحة</span><span class="font-mono text-xs text-wp-text-secondary" dir="ltr">18px · 700</span></div>
                    <div class="flex items-baseline justify-between gap-3 border-b border-wp-border pb-2"><span class="text-[15px] font-bold">عنوان القسم</span><span class="font-mono text-xs text-wp-text-secondary" dir="ltr">15px · 700</span></div>
                    <div class="flex items-baseline justify-between gap-3 border-b border-wp-border pb-2"><span class="text-sm">النص الأساسي للنماذج والقوائم</span><span class="font-mono text-xs text-wp-text-secondary" dir="ltr">14px · 400</span></div>
                    <div class="flex items-baseline justify-between gap-3 border-b border-wp-border pb-2"><span class="text-[13px]">خلايا الجداول والحقول</span><span class="font-mono text-xs text-wp-text-secondary" dir="ltr">13px · 400</span></div>
                    <div class="flex items-baseline justify-between gap-3"><span class="text-xs text-wp-text-secondary">نص مساعد وتسميات — أصغر حجم مسموح</span><span class="font-mono text-xs text-wp-text-secondary" dir="ltr">12px · 600</span></div>
                    <div class="wp-alert wp-alert-info mt-2"><flux:icon.information-circle aria-hidden="true" /><span>الأرقام والمبالغ بعرض ثابت ومحاذاة لليسار: <span class="wp-num font-bold">15,400.00</span></span></div>
                </div>
            </section>

            {{-- ===== Shortcuts ===== --}}
            <section class="wp-card" aria-labelledby="sg-keys">
                <div class="wp-card-header"><h2 id="sg-keys" class="wp-section-title">اختصارات لوحة المفاتيح</h2><span class="wp-help">تظهر على الأزرار نفسها</span></div>
                <div class="wp-card-body grid grid-cols-1 gap-x-4 gap-y-1.5 sm:grid-cols-2">
                    @foreach ($shortcuts as [$key, $label])
                        <div class="flex items-center justify-between gap-3 rounded-md px-2 py-1 odd:bg-wp-surface-alt"><span class="text-[13px]">{{ $label }}</span><span class="wp-kbd" dir="ltr">{{ $key }}</span></div>
                    @endforeach
                </div>
            </section>
        </div>

        {{-- ===== Buttons ===== --}}
        <section class="wp-card" aria-labelledby="sg-buttons">
            <div class="wp-card-header"><h2 id="sg-buttons" class="wp-section-title">الأزرار</h2><span class="wp-help">الحفظ أخضر، الإجراء الأساسي أزرق، الحذف أحمر</span></div>
            <div class="wp-card-body space-y-3">
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" class="wp-btn wp-btn-save" x-on:click="saving = true; setTimeout(() => saving = false, 1200)" x-bind:disabled="saving">
                        <span x-show="!saving" class="contents"><flux:icon.check aria-hidden="true" /> حفظ <span class="wp-kbd" dir="ltr">F3</span></span>
                        <span x-show="saving" x-cloak class="contents"><span class="wp-spinner" aria-hidden="true"></span> جارٍ الحفظ…</span>
                    </button>
                    <button type="button" class="wp-btn wp-btn-primary"><flux:icon.plus aria-hidden="true" /> فاتورة جديدة <span class="wp-kbd" dir="ltr">F4</span></button>
                    <button type="button" class="wp-btn wp-btn-secondary"><flux:icon.printer aria-hidden="true" /> طباعة</button>
                    <button type="button" class="wp-btn wp-btn-soft"><flux:icon.funnel aria-hidden="true" /> تصفية</button>
                    <button type="button" class="wp-btn wp-btn-ghost">إلغاء</button>
                    <button type="button" class="wp-btn wp-btn-danger"><flux:icon.trash aria-hidden="true" /> حذف</button>
                    <button type="button" class="wp-btn wp-btn-secondary wp-btn-icon" aria-label="تحديث"><flux:icon.arrow-path aria-hidden="true" /></button>
                    <button type="button" class="wp-btn wp-btn-primary" disabled>غير متاح</button>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="wp-help w-24">الأحجام</span>
                    <button type="button" class="wp-btn wp-btn-primary wp-btn-sm">صغير</button>
                    <button type="button" class="wp-btn wp-btn-primary">عادي</button>
                    <button type="button" class="wp-btn wp-btn-primary wp-btn-lg">كبير</button>
                    <button type="button" class="wp-btn wp-btn-save wp-btn-pos"><flux:icon.printer aria-hidden="true" /> حفظ وطباعة <span class="wp-kbd" dir="ltr">F6</span></button>
                    <span class="wp-help">→ حجم أجهزة POS (56px)</span>
                </div>
            </div>
        </section>

        {{-- ===== Fields ===== --}}
        <section class="wp-card" aria-labelledby="sg-fields">
            <div class="wp-card-header"><h2 id="sg-fields" class="wp-section-title">حقول الإدخال</h2><span class="wp-help">مضغوطة على الكمبيوتر، أكبر تلقائياً على شاشات اللمس</span></div>
            <div class="wp-card-body grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div class="wp-field">
                    <label for="sg-customer" class="wp-label">الزبون <span class="wp-required">*</span></label>
                    <input id="sg-customer" class="wp-input" placeholder="ابحث بالاسم أو الهاتف" autocomplete="off">
                </div>
                <div class="wp-field">
                    <label for="sg-branch" class="wp-label">الفرع</label>
                    <select id="sg-branch" class="wp-select"><option>الفرع الرئيسي</option><option>فرع المدينة</option></select>
                </div>
                <div class="wp-field">
                    <label for="sg-amount" class="wp-label">المبلغ</label>
                    <div class="wp-input-group">
                        <input id="sg-amount" class="wp-input wp-input-number" inputmode="decimal" value="1,250.00">
                        <span class="wp-input-addon">₪</span>
                    </div>
                </div>
                <div class="wp-field">
                    <label for="sg-date" class="wp-label">التاريخ</label>
                    <input id="sg-date" type="date" class="wp-input" value="2026-12-07">
                </div>
                <div class="wp-field">
                    <label for="sg-discount" class="wp-label">الخصم</label>
                    <input id="sg-discount" class="wp-input wp-input-number" aria-invalid="true" aria-describedby="sg-discount-error" value="150">
                    <p id="sg-discount-error" class="wp-error">الخصم أكبر من المسموح (100)</p>
                </div>
                <div class="wp-field">
                    <label for="sg-code" class="wp-label">رقم الفاتورة</label>
                    <input id="sg-code" class="wp-input" value="INV-10421" disabled>
                    <p class="wp-help">يُولَّد تلقائياً</p>
                </div>
                <div class="wp-field lg:col-span-2">
                    <label for="sg-notes" class="wp-label">ملاحظات</label>
                    <textarea id="sg-notes" class="wp-textarea" rows="2" placeholder="اختياري"></textarea>
                </div>
                <div class="flex flex-wrap items-center gap-4 sm:col-span-2 lg:col-span-4">
                    <label class="wp-check"><input type="checkbox" checked> طباعة بعد الحفظ</label>
                    <label class="wp-check"><input type="radio" name="sg-pay" checked> نقدي</label>
                    <label class="wp-check"><input type="radio" name="sg-pay"> آجل</label>
                    <span class="flex items-center gap-2 text-[13px]">
                        <button type="button" role="switch" class="wp-switch" x-bind:aria-checked="merge ? 'true' : 'false'" x-on:click="merge = !merge" aria-labelledby="sg-merge-label"></button>
                        <span id="sg-merge-label">تجميع الأصناف المتشابهة</span>
                    </span>
                </div>
            </div>
        </section>

        {{-- ===== Table ===== --}}
        <section class="wp-card" aria-labelledby="sg-table">
            <div class="wp-card-header"><h2 id="sg-table" class="wp-section-title">الجداول</h2><span class="wp-help">رأس كحلي، صفوف بيضاء، تحديد بالأسهم</span></div>
            <div class="wp-card-body space-y-3">
                <div class="wp-toolbar">
                    <div class="wp-input-group w-full max-w-xs">
                        <span class="wp-input-addon"><flux:icon.magnifying-glass class="size-4" aria-hidden="true" /></span>
                        <input class="wp-input" type="search" aria-label="بحث في الفواتير" placeholder="بحث في الفواتير…">
                    </div>
                    <select class="wp-select w-auto" aria-label="الحالة"><option>كل الحالات</option><option>مدفوعة</option><option>آجلة</option></select>
                    <span class="wp-toolbar-divider" aria-hidden="true"></span>
                    <button type="button" class="wp-btn wp-btn-secondary wp-btn-sm"><flux:icon.arrow-down-tray aria-hidden="true" /> Excel</button>
                    <button type="button" class="wp-btn wp-btn-secondary wp-btn-sm"><flux:icon.printer aria-hidden="true" /> طباعة</button>
                    <button type="button" class="wp-btn wp-btn-primary wp-btn-sm ms-auto"><flux:icon.plus aria-hidden="true" /> فاتورة جديدة</button>
                </div>
                <div class="wp-table-wrap">
                    <table class="wp-table" data-style-guide-table>
                        <thead>
                            <tr>
                                <th scope="col">رقم الفاتورة</th>
                                <th scope="col">الزبون</th>
                                <th scope="col">التاريخ</th>
                                <th scope="col">طريقة الدفع</th>
                                <th scope="col" class="wp-num">الإجمالي</th>
                                <th scope="col" class="wp-num">المدفوع</th>
                                <th scope="col">الحالة</th>
                                <th scope="col"><span class="sr-only">إجراءات</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($sampleInvoices as $invoice)
                                <tr tabindex="0" @if ($loop->index === 1) aria-selected="true" @endif>
                                    <td class="font-mono" dir="ltr">{{ $invoice['number'] }}</td>
                                    <td class="font-semibold">{{ $invoice['customer'] }}</td>
                                    <td class="font-mono" dir="ltr">{{ $invoice['date'] }}</td>
                                    <td>{{ $invoice['method'] }}</td>
                                    <td class="wp-num">{{ number_format($invoice['total'], 2) }}</td>
                                    <td class="wp-num">{{ number_format($invoice['paid'], 2) }}</td>
                                    <td><span class="wp-badge wp-badge-{{ $invoice['status'] }}">{{ $invoice['statusLabel'] }}</span></td>
                                    <td class="text-end">
                                        <button type="button" class="wp-btn wp-btn-ghost wp-btn-sm wp-btn-icon !min-h-7 !w-7" aria-label="عرض {{ $invoice['number'] }}"><flux:icon.eye aria-hidden="true" /></button>
                                        <button type="button" class="wp-btn wp-btn-ghost wp-btn-sm wp-btn-icon !min-h-7 !w-7" aria-label="طباعة {{ $invoice['number'] }}"><flux:icon.printer aria-hidden="true" /></button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="4">الإجمالي (5 فواتير)</td>
                                <td class="wp-num">{{ number_format(collect($sampleInvoices)->sum('total'), 2) }}</td>
                                <td class="wp-num">{{ number_format(collect($sampleInvoices)->sum('paid'), 2) }}</td>
                                <td colspan="2"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </section>

        <div class="grid gap-4 lg:grid-cols-3">
            {{-- ===== Stat tiles ===== --}}
            <section class="wp-card lg:col-span-2" aria-labelledby="sg-stats">
                <div class="wp-card-header"><h2 id="sg-stats" class="wp-section-title">بطاقات المؤشرات</h2></div>
                <div class="grid grid-cols-2 divide-wp-border sm:grid-cols-4 sm:divide-x sm:divide-x-reverse">
                    <div class="wp-stat"><div class="wp-stat-label">مبيعات اليوم</div><div class="wp-stat-value font-mono"><bdi dir="ltr">21,136.75</bdi></div><div class="wp-stat-trend text-wp-success-strong">▲ 12% عن الأمس</div></div>
                    <div class="wp-stat"><div class="wp-stat-label">عدد الفواتير</div><div class="wp-stat-value">48</div><div class="wp-stat-trend text-wp-text-secondary">منها 6 آجلة</div></div>
                    <div class="wp-stat"><div class="wp-stat-label">النقد في الدرج</div><div class="wp-stat-value font-mono"><bdi dir="ltr">8,420.00</bdi></div><div class="wp-stat-trend text-wp-text-secondary">الشيفت مفتوح</div></div>
                    <div class="wp-stat"><div class="wp-stat-label">ذمم الزبائن</div><div class="wp-stat-value font-mono"><bdi dir="ltr">3,400.50</bdi></div><div class="wp-stat-trend text-wp-danger">▼ 2 متأخرة</div></div>
                </div>
            </section>

            {{-- ===== Dialog trigger ===== --}}
            <section class="wp-card" aria-labelledby="sg-dialog">
                <div class="wp-card-header"><h2 id="sg-dialog" class="wp-section-title">النوافذ المنبثقة</h2></div>
                <div class="wp-card-body space-y-2">
                    <p class="text-[13px] text-wp-text-secondary">مضغوطة، برأس كحلي، والتركيز يبقى داخلها، وتُغلق بـ Esc.</p>
                    <button type="button" class="wp-btn wp-btn-primary" x-on:click="dialog = true" data-style-guide-open-dialog><flux:icon.arrows-pointing-out aria-hidden="true" /> فتح نافذة تجريبية</button>
                </div>
            </section>
        </div>

        {{-- ===== Alerts and badges ===== --}}
        <section class="wp-card" aria-labelledby="sg-feedback">
            <div class="wp-card-header"><h2 id="sg-feedback" class="wp-section-title">التنبيهات والحالات</h2></div>
            <div class="wp-card-body grid gap-2 md:grid-cols-2">
                <div class="wp-alert wp-alert-success" role="status"><flux:icon.check-circle aria-hidden="true" /><span>تم حفظ الفاتورة INV-10421 بنجاح.</span></div>
                <div class="wp-alert wp-alert-info"><flux:icon.information-circle aria-hidden="true" /><span>سعر الصرف المعتمد اليوم: 3.65.</span></div>
                <div class="wp-alert wp-alert-warning"><flux:icon.exclamation-triangle aria-hidden="true" /><span>الصنف «زيت زيتون 1 لتر» أوشك على النفاد (3 قطع).</span></div>
                <div class="wp-alert wp-alert-danger"><flux:icon.x-circle aria-hidden="true" /><span>لا يمكن البيع بأقل من سعر التكلفة.</span></div>
                <div class="flex flex-wrap gap-2 md:col-span-2">
                    <span class="wp-badge wp-badge-success">مدفوعة</span>
                    <span class="wp-badge wp-badge-warning">جزئية</span>
                    <span class="wp-badge wp-badge-danger">غير مدفوعة</span>
                    <span class="wp-badge wp-badge-primary">مسودة</span>
                    <span class="wp-badge wp-badge-neutral">مؤرشفة</span>
                </div>
            </div>
        </section>

        {{-- ===== Dialog ===== --}}
        <div class="wp-overlay" x-cloak x-show="dialog" x-transition.opacity.duration.150ms x-on:keydown.escape.prevent.stop="dialog = false">
            <div class="wp-dialog" role="dialog" aria-modal="true" aria-labelledby="sg-dialog-title" x-trap.inert.noscroll="dialog" x-on:click.outside="dialog = false">
                <div class="wp-dialog-header">
                    <h3 id="sg-dialog-title" class="wp-dialog-title">تسجيل دفعة من زبون</h3>
                    <button type="button" class="wp-dialog-close" aria-label="إغلاق" x-on:click="dialog = false"><flux:icon.x-mark aria-hidden="true" /></button>
                </div>
                <div class="wp-dialog-body grid gap-3 sm:grid-cols-2">
                    <div class="wp-field sm:col-span-2"><label for="sg-d-customer" class="wp-label">الزبون</label><input id="sg-d-customer" class="wp-input" value="سوبرماركت الريّان"></div>
                    <div class="wp-field"><label for="sg-d-amount" class="wp-label">المبلغ</label><input id="sg-d-amount" class="wp-input wp-input-number" value="1,000.00"></div>
                    <div class="wp-field"><label for="sg-d-method" class="wp-label">طريقة الدفع</label><select id="sg-d-method" class="wp-select"><option>نقدي</option><option>تحويل</option></select></div>
                    <div class="wp-alert wp-alert-info sm:col-span-2"><flux:icon.information-circle aria-hidden="true" /><span>الرصيد بعد الدفعة: <span class="wp-num font-bold">2,480.50</span></span></div>
                </div>
                <div class="wp-dialog-footer">
                    <button type="button" class="wp-btn wp-btn-ghost" x-on:click="dialog = false">إلغاء <span class="wp-kbd" dir="ltr">Esc</span></button>
                    <button type="button" class="wp-btn wp-btn-save" x-on:click="dialog = false"><flux:icon.check aria-hidden="true" /> حفظ الدفعة</button>
                </div>
            </div>
        </div>
    </main>

    @livewireScripts
    @fluxScripts
</body>
</html>
