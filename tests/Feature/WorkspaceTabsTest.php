<?php

use App\Http\Middleware\BlockComingSoonPages;
use App\Models\Branch;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PaymentVoucherAccess;
use App\Services\TenantNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $tenant = Tenant::query()->create(['name' => 'متجر التبويبات']);
    $branch = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'الرئيسي']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'is_owner' => true]);
    $this->actingAs($user)->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $branch->id]);
});

test('tenant pages expose one accessible workspace without duplicating the livewire page', function (string $path): void {
    $response = $this->get($path)->assertSuccessful()->assertSee('data-workspace-tabs', false)
        ->assertSee('role="tablist"', false)->assertSee('data-workspace-loading', false);
    if ($path === '/dashboard/pos') {
        $response->assertSee('فتح قسم')->assertDontSee('data-tenant-shell', false);
    } else {
        // Shown only while a point of sale tab hides the side menu.
        $response->assertSee('workspace-menu workspace-menu-pos-only', false)->assertSee('data-tenant-shell', false);
    }
    $html = $response->getContent();
    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);
    expect($xpath->query('//*[@data-workspace-tabs]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-workspace-initial]')->length)->toBe(1);
    if ($path !== '/dashboard/pos') {
        expect($xpath->query('//body/*[@data-workspace-tabs and @data-flux-main]')->length)->toBe(1);
    } else {
        expect($xpath->query('//*[@data-workspace-tabs and @data-flux-main]')->length)->toBe(0);
    }
})->with(['/dashboard', '/dashboard/pos', '/dashboard/product', '/dashboard/reports']);

test('framed pages keep their normal permissions and omit nested workspace controls', function (): void {
    $this->withHeader('Sec-Fetch-Dest', 'iframe')->get('/dashboard/product')->assertSuccessful()
        ->assertDontSee('data-workspace-tabs', false)->assertSee('workspace-frame-body')->assertDontSee('data-flux-sidebar', false)
        ->assertDontSee('data-tenant-shell', false);
    auth()->user()->update(['is_owner' => false]);
    $this->withHeader('Sec-Fetch-Dest', 'iframe')->get('/dashboard/product')->assertForbidden();
});

test('a legacy frame marker in a normal page address no longer removes its navigation', function (): void {
    $this->withHeader('Sec-Fetch-Dest', 'document')->get('/dashboard/product?_workspace=frame')
        ->assertSuccessful()->assertSee('data-workspace-tabs', false)->assertSee('data-flux-sidebar', false);
});

test('reports retain frame detection when a request has no fetch destination header', function (): void {
    $this->get('/dashboard/reports')->assertSuccessful()
        ->assertSee('data-workspace-frame-bootstrap', false)
        ->assertSee('window.self !== window.top', false);
    $this->withHeader('Sec-Fetch-Dest', 'iframe')->get('/dashboard/reports')->assertSuccessful()
        ->assertDontSee('data-workspace-tabs', false)->assertDontSee('data-flux-sidebar', false);
});

test('a page opened in a workspace tab without the iframe header can still scroll', function (): void {
    $styles = (string) file_get_contents(resource_path('css/workspace-tabs.css'));
    expect($styles)->toContain("html[data-tenant-shell]:not([data-workspace-frame]),\n    html:not([data-workspace-frame]) body[data-tenant-shell] {")
        ->and($styles)->not->toMatch('/^\s{4}body\[data-tenant-shell\]/m');

    $html = $this->get('/dashboard/product')->assertSuccessful()->assertSee('data-tenant-shell', false)
        ->assertSee('data-workspace-frame-bootstrap', false)->getContent();
    if ($previewPath = getenv('CODEX_FRAME_PREVIEW')) {
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true);
        $css = file_get_contents(public_path('build/'.$manifest['resources/css/app.css']['file']));
        $html = preg_replace('/<script\b[^>]*>[\s\S]*?<\/script>/i', '', $html);
        $html = preg_replace('/<link[^>]+(?:stylesheet|modulepreload)[^>]*>/i', '', $html);
        file_put_contents($previewPath, str_replace('</head>', '<style>'.$css.'</style></head>', $html));
    }
});

