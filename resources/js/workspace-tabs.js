export function workspaceUrl(value, base) {
    const url = new URL(value, base);
    const origin = new URL(base).origin;
    if (url.origin !== origin || !['http:', 'https:'].includes(url.protocol)
        || !/^\/(dashboard|admin|settings)(\/|$)/.test(url.pathname)) return null;
    url.searchParams.delete('_workspace');
    url.hash = '';
    return url.href;
}

export function workspaceSectionKey(value, base) {
    const normalized = workspaceUrl(value, base);
    if (!normalized) return null;
    const url = new URL(normalized);
    let pathname = url.pathname.replace(/\/+$/, '') || '/';
    if (/^\/dashboard\/pos(?:\/.*)?$/i.test(pathname)) pathname = '/dashboard/pos';
    return `${url.origin}${pathname}`;
}

export function cleanWorkspaceAddress(view) {
    const url = new URL(view.location.href);
    if (!url.searchParams.has('_workspace')) return;
    url.searchParams.delete('_workspace');
    view.history.replaceState(view.history.state, '', url.href);
}

export function normalizeWorkspaceFrame(view) {
    if (view.self === view.top) return false;
    const page = view.document;
    page.documentElement.setAttribute('data-workspace-frame', 'true');
    if (!page.body) return true;
    page.body.classList.add('workspace-frame-body');
    // Some proxies and embedded browsers omit Sec-Fetch-Dest. Keep the same
    // Livewire content nodes, but remove the shell rendered around them.
    for (const shell of page.querySelectorAll('[data-workspace-tabs]')) {
        const initial = shell.querySelector('[data-workspace-initial]');
        if (initial) shell.replaceWith(...initial.childNodes);
    }
    return true;
}

/** A tab is named after its link; a menu card names itself, so its description stays out of the tab. */
export function workspaceLinkTitle(link) {
    return (link.dataset?.workspaceTitle || link.textContent).trim();
}

export function interceptWorkspaceNavigation(event, base, openPage) {
    const link = event.target.closest?.('a[href]');
    const plainActivation = event.type === 'keydown' ? event.key === 'Enter' : event.button === 0;
    if (!link || event.defaultPrevented || !plainActivation || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey
        || link.target === '_blank' || link.hasAttribute('download') || link.hasAttribute('wire:click')
        || !link.hasAttribute('wire:navigate')) return false;
    const raw = link.getAttribute('href');
    if (!raw || raw.startsWith('#')) return false;
    const url = workspaceUrl(raw, base);
    if (!url) return false;
    event.preventDefault();
    event.stopImmediatePropagation();
    if (event.type === 'mousedown') return true;
    openPage(url, workspaceLinkTitle(link));
    link.closest('[data-flux-sidebar][data-flux-sidebar-on-mobile]')?.querySelector('[data-flux-sidebar-collapse] button')?.click();
    link.closest('[data-tenant-topnav]')?.dispatchEvent(new CustomEvent('tenant-topnav-close'));
    return true;
}

export function openWorkspaceLinkInTab(event, base, openPage) {
    const link = event.target.closest?.('a[href]');
    if (!link || event.defaultPrevented || event.button !== 2 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey
        || link.target === '_blank' || link.hasAttribute('download') || link.hasAttribute('wire:click')
        || !link.hasAttribute('wire:navigate')) return false;
    const raw = link.getAttribute('href');
    if (!raw || raw.startsWith('#')) return false;
    const url = workspaceUrl(raw, base);
    if (!url) return false;
    event.preventDefault();
    event.stopImmediatePropagation();
    openPage(url, workspaceLinkTitle(link), true);
    link.closest('[data-tenant-topnav]')?.dispatchEvent(new CustomEvent('tenant-topnav-close'));
    return true;
}

export function workspaceUsesFullWidth(url) {
    return Boolean(url && /\/dashboard\/pos\/?$/.test(new URL(url).pathname));
}

/** Pages that hide the side menu on computer screens for more room; phones keep their own header. */
export function workspaceUsesWideLayout(url) {
    return Boolean(url && /\/dashboard\/reports\/?$/.test(new URL(url).pathname));
}

