<?php

use App\Models\Branch;
use App\Models\Party;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::query()->create(['name' => 'Theme tenant']);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Main']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->actingAs($this->user)->withSession(['active_tenant_id' => $this->tenant->id, 'active_branch_id' => $this->branch->id]);
});

test('the products page uses the WaslaPOS theme with a navy table head and green save buttons', function (): void {
    Product::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Theme product']);

    $html = Livewire::test('pages::tenant.products.index')
        ->call('searchProducts')
        ->assertSeeHtml('space-y-4 bg-wp-bg" data-search-nav')
        ->assertSeeHtml('<thead data-wp-table-head class="bg-wp-navy">')
        ->assertSeeHtml('<tr class="text-xs font-bold text-white">')
        ->call('openCreateModal')
        ->html();

    expect($html)->toMatch('/<button[^>]*type="submit"[^>]*data-wp-save|<button[^>]*data-wp-save[^>]*type="submit"/')
        ->not->toContain('rounded-2xl border border-zinc-200 bg-white')
        ->not->toMatch('/text-\[(9|10|11)px\]/');
});

test('the customers and suppliers page uses the WaslaPOS theme with a navy table head and themed controls', function (): void {
    Party::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Theme customer', 'type' => 'customer']);

    $html = Livewire::test('pages::tenant.customers.index')
        ->assertSeeHtml('data-wp-table-head class="bg-wp-navy text-xs font-bold text-white"')
        ->assertSeeHtml('class="wp-btn wp-btn-primary w-full sm:w-auto"')
        ->assertSeeHtml('class="wp-input pl-4 pr-10 dark:text-white"')
        ->assertSeeHtml('wire:click="clearFilters" class="wp-btn wp-btn-secondary self-end"')
        ->call('openCreateModal')
        ->assertSeeHtml('data-wp-save class="wp-btn wp-btn-save"')
        ->html();

    expect($html)->not->toContain('🔍')
        ->not->toContain('bg-gray-900 hover:bg-black')
        ->not->toMatch('/text-\[(9|10|11)px\]/');
});

test('flux save buttons are green and the blue theme uses the WaslaPOS primary', function (): void {
    expect(file_get_contents(resource_path('css/wasla-theme.css')))
        ->toContain('[data-flux-button][data-wp-save] { background-color: var(--color-wp-success-strong); color: #ffffff; }')
        ->and(file_get_contents(resource_path('css/app.css')))->toContain('--color-accent: #1f4fd6;');
});

test('the stock pages use the WaslaPOS theme with navy table heads and green save buttons', function (string $page): void {
    $source = file_get_contents(resource_path("views/pages/tenant/{$page}/⚡index.blade.php"));
    $markup = Str::after($source, "\n?>\n");

    expect($markup)->toContain('bg-wp-bg')
        ->not->toMatch('/<thead(?! data-wp-table-head)/')
        ->not->toMatch('/text-\[(9|10|11)px\]/')
        ->not->toMatch('/\brounded-(2xl|3xl)\b/')
        ->not->toMatch('/\bbg-(indigo|blue)-600\b/')
        ->not->toMatch('/<thead class="[^"]*bg-(slate|zinc|gray)-(50|100)/');

    Livewire::test("pages::tenant.{$page}.index")->assertSeeHtml('bg-wp-bg');
})->with(['stock-movements', 'stock-transfers', 'stock-counts', 'stock-vouchers']);

test('stock saves and approvals are green', function (): void {
    expect(file_get_contents(resource_path('views/pages/tenant/stock-transfers/⚡index.blade.php')))
        ->toContain('wire:click="saveTransfer" wire:loading.attr="disabled" class="rounded-xl bg-wp-success-strong')
        ->and(file_get_contents(resource_path('views/pages/tenant/stock-counts/⚡index.blade.php')))->toContain('variant="primary" data-wp-save icon="check-badge" wire:click="approve"')
        ->and(file_get_contents(resource_path('views/pages/tenant/stock-vouchers/⚡index.blade.php')))->toContain('variant="primary" data-wp-save wire:click="save"');
});