test('the point of sale tab opens sections from «فتح قسم» because it hides the side menu', function (): void {
    $this->get('/dashboard')->assertSuccessful()
        ->assertSee('فتح قسم')
        ->assertSee('data-tenant-navigation-trigger', false);

    $css = file_get_contents(resource_path('css/workspace-tabs.css'));
    expect($css)->toContain('body.workspace-pos-active > [data-flux-sidebar],')
        ->and($css)->toContain('.workspace-menu.workspace-menu-pos-only { display: none; }')
        ->and($css)->toContain('body.workspace-pos-active .workspace-menu.workspace-menu-pos-only { display: block; }')
        ->and($css)->toContain('body.workspace-pos-active [data-tenant-navigation-trigger] { display: none !important; }');
});

test('the reports tab hides the side menu on computer screens and opens sections from «فتح قسم»', function (): void {
    $css = file_get_contents(resource_path('css/workspace-tabs.css'));
    $wide = Str::after($css, '@media screen and (min-width: 1024px) {'."\n".'    body.workspace-wide-active');

    expect($wide)->toContain('[data-flux-sidebar]')
        ->and($css)->toContain('body.workspace-wide-active .workspace-menu.workspace-menu-pos-only { display: block; }')
        ->and($css)->toContain('body.workspace-wide-active [data-tenant-navigation-trigger] { display: none !important; }')
        ->and(file_get_contents(resource_path('js/workspace-tabs.js')))->toContain("classList.toggle('workspace-wide-active', workspaceUsesWideLayout(activeUrl))");
});

test('computer screens get a top bar with the same menu groups as the side menu', function (): void {
    $html = $this->get('/dashboard')->assertSuccessful()->getContent();
    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    $topnav = $xpath->query('//*[@data-workspace-tabs]/nav[@data-tenant-topnav]');
    expect($topnav->length)->toBe(1);
    $sideGroups = $xpath->query('//*[@data-flux-sidebar]//*[@data-tenant-navigation-group]')->length;
    $topGroups = $xpath->query('//nav[@data-tenant-topnav]//*[@data-tenant-topnav-button]')->length
        + $xpath->query('//nav[@data-tenant-topnav]//*[@data-tenant-topnav-link]')->length;
    expect($sideGroups)->toBeGreaterThan(3)->and($topGroups)->toBe($sideGroups);

    // Every page is a link the tab system opens, named by its title and not its description.
    $sideLinks = [];
    foreach ($xpath->query('//*[@data-flux-sidebar]//a[@data-flux-sidebar-item]') as $link) {
        $sideLinks[] = $link->getAttribute('href');
    }
    $topLinks = [];
    foreach ($xpath->query('//nav[@data-tenant-topnav]//a[@data-topnav-item]') as $link) {
        expect($link->hasAttribute('wire:navigate'))->toBeTrue()->and($link->getAttribute('data-workspace-title'))->not->toBe('');
        $topLinks[] = $link->getAttribute('href');
    }
    sort($sideLinks);
    sort($topLinks);
    expect($topLinks)->toBe($sideLinks);

    // The store and branch switcher and the account menu are in the bar too.
    expect($xpath->query('//nav[@data-tenant-topnav]//*[@data-tenant-topnav-context]')->length)->toBe(1)
        ->and($xpath->query('//nav[@data-tenant-topnav]//*[@data-tenant-topnav-user]')->length)->toBe(1);

    $css = file_get_contents(resource_path('css/workspace-tabs.css'));
    $desktop = Str::after($css, '@media screen and (min-width: 1280px) {');
    expect($css)->toContain('[data-tenant-topnav] { display: none; }')
        ->and($desktop)->toContain('body:has([data-tenant-topnav]) > [data-flux-sidebar],')
        // The point of sale shows the same bar as every other page, names included.
        ->and($desktop)->not->toContain('body.workspace-pos-active .tenant-topnav');
});

test('every page in the menu has an arabic name', function (): void {
    app()->setLocale('ar');
    $labels = collect(TenantNavigation::groups(auth()->user()))->pluck('items')->flatten(1)->pluck('label', 'route');

    expect($labels['tenant.stock-vouchers'])->toBe('سند إدخال وإخراج بضاعة');
    foreach ($labels as $label) {
        expect($label)->toMatch('/\p{Arabic}/u');
    }
});