export function syncWorkspaceNavigation(page, activeUrl) {
    if (!activeUrl) return;
    const active = new URL(activeUrl);
    const path = active.pathname.replace(/\/$/, '');
    for (const link of page.querySelectorAll('[data-flux-sidebar] a[data-flux-sidebar-item][href]')) {
        const target = new URL(link.getAttribute('href'), active);
        const selected = target.origin === active.origin && target.pathname.replace(/\/$/, '') === path;
        const wasSelected = link.hasAttribute('data-current');
        link.toggleAttribute('data-current', selected);
        if (selected) {
            link.setAttribute('aria-current', 'page');
            const group = link.closest('details');
            if (group && !wasSelected) group.open = true;
        } else {
            link.removeAttribute('aria-current');
        }
    }
    // The top bar marks the open page and its group.
    for (const link of page.querySelectorAll('[data-tenant-topnav] a[data-topnav-item][href]')) {
        const target = new URL(link.getAttribute('href'), active);
        const selected = target.origin === active.origin && target.pathname.replace(/\/$/, '') === path;
        link.toggleAttribute('data-current', selected);
        if (selected) link.setAttribute('aria-current', 'page'); else link.removeAttribute('aria-current');
    }
    for (const group of page.querySelectorAll('[data-tenant-topnav] [data-tenant-topnav-group]')) {
        group.querySelector('[data-tenant-topnav-button]')?.toggleAttribute('data-current', Boolean(group.querySelector('a[data-topnav-item][data-current]')));
    }
}

/** Saved frame names let a page (for example the POS) recognise its own tab after a reload. */
const WORKSPACE_FRAME_NAME = /^(ws|pos)-[A-Za-z0-9]{6,32}$/;

export function newWorkspaceFrameName() {
    const value = typeof crypto !== 'undefined' && crypto.randomUUID
        ? crypto.randomUUID()
        : Math.random().toString(36).slice(2) + Date.now().toString(36);

    return 'ws-' + value.replaceAll('-', '').slice(0, 20);
}

export function readWorkspaceSnapshot(raw, base) {
    try {
        const data = JSON.parse(raw);
        if (!Array.isArray(data?.tabs)) return null;
        const tabs = [];
        for (const item of data.tabs.slice(0, 50)) {
            if (typeof item?.url !== 'string' || typeof item.title !== 'string') continue;
            let url;
            try { url = workspaceUrl(item.url, base); } catch { continue; }
            if (!url) continue;
            const tab = {url, title: item.title.slice(0, 160)};
            if (typeof item.frameName === 'string' && WORKSPACE_FRAME_NAME.test(item.frameName)) tab.frameName = item.frameName;
            tabs.push(tab);
        }
        let activeUrl = null;
        try { if (typeof data.activeUrl === 'string') activeUrl = workspaceUrl(data.activeUrl, base); } catch {}
        const requestedActiveIndex = Number.isInteger(data.activeTabIndex) ? data.activeTabIndex : -1;
        const matchingActiveIndex = tabs.findIndex(tab => tab.url === activeUrl);
        const activeIndex = requestedActiveIndex >= 0 && requestedActiveIndex < tabs.length
            ? requestedActiveIndex
            : Math.max(0, matchingActiveIndex);
        return tabs.length ? {tabs, activeUrl: tabs[activeIndex].url, activeIndex} : null;
    } catch { return null; }
}

/**
 * A page asked to open one document (an invoice or voucher from a statement): it always gets a new tab,
 * so no open tab is closed, reloaded or changed, even one showing the same document.
 */
export function needsOwnDocumentTab(state, raw, base) {
    const url = workspaceUrl(raw, base);

    return Boolean(url && new URL(url).search !== '');
}

/**
 * True when the same page was requested less than a second ago, i.e. a duplicate of one click.
 */
export function isRepeatedOpenRequest(recent, url, now, windowMs = 1000) {
    for (const [requestedUrl, at] of recent) {
        if (now - at > windowMs) recent.delete(requestedUrl);
    }
    if (recent.has(url)) return true;
    recent.set(url, now);

    return false;
}

