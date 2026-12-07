<?php

use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Services\ExemptSalesTax;
use App\Services\InvoiceBonus;
use App\Services\InvoicePrintOptions;
use App\Services\MovingAverageCost;
use App\Services\PrintPaper;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Component;

new class extends Component
{
    public ?int $tenantId = null;

    public string $storeName = '';

    public string $storePhone = '';

    public string $storeAddress = '';

    public string $currency = 'ILS';

    public string $receiptFooter = 'شكراً لتعاملكم معنا';

    public string $printPaper = PrintPaper::A4;

    public string $uiTheme = 'blue';

    public bool $unifiedStock = false;

    public bool $allowNegativeStock = false;

    public bool $mergeSimilarProducts = false;

    public bool $showTax = true;

    public bool $movingAverageCost = true;

    public bool $trackExpiry = false;

    public bool $onlineShop = false;

    public bool $showHomeDashboard = false;

    public bool $roundTotalToHalf = false;

    public bool $returnsWithoutHistory = false;

    /** @var list<int> Branches whose invoices leave out the bonus field. */
    public array $bonusHiddenBranches = [];

    /** @var array<string, bool> What the printed invoices show, by InvoicePrintOptions key. */
    public array $printOptions = [];

    /** Every permission and branch opened to every employee while the system is being tried out; owner only. */
    public bool $openPermissions = false;

    public function mount(): void
    {
        $user = Auth::user();
        abort_unless($user?->hasPermission('store.settings.manage'), 403);

        $tenant = Tenant::query()
            ->whereKey(session('active_tenant_id'))
            ->where(function ($query) use ($user): void {
                $query->where('owner_id', $user->id)
                    ->orWhere('id', $user->tenant_id);
            })
            ->firstOrFail();

        $this->tenantId = (int) $tenant->id;
        $this->storeName = (string) $tenant->name;
        $this->storePhone = (string) ($tenant->phone ?? '');
        $this->storeAddress = (string) TenantSetting::get($tenant->id, 'store_address', '');
        $this->currency = (string) TenantSetting::get($tenant->id, 'currency', 'ILS');
        $this->receiptFooter = (string) TenantSetting::get($tenant->id, 'receipt_footer', 'شكراً لتعاملكم معنا');
        $this->uiTheme = (string) TenantSetting::get($tenant->id, 'ui_theme', 'blue');
        $this->printPaper = PrintPaper::forTenant($tenant->id);
        $this->unifiedStock = TenantSetting::getBool($tenant->id, 'unified_stock');
        $this->allowNegativeStock = TenantSetting::getBool($tenant->id, 'allow_negative_stock');
        $this->mergeSimilarProducts = TenantSetting::getBool($tenant->id, 'merge_similar_products');
        $this->showTax = TenantSetting::getBool($tenant->id, 'show_tax', true);
        $this->movingAverageCost = TenantSetting::getBool($tenant->id, MovingAverageCost::SETTING, true);
        $this->trackExpiry = TenantSetting::getBool($tenant->id, 'track_expiry');
        $this->onlineShop = TenantSetting::getBool($tenant->id, 'online_shop_enabled');
        $this->showHomeDashboard = TenantSetting::getBool($tenant->id, 'show_home_dashboard');
        $this->roundTotalToHalf = TenantSetting::getBool($tenant->id, 'pos_round_total_to_half');
        $this->returnsWithoutHistory = TenantSetting::getBool($tenant->id, 'returns_without_history');
        $this->bonusHiddenBranches = array_map('strval', InvoiceBonus::hiddenBranchIds($tenant->id));
        $this->printOptions = InvoicePrintOptions::forTenant($tenant->id);
        $this->openPermissions = TenantSetting::getBool($tenant->id, \App\Models\User::OPEN_PERMISSIONS_SETTING);
    }

    public function save(): void
    {
        $validated = $this->validate([
            'storeName' => ['required', 'string', 'max:255'],
            'storePhone' => ['nullable', 'string', 'max:50'],
            'storeAddress' => ['nullable', 'string', 'max:500'],
            'currency' => ['required', 'in:ILS,USD,JOD'],
            'receiptFooter' => ['nullable', 'string', 'max:255'],
            'printPaper' => ['required', 'in:'.implode(',', array_keys(PrintPaper::OPTIONS))],
            'uiTheme' => ['required', 'in:blue,orange,green'],
            'unifiedStock' => ['boolean'],
            'allowNegativeStock' => ['boolean'],
            'mergeSimilarProducts' => ['boolean'],
            'showTax' => ['boolean'],
            'movingAverageCost' => ['boolean'],
            'trackExpiry' => ['boolean'],
            'onlineShop' => ['boolean'],
            'showHomeDashboard' => ['boolean'],
            'roundTotalToHalf' => ['boolean'],
            'returnsWithoutHistory' => ['boolean'],
            'bonusHiddenBranches' => ['array'],
            'bonusHiddenBranches.*' => ['integer', Rule::exists('branches', 'id')->where('tenant_id', $this->tenantId)],
            'openPermissions' => ['boolean'],
            'printOptions' => ['array'],
            'printOptions.*' => ['boolean'],
        ]);

        DB::transaction(function () use ($validated): void {
            Tenant::query()->whereKey($this->tenantId)->update([
                'name' => $validated['storeName'],
                'phone' => $validated['storePhone'] ?: null,
            ]);

            TenantSetting::set($this->tenantId, 'store_address', $validated['storeAddress'] ?: null);
            TenantSetting::set($this->tenantId, 'currency', $validated['currency']);
            TenantSetting::set($this->tenantId, 'receipt_footer', $validated['receiptFooter'] ?: null);
            TenantSetting::set($this->tenantId, PrintPaper::SETTING, $validated['printPaper']);
            TenantSetting::set($this->tenantId, 'ui_theme', $validated['uiTheme']);
            TenantSetting::setBool($this->tenantId, 'unified_stock', $validated['unifiedStock']);
            TenantSetting::setBool($this->tenantId, 'allow_negative_stock', $validated['allowNegativeStock']);
            TenantSetting::setBool($this->tenantId, 'merge_similar_products', $validated['mergeSimilarProducts']);
            TenantSetting::setBool($this->tenantId, 'show_tax', $validated['showTax']);
            TenantSetting::setBool($this->tenantId, MovingAverageCost::SETTING, $validated['movingAverageCost']);
            TenantSetting::setBool($this->tenantId, 'track_expiry', $validated['trackExpiry']);
            TenantSetting::setBool($this->tenantId, 'online_shop_enabled', $validated['onlineShop']);
            TenantSetting::setBool($this->tenantId, 'show_home_dashboard', $validated['showHomeDashboard']);
            TenantSetting::setBool($this->tenantId, 'pos_round_total_to_half', $validated['roundTotalToHalf']);
            TenantSetting::setBool($this->tenantId, 'returns_without_history', $validated['returnsWithoutHistory']);
            InvoiceBonus::setHiddenBranchIds($this->tenantId, $validated['bonusHiddenBranches'] ?? []);
            InvoicePrintOptions::save($this->tenantId, $validated['printOptions'] ?? []);
            // Only the owner opens or closes every permission: an employee holding them all cannot.
            if (Auth::user()?->isTenantOwner()) {
                TenantSetting::setBool($this->tenantId, \App\Models\User::OPEN_PERMISSIONS_SETTING, $validated['openPermissions']);
            }
        });

        $this->dispatch('store-theme-updated', theme: $this->uiTheme);
        session()->flash('message', 'تم حفظ إعدادات المتجر بنجاح / Store settings saved.');
    }

    /** Past invoices that still record a tax, offered for correction once the store saved tax as off. */
    public function taxedInvoiceCount(): int
    {
        return TenantSetting::getBool((int) $this->tenantId, 'show_tax', true) ? 0 : app(ExemptSalesTax::class)->taxedInvoices((int) $this->tenantId)->count();
    }

    public function removePastTax(ExemptSalesTax $exemptSalesTax): void
    {
        abort_if(TenantSetting::getBool((int) $this->tenantId, 'show_tax', true), 403);

        $corrected = $exemptSalesTax->remove((int) $this->tenantId);
        session()->flash('message', "أُزيلت الضريبة من {$corrected} فاتورة سابقة، وأُعيد حساب ربحها.");
    }
};
?>