test('receipts and payment vouchers are listed with the invoices', function (): void {
    $routes = collect(TenantNavigation::groups(auth()->user()))
        ->mapWithKeys(fn (array $group): array => [$group['label'] => array_column($group['items'], 'route')]);

    expect($routes[__('Invoices')])->toContain('tenant.receipts')
        ->and($routes[__('Reports and Accounts')])->not->toContain('tenant.receipts', 'tenant.payment');
    if (app(PaymentVoucherAccess::class)->available()) {
        expect($routes[__('Invoices')])->toContain('tenant.payment');
    }
});

test('the top bar store button names the branch the user is working in', function (): void {
    $tenant = Tenant::query()->first();
    // The owner's branch switcher keeps the chosen branch only for a store the owner owns.
    $tenant->update(['owner_id' => auth()->id()]);
    $other = Branch::query()->create(['tenant_id' => $tenant->id, 'name' => 'فرع الجملة']);
    $contextLabel = function (): string {
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$this->get('/dashboard')->assertSuccessful()->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return trim((new DOMXPath($dom))->query('//*[@data-tenant-topnav-context]//*[contains(@class, "tenant-topnav-label")]')->item(0)->textContent);
    };

    expect($contextLabel())->toBe('الرئيسي');

    $this->withSession(['active_tenant_id' => $tenant->id, 'active_branch_id' => $other->id]);
    expect($contextLabel())->toBe('فرع الجملة');

    // An employee whose session has no chosen branch sees their own branch.
    $role = Role::create(['tenant_id' => $tenant->id, 'name' => 'Viewer']);
    $role->permissions()->attach(Permission::firstOrCreate(['name' => 'dashboard.view'], ['display_name' => 'dashboard.view', 'group' => 'dashboard'])->id);
    $employee = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => $other->id, 'role_id' => $role->id, 'is_owner' => false, 'type' => 'tenant_user']);
    $this->actingAs($employee)->flushSession()->withSession(['active_tenant_id' => $tenant->id]);
    expect($contextLabel())->toBe('فرع الجملة');
});

test('the top bar lists only the pages the employee may open', function (): void {
    $tenant = Tenant::query()->first();
    $role = Role::create(['tenant_id' => $tenant->id, 'name' => 'Cashier']);
    foreach (['dashboard.view', 'pos.view'] as $name) {
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'pos'])->id);
    }
    $cashier = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => Branch::query()->first()->id, 'role_id' => $role->id, 'is_owner' => false, 'type' => 'tenant_user']);

    $html = $this->actingAs($cashier)->get('/dashboard')->assertSuccessful()->getContent();
    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $links = [];
    foreach ((new DOMXPath($dom))->query('//nav[@data-tenant-topnav]//a[@data-topnav-item]') as $link) {
        $links[] = parse_url($link->getAttribute('href'), PHP_URL_PATH);
    }

    expect($links)->toContain('/dashboard', '/dashboard/pos')->not->toContain('/dashboard/reports', '/dashboard/branch');
});

test('the top bar groups are disclosures that close when focus leaves them', function (): void {
    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$this->get('/dashboard')->assertSuccessful()->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    // The panels hold plain links, so screen readers must not announce a menu.
    $buttons = $xpath->query('//nav[@data-tenant-topnav]//*[@data-tenant-topnav-button or @data-tenant-topnav-context]');
    expect($buttons->length)->toBeGreaterThan(1);
    foreach ($buttons as $button) {
        expect($button->hasAttribute('aria-haspopup'))->toBeFalse()
            ->and($button->hasAttribute('aria-controls'))->toBeTrue()
            ->and($button->hasAttribute('x-bind:aria-expanded'))->toBeTrue();
    }

    // Tabbing out of an open group closes it instead of leaving its panel over the page.
    $groups = $xpath->query('//nav[@data-tenant-topnav]//*[@data-tenant-topnav-group]');
    foreach ($groups as $group) {
        expect($group->getAttribute('x-on:focusout'))->toBe('closeWhenFocusLeaves($event)');
    }
    expect($xpath->query('//nav[@data-tenant-topnav]')->item(0)->getAttribute('x-data'))
        ->toContain('if (event.relatedTarget && ! event.currentTarget.contains(event.relatedTarget)) this.close();');
});