export class WorkspaceTabState {
    constructor(url, title) {
        this.tabs = [{ id: 'initial', url, title }];
        this.active = 'initial';
        this.sequence = 0;
    }
    open(url, title, forceNew = false) {
        const requestedSection = workspaceSectionKey(url, url);
        let tab = forceNew ? null : (this.tabs.find(existing => existing.url === url)
            ?? this.tabs.find(existing => workspaceSectionKey(existing.url, url) === requestedSection));
        if (!tab) {
            tab = { id: `page-${++this.sequence}`, url, title };
            this.tabs.push(tab);
        }
        this.active = tab.id;
        return tab;
    }
    select(id) {
        if (this.tabs.some(tab => tab.id === id)) this.active = id;
    }
    close(id) {
        const index = this.tabs.findIndex(tab => tab.id === id);
        if (index < 0) return;
        this.tabs.splice(index, 1);
        if (this.active === id) this.active = this.tabs[Math.max(0, index - 1)]?.id ?? null;
    }
}

export function cycleWorkspaceTab(event, state, onSelect) {
    const ctrlTab = event.key === 'Tab' && event.ctrlKey && !event.altKey && !event.metaKey;
    const ctrlSpace = (event.code === 'Space' || event.key === ' ' || event.key === 'Spacebar') && event.ctrlKey && !event.altKey && !event.metaKey;
    const altPage = ['PageDown', 'PageUp'].includes(event.key) && event.altKey && !event.ctrlKey && !event.shiftKey && !event.metaKey;
    if ((!ctrlTab && !ctrlSpace && !altPage) || event.isComposing || state.tabs.length < 2) return false;
    event.preventDefault();
    event.stopImmediatePropagation();
    const current = Math.max(0, state.tabs.findIndex(tab => tab.id === state.active));
    const backwards = altPage ? event.key === 'PageUp' : event.shiftKey;
    const next = (current + (backwards ? -1 : 1) + state.tabs.length) % state.tabs.length;
    state.select(state.tabs[next].id);
    onSelect(state.active);
    return true;
}

/**
 * Ctrl+K (⌘K on a Mac) opens the top bar's page search, also while focus is inside a page tab.
 * The physical K key counts too, so it works with an Arabic keyboard layout. Phones and smaller
 * screens have no top bar, so the browser keeps the shortcut there. Returns true when it opened.
 */
