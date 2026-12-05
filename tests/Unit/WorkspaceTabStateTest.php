<?php

use Symfony\Component\Process\Process;

test('sidebar selection follows workspace tab switching closing and restored URLs', function (): void {
    $script = <<<'JAVASCRIPT'
    import fs from 'node:fs';
    import assert from 'node:assert/strict';
    const source = fs.readFileSync('resources/js/workspace-tabs.js', 'utf8');
    const { WorkspaceTabState, syncWorkspaceNavigation } = await import('data:text/javascript;base64,' + Buffer.from(source).toString('base64'));
    const base = 'https://pos.example/dashboard';
    const homeGroup = {open: true};
    const invoiceGroup = {open: false};
    function link(href, group, current = false) {
        const attrs = new Map([['href', href]]);
        if (current) attrs.set('data-current', '');
        return {
            getAttribute: key => attrs.get(key), hasAttribute: key => attrs.has(key),
            setAttribute: (key, value) => attrs.set(key, value),
            removeAttribute: key => attrs.delete(key),
            toggleAttribute: (key, enabled) => enabled ? attrs.set(key, '') : attrs.delete(key),
            closest: () => group,
        };
    }
    const home = link(base, homeGroup, true);
    const sales = link(base + '/sales', invoiceGroup);
    const purchases = link(base + '/purchases', invoiceGroup);
    const external = link('https://other.example/dashboard/sales', null);
    const links = [home, sales, purchases, external];
    const page = {querySelectorAll: selector => selector.includes('data-tenant-topnav') ? [] : links};
    const state = new WorkspaceTabState(base, 'Home');
    function draw(expected) {
        syncWorkspaceNavigation(page, state.tabs.find(tab => tab.id === state.active)?.url);
        for (const item of links) {
            assert.equal(item.hasAttribute('data-current'), item === expected);
            assert.equal(item.getAttribute('aria-current'), item === expected ? 'page' : undefined);
        }
    }
    draw(home);
    const saleTab = state.open(base + '/sales?invoice=12&_workspace=frame', 'Sales');
    draw(sales);
    assert.equal(invoiceGroup.open, true, 'The active menu group must expand');
    invoiceGroup.open = false;
    draw(sales);
    assert.equal(invoiceGroup.open, false, 'Redrawing the same tab must respect manual collapse');
    const purchaseTab = state.open(base + '/purchases/', 'Purchases');
    draw(purchases);
    assert.equal(invoiceGroup.open, true);
    state.select(saleTab.id); draw(sales);
    state.select(purchaseTab.id); draw(purchases);
    state.close(purchaseTab.id); draw(sales);
    state.select('initial'); draw(home);
    state.open(base + '/unknown', 'Unknown'); draw(null);
    JAVASCRIPT;

    $process = new Process(['node', '--input-type=module', '-e', $script], dirname(__DIR__, 2));
    $process->run();

    expect($process->getErrorOutput())->toBe('');
    expect($process->isSuccessful())->toBeTrue();
});