test('the top bar keeps the branch name on mid-sized computer screens', function (): void {
    $css = file_get_contents(resource_path('css/workspace-tabs.css'));
    $midScreens = Str::before(Str::after($css, '@media (max-width: 1759.98px) {'), '.dark .tenant-topnav');

    expect($midScreens)->toContain('.tenant-topnav-user .tenant-topnav-label')
        ->toContain('.tenant-topnav-context .tenant-topnav-label { max-width: 7rem;')
        ->not->toContain('.tenant-topnav-end .tenant-topnav-label');
});

test('a page keeps its tile colour whatever pages the role hides', function (): void {
    $tileFor = function (string $path): string {
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$this->get('/dashboard')->assertSuccessful()->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        foreach ((new DOMXPath($dom))->query('//nav[@data-tenant-topnav]//a[@data-topnav-item]') as $link) {
            if (parse_url($link->getAttribute('href'), PHP_URL_PATH) === $path) {
                return (new DOMXPath($dom))->query('.//*[contains(@class, "tenant-topnav-tile")]', $link)->item(0)?->getAttribute('class') ?? '';
            }
        }

        return '';
    };
    $salesInvoices = parse_url(route('tenant.sale-invoices'), PHP_URL_PATH);
    $ownerTile = $tileFor($salesInvoices);

    // Without the point of sale, the sales invoices are first in their group but keep the same colour.
    $tenant = Tenant::query()->first();
    $role = Role::create(['tenant_id' => $tenant->id, 'name' => 'Sales clerk']);
    foreach (['dashboard.view', 'sales_invoices.view', 'returns.view'] as $name) {
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'sales'])->id);
    }
    $clerk = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => Branch::query()->first()->id, 'role_id' => $role->id, 'is_owner' => false, 'type' => 'tenant_user']);
    $this->actingAs($clerk);

    expect($ownerTile)->toContain('bg-violet-50', 'dark:bg-violet-500/15')
        ->and($tileFor($salesInvoices))->toBe($ownerTile);

    foreach (TenantNavigation::groups(auth()->user()) as $group) {
        foreach ($group['items'] as $item) {
            expect($item['tone'])->toBeIn(['blue', 'violet', 'emerald', 'orange', 'sky', 'rose', 'amber', 'teal']);
        }
    }
});

test('the top bar marks the current page apart from hover and follows the reading direction', function (): void {
    $css = file_get_contents(resource_path('css/workspace-tabs.css'));
    // Wasla UI identity: hover is a soft navy, the current page is filled blue and underlined.
    expect($css)->toContain('.tenant-topnav-button:hover { border-color: transparent; background: var(--ui-nav-hover);')
        ->toContain('.tenant-topnav-button[data-current] { border-color: var(--ui-nav-active); background: var(--ui-nav-active);')
        ->toContain('.tenant-topnav-button[data-current]::after')
        ->toContain('.tenant-topnav-card[data-current] { background: var(--ui-primary-soft); box-shadow: inset 0 0 0 2px var(--ui-primary); }');

    $view = file_get_contents(resource_path('views/layouts/tenant/topnav.blade.php'));
    expect($view)->toContain("isRtl() { return getComputedStyle(this.\$root).direction === 'rtl' }")
        ->toContain('x-on:keydown.arrow-left.prevent="moveGroup(isRtl() ? 1 : -1)"')
        ->toContain('x-on:keydown.arrow-right.prevent="moveItem(isRtl() ? -1 : 1)"')
        ->not->toContain('moveGroup(1)"');
});