test('the report center takes the WaslaPOS theme on screen only, leaving print and PDF styles alone', function (): void {
    $css = file_get_contents(resource_path('css/reports.css'));
    $theme = Str::after($css, '/* WaslaPOS theme on screen');

    expect($theme)->toStartWith(' (resources/css/wasla-ui.css)')
        ->toContain('@media screen {')
        ->toContain('html:root .reports-center { --report-blue: var(--ui-primary);')
        ->toContain('thead th { background: var(--ui-table-head); color: var(--ui-text-secondary); font-weight: 600;')
        ->toContain('.reports-category-tab.is-active { background: var(--ui-primary);')
        ->not->toContain('@media print');
});

test('the employee and HR pages use the WaslaPOS theme with navy table heads and green save buttons', function (string $page): void {
    $source = file_get_contents(resource_path("views/pages/tenant/{$page}.blade.php"));
    $markup = preg_split('/\n[ \t]*\?>[ \t]*\n/', $source, 2)[1];

    expect($markup)->not->toMatch('/<thead(?! data-wp-table-head)/')
        ->not->toMatch('/\brounded-(2xl|3xl)\b/')
        ->not->toMatch('/(?<![\w:-])(bg|text|border)-indigo-\d+/')
        ->not->toMatch('/<flux:button[^>]*type="submit"(?![^>]*data-wp-save)[^>]*variant="primary"(?![^>]*data-wp-save)/');
})->with(['employees/⚡index', 'hr/⚡tasks', 'hr/⚡payroll-manager', 'hr/⚡casual-jobs', 'hr/⚡payroll-adjustments', 'hr/⚡payroll-settings']);

test('HR saves and payroll approval are green', function (): void {
    expect(file_get_contents(resource_path('views/pages/tenant/hr/⚡payroll-manager.blade.php')))
        ->toContain('variant="primary" data-wp-save icon="check-circle" wire:click="approvePayroll"')
        ->toContain('<thead data-wp-table-head class="bg-wp-navy text-xs font-bold text-white">')
        ->and(file_get_contents(resource_path('views/pages/tenant/hr/⚡payroll-settings.blade.php')))->toContain('variant="primary" data-wp-save wire:click="saveSettings"')
        ->and(file_get_contents(resource_path('views/pages/tenant/hr/⚡casual-jobs.blade.php')))->toContain('variant="primary" data-wp-save wire:click="save"');

    Livewire::test('pages::tenant.employees.index')->assertSeeHtml('space-y-6 bg-wp-bg');
});

test('the branches and online orders pages use the WaslaPOS theme while the public storefront keeps its own look', function (): void {
    $branches = preg_split('/\n[ \t]*\?>[ \t]*\n/', file_get_contents(resource_path('views/pages/tenant/branches/⚡index.blade.php')), 2)[1];
    $online = preg_split('/\n[ \t]*\?>[ \t]*\n/', file_get_contents(resource_path('views/pages/tenant/stores/⚡online.blade.php')), 2)[1];

    foreach ([$branches, $online] as $markup) {
        expect($markup)->toContain('bg-wp-bg')
            ->not->toMatch('/<thead(?! data-wp-table-head)/')
            ->not->toMatch('/\brounded-(2xl|3xl)\b/')
            ->not->toMatch('/text-\[(9|10|11)px\]/')
            ->not->toMatch('/(?<![\w:-])(bg|text|border)-(indigo|blue)-\d+/');
    }

    expect($branches)->toContain('variant="primary" data-wp-save')
        ->and($online)->toContain('<th class="px-4 py-2.5 font-bold text-white">')
        ->not->toMatch('/<th [^>]*text-zinc-500/')
        ->and(file_get_contents(resource_path('views/pages/tenant/stores/⚡index.blade.php')))->not->toContain('wp-');
});

test('the settings, system and roles pages use the WaslaPOS theme', function (string $page): void {
    $source = file_get_contents(resource_path("views/pages/{$page}.blade.php"));
    $markup = preg_split('/\?>[ \t]*\r?\n/', $source, 2)[1] ?? $source;

    expect($markup)->not->toMatch('/<thead(?! data-wp-table-head)/')
        ->not->toMatch('/\brounded-(2xl|3xl)\b/')
        ->not->toMatch('/text-\[(9|10|11)px\]/')
        ->not->toMatch('/<th [^>]*text-(gray|zinc|slate)-[4-6]00/')
        ->not->toMatch('/<flux:button[^>]*type="submit"(?![^>]*data-wp-save)[^>]*variant="primary"(?![^>]*data-wp-save)/');
})->with([
    'settings/layout', 'settings/⚡appearance', 'settings/⚡profile', 'settings/⚡security', 'settings/⚡shop-appearance',
    'settings/⚡store', 'settings/⚡telegram', 'settings/⚡web-categories', 'tenant/system/tenant-backups',
    'tenant/system/⚡backup', 'tenant/system/⚡excel', 'tenant/system/⚡logs', 'tenant/roles/⚡index',
]);