test('workspace deduplicates pages preserves tab identities and closes to adjacent tabs', function (): void {
    $script = <<<'JAVASCRIPT'
    import fs from 'node:fs';
    import assert from 'node:assert/strict';
    const source = fs.readFileSync('resources/js/workspace-tabs.js', 'utf8');
    const { WorkspaceTabState, workspaceUrl, cleanWorkspaceAddress, syncWorkspacePanels, workspaceLifecycle, interceptWorkspaceNavigation, openWorkspaceLinkInTab, workspaceUsesFullWidth, workspaceUsesWideLayout, readWorkspaceSnapshot, loadWorkspaceFrame, cycleWorkspaceTab, normalizeWorkspaceFrame } = await import('data:text/javascript;base64,' + Buffer.from(source).toString('base64'));
    const base = 'https://pos.example/dashboard/pos';
    const pageContent = { livewireId: 'same-component', value: 'unsaved invoice' };
    let frameMarked = false, frameClass = false, replacements = 0;
    const shell = {
        querySelector() { return {childNodes: [pageContent]}; },
        replaceWith(...children) { assert.equal(children[0], pageContent); replacements++; },
    };
    const frameDocument = {
        documentElement: {setAttribute(name, value) { assert.equal(name, 'data-workspace-frame'); frameMarked = value === 'true'; }},
        body: {classList: {add(name) { assert.equal(name, 'workspace-frame-body'); frameClass = true; }}},
        querySelectorAll() { return replacements ? [] : [shell]; },
    };
    const embeddedView = {self: {}, top: {}, document: frameDocument};
    assert.equal(normalizeWorkspaceFrame(embeddedView), true);
    assert.equal(frameMarked, true);
    assert.equal(frameClass, true);
    assert.equal(replacements, 1, 'Nested tab shell was not removed');
    assert.equal(pageContent.value, 'unsaved invoice', 'Existing component state was replaced');
    normalizeWorkspaceFrame(embeddedView);
    assert.equal(replacements, 1, 'Repeated initialization changed the component again');
    const topView = {self: {}, document: {querySelectorAll() {throw new Error('Top level navigation was touched');}}};
    topView.top = topView.self;
    assert.equal(normalizeWorkspaceFrame(topView), false);

    assert.equal(workspaceUsesFullWidth(base), true);
    assert.equal(workspaceUsesFullWidth(base + '/?_workspace=frame'), true);
    assert.equal(workspaceUsesFullWidth('https://pos.example/dashboard/product'), false);
    assert.equal(workspaceUsesFullWidth(undefined), false);
    assert.equal(workspaceUsesWideLayout('https://pos.example/dashboard/reports?report=statement'), true);
    assert.equal(workspaceUsesWideLayout('https://pos.example/dashboard/reports/'), true);
    assert.equal(workspaceUsesWideLayout(base), false);
    assert.equal(workspaceUsesWideLayout('https://pos.example/dashboard/reports/print'), false);
    assert.equal(workspaceUrl('/dashboard/product?_workspace=frame&search=44', base), 'https://pos.example/dashboard/product?search=44');
    assert.equal(workspaceUrl('https://evil.example/dashboard', base), null);
    assert.equal(workspaceUrl('javascript:alert(1)', base), null);
    assert.equal(workspaceUrl('/logout', base), null);
    let replacement;
    const historyState = { preserve: true };
    cleanWorkspaceAddress({ location: { href: base + '?_workspace=frame&search=44#cart' }, history: { state: historyState,
        replaceState(state, title, url) { assert.equal(state, historyState); replacement = url; } } });
    assert.equal(replacement, base + '?search=44#cart');
    const oldSnapshot = readWorkspaceSnapshot(JSON.stringify({ tabs: [{url: base, title: 'POS'},
        {url: '/dashboard/product?_workspace=frame', title: 'Products'}], activeUrl: '/dashboard/product?_workspace=frame' }), base);
    assert.equal(oldSnapshot.activeUrl, 'https://pos.example/dashboard/product');
    const tabs = new WorkspaceTabState(base, 'نقطة البيع');
    assert.equal(tabs.open(base + '/?invoice=another', 'نقطة البيع - فاتورة أخرى').id, 'initial', 'A section with a different query must reuse its existing tab');
    assert.equal(tabs.tabs.length, 1, 'The same section must not open twice');
    const duplicateTabs = new WorkspaceTabState(base, 'نقطة البيع');
    assert.notEqual(duplicateTabs.open(base + '/?invoice=another', 'نقطة البيع - فاتورة أخرى', true).id, 'initial');
    assert.equal(duplicateTabs.tabs.length, 2, 'Explicit new tabs may open the same section independently');
    const products = tabs.open('https://pos.example/dashboard/product', 'الأصناف');
    const customer = tabs.open('https://pos.example/dashboard/customer', 'الزبائن');
    const focused = [];
    const cycle = (extra = {}) => {
        const event = {key: 'Tab', ctrlKey: true, prevented: false, stopped: false,
            preventDefault() {this.prevented = true;}, stopImmediatePropagation() {this.stopped = true;}, ...extra};
        const handled = cycleWorkspaceTab(event, tabs, id => focused.push(id));
        return {handled, event};
    };
    assert.equal(cycle().handled, true);
    assert.equal(tabs.active, 'initial', 'Ctrl+Tab must wrap from last to first');
    assert.equal(cycle().event.prevented, true);
    assert.equal(tabs.active, products.id);
    assert.equal(cycle({shiftKey: true}).event.stopped, true);
    assert.equal(tabs.active, 'initial');
    cycle({shiftKey: true});
    assert.equal(tabs.active, customer.id, 'Ctrl+Shift+Tab must wrap backwards');
    assert.equal(cycle({ctrlKey: false}).handled, false, 'Plain Tab must retain form navigation');
    assert.equal(cycle({altKey: true}).handled, false);
    assert.equal(cycle({isComposing: true}).handled, false);
    assert.equal(tabs.tabs.length, 3, 'Cycling must preserve loaded tabs and their data');
    assert.equal(focused.length, 4);
    assert.equal(cycle({key: 'PageDown', ctrlKey: false, altKey: true, target: {tagName: 'INPUT'}}).handled, true);
    assert.equal(tabs.active, 'initial', 'Alt+PageDown must switch directly from a form field');
    assert.equal(cycle({key: 'PageUp', ctrlKey: false, altKey: true, target: {tagName: 'TEXTAREA'}}).handled, true);
    assert.equal(tabs.active, customer.id, 'Alt+PageUp must wrap backwards from a form field');
    assert.equal(cycle({key: 'PageDown', ctrlKey: false}).handled, false, 'Plain PageDown must retain scrolling');
    assert.equal(cycle({key: 'PageUp', ctrlKey: true}).handled, false, 'Browser shortcuts must be preserved');
    assert.equal(cycle({key: ' ', code: 'Space', target: {tagName: 'INPUT'}}).handled, true);
    assert.equal(tabs.active, 'initial', 'Ctrl+Space must wrap to the next tab while editing');
    assert.equal(cycle({key: ' ', code: 'Space', shiftKey: true, target: {tagName: 'TEXTAREA'}}).handled, true);
    assert.equal(tabs.active, customer.id, 'Ctrl+Shift+Space must wrap to the previous tab');
    assert.equal(cycle({key: ' ', code: 'Space', ctrlKey: false}).handled, false, 'Typing spaces must not switch tabs');
    tabs.select('initial');
    assert.equal(tabs.tabs.length, 3);
    assert.equal(tabs.open(products.url, 'الأصناف'), products, 'Switching recreated the page');
    assert.equal(tabs.tabs.length, 3);
    tabs.close(customer.id);
    assert.equal(tabs.active, products.id, 'Closing an inactive tab changed selection');
    tabs.close(products.id);
    assert.equal(tabs.active, 'initial');
    tabs.select('missing');
    assert.equal(tabs.active, 'initial');
    tabs.close('initial');
    assert.equal(tabs.active, null);
    assert.equal(tabs.tabs.length, 0);
    assert.notEqual(tabs.open(base, 'نقطة البيع').id, 'initial');
    const makePanel = id => ({
        id: 'workspace-panel-' + id, hidden: false, inert: false,
        setAttribute(name, value) { this[name] = value; },
        style: {display: '', setProperty(name, value, priority) { this[name] = value; this.priority = priority; }, removeProperty(name) { delete this[name]; }},
    });
    const panels = {children: [makePanel('initial'), makePanel('page-1'), makePanel('page-2')]};
    for (const active of ['page-1', 'page-2', 'initial']) {
        syncWorkspacePanels(panels, active);
        assert.equal(panels.children.filter(view => !view.hidden).length, 1);
        for (const view of panels.children) {
            assert.equal(view.inert, view.id !== 'workspace-panel-' + active);
            if (view.hidden) assert.equal(view.style.display, 'none');
        }
    }
    let currentRoot = {};
    let mounts = 0, disposals = 0;
    const lifecycle = workspaceLifecycle(() => currentRoot, () => { mounts++; return () => disposals++; });
    lifecycle.init();
    lifecycle.init();
    assert.equal(mounts, 1, 'Repeated page-ready events recreated existing tabs');
    assert.equal(disposals, 0, 'Existing tabs were discarded');
    currentRoot = {};
    lifecycle.init();
    assert.equal(mounts, 2);
    assert.equal(disposals, 1);
    lifecycle.dispose();
    assert.equal(disposals, 2);
    const opened = [];
    let livewireNavigations = 0;
    const link = {
        target: '', textContent: 'الأصناف',
        hasAttribute(name) { return name === 'wire:navigate'; },
        getAttribute() { return '/dashboard/product'; },
        closest() { return null; },
    };
    function activate(type, extra = {}) {
        const event = {type, button: 0, target: {closest: () => link}, defaultPrevented: false, stopped: false,
            preventDefault() {this.defaultPrevented = true;}, stopImmediatePropagation() {this.stopped = true;}, ...extra};
        interceptWorkspaceNavigation(event, base, url => opened.push(url));
        if (type === 'mousedown' && !event.stopped) livewireNavigations++;
        return event;
    }
    activate('mousedown');
    assert.equal(livewireNavigations, 0, 'Livewire started navigation before the tab opened');
    assert.equal(opened.length, 0, 'Mouse press opened a tab before click');
    activate('click');
    assert.equal(opened.length, 1);
    activate('keydown', {key: 'Enter'});
    assert.equal(opened.length, 2);
    assert.equal(activate('mousedown', {ctrlKey: true}).stopped, false, 'Modified clicks should retain browser behavior');
    let newWorkspacePage;
    const contextMenu = (button = 2, extra = {}) => {
        const event = {target: {closest: () => link}, button, defaultPrevented: false, stopped: false,
            preventDefault() {this.defaultPrevented = true;}, stopImmediatePropagation() {this.stopped = true;}, ...extra};
        const handled = openWorkspaceLinkInTab(event, base, (url, title, forceNew) => { newWorkspacePage = {url, title, forceNew}; });
        return {event, handled};
    };
    const rightClick = contextMenu();
    assert.equal(rightClick.handled, true);
    assert.equal(rightClick.event.defaultPrevented, true);
    assert.equal(rightClick.event.stopped, true);
    assert.deepEqual(newWorkspacePage, {url: 'https://pos.example/dashboard/product', title: 'الأصناف', forceNew: true});
    assert.equal(contextMenu(0).handled, false, 'Left clicks should stay in the current workspace');
    const saved = readWorkspaceSnapshot(JSON.stringify({tabs: [
        {url: base, title: 'نقطة البيع'}, {url: '/dashboard/pos?invoice=another', title: 'نقطة البيع الثانية'},
        {url: '/dashboard/product', title: 'الأصناف'},
        {url: 'https://evil.example/dashboard', title: 'External'}, {url: '/logout', title: 'Logout'},
        {url: '/dashboard/product', title: 'Duplicate'}], activeUrl: '/dashboard/pos?invoice=another'}), base);
    assert.equal(saved.tabs.length, 4, 'Saved tabs must restore separate instances of the same section');
    assert.equal(saved.activeUrl, 'https://pos.example/dashboard/pos?invoice=another');
    assert.equal(saved.activeIndex, 1);
    assert.equal(readWorkspaceSnapshot('corrupt', base), null);
    const restored = new WorkspaceTabState(base, 'نقطة البيع');
    restored.close('initial');
    saved.tabs.forEach(tab => restored.open(tab.url, tab.title, true));
    restored.select(restored.tabs[saved.activeIndex].id);
    assert.equal(restored.tabs.length, 4);
    assert.equal(restored.tabs.find(tab => tab.id === restored.active).url, saved.activeUrl);
    let requests = 0;
    let requestedUrl;
    const deferred = {dataset: {src: 'https://pos.example/dashboard/product?_workspace=frame'}, setAttribute() {}, set src(value) { requestedUrl = value; requests++; }};
    const background = {dataset: {src: 'https://pos.example/dashboard/customer?_workspace=frame'}};
    assert.equal(requests, 0);
    assert.equal(loadWorkspaceFrame(deferred), true);
    assert.equal(requests, 1);
    assert.equal(requestedUrl, 'https://pos.example/dashboard/product');
    assert.equal(loadWorkspaceFrame(deferred), false);
    assert.equal(requests, 1, 'Switching back loaded the same page again');
    assert.equal(background.dataset.started, undefined, 'Background tab loaded prematurely');
    console.log('WORKSPACE_OK');
    JAVASCRIPT;
    $scriptFile = sys_get_temp_dir().'/wasla-workspace-'.bin2hex(random_bytes(8)).'.mjs';
    file_put_contents($scriptFile, $script);
    $process = new Process(['node', $scriptFile], dirname(__DIR__, 2));
    try {
        $process->run();
    } finally {
        unlink($scriptFile);
    }
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('WORKSPACE_OK');
});