test('the top bar searches every page the user may open', function (): void {
    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$this->get('/dashboard')->assertSuccessful()->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    $button = $xpath->query('//nav[@data-tenant-topnav]//*[@data-tenant-topnav-search]')->item(0);
    expect($button)->not->toBeNull()
        ->and($button->getAttribute('aria-controls'))->toBe('tenant-topnav-panel-search')
        ->and($button->getAttribute('aria-keyshortcuts'))->toBe('Control+K')
        ->and($xpath->query('//nav[@data-tenant-topnav]')->item(0)->getAttribute('x-on:tenant-topnav-search'))->toBe('openSearch()')
        ->and($xpath->query('//*[@id="tenant-topnav-panel-search"]//input[@data-tenant-topnav-search-input]')->length)->toBe(1);

    // The results are the same pages as the groups, each once, opening in a tab under its own title,
    // and they are not menu items, so the tab system does not mark the search as the current group.
    $menuLinks = [];
    foreach ($xpath->query('//nav[@data-tenant-topnav]//a[@data-topnav-item]') as $link) {
        $menuLinks[] = $link->getAttribute('href');
    }
    $searchLinks = [];
    foreach ($xpath->query('//*[@id="tenant-topnav-panel-search"]//a[@data-topnav-search-item]') as $link) {
        expect($link->hasAttribute('wire:navigate'))->toBeTrue()
            ->and($link->hasAttribute('data-topnav-item'))->toBeFalse()
            ->and($link->getAttribute('x-show'))->toBe('matches($el.dataset.search)')
            ->and($link->getAttribute('data-search'))->toContain($link->getAttribute('data-workspace-title'));
        $searchLinks[] = $link->getAttribute('href');
    }
    sort($menuLinks);
    sort($searchLinks);
    expect($searchLinks)->toBe($menuLinks)
        ->and($xpath->query('//*[@id="tenant-topnav-panel-search"]//*[@role="status"]')->item(0)->getAttribute('x-show'))->toBe('! hasResults()');
});

test('top bar panels support Home, End and going back up, and separate cards only within a row', function (): void {
    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$this->get('/dashboard')->assertSuccessful()->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    $panels = $xpath->query('//nav[@data-tenant-topnav]//*[@data-tenant-topnav-panel][contains(@class, "tenant-topnav-panel")][not(@data-tenant-topnav-panel="search")][not(@data-tenant-topnav-panel="context")]');
    expect($panels->length)->toBeGreaterThan(1);
    foreach ($panels as $panel) {
        expect($panel->getAttribute('x-on:keydown.home.prevent'))->toBe('focusItem(0)')
            ->and($panel->getAttribute('x-on:keydown.end.prevent'))->toBe('focusItem(-1)');
        $columns = min(3, $xpath->query('.//a[@data-topnav-item]', $panel)->length);
        foreach ($xpath->query('.//a[@data-topnav-item]', $panel) as $index => $card) {
            expect($card->hasAttribute('data-row-start'))->toBe($index % $columns === 0);
        }
    }

    $view = file_get_contents(resource_path('views/layouts/tenant/topnav.blade.php'));
    expect($view)->toContain("(this.open === 'search' ? this.\$refs.searchInput : this.ownerOf(this.open))?.focus();");

    $css = file_get_contents(resource_path('css/workspace-tabs.css'));
    expect($css)->toContain('.tenant-topnav-card:not([data-row-start])::before')
        ->not->toContain('.tenant-topnav-card:not(:first-child)')
        // An open group is outlined on the navy bar, not filled with the blue of the current page.
        ->toContain('.tenant-topnav-button[data-open="true"] { border-color: var(--ui-blue-400); background: var(--ui-nav-hover);');
});

test('the top bar search matches Arabic page names loosely', function (): void {
    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$this->get('/dashboard')->assertSuccessful()->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $component = (new DOMXPath($dom))->query('//nav[@data-tenant-topnav]')->item(0)->getAttribute('x-data');

    // The rendered Alpine component must be valid JavaScript; its search ignores diacritics and hamza forms.
    $script = 'const topnav = (new Function("return (" + process.argv[1] + ")"))();'
        .'const check = (query, text) => { topnav.query = query; return topnav.matches(text); };'
        .'const results = [check("", "فواتير المبيعات"), check("فاتوره", "فاتورة"), check("اسعار", "أسعار الصرف"), check("مبيعات فواتير", "فواتير المبيعات"),'
        .'check("SALES", "Sales Invoices"), check("مُوردين", "فواتير الموردين"), check("رواتب", "فواتير المبيعات")];'
        .'console.log(JSON.stringify(results));';
    $process = new Process(['node', '-e', $script, $component], base_path());
    $process->mustRun();

    expect(json_decode(trim($process->getOutput())))->toBe([true, true, true, true, true, true, false]);
});