export function openTopnavSearch(event, shellDocument) {
    const shortcut = (event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey
        && (event.code === 'KeyK' || event.key?.toLowerCase() === 'k');
    if (!shortcut || event.isComposing) return false;
    const topnav = shellDocument.querySelector('[data-tenant-topnav]');
    if (!topnav || !topnav.getClientRects().length) return false;
    event.preventDefault();
    event.stopImmediatePropagation();
    const CustomEventType = shellDocument.defaultView?.CustomEvent ?? CustomEvent;
    topnav.dispatchEvent(new CustomEventType('tenant-topnav-search'));

    return true;
}

/**
 * Ctrl+P (⌘P on a Mac) prints the open page tab. The browser would print the shell around it, which cuts the
 * page to the size of its frame. The first tab is part of the shell itself, so the browser prints that one;
 * the desktop app has no print shortcut of its own, so it is printed here. "wholePage" asks the desktop app
 * for sheet margins, which receipts and labels must not have; browsers ignore it.
 * The physical P key counts too, so it works with an Arabic keyboard layout. Returns true when it printed.
 */
export function printWorkspacePage(event, frame, shell = globalThis) {
    const shortcut = (event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey
        && (event.code === 'KeyP' || event.key?.toLowerCase() === 'p');
    if (!shortcut || event.isComposing || !frame) return false;
    let page = shell;
    if (frame.tagName !== 'IFRAME') {
        if (!shell.waslaDesktop) return false;
    } else {
        try {
            if (!frame.contentDocument || frame.contentDocument.readyState === 'loading') return false;
            page = frame.contentWindow;
        } catch { return false; }
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    if (!event.repeat) page.print({ wholePage: true });

    return true;
}

/** The browser's own print menu prints the shell: give the open page's frame the height its content needs on A4. */
export function fitWorkspaceFrameToPaper(frame) {
    if (frame?.tagName !== 'IFRAME') return;
    const { width, height } = frame.style;
    try {
        frame.style.width = '700px';
        frame.style.height = '0px';
        const content = frame.contentDocument.documentElement.scrollHeight;
        frame.style.setProperty('--workspace-print-height', `${content}px`);
    } catch { /* The page is still loading: the stylesheet gives the frame one sheet. */ }
    frame.style.width = width;
    frame.style.height = height;
}

/**
 * Sends a key pressed in the workspace shell to the active page frame.
 *
 * When focus sits on the shell itself (nothing focused, or a tab button for F-keys),
 * barcode scanners and page shortcuts would otherwise never reach the page, e.g. the
 * POS "scan anywhere" capture and its F-key actions. Typing in the shell's own fields
 * and tab-bar navigation keys are left alone. Returns true when the key was forwarded.
 */
export function forwardWorkspaceKey(event, frame, shellDocument) {
    if (!frame || frame.tagName !== 'IFRAME' || event.isComposing) return false;
    let child;
    let childWindow;
    try {
        childWindow = frame.contentWindow;
        child = frame.contentDocument;
    } catch { return false; }
    if (!child || !childWindow || child.readyState === 'loading') return false;

    const target = event.target;
    const typingInShell = Boolean(target?.closest?.('input, textarea, select, [contenteditable="true"]'));
    if (typingInShell) return false;

    const focused = shellDocument.activeElement;
    const nothingFocused = !focused || focused === shellDocument.body || focused === shellDocument.documentElement;
    const functionKey = /^F\d+$/.test(event.key);
    if (!nothingFocused && !functionKey) return false;

    const KeyboardEventType = childWindow.KeyboardEvent ?? KeyboardEvent;
    const forwarded = new KeyboardEventType('keydown', {
        key: event.key, code: event.code, location: event.location, repeat: event.repeat,
        ctrlKey: event.ctrlKey, shiftKey: event.shiftKey, altKey: event.altKey, metaKey: event.metaKey,
        bubbles: true, cancelable: true, composed: true,
    });
    const receiver = child.activeElement && child.activeElement !== child.documentElement ? child.activeElement : child.body;
    if (!receiver) return false;

    event.preventDefault();
    event.stopImmediatePropagation();
    receiver.dispatchEvent(forwarded);

    return true;
}

export function loadWorkspaceFrame(frame) {
    if (!frame?.dataset.src || frame.dataset.started) return false;
    const url = workspaceUrl(frame.dataset.src, frame.dataset.src);
    if (!url) return false;
    frame.dataset.started = 'true';
    frame.src = url;
    frame.setAttribute('aria-busy', 'true');
    return true;
}

export function syncWorkspacePanels(panels, active) {
    let visible = false;
    for (const view of panels.children) {
        if (view.hasAttribute?.('data-workspace-loading')) continue;
        const selected = !visible && view.id === `workspace-panel-${active}`;
        visible ||= selected;
        view.hidden = !selected;
        view.inert = !selected;
        view.setAttribute('aria-hidden', String(!selected));
        if (selected) view.style.removeProperty('display');
        else view.style.setProperty('display', 'none', 'important');
    }
}

export function workspaceLifecycle(findRoot, mount) {
    let root;
    let cleanup;
    return {
        init() {
            const next = findRoot();
            if (next === root || next?.__workspaceMounted) return;
            this.dispose();
            if (!next) return;
            root = next;
            root.__workspaceMounted = true;
            cleanup = mount(root);
        },
        dispose() {
            cleanup?.();
            if (root) delete root.__workspaceMounted;
            root = undefined;
            cleanup = undefined;
        },
    };
}

function mountWorkspace(root) {
    const initialUrl = workspaceUrl(window.location.href, window.location.href);
    if (!initialUrl) return;
    const state = new WorkspaceTabState(initialUrl, document.title.replace(/ - [^-]+$/, ''));
    // The first tab is this window itself: keep its name so its page (for example the POS cart) is found again after a reload.
    if (!WORKSPACE_FRAME_NAME.test(window.name || '')) window.name = newWorkspaceFrameName();
    state.tabs[0].frameName = window.name;
    const list = root.querySelector('[data-workspace-tab-list]');
    const panels = root.querySelector('[data-workspace-panels]');
    const initial = root.querySelector('[data-workspace-initial]');
    const views = new Map([['initial', initial]]);
    const bindings = new Map();
    const storageKey = root.dataset.persistenceKey;
    let restoring = true;
    let saved;
    try { saved = storageKey ? readWorkspaceSnapshot(sessionStorage.getItem(storageKey), initialUrl) : null; } catch { saved = null; }
    function persist() {
        if (restoring || !storageKey) return;
        try {
            sessionStorage.setItem(storageKey, JSON.stringify({
                tabs: state.tabs.map(({url, title, frameName}) => (frameName ? {url, title, frameName} : {url, title})),
                activeUrl: state.tabs.find(tab => tab.id === state.active)?.url,
                activeTabIndex: state.tabs.findIndex(tab => tab.id === state.active),
            }));
        } catch { /* Storage can be unavailable in private or restricted browsing. */ }
    }
    initial.id = 'workspace-panel-initial';
    initial.setAttribute('aria-labelledby', 'workspace-tab-initial');

    function focusPage(id) {
        const view = views.get(id);
        if (!view) return;
        if (view.tagName === 'IFRAME') view.contentWindow?.focus();
        else view.querySelector('[data-pos-barcode-input]')?.focus({ preventScroll: true });
    }
    function draw() {
        const active = state.tabs.find(tab => tab.id === state.active);
        const activeView = views.get(state.active);
        if (!restoring && activeView?.tagName === 'IFRAME' && loadWorkspaceFrame(activeView)) active.loading = true;
        list.replaceChildren();
        for (const tab of state.tabs) {
            const group = document.createElement('div');
            group.className = 'workspace-tab';
            group.dataset.active = String(state.active === tab.id);
            const button = document.createElement('button');
            button.type = 'button';
            button.id = `workspace-tab-${tab.id}`;
            button.setAttribute('role', 'tab');
            button.setAttribute('aria-selected', String(state.active === tab.id));
            button.setAttribute('aria-controls', `workspace-panel-${tab.id}`);
            button.tabIndex = state.active === tab.id ? 0 : -1;
            button.textContent = tab.title;
            button.title = tab.title;
            button.setAttribute('aria-busy', String(Boolean(tab.loading)));
            if (tab.loading) {
                const spinner = document.createElement('span');
                spinner.className = 'workspace-spinner';
                spinner.setAttribute('aria-hidden', 'true');
                button.prepend(spinner);
            }
            button.addEventListener('click', () => { state.select(tab.id); draw(); focusPage(tab.id); });
            button.addEventListener('keydown', event => {
                if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
                event.preventDefault();
                const index = state.tabs.findIndex(item => item.id === tab.id);
                const direction = root.dir === 'rtl' ? -1 : 1;
                let next = event.key === 'Home' ? 0 : event.key === 'End' ? state.tabs.length - 1
                    : (index + (event.key === 'ArrowRight' ? direction : -direction) + state.tabs.length) % state.tabs.length;
                state.select(state.tabs[next].id);
                draw();
                document.getElementById(`workspace-tab-${state.active}`)?.focus();
            });
            const close = document.createElement('button');
            close.type = 'button';
            close.className = 'workspace-tab-close';
            close.textContent = '×';
            close.setAttribute('aria-label', `إغلاق ${tab.title}`);
            close.addEventListener('click', () => closeTab(tab.id));
            group.append(button, close);
            list.append(group);
        }
        syncWorkspacePanels(panels, state.active);
        syncWorkspaceNavigation(document, active?.url);
        const activeUrl = state.tabs.find(tab => tab.id === state.active)?.url;
        document.body.classList.toggle('workspace-pos-active', workspaceUsesFullWidth(activeUrl));
        document.body.classList.toggle('workspace-wide-active', workspaceUsesWideLayout(activeUrl));
        const loading = root.querySelector('[data-workspace-loading]');
        if (loading) {
            loading.hidden = !active?.loading && !active?.loadError;
            loading.querySelector('[data-workspace-loading-text]').textContent = active?.loadError
                ? 'تعذر تحميل الصفحة. حاول مرة أخرى.' : 'جارٍ فتح ' + (active?.title || 'الصفحة') + '…';
            loading.querySelector('[data-workspace-retry]').hidden = !active?.loadError;
            loading.querySelector('.workspace-spinner').hidden = Boolean(active?.loadError);
        }
        persist();
        list.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
    function closeTab(id) {
        const view = views.get(id);
        let page = document;
        try { if (view?.tagName === 'IFRAME') page = view.contentDocument; } catch { page = null; }
        const scope = id === 'initial' ? initial : page;
        if (scope?.querySelector('[data-pos-cart-line]')
            && !window.confirm('هل تريد إغلاق تبويب الفاتورة؟ ستبقى مسودة السلة محفوظة لهذا الحساب.')) return;
        state.close(id);
        if (view?.tagName === 'IFRAME') {
            bindings.get(id)?.();
            bindings.delete(id);
        }
        view?.remove();
        views.delete(id);
        if (!state.tabs.length) openPage(root.dataset.homeUrl || '/dashboard', 'لوحة التحكم');
        else { draw(); focusPage(state.active); }
    }
    function openPage(raw, title, forceNew = false, frameName = null) {
        const url = workspaceUrl(raw, window.location.href);
        if (!url) return false;
        const tab = state.open(url, title || 'صفحة', forceNew);
        if (!views.has(tab.id)) {
            tab.frameName ??= frameName || newWorkspaceFrameName();
            const frame = document.createElement('iframe');
            frame.name = tab.frameName;
            frame.className = 'workspace-frame';
            frame.id = `workspace-panel-${tab.id}`;
            frame.title = tab.title;
            frame.setAttribute('role', 'tabpanel');
            frame.setAttribute('aria-labelledby', `workspace-tab-${tab.id}`);
            frame.dataset.src = url;
            frame.addEventListener('load', () => {
                if (!frame.dataset.started) return;
                try { if (frame.contentWindow.location.href === 'about:blank') return; } catch {}
                tab.loading = false;
                tab.loadError = false;
                frame.setAttribute('aria-busy', 'false');
                draw();
                // The frame could not take focus before its page loaded; give it focus now
                // unless the user has meanwhile moved to a field in the shell.
                const shellFocus = document.activeElement;
                if (state.active === tab.id && (!shellFocus || shellFocus === document.body || shellFocus === frame)) {
                    focusPage(tab.id);
                }
                bindings.get(tab.id)?.();
                try {
                    const child = frame.contentDocument;
                    const childUrl = frame.contentWindow.location;
                    if (child.body?.dataset.workspaceContext && child.body.dataset.workspaceContext !== document.body.dataset.workspaceContext) {
                        window.location.reload();
                        return;
                    }
                    if (childUrl.origin !== window.location.origin) return;
                    normalizeWorkspaceFrame(frame.contentWindow);
                    if (/^\/(login|register)(\/|$)/.test(childUrl.pathname)) {
                        window.location.assign(childUrl.href);
                        return;
                    }
                    const click = event => intercept(event, childUrl.href);
                    const contextMenu = event => openWorkspaceLinkInTab(event, childUrl.href, openPage);
                    const press = event => {
                        if (event.type === 'keydown' && openTopnavSearch(event, document)) return;
                        if (event.type === 'keydown' && printWorkspacePage(event, frame)) return;
                        if (event.type === 'keydown' && cycleWorkspaceTab(event, state, id => { draw(); focusPage(id); })) return;
                        if (event.type !== 'keydown' || event.key === 'Enter') intercept(event, childUrl.href);
                    };
                    child.addEventListener('click', click, true);
                    child.addEventListener('contextmenu', contextMenu, true);
                    child.addEventListener('mousedown', press, true);
                    child.addEventListener('keydown', press, true);
                    const contextChanged = () => window.location.reload();
                    frame.contentWindow.addEventListener('tenant-changed', contextChanged);
                    frame.contentWindow.addEventListener('branch-changed', contextChanged);
                    bindings.set(tab.id, () => {
                        child.removeEventListener('click', click, true);
                        child.removeEventListener('contextmenu', contextMenu, true);
                        child.removeEventListener('mousedown', press, true);
                        child.removeEventListener('keydown', press, true);
                        frame.contentWindow?.removeEventListener('tenant-changed', contextChanged);
                        frame.contentWindow?.removeEventListener('branch-changed', contextChanged);
                    });
                } catch { /* The frame may be navigating while its document changes. */ }
            });
            frame.addEventListener('error', () => {
                tab.loading = false;
                tab.loadError = true;
                frame.setAttribute('aria-busy', 'false');
                draw();
            });
            views.set(tab.id, frame);
            panels.append(frame);
        }
        draw();
        root.querySelector('[data-workspace-menu]')?.removeAttribute('open');
        focusPage(tab.id);
        return true;
    }
    // Livewire pages inside a workspace iframe cannot use a normal browser
    // navigation when they need to keep their parent page open. They can ask
    // the shell to open a destination through this same internal tab manager.
    const recentRequests = new Map();
    const openRequestedPage = event => {
        const {url, title} = event.detail ?? {};
        if (typeof url !== 'string') return;
        // One click can reach the shell twice; the second copy must not open a duplicate tab.
        if (isRepeatedOpenRequest(recentRequests, url, performance.now())) return;
        openPage(url, typeof title === 'string' ? title : 'صفحة', needsOwnDocumentTab(state, url, window.location.href));
    };
    function intercept(event, base = window.location.href) {
        return interceptWorkspaceNavigation(event, base, openPage);
    }
    const click = event => intercept(event);
    const contextMenu = event => openWorkspaceLinkInTab(event, window.location.href, openPage);
    const press = event => {
        if (event.type !== 'keydown' || event.key === 'Enter') intercept(event);
    };
    const key = event => {
        if (openTopnavSearch(event, document)) return;
        if (printWorkspacePage(event, views.get(state.active))) return;
        if (cycleWorkspaceTab(event, state, id => { draw(); focusPage(id); })) return;
        // Keys pressed while the shell has focus belong to the active page (barcode scans, F-keys).
        if (state.active !== 'initial' && forwardWorkspaceKey(event, views.get(state.active), document)) return;
        if (state.active !== 'initial' && /^F\d+$/.test(event.key)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    };
    const retry = () => {
        const active = state.tabs.find(tab => tab.id === state.active);
        const frame = views.get(state.active);
        if (!active || frame?.tagName !== 'IFRAME') return;
        delete frame.dataset.started;
        active.loadError = false;
        draw();
    };
    root.querySelector('[data-workspace-retry]')?.addEventListener('click', retry);
    const contextChanged = () => window.location.reload();
    document.addEventListener('click', click, true);
    document.addEventListener('contextmenu', contextMenu, true);
    document.addEventListener('mousedown', press, true);
    document.addEventListener('keydown', press, true);
    document.addEventListener('keydown', key, true);
    const beforePrint = () => fitWorkspaceFrameToPaper(views.get(state.active));
    window.addEventListener('beforeprint', beforePrint);
    window.addEventListener('tenant-changed', contextChanged);
    window.addEventListener('branch-changed', contextChanged);
    window.addEventListener('workspace:open-page', openRequestedPage);
    if (saved) {
        state.close('initial');
        views.delete('initial');
        initial.remove();
        for (const tab of saved.tabs) openPage(tab.url, tab.title, true, tab.frameName);
        const active = state.tabs[saved.activeIndex];
        if (active) state.select(active.id);
    }
    restoring = false;
    draw();
    focusPage(state.active);
    return () => {
        root.querySelector('[data-workspace-retry]')?.removeEventListener('click', retry);
        document.body.classList.remove('workspace-pos-active', 'workspace-wide-active');
        document.removeEventListener('click', click, true);
        document.removeEventListener('contextmenu', contextMenu, true);
        document.removeEventListener('mousedown', press, true);
        document.removeEventListener('keydown', press, true);
        document.removeEventListener('keydown', key, true);
        window.removeEventListener('beforeprint', beforePrint);
        window.removeEventListener('tenant-changed', contextChanged);
        window.removeEventListener('branch-changed', contextChanged);
        window.removeEventListener('workspace:open-page', openRequestedPage);
        bindings.forEach(cleanup => cleanup());
    };
}

if (typeof document !== 'undefined') {
    normalizeWorkspaceFrame(window);
    cleanWorkspaceAddress(window);
    const lifecycle = workspaceLifecycle(
        () => window.self === window.top ? document.querySelector('[data-workspace-tabs]') : null,
        mountWorkspace,
    );
    document.addEventListener('DOMContentLoaded', () => { normalizeWorkspaceFrame(window); lifecycle.init(); }, { once: true });
    document.addEventListener('livewire:navigated', () => { normalizeWorkspaceFrame(window); cleanWorkspaceAddress(window); lifecycle.init(); });
    document.addEventListener('livewire:navigating', () => lifecycle.dispose());
}