test('keys pressed on the workspace shell reach the active page frame', function (): void {
    $script = <<<'JAVASCRIPT'
    import fs from 'node:fs';
    import assert from 'node:assert/strict';
    const source = fs.readFileSync('resources/js/workspace-tabs.js', 'utf8');
    const { forwardWorkspaceKey } = await import('data:text/javascript;base64,' + Buffer.from(source).toString('base64'));

    class FakeKeyboardEvent { constructor(type, init) { Object.assign(this, init, {type}); } }
    const received = [];
    const childBody = {dispatchEvent: event => received.push(event)};
    const child = {readyState: 'complete', body: childBody, documentElement: {}, activeElement: childBody};
    const frame = {tagName: 'IFRAME', contentWindow: {KeyboardEvent: FakeKeyboardEvent}, contentDocument: child};
    const shellBody = {closest: () => null};
    const tabButton = {closest: () => null};
    const shellInput = {closest: selector => selector.includes('input') ? {} : null};
    const shell = {body: shellBody, documentElement: {}, activeElement: shellBody};
    const press = (key, target, extra = {}) => {
        const event = {key, code: key, target, prevented: false, stopped: false,
            preventDefault() { this.prevented = true; }, stopImmediatePropagation() { this.stopped = true; }, ...extra};
        return [forwardWorkspaceKey(event, frame, shell), event];
    };

    // A scanner typing while nothing in the shell is focused goes to the page.
    for (const key of ['6', '2', '9', 'Enter']) {
        const [forwarded, event] = press(key, shellBody);
        assert.equal(forwarded, true);
        assert.ok(event.prevented && event.stopped);
    }
    assert.deepEqual(received.map(event => event.key), ['6', '2', '9', 'Enter']);
    assert.equal(received[0].type, 'keydown');
    assert.equal(received[0].bubbles, true);

    // F-keys reach the page even from a focused tab button; other keys stay with the tab bar.
    shell.activeElement = tabButton;
    assert.equal(press('F3', tabButton)[0], true);
    assert.equal(press('ArrowLeft', tabButton)[0], false);
    assert.equal(received.at(-1).key, 'F3');

    // Typing in a shell field is never stolen, and initial or non-frame views are ignored.
    shell.activeElement = shellInput;
    assert.equal(press('a', shellInput)[0], false);
    assert.equal(press('F3', shellInput)[0], false);
    shell.activeElement = shellBody;
    assert.equal(forwardWorkspaceKey({key: 'a', target: shellBody}, {tagName: 'DIV'}, shell), false);
    assert.equal(forwardWorkspaceKey({key: 'a', target: shellBody}, undefined, shell), false);
    child.readyState = 'loading';
    assert.equal(press('a', shellBody)[0], false);
    console.log('WORKSPACE_KEY_FORWARD_OK');
    JAVASCRIPT;

    $process = new Process(['node', '--input-type=module', '-e', $script], dirname(__DIR__, 2));
    $process->mustRun();

    expect($process->getOutput())->toContain('WORKSPACE_KEY_FORWARD_OK');
});