test('settings saves are green while the store colour choices keep showing the real storefront colours', function (): void {
    expect(file_get_contents(resource_path('views/pages/settings/⚡profile.blade.php')))->toContain('variant="primary" data-wp-save type="submit"')
        ->and(file_get_contents(resource_path('views/pages/settings/⚡telegram.blade.php')))->toContain('variant="primary" data-wp-save wire:click="saveNotifications"')
        ->and(file_get_contents(resource_path('views/pages/settings/⚡store.blade.php')))
        ->toContain("'blue' => ['label' => 'أزرق / Blue', 'color' => 'bg-blue-600']")
        ->toContain("'green' => ['label' => 'أخضر / Green', 'color' => 'bg-emerald-600']")
        ->toContain('rounded-lg bg-wp-success-strong px-6 py-3');
});

test('the analytics page, product and customer dialogs and the stock voucher totals follow the WaslaPOS theme', function (string $page): void {
    $source = file_get_contents(resource_path("views/pages/tenant/{$page}.blade.php"));
    $markup = preg_split('/\?>[ \t]*\r?\n/', $source, 2)[1];

    expect($markup)->not->toMatch('/<thead(?! data-wp-table-head)/')
        ->not->toMatch('/\brounded-(2xl|3xl)\b/')
        ->not->toMatch('/text-\[(9|10|11)px\]/')
        ->not->toMatch('/(?<![\w:\[-])(?:(?:hover|focus|group-hover|group-focus|peer-checked):)*(bg|text|border|ring)-(indigo|blue|violet)-\d+/');
})->with(['reports/⚡analytics', 'products/⚡index', 'customers/⚡index', 'stock-vouchers/⚡index']);