<div class="space-y-6" dir="rtl" x-on:store-theme-updated.window="document.documentElement.dataset.theme = $event.detail.theme">
    <header class="rounded-lg border border-wp-border bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900 sm:p-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <p class="text-xs font-black uppercase tracking-wide text-wp-primary">إدارة المتجر / Store management</p>
                <flux:heading size="xl" class="mt-1">إعدادات المتجر / Store settings</flux:heading>
                <flux:subheading class="mt-1">إعدادات مرتبة لهوية المحل، البيع والمخزون، الإيصال والمظهر.</flux:subheading>
            </div>
            <div class="rounded-xl border border-wp-primary/40 bg-wp-primary-soft px-4 py-2 text-sm font-bold text-wp-primary dark:border-indigo-900 dark:bg-indigo-950 dark:text-indigo-200">
                {{ $storeName ?: 'المتجر الحالي' }}
            </div>
        </div>
        <nav aria-label="أقسام إعدادات المتجر" class="mt-5 flex flex-wrap gap-2">
            <a href="#store-profile" class="rounded-full bg-zinc-100 px-3 py-2 text-xs font-bold text-zinc-700 hover:bg-wp-primary-soft dark:bg-zinc-800 dark:text-zinc-200">بيانات المتجر / Store profile</a>
            <a href="#sales-inventory" class="rounded-full bg-zinc-100 px-3 py-2 text-xs font-bold text-zinc-700 hover:bg-wp-primary-soft dark:bg-zinc-800 dark:text-zinc-200">البيع والمخزون / Sales & inventory</a>
            <a href="#receipts" class="rounded-full bg-zinc-100 px-3 py-2 text-xs font-bold text-zinc-700 hover:bg-wp-primary-soft dark:bg-zinc-800 dark:text-zinc-200">الفواتير والإيصال / Receipts</a>
            <a href="#store-appearance" class="rounded-full bg-zinc-100 px-3 py-2 text-xs font-bold text-zinc-700 hover:bg-wp-primary-soft dark:bg-zinc-800 dark:text-zinc-200">مظهر المتجر / Appearance</a>
        </nav>
    </header>

    @if (session('message'))
        <div role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-bold text-emerald-800">{{ session('message') }}</div>
    @endif

    <form wire:submit="save" class="space-y-5">
        @if (auth()->user()?->isTenantOwner())
            <label data-open-permissions-setting @class([
                'flex cursor-pointer items-start justify-between gap-4 rounded-lg border p-5 shadow-sm',
                'border-rose-300 bg-rose-50 dark:border-rose-800 dark:bg-rose-950/40' => $openPermissions,
                'border-wp-border bg-white dark:border-zinc-700 dark:bg-zinc-900' => ! $openPermissions,
            ])>
                <span>
                    <strong class="block">فتح كل الصلاحيات لكل الموظفين مؤقتاً / Open every permission to all employees</strong>
                    <span class="mt-1 block text-sm leading-6 text-zinc-600 dark:text-zinc-400">عند التحديد يستطيع كل موظف فتح أي صفحة، ورؤية وتعديل أي فاتورة أو سند في كل الفروع، والتنقل بين كل الفروع، مهما كان دوره. مفيد أثناء تجربة النظام. الأدوار وصلاحياتها تبقى محفوظة كما هي، وتعود للعمل فور إلغاء التحديد. لا يظهر هذا الخيار إلا لصاحب المتجر.</span>
                </span>
                <input type="checkbox" wire:model.live="openPermissions" class="mt-1 size-5 rounded border-zinc-300 text-rose-600">
            </label>
        @endif

        <section id="store-profile" class="scroll-mt-6 rounded-lg border border-wp-border bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900 sm:p-6">
            <div class="mb-5 flex items-start gap-3">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-wp-primary-soft text-sm font-black text-wp-primary dark:bg-blue-950 dark:text-blue-200">01</span>
                <div><h2 class="font-black text-zinc-900 dark:text-white">بيانات المتجر / Store profile</h2><p class="mt-1 text-sm text-zinc-500">معلومات المحل التي تظهر على الفواتير والإيصالات.</p></div>
            </div>
            <div class="grid gap-4 md:grid-cols-2">
                <label class="space-y-1 text-sm font-bold">اسم المتجر / Store name
                    <input wire:model="storeName" autocomplete="organization" class="w-full rounded-xl border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                    @error('storeName') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                </label>
                <label class="space-y-1 text-sm font-bold">رقم الهاتف / Phone
                    <input wire:model="storePhone" type="tel" dir="ltr" autocomplete="tel" class="w-full rounded-xl border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                    @error('storePhone') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                </label>
                <label class="space-y-1 text-sm font-bold md:col-span-2">عنوان المتجر / Address
                    <input wire:model="storeAddress" autocomplete="street-address" class="w-full rounded-xl border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                    @error('storeAddress') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                </label>
            </div>
        </section>

        <section id="sales-inventory" class="scroll-mt-6 rounded-lg border border-wp-border bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900 sm:p-6">
            <div class="mb-5 flex items-start gap-3">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-sm font-black text-amber-700 dark:bg-amber-950 dark:text-amber-200">02</span>
                <div><h2 class="font-black text-zinc-900 dark:text-white">البيع والمخزون / Sales & inventory</h2><p class="mt-1 text-sm text-zinc-500">حدد كيف يتعامل النظام مع أرصدة الفروع وأصناف سلة البيع.</p></div>
            </div>
            <div class="space-y-3">
                <label class="flex cursor-pointer items-start justify-between gap-4 rounded-xl border border-wp-border p-4 dark:border-zinc-700">
                    <span><strong class="block">إظهار لوحة الملخص في الصفحة الرئيسية / Show home dashboard</strong><span class="mt-1 block text-sm leading-6 text-zinc-500">اللوحة مخفية افتراضياً. عند التحديد تظهر أرقام المبيعات والأرباح والرسوم في الصفحة الرئيسية لمن له صلاحية التقارير والأرباح.</span></span>
                    <input type="checkbox" wire:model="showHomeDashboard" class="mt-1 size-5 rounded border-zinc-300 text-wp-primary">
                </label>
                <label class="flex cursor-pointer items-start justify-between gap-4 rounded-xl border border-wp-border p-4 dark:border-zinc-700">
                    <span><strong class="block">إجمالي نقطة البيع بدون كسور / No fractions in POS totals</strong><span class="mt-1 block text-sm leading-6 text-zinc-500">عند التحديد يُقرَّب إجمالي فاتورة نقطة البيع لأسفل إلى أقرب نصف (8.58 تصبح 8.50)، ويُسجَّل الفرق في خصم الفاتورة.</span></span>
                    <input type="checkbox" wire:model="roundTotalToHalf" class="mt-1 size-5 rounded border-zinc-300 text-wp-primary">
                </label>
                <label class="flex cursor-pointer items-start justify-between gap-4 rounded-xl border border-wp-border p-4 dark:border-zinc-700">
                    <span><strong class="block">مردودات بدون فاتورة سابقة / Returns without earlier invoices</strong><span class="mt-1 block text-sm leading-6 text-zinc-500">عند التحديد تقبل مردودات المبيعات والمشتريات أي صنف لأي زبون أو مورد، حتى لو لم تُسجَّل فاتورته في البرنامج. مفيد عند الانتقال من برنامج قديم؛ أطفئه بعد الانتهاء.</span></span>
                    <input type="checkbox" wire:model="returnsWithoutHistory" class="mt-1 size-5 rounded border-zinc-300 text-wp-primary">
                </label>
                <label class="flex cursor-pointer items-start justify-between gap-4 rounded-xl border border-wp-border p-4 dark:border-zinc-700">
                    <span><strong class="block">إظهار خانة الضريبة / Show tax</strong><span class="mt-1 block text-sm leading-6 text-zinc-500">عند التحديد تظهر خانة الضريبة في فواتير المشتريات والمبيعات والطباعة، وعند إلغاء التحديد تختفي، وتُحسب فواتير المبيعات والمردودات بلا ضريبة كما في المنشآت المعفاة من الضريبة.</span></span>
                    <input type="checkbox" wire:model="showTax" class="mt-1 size-5 rounded border-zinc-300 text-wp-primary">
                </label>
                @php($taxedInvoiceCount = $this->taxedInvoiceCount())
                @if ($taxedInvoiceCount > 0)
                    <div data-remove-past-tax class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm dark:border-amber-900 dark:bg-amber-950">
                        <span class="leading-6 text-amber-900 dark:text-amber-100">يوجد {{ $taxedInvoiceCount }} فاتورة مبيعات أو مردود سابقة محفوظة بضريبة. إزالتها تجعل الضريبة صفراً وتضيف قيمتها إلى الربح، ولا تغيّر إجمالي الفاتورة.</span>
                        <flux:button type="button" variant="primary" wire:click="removePastTax" wire:confirm="إزالة الضريبة من {{ $taxedInvoiceCount }} فاتورة سابقة؟ لا يمكن التراجع عن ذلك تلقائياً.">إزالة الضريبة من الفواتير السابقة</flux:button>
                    </div>
                @endif
                @php($bonusBranches = \App\Models\Branch::query()->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']))
                @if ($bonusBranches->isNotEmpty())
                    <div data-bonus-hidden-setting class="rounded-xl border border-wp-border p-4 dark:border-zinc-700">
                        <strong class="block">إخفاء البونص من الفواتير / Hide bonus from invoices</strong>
                        <span class="mt-1 block text-sm leading-6 text-zinc-500">حدّد الفروع التي لا تستخدم البونص: تختفي خانة «بونص» من فواتير المبيعات والمشتريات والمرتجعات وطباعتها في هذه الفروع فقط. الفاتورة القديمة التي فيها بونص يبقى البونص ظاهراً فيها.</span>
                        <div class="mt-3 flex flex-wrap gap-2">
                            @foreach ($bonusBranches as $bonusBranch)
                                <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-wp-border px-3 py-2 text-sm font-bold has-[:checked]:border-indigo-400 has-[:checked]:bg-indigo-50 dark:border-zinc-700 dark:has-[:checked]:bg-indigo-950">
                                    <input type="checkbox" wire:model="bonusHiddenBranches" value="{{ $bonusBranch->id }}" class="size-4 rounded border-zinc-300 text-wp-primary">
                                    {{ $bonusBranch->name }}
                                </label>
                            @endforeach
                        </div>
                        @error('bonusHiddenBranches.*') <span class="mt-1 block text-xs text-rose-600">{{ $message }}</span> @enderror
                    </div>
                @endif
                <label class="flex cursor-pointer items-start justify-between gap-4 rounded-xl border border-wp-border p-4 dark:border-zinc-700">
                    <span><strong class="block">مشاركة المخزون بين الفروع / Shared branch stock</strong><span class="mt-1 block text-sm leading-6 text-zinc-500">يتيح استخدام المخزون المتاح في فروع المتجر وفق آلية البيع المعتمدة.</span></span>
                    <input type="checkbox" wire:model="unifiedStock" class="mt-1 size-5 rounded border-zinc-300 text-wp-primary">
                </label>
                <label class="flex cursor-pointer items-start justify-between gap-4 rounded-xl border border-wp-border p-4 dark:border-zinc-700">
                    <span><strong class="block">السماح بالمخزون السالب / Allow negative stock</strong><span class="mt-1 block text-sm leading-6 text-zinc-500">يسمح بإتمام البيع عندما تصبح الكمية المتاحة أقل من الكمية المباعة.</span></span>
                    <input type="checkbox" wire:model="allowNegativeStock" class="mt-1 size-5 rounded border-zinc-300 text-amber-600">
                </label>
                <label class="flex cursor-pointer items-start justify-between gap-4 rounded-xl border border-wp-border p-4 dark:border-zinc-700">
                    <span><strong class="block">دمج الصنف المكرر في السلة / Merge duplicate items</strong><span class="mt-1 block text-sm leading-6 text-zinc-500">يجمع الصنف نفسه في سطر واحد داخل سلة نقطة البيع.</span></span>
                    <input type="checkbox" wire:model="mergeSimilarProducts" class="mt-1 size-5 rounded border-zinc-300 text-wp-primary">
                </label>
                <label class="flex cursor-pointer items-start justify-between gap-4 rounded-xl border border-wp-border p-4 dark:border-zinc-700">
                    <span><strong class="block">التكلفة بالمتوسط المرجّح المتحرك / Moving average cost</strong><span class="mt-1 block text-sm leading-6 text-zinc-500">تُحسب تكلفة الصنف تلقائياً عند كل فاتورة شراء أو سند إدخال: (الكمية الموجودة × تكلفتها + الكمية الجديدة × سعر شرائها) ÷ مجموع الكميات، ومردود المشتريات يخرج بسعر رده. عند الإيقاف تبقى التكلفة كما هي ويُسأل المستخدم بعد الشراء إن كان يريد تحديثها.</span></span>
                    <input type="checkbox" wire:model="movingAverageCost" class="mt-1 size-5 rounded border-zinc-300 text-wp-primary">
                </label>
                <label class="flex cursor-pointer items-start justify-between gap-4 rounded-xl border border-wp-border p-4 dark:border-zinc-700">
                    <span><strong class="block">تتبع تواريخ الصلاحية / Track expiry dates</strong><span class="mt-1 block text-sm leading-6 text-zinc-500">للمتاجر التي تبيع مواد لها صلاحية: تظهر خانة «الصلاحية» لكل سطر في فاتورة المشتريات، وتقرير الأصناف القريبة من الانتهاء، وتنبيه في القائمة.</span></span>
                    <input type="checkbox" wire:model="trackExpiry" class="mt-1 size-5 rounded border-zinc-300 text-wp-primary">
                </label>
                <div class="rounded-xl border border-wp-border p-4 dark:border-zinc-700" data-online-shop-setting>
                    <label class="flex cursor-pointer items-start justify-between gap-4">
                        <span><strong class="block">المتجر الإلكتروني وبوابة الزبائن / Online shop</strong><span class="mt-1 block text-sm leading-6 text-zinc-500">يفتح متجراً عاماً لكل فرع له «نطاق» في صفحة الفروع: يتصفح الزبائن الأصناف المعروضة في الموقع ويرسلون طلبات تراجعها في «طلبات المتجر» قبل تحويلها لفاتورة، ويرى زبائن الحسابات فواتيرهم وكشف حسابهم.</span></span>
                        <input type="checkbox" wire:model="onlineShop" class="mt-1 size-5 rounded border-zinc-300 text-wp-primary">
                    </label>
                    @php($shopBranches = \App\Models\Branch::query()->where('tenant_id', $tenantId)->whereNotNull('domain')->where('domain', '!=', '')->orderBy('name')->get(['name', 'domain']))
                    <div class="mt-3 space-y-1 text-sm">
                        @forelse ($shopBranches as $shopBranch)
                            <div class="flex flex-wrap items-center gap-2"><span class="text-zinc-500">{{ $shopBranch->name }}:</span><a href="{{ route('shop.home', ['shop' => $shopBranch->domain]) }}" target="_blank" rel="noopener" class="font-mono text-wp-primary hover:underline" dir="ltr">{{ route('shop.home', ['shop' => $shopBranch->domain]) }}</a></div>
                        @empty
                            <p class="text-amber-700">لا يوجد فرع له نطاق بعد. أضف «النطاق» للفرع من صفحة الفروع (مثلاً: fanous) ليصبح رابط متجره.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </section>

        <section id="receipts" class="scroll-mt-6 rounded-lg border border-wp-border bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900 sm:p-6">
            <div class="mb-5 flex items-start gap-3">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-emerald-100 text-sm font-black text-emerald-700 dark:bg-emerald-950 dark:text-emerald-200">03</span>
                <div><h2 class="font-black text-zinc-900 dark:text-white">الفواتير والإيصال / Invoices & receipts</h2><p class="mt-1 text-sm text-zinc-500">اختر العملة الأساسية المعروضة واكتب رسالة الإيصال.</p></div>
            </div>
            <div class="grid gap-4 md:grid-cols-2">
                <label class="space-y-1 text-sm font-bold">عملة العرض الأساسية / Display currency
                    <select wire:model="currency" class="w-full rounded-xl border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                        <option value="ILS">شيكل (₪) — ILS</option>
                        <option value="USD">دولار ($) — USD</option>
                        <option value="JOD">دينار أردني (د.أ) — JOD</option>
                    </select>
                    @error('currency') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                </label>
                <label class="space-y-1 text-sm font-bold">رسالة أسفل الإيصال / Receipt footer
                    <input wire:model="receiptFooter" maxlength="255" class="w-full rounded-xl border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                    @error('receiptFooter') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                </label>
                <label class="space-y-1 text-sm font-bold md:col-span-2">ورق طباعة الفواتير والكشوفات / Print paper
                    <select wire:model="printPaper" data-print-paper class="w-full rounded-xl border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-800">
                        @foreach (PrintPaper::OPTIONS as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <span class="block text-xs font-normal text-zinc-500">اختر الحرارية إذا لم تتوفر طابعة A4: تُطبع فواتير المبيعات والمشتريات والمرتجعات وكشوفات الحساب بعرض الإيصال.</span>
                    @error('printPaper') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                </label>
            </div>
            <div data-invoice-print-options class="mt-4 rounded-xl border border-wp-border p-4 dark:border-zinc-700">
                <strong class="block">ما يظهر في طباعة الفواتير / Printed invoice fields</strong>
                <span class="mt-1 block text-sm leading-6 text-zinc-500">تنطبق على طباعة فواتير المبيعات والمشتريات ومردوداتها، على ورق A4 والحراري. ألغِ تحديد ما لا تريد طباعته.</span>
                <div class="mt-3 grid gap-2 sm:grid-cols-2">
                    @foreach (InvoicePrintOptions::OPTIONS as $option => [$optionLabel, $optionHint])
                        <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-wp-border px-3 py-2 text-sm has-[:checked]:border-indigo-400 has-[:checked]:bg-indigo-50 dark:border-zinc-700 dark:has-[:checked]:bg-indigo-950">
                            <input type="checkbox" wire:model="printOptions.{{ $option }}" data-print-option="{{ $option }}" class="mt-0.5 size-4 rounded border-zinc-300 text-wp-primary">
                            <span><strong class="block">{{ $optionLabel }}</strong><span class="block text-xs leading-5 text-zinc-500">{{ $optionHint }}</span></span>
                        </label>
                    @endforeach
                </div>
            </div>
            <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                <p>تغيير عملة العرض لا يعيد تسعير المنتجات أو يعدّل الفواتير السابقة.</p>
                @if (Auth::user()?->hasPermission('currency_rates.manage'))
                    <a href="{{ route('tenant.currency-rates') }}" wire:navigate class="font-black underline">أسعار الصرف والمحوّل / Exchange rates</a>
                @endif
            </div>
        </section>

        <section id="store-appearance" class="scroll-mt-6 rounded-lg border border-wp-border bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900 sm:p-6">
            <div class="mb-5 flex items-start gap-3">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-violet-100 text-sm font-black text-violet-700 dark:bg-violet-950 dark:text-violet-200">04</span>
                <div><h2 class="font-black text-zinc-900 dark:text-white">مظهر المتجر / Store appearance</h2><p class="mt-1 text-sm text-zinc-500">يُطبّق اللون المختار على جميع مستخدمي وفروع هذا المتجر.</p></div>
            </div>
            <div class="grid gap-3 sm:grid-cols-3">
                @foreach ([
                    'blue' => ['label' => 'أزرق / Blue', 'color' => 'bg-blue-600'],
                    'orange' => ['label' => 'برتقالي / Orange', 'color' => 'bg-orange-600'],
                    'green' => ['label' => 'أخضر / Green', 'color' => 'bg-emerald-600'],
                ] as $theme => $option)
                    <label class="flex cursor-pointer items-center gap-3 rounded-xl border p-3 transition {{ $uiTheme === $theme ? 'border-wp-primary bg-wp-primary-soft ring-2 ring-wp-primary/20 dark:bg-zinc-800' : 'border-wp-border dark:border-zinc-700' }}">
                        <input type="radio" wire:model="uiTheme" value="{{ $theme }}" class="size-4 border-zinc-300 text-wp-primary">
                        <span class="size-6 rounded-full {{ $option['color'] }}"></span>
                        <span class="text-sm font-bold">{{ $option['label'] }}</span>
                    </label>
                @endforeach
            </div>
        </section>

        <div class="sticky bottom-3 flex justify-end rounded-lg border border-wp-border bg-white/95 p-3 shadow-lg backdrop-blur dark:border-zinc-700 dark:bg-zinc-900/95">
            <button type="submit" wire:loading.attr="disabled" class="rounded-xl bg-wp-success-strong px-6 py-3 text-sm font-black text-white shadow-sm transition hover:bg-wp-success-hover disabled:opacity-60">
                <span wire:loading.remove>حفظ إعدادات المتجر / Save store settings</span>
                <span wire:loading>جارٍ الحفظ… / Saving…</span>
            </button>
        </div>
    </form>
    <livewire:pages::settings.shop-appearance />
    <livewire:pages::settings.web-categories />
</div>