test('Ctrl+K opens the top bar page search when the bar is shown', function (): void {
    $script = <<<'JAVASCRIPT'
    import fs from 'node:fs';
    import assert from 'node:assert/strict';
    const source = fs.readFileSync('resources/js/workspace-tabs.js', 'utf8');
    const { openTopnavSearch } = await import('data:text/javascript;base64,' + Buffer.from(source).toString('base64'));

    const opened = [];
    const topnav = {shown: true, getClientRects() { return this.shown ? [{}] : []; }, dispatchEvent: event => opened.push(event.type)};
    const shell = {querySelector: selector => selector === '[data-tenant-topnav]' ? topnav : null, defaultView: {CustomEvent}};
    const press = extra => {
        const event = {prevented: false, stopped: false, preventDefault() { this.prevented = true; }, stopImmediatePropagation() { this.stopped = true; }, ...extra};
        return [openTopnavSearch(event, shell), event];
    };

    // Ctrl+K, ⌘K and the K key on an Arabic layout («ن») all open it and keep the browser's own shortcut away.
    for (const keys of [{ctrlKey: true, key: 'k', code: 'KeyK'}, {metaKey: true, key: 'K', code: 'KeyK'}, {ctrlKey: true, key: 'ن', code: 'KeyK'}]) {
        const [handled, event] = press(keys);
        assert.equal(handled, true);
        assert.ok(event.prevented && event.stopped);
    }
    assert.deepEqual(opened, ['tenant-topnav-search', 'tenant-topnav-search', 'tenant-topnav-search']);

    // Other keys, extra modifiers and typing an Arabic «ن» stay with the page.
    assert.equal(press({key: 'k', code: 'KeyK'})[0], false);
    assert.equal(press({ctrlKey: true, shiftKey: true, key: 'K', code: 'KeyK'})[0], false);
    assert.equal(press({ctrlKey: true, key: 'j', code: 'KeyJ'})[0], false);
    assert.equal(press({ctrlKey: true, key: 'k', code: 'KeyK', isComposing: true})[0], false);

    // Smaller screens hide the bar, so the browser keeps Ctrl+K there.
    topnav.shown = false;
    const [handled, event] = press({ctrlKey: true, key: 'k', code: 'KeyK'});
    assert.equal(handled, false);
    assert.equal(event.prevented, false);
    assert.equal(opened.length, 3);

    // Both the shell and every page tab listen for it.
    assert.ok(source.includes("if (openTopnavSearch(event, document)) return;"));
    assert.ok(source.includes("if (event.type === 'keydown' && openTopnavSearch(event, document)) return;"));
    console.log('TOPNAV_SEARCH_SHORTCUT_OK');
    JAVASCRIPT;

    $process = new Process(['node', '--input-type=module', '-e', $script], dirname(__DIR__, 2));
    $process->mustRun();

    expect($process->getOutput())->toContain('TOPNAV_SEARCH_SHORTCUT_OK');
});