test('the top bar groups sit in the middle and keep their icons where there is room', function (): void {
    $css = file_get_contents(resource_path('css/workspace-tabs.css'));
    $midScreens = Str::before(Str::after($css, '@media (max-width: 1759.98px) {'), '}');
    $narrowScreens = Str::before(Str::after($css, '@media (max-width: 1535.98px) {'), '}');

    expect($css)->toContain('.tenant-topnav-groups { display: flex; flex: 1; min-width: 0; align-items: center; justify-content: safe center;')
        // From 1536px wide the group buttons show their icons; only narrower screens hide them for room.
        ->and($midScreens)->not->toContain('svg:first-child')
        ->and($narrowScreens)->toContain('.tenant-topnav-groups .tenant-topnav-button > svg:first-child { display: none;')
        // Near 1280px a long branch name is cut shorter so the groups still fit; its full name shows on hover.
        ->and(Str::after($css, '@media (max-width: 1365.98px) {'))->toStartWith("\n        .tenant-topnav-context .tenant-topnav-label { max-width: 5rem; }");

    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$this->get('/dashboard')->assertSuccessful()->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    expect((new DOMXPath($dom))->query('//*[@data-tenant-topnav-context]')->item(0)->getAttribute('title'))->toBe('المتجر والفرع: الرئيسي');
});

test('pages that are coming soon are named in the menus but cannot be opened from them', function (): void {
    $soon = ['tenant.stock-counts', 'tenant.customer-visits', 'tenant.tenant.stock-transfers', 'tenant.online-orders'];
    $groups = collect(TenantNavigation::groups(auth()->user()));
    $group = $groups->last();

    expect($group['label'])->toBe(__('Coming Soon'))
        ->and(array_column($group['items'], 'route'))->toBe($soon)
        ->and(array_filter(array_column($group['items'], 'url')))->toBe([])
        ->and($groups->slice(0, -1)->pluck('items')->flatten(1)->whereNull('url'))->toBeEmpty();

    $html = $this->get('/dashboard')->assertSuccessful()->getContent();
    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);
    foreach ($soon as $route) {
        expect($xpath->query('//a[@href="'.route($route).'"]')->length)->toBe(0);
    }
    foreach (['//nav[@data-tenant-topnav]', '//*[@data-flux-sidebar]'] as $menu) {
        expect($xpath->query($menu.'//*[@data-coming-soon and @aria-disabled="true"]')->length)->toBe(count($soon));
    }
});

test('an employee with one coming soon page sees it in the top bar without a link', function (): void {
    $tenant = Tenant::query()->first();
    $role = Role::create(['tenant_id' => $tenant->id, 'name' => 'Store keeper']);
    foreach (['dashboard.view', 'stock_transfers.view'] as $name) {
        $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'stock'])->id);
    }
    $keeper = User::factory()->create(['tenant_id' => $tenant->id, 'branch_id' => Branch::query()->first()->id, 'role_id' => $role->id, 'is_owner' => false, 'type' => 'tenant_user']);

    $html = $this->actingAs($keeper)->get('/dashboard')->assertSuccessful()->getContent();
    $dom = new DOMDocument;
    $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    expect($xpath->query('//nav[@data-tenant-topnav]//*[@data-coming-soon]')->length)->toBe(1)
        ->and($xpath->query('//a[@href="" or @href="'.route('tenant.tenant.stock-transfers').'"]')->length)->toBe(0);
});

test('pages that are coming soon stay closed by their direct address, even to the owner', function (string $path): void {
    $this->get($path)->assertForbidden()->assertSee('غير متاحة حالياً')->assertDontSee('wire:snapshot', false);
    $this->withHeader('Sec-Fetch-Dest', 'iframe')->get($path.'?local=1&_workspace=frame')->assertForbidden();

    auth()->logout();
    $this->get($path)->assertRedirect(route('login'));
})->with(['/dashboard/stock-counts', '/dashboard/customer-visits', '/dashboard/stock-transfers', '/dashboard/online-orders']);

test('closing the coming soon pages leaves the phone app and the other pages open', function (): void {
    $this->getJson('/api/customer-visits')->assertOk();
    $this->get('/dashboard/stock-vouchers')->assertOk();

    $guarded = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($route): bool => in_array(BlockComingSoonPages::class, $route->gatherMiddleware(), true));
    expect($guarded)->not->toBeEmpty()
        ->and($guarded->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/')))->toBeEmpty();
});