test('analytics buttons and the stock voucher totals use theme components', function (): void {
    $analytics = file_get_contents(resource_path('views/pages/tenant/reports/⚡analytics.blade.php'));

    expect($analytics)->toContain('wire:click="resetFilters"
                class="wp-btn wp-btn-secondary"')
        ->toContain('onclick="window.print()" class="wp-btn wp-btn-primary"')
        ->not->toContain('bg-slate-900')
        ->and(file_get_contents(resource_path('views/pages/tenant/stock-vouchers/⚡index.blade.php')))
        ->toContain('<tfoot data-wp-table-foot class="border-t-2 border-wp-primary/40 bg-wp-primary-soft font-black text-wp-navy');
});

test('the home dashboard and welcome page use the Wasla UI identity: KPI cards, tinted tiles, a segmented period and the chart palette', function (): void {
    $home = file_get_contents(resource_path('views/pages/tenant/⚡home-dashboard.blade.php'));
    $welcome = file_get_contents(resource_path('views/pages/tenant/dashboard.blade.php'));

    expect($home)->toContain("\$palette = ['#1f4fd6', '#0e8079', '#f08a1c', '#cc3b3b',")
        ->toContain('<div class="ui-segmented" role="group" aria-label="الفترة">')
        ->toContain("aria-pressed=\"{{ \$period === \$key ? 'true' : 'false' }}\"")
        ->toContain('<div class="ui-card ui-kpi relative')
        ->toContain("<span class=\"ui-icon-tile {{ \$card['tile'] }}\">")
        ->toContain("'ui-badge-danger' => \$alert['tone'] === 'rose'")
        ->not->toContain('dark:bg-slate-900')
        ->not->toMatch('/\bteal-\d/')
        ->not->toContain('text-[11px]')
        ->not->toContain('👋')
        ->and($welcome)->toContain('bg-(--ui-bg) px-4 py-5')
        ->toContain('<section data-welcome-hero class="relative isolate overflow-hidden rounded-lg bg-(--ui-nav-bg) px-6 py-6 text-white')
        ->toContain('<section aria-label="{{ __(\'Today at a glance\') }}" class="grid gap-3 md:grid-cols-3" data-welcome-cards>')
        ->toContain('<article class="ui-card ui-kpi">')
        ->not->toContain('dashboard-float')
        ->not->toContain('dashboard-orbit')
        ->not->toContain('blur-2xl')
        ->not->toContain('backdrop-blur')
        ->not->toContain('w-2/3 rounded-full')
        ->not->toMatch('/\b(?:dark:)?(?:bg|text|border)-(?:zinc|indigo|violet|emerald|amber|cyan)-\d/')
        ->not->toContain('from-indigo-950 via-indigo-800 to-violet-700');
});

test('the list pages take their colours from the Wasla UI tokens, so dark mode comes from the tokens and not dark: copies', function (string $page): void {
    $view = file_get_contents(resource_path('views/pages/tenant/'.$page));

    expect($view)->not->toMatch('/(?<![\w\-\/:\[(])(?:[a-z0-9\-]+:)*(?:bg|text|border|divide|ring)-(?:slate|zinc|gray|indigo|violet|emerald|amber|rose|sky|blue|green|red|orange)-(?:50|100|200|600|700|800|900)\b/')
        ->not->toMatch('/\bdark:(?:bg|border|divide)-/');
})->with([
    'products/⚡index.blade.php',
    'customers/⚡index.blade.php',
    'categories/⚡index.blade.php',
    'stock-counts/⚡index.blade.php',
    'stock-transfers/⚡index.blade.php',
    'stock-vouchers/⚡index.blade.php',
    'accounting/⚡notes.blade.php',
    'accounting/⚡exchange-rates.blade.php',
    'accounting/⚡daily-settlement.blade.php',
    'accounting/partials/voucher-form.blade.php',
    'accounting/partials/voucher-table.blade.php',
    'reports/⚡center.blade.php',
    'reports/⚡analytics.blade.php',
    'reports/⚡balance-check.blade.php',
    'reports/partials/statement-result.blade.php',
]);

test('the older wp-* colours follow dark mode through the Wasla UI tokens', function (): void {
    $css = str_replace("\r\n", "\n", file_get_contents(resource_path('css/wasla-ui.css')));

    expect(Str::between($css, "html.dark {\n    --color-wp-bg", '}'))
        ->toContain('--color-wp-surface: var(--ui-surface);')
        ->toContain('--color-wp-text: var(--ui-text);')
        ->toContain('--color-wp-border: var(--ui-border);')
        ->not->toContain('--color-wp-navy');
});

test('the report and account statement styles take every colour from the tokens, with no separate dark copies', function (string $stylesheet): void {
    $css = file_get_contents(resource_path('css/'.$stylesheet));

    expect($css)->not->toMatch('/#[0-9a-fA-F]{3,8}\b/')
        ->not->toMatch('/(?<![\w-])\.dark /')
        ->not->toContain('html:not(.dark)');
})->with(['reports.css', 'customer-statement.css']);

test('the dark colours are for the screen only, so a page printed from dark mode comes out light', function (): void {
    $css = str_replace("\r\n", "\n", file_get_contents(resource_path('css/wasla-ui.css')));

    expect($css)->toContain("@media not print {\nhtml.dark,\n.ui-root[data-mode='dark'] {")
        ->toContain("@media not print {\nhtml.dark {\n    --color-wp-bg");
});

test('the statement filter buttons wrap on a phone instead of widening the page', function (): void {
    expect(file_get_contents(resource_path('css/reports.css')))
        ->toContain('@media(max-width:760px){.reports-statement-filter .reports-filter-fields>.reports-filter-actions,.reports-statement-filter .reports-ranges{flex-wrap:wrap}}');
});

test('the users, staff, settings and system pages take their colours from the Wasla UI tokens', function (string $page): void {
    // The storefront colour choices in the store settings show the real shop colours, so they stay as they are.
    $view = preg_replace("/'color' => 'bg-[a-z]+-600'/", '', file_get_contents(resource_path('views/pages/'.$page.'.blade.php')));

    expect($view)->not->toMatch('/(?<![\w\-\/])(?:bg|text|border|divide|ring|from|to|via)-(?:slate|zinc|gray|indigo|blue|sky|violet|purple|emerald|green|amber|orange|yellow|rose|red|cyan|teal)-\d{2,3}\b/')
        ->not->toMatch('/\bdark:(?:[a-z\-\[\]:]+:)?(?:bg|border|divide)-/')
        ->not->toMatch('/\brounded-(?:xl|2xl|3xl)\b/');
})->with([
    'admin/⚡users', 'settings/layout', 'settings/⚡appearance', 'settings/⚡profile', 'settings/⚡security', 'settings/⚡shop-appearance',
    'settings/⚡store', 'settings/⚡telegram', 'settings/⚡two-factor-setup-modal', 'settings/⚡web-categories',
    'tenant/branches/⚡index', 'tenant/roles/⚡index', 'tenant/employees/⚡index',
    'tenant/hr/⚡casual-jobs', 'tenant/hr/⚡payroll-adjustments', 'tenant/hr/⚡payroll-manager', 'tenant/hr/⚡payroll-settings', 'tenant/hr/⚡tasks',
    'tenant/system/tenant-backups', 'tenant/system/⚡backup', 'tenant/system/⚡excel', 'tenant/system/⚡logs',
]);

test('primary coloured text and status badges stay readable in light and dark mode', function (): void {
    expect(file_get_contents(resource_path('css/wasla-theme.css')))->toContain('--text-color-wp-primary: var(--color-wp-primary);')
        ->and(file_get_contents(resource_path('css/wasla-ui.css')))->toContain('--text-color-wp-primary: var(--ui-primary-text);');

    foreach (['admin/⚡users', 'tenant/branches/⚡index', 'tenant/employees/⚡index'] as $page) {
        expect(file_get_contents(resource_path("views/pages/{$page}.blade.php")))->not->toMatch('/<flux:badge[^>]*variant="solid"/');
    }

    foreach (['settings/⚡store', 'tenant/categories/⚡index', 'tenant/accounting/partials/voucher-form'] as $page) {
        expect(file_get_contents(resource_path("views/pages/{$page}.blade.php")))->not->toMatch('/(?<![\w:-])bg-white\/(?:70|90|95)\b/');
    }
});

test('Flux tables share the head of the other tables and keep room at the card edges', function (): void {
    expect(file_get_contents(resource_path('css/wasla-ui.css')))
        ->toContain('[data-flux-table] [data-flux-column] { background: var(--ui-table-head);')
        ->toContain('[data-flux-table] :is([data-flux-column], [data-flux-cell]):first-child { padding-inline-start: 0.75rem; }');
});

test('the login page shows the WaslaPOS logo above one card in the identity colours', function (): void {
    auth()->logout();

    $this->get(route('login'))->assertOk()
        ->assertSee('data-wasla-logo="full-color"', false)
        ->assertSee('data-auth-card', false)
        ->assertSee('bg-(--ui-bg)', false)
        ->assertDontSee('dark:from-neutral-950', false)
        ->assertSee('data-login-progress', false)
        ->assertSee('data-login-remember', false);
});

test('the sign in and standalone setup pages take their colours from the Wasla UI tokens', function (): void {
    $files = [
        ...glob(resource_path('views/pages/auth/*.blade.php')),
        ...glob(resource_path('views/pages/standalone/*.blade.php')),
        resource_path('views/layouts/auth/simple.blade.php'),
        resource_path('views/components/passkey-verify.blade.php'),
        resource_path('views/components/auth-session-status.blade.php'),
    ];

    expect(count($files))->toBeGreaterThan(10);
    foreach ($files as $file) {
        expect(file_get_contents($file))->not->toMatch('/(?<![\w\-\/])(?:bg|text|border)-(?:slate|zinc|gray|neutral|stone|blue|green|red)-\d{2,3}\b/', basename($file))
            ->not->toMatch('/\bdark:(?:bg|text|border|from|to)-/', basename($file));
    }
});

test('links stay readable in dark mode with every store colour', function (): void {
    $css = str_replace("\r\n", "\n", file_get_contents(resource_path('css/app.css')));

    expect($css)->toContain(":root.dark[data-theme] {\n    --color-accent-content: var(--theme-primary-300);\n}");
});

test('the wholesale pages, invoice pages and every dialog take their colours and backdrop from the Wasla UI tokens', function (): void {
    $files = [
        ...glob(resource_path('views/pages/tenant/wholesale/*.blade.php')),
        resource_path('views/pages/tenant/sales/⚡invoices.blade.php'),
        resource_path('views/pages/tenant/purchases/⚡invoices.blade.php'),
        resource_path('views/pages/tenant/returns/⚡index.blade.php'),
        ...glob(resource_path('views/pages/tenant/pos/partials/*-modal*.blade.php')),
        resource_path('views/pages/tenant/accounting/partials/receipt-customer-modal.blade.php'),
        resource_path('views/components/new-invoice-dialog.blade.php'),
        resource_path('views/components/product-price-history.blade.php'),
        resource_path('views/components/⚡product-history.blade.php'),
    ];

    expect(count($files))->toBeGreaterThan(17);
    foreach ($files as $file) {
        expect(file_get_contents($file))
            ->not->toMatch('/(?<![\w\-\/])(?:bg|text|border|divide|ring)-(?:slate|zinc|gray|neutral|stone|blue|indigo|green|emerald|red|rose|amber|violet)-\d{2,3}\b/', basename($file))
            ->not->toMatch('/\bdark:(?:bg|text|border)-/', basename($file))
            ->not->toMatch('/\bbg-black\/|backdrop-blur/', basename($file));
    }
});

test('the POS screen, offers, orders, visits, admin pages and layouts take their colours from the Wasla UI tokens', function (): void {
    $tenant = resource_path('views/pages/tenant');
    $files = [
        "{$tenant}/pos/⚡sales.blade.php",
        ...array_map(fn (string $part): string => "{$tenant}/pos/partials/{$part}.blade.php", ['cart', 'toolbar', 'payment', 'invoice-actions', 'connection-status', 'mobile-header', 'quick-product-results', 'stock-badge']),
        ...array_map(fn (string $page): string => "{$tenant}/{$page}/⚡index.blade.php", ['offers', 'customer-orders', 'customer-visits', 'deleted-invoices', 'sales-orders', 'device-upload']),
        "{$tenant}/stores/⚡online.blade.php",
        ...glob(resource_path('views/pages/admin/*.blade.php')),
        ...array_map(fn (string $layout): string => resource_path("views/layouts/{$layout}.blade.php"), ['pos', 'tenant', 'admin']),
    ];

    foreach ($files as $file) {
        expect(file_get_contents($file))
            ->not->toMatch('/(?<![\w\-\/])(?:bg|text|border|divide|ring)-(?:slate|zinc|gray|neutral|stone|blue|indigo|green|emerald|red|rose|amber|violet|fuchsia|sky)-\d{2,3}\b/', basename(dirname($file)).'/'.basename($file))
            ->not->toMatch('/\bdark:(?:bg|text|border)-/', basename(dirname($file)).'/'.basename($file));
    }

    expect(file_get_contents(resource_path('css/pos.css')))->toContain('var(--ui-surface)', 'var(--ui-primary)')
        ->not->toMatch('/#(?!fff\b)[0-9a-f]{6}\b/i');
});

test('dark mode styles apply to the screen only, so pages print dark text on white paper', function (): void {
    $css = str_replace("\r\n", "\n", file_get_contents(resource_path('css/app.css')));

    expect($css)->toMatch('/@custom-variant dark \{\s*@media not print \{\s*&:where\(\.dark, \.dark \*\)/')
        ->toContain(':root.dark { color-scheme: light !important; }');
});

test('a printed page leaves out the menus and the page background', function (): void {
    $css = str_replace("\r\n", "\n", file_get_contents(resource_path('css/workspace-tabs.css')));

    expect(substr($css, (int) strpos($css, '@media print {')))
        ->toContain('body:has(> .workspace-shell) { display: block !important; }', 'body > [data-flux-sidebar]', 'body > .pos-mobile-header', '--ui-bg: #fff !important');
});

test('the voucher print window follows the identity and the voucher search fits a phone', function (): void {
    $partials = resource_path('views/pages/tenant/accounting/partials');

    expect(file_get_contents("{$partials}/voucher-print.blade.php"))
        ->toContain('bg-(--ui-surface)', 'bg-(--ui-overlay)', '.voucher-print-modal [data-invoice-copyright]')
        ->not->toMatch('/(?:bg|text|border)-(?:slate|indigo|emerald)-\d+/')
        ->and(file_get_contents("{$partials}/voucher-form.blade.php"))->toContain('max-sm:basis-full');
});