test('a document opened from a statement always gets a new tab and leaves open tabs as they are', function (): void {
    $script = <<<'JAVASCRIPT'
    import fs from 'node:fs';
    import assert from 'node:assert/strict';
    const source = fs.readFileSync('resources/js/workspace-tabs.js', 'utf8');
    const { WorkspaceTabState, needsOwnDocumentTab, isRepeatedOpenRequest } = await import('data:text/javascript;base64,' + Buffer.from(source).toString('base64'));
    const base = 'https://pos.example/dashboard';
    const state = new WorkspaceTabState(base, 'Home');
    const openInvoices = state.open(base + '/sale-invoices', 'Sales');

    const first = base + '/sale-invoices?invoice=7';
    assert.equal(needsOwnDocumentTab(state, first, base), true);
    const firstTab = state.open(first, 'Invoice 7', needsOwnDocumentTab(state, first, base));
    assert.notEqual(firstTab.id, openInvoices.id, 'The clicked invoice must not reuse the tab of another invoice');

    // Clicking the same document again opens yet another tab and leaves the earlier ones untouched.
    assert.equal(needsOwnDocumentTab(state, first, base), true);
    const again = state.open(first, 'Invoice 7', needsOwnDocumentTab(state, first, base));
    assert.notEqual(again.id, firstTab.id);
    assert.equal(state.tabs.length, 4);

    // The same request arriving twice from one click is ignored; a later deliberate click is not.
    const recent = new Map();
    assert.equal(isRepeatedOpenRequest(recent, first, 1000), false);
    assert.equal(isRepeatedOpenRequest(recent, first, 1200), true);
    assert.equal(isRepeatedOpenRequest(recent, base + '/receipts?voucher=3', 1250), false);
    assert.equal(isRepeatedOpenRequest(recent, first, 2600), false);

    // A plain section link still reuses the section tab.
    assert.equal(needsOwnDocumentTab(state, base + '/sale-invoices', base), false);
    assert.equal(state.open(base + '/sale-invoices', 'Sales').id, openInvoices.id);
    JAVASCRIPT;

    $process = new Process(['node', '--input-type=module', '-e', $script], dirname(__DIR__, 2));
    $process->run();

    expect($process->getErrorOutput())->toBe('');
    expect($process->isSuccessful())->toBeTrue();
});

test('top bar cards open tabs under their own title and mark the open page and its group', function (): void {
    $script = <<<'JAVASCRIPT'
    import fs from 'node:fs';
    import assert from 'node:assert/strict';
    const source = fs.readFileSync('resources/js/workspace-tabs.js', 'utf8');
    const { workspaceLinkTitle, interceptWorkspaceNavigation, syncWorkspaceNavigation } = await import('data:text/javascript;base64,' + Buffer.from(source).toString('base64'));
    const base = 'https://pos.example/dashboard';
    const closed = [];
    const topnav = {dispatchEvent: event => closed.push(event.type)};
    function element(attributes, text = '', closestMap = {}) {
        const attrs = new Map(Object.entries(attributes));
        return {
            textContent: text,
            dataset: attrs.has('data-workspace-title') ? {workspaceTitle: attrs.get('data-workspace-title')} : {},
            getAttribute: key => attrs.get(key), hasAttribute: key => attrs.has(key),
            setAttribute: (key, value) => attrs.set(key, value), removeAttribute: key => attrs.delete(key),
            toggleAttribute: (key, enabled) => enabled ? attrs.set(key, '') : attrs.delete(key),
            closest: selector => selector === 'a[href]' ? closestMap.self : (closestMap[selector] ?? null),
        };
    }

    // A card holds a title and a description; only the title names the tab.
    const card = element({href: base + '/sale-invoices', 'wire:navigate': '', 'data-workspace-title': 'فواتير المبيعات'}, 'فواتير المبيعات فواتير الزبائن', {'[data-tenant-topnav]': topnav});
    card.closest = selector => selector === 'a[href]' ? card : (selector === '[data-tenant-topnav]' ? topnav : null);
    assert.equal(workspaceLinkTitle(card), 'فواتير المبيعات');
    assert.equal(workspaceLinkTitle(element({}, '  الفروع  ')), 'الفروع');

    const opened = [];
    const event = {type: 'click', button: 0, target: card, defaultPrevented: false, preventDefault() {}, stopImmediatePropagation() {}};
    assert.equal(interceptWorkspaceNavigation(event, base, (url, title) => opened.push([url, title])), true);
    assert.deepEqual(opened, [[base + '/sale-invoices', 'فواتير المبيعات']]);
    assert.deepEqual(closed, ['tenant-topnav-close'], 'Opening a page closes the top bar menu');

    // The open page and its group are marked in the top bar.
    const sales = element({href: base + '/sale-invoices'});
    const purchases = element({href: base + '/purchase-invoices'});
    const button = element({});
    const invoices = {querySelector: selector => selector === '[data-tenant-topnav-button]' ? button : ([sales, purchases].find(link => link.hasAttribute('data-current')) ?? null)};
    const page = {querySelectorAll: selector => selector.includes('[data-tenant-topnav-group]') ? [invoices] : (selector.includes('data-tenant-topnav') ? [sales, purchases] : [])};
    syncWorkspaceNavigation(page, base + '/sale-invoices?invoice=4');
    assert.equal(sales.hasAttribute('data-current'), true);
    assert.equal(sales.getAttribute('aria-current'), 'page');
    assert.equal(purchases.hasAttribute('data-current'), false);
    assert.equal(button.hasAttribute('data-current'), true);
    syncWorkspaceNavigation(page, base + '/reports');
    assert.equal(sales.hasAttribute('data-current'), false);
    assert.equal(button.hasAttribute('data-current'), false);
    JAVASCRIPT;

    $process = new Process(['node', '--input-type=module', '-e', $script], dirname(__DIR__, 2));
    $process->run();

    expect($process->getErrorOutput())->toBe('');
    expect($process->isSuccessful())->toBeTrue();
});
