@php
    $topnavGroups = \App\Services\TenantNavigation::groups(auth()->user());
    $topnavBranch = \App\Models\Branch::query()->where('id', session('active_branch_id') ?: auth()->user()->branch_id)->where('tenant_id', session('active_tenant_id'))->value('name');
    /** Icon tile colours by each page's own tone (see TenantNavigation), with soft tints for dark mode. */
    $topnavTiles = [
        'blue' => 'bg-blue-50 text-blue-600 dark:bg-blue-500/15 dark:text-blue-300',
        'violet' => 'bg-violet-50 text-violet-600 dark:bg-violet-500/15 dark:text-violet-300',
        'emerald' => 'bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-300',
        'orange' => 'bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-300',
        'sky' => 'bg-sky-50 text-sky-600 dark:bg-sky-500/15 dark:text-sky-300',
        'rose' => 'bg-rose-50 text-rose-600 dark:bg-rose-500/15 dark:text-rose-300',
        'amber' => 'bg-amber-50 text-amber-600 dark:bg-amber-500/15 dark:text-amber-300',
        'teal' => 'bg-teal-50 text-teal-600 dark:bg-teal-500/15 dark:text-teal-300',
    ];
@endphp

{{--
    The main menu as a top bar on computer screens (1280px and wider); smaller screens keep the side menu.
    Groups open on click (not hover, for touch screens) and work with the keyboard: ↓ opens a group,
    arrows move between pages, Home/End jump to the first/last page, ↑ on the first page goes back to
    its button, and Esc or tabbing out closes. Ctrl+K opens the page search (see openTopnavSearch). Buttons are disclosures (aria-expanded), not menus,
    because their panels hold plain links. A page opens in its own tab, so the tab system closes the bar.
--}}
<nav data-tenant-topnav aria-label="التنقل الرئيسي" class="tenant-topnav"
    x-data="{
        open: null,
        query: '',
        toggle(index) { this.open = this.open === index ? null : index },
        close(focusGroup = false) {
            const index = this.open;
            this.open = null;
            if (focusGroup && index !== null) this.ownerOf(index)?.focus();
        },
        ownerOf(index) {
            return this.$root.querySelector(`[aria-controls='tenant-topnav-panel-${index}']`);
        },
        openSearch() {
            this.query = '';
            this.open = 'search';
            this.$nextTick(() => this.$refs.searchInput?.focus());
        },
        {{-- Arabic letters are compared without diacritics, and أ إ آ / ة / ى match ا / ه / ي. --}}
        normalize(text) {
            return (text || '').toLowerCase().replace(/[\u064B-\u065F\u0640]/g, '').replace(/[أإآ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي').trim();
        },
        matches(text) {
            const haystack = this.normalize(text);
            return this.normalize(this.query).split(/\s+/).filter(Boolean).every(word => haystack.includes(word));
        },
        hasResults() {
            return [...this.$root.querySelectorAll('[data-topnav-search-item]')].some(item => this.matches(item.dataset.search));
        },
        {{-- The «next» arrow follows the reading direction: ← in Arabic, → in English. --}}
        isRtl() { return getComputedStyle(this.$root).direction === 'rtl' },
        closeWhenFocusLeaves(event) {
            {{-- A click on plain text in a panel blurs with no new target; only moving focus elsewhere (Tab) closes it. --}}
            if (event.relatedTarget && ! event.currentTarget.contains(event.relatedTarget)) this.close();
        },
        openAndFocus(index) {
            this.open = index;
            this.$nextTick(() => this.panelItems()[0]?.focus());
        },
        panelItems() {
            return [...this.$root.querySelectorAll(`[data-tenant-topnav-panel='${this.open}'] :is([data-topnav-item], [data-topnav-search-item])`)]
                .filter(item => item.getClientRects().length);
        },
        moveItem(step) {
            const items = this.panelItems();
            if (! items.length) return;
            const index = items.indexOf(document.activeElement);
            {{-- ↑ on the first page goes back to the group button (or the search field), with the panel still open. --}}
            if (step === -1 && index === 0) {
                (this.open === 'search' ? this.$refs.searchInput : this.ownerOf(this.open))?.focus();
                return;
            }
            items[(index + step + items.length) % items.length].focus();
        },
        focusItem(position) {
            this.panelItems().at(position)?.focus();
        },
        moveGroup(step) {
            const buttons = [...this.$root.querySelectorAll('[data-tenant-topnav-button]')];
            const index = buttons.indexOf(document.activeElement);
            if (index === -1) return;
            buttons[(index + step + buttons.length) % buttons.length].focus();
            if (this.open !== null) this.open = Number(buttons[(index + step + buttons.length) % buttons.length].dataset.tenantTopnavButton);
        },
    }"
    x-on:click.outside="close()"
    x-on:blur.window="close()"
    x-on:keydown.escape="close(true)"
    x-on:tenant-topnav-close="close()"
    x-on:tenant-topnav-search="openSearch()">
    <a href="{{ route('tenant.dashboard') }}" wire:navigate data-workspace-title="{{ __('Dashboard') }}" class="tenant-topnav-brand" aria-label="WaslaPOS — {{ __('Dashboard') }}">
        <img src="{{ asset('wasla-mark.svg') }}" class="size-8" alt="">
        <span class="tenant-topnav-label">WaslaPOS</span>
    </a>

    <div class="tenant-topnav-groups">
        @foreach ($topnavGroups as $group)
            @if (count($group['items']) === 1 && $group['items'][0]['url'] !== null)
                @php($item = $group['items'][0])
                <a href="{{ $item['url'] }}" wire:navigate data-workspace-title="{{ $item['label'] }}" data-topnav-item data-tenant-topnav-link
                    class="tenant-topnav-button" title="{{ $item['label'] }}"
                    @if (request()->routeIs($item['route'])) data-current aria-current="page" @endif>
                    <flux:icon :name="$group['icon']" class="size-5 shrink-0" aria-hidden="true" />
                    <span class="tenant-topnav-label">{{ $group['label'] }}</span>
                </a>
            @else
                @php($groupIndex = $loop->index)
                <div data-tenant-topnav-group class="tenant-topnav-group" x-on:focusout="closeWhenFocusLeaves($event)">
                    <button type="button" class="tenant-topnav-button" data-tenant-topnav-button="{{ $groupIndex }}" title="{{ $group['label'] }}"
                        aria-controls="tenant-topnav-panel-{{ $groupIndex }}"
                        x-bind:aria-expanded="open === {{ $groupIndex }}" x-bind:data-open="open === {{ $groupIndex }}"
                        x-on:click="toggle({{ $groupIndex }})"
                        x-on:keydown.arrow-down.prevent="openAndFocus({{ $groupIndex }})"
                        x-on:keydown.arrow-left.prevent="moveGroup(isRtl() ? 1 : -1)"
                        x-on:keydown.arrow-right.prevent="moveGroup(isRtl() ? -1 : 1)"
                        @if (collect($group['items'])->contains(fn (array $item): bool => request()->routeIs($item['route']))) data-current @endif>
                        <flux:icon :name="$group['icon']" class="size-5 shrink-0" aria-hidden="true" />
                        <span class="tenant-topnav-label">{{ $group['label'] }}</span>
                        <flux:icon.chevron-down class="tenant-topnav-chevron size-4 shrink-0" aria-hidden="true" />
                    </button>

                    <div id="tenant-topnav-panel-{{ $groupIndex }}" data-tenant-topnav-panel="{{ $groupIndex }}" x-cloak x-show="open === {{ $groupIndex }}"
                        x-transition.opacity.duration.150ms
                        @class(['tenant-topnav-panel', 'tenant-topnav-panel-end' => $loop->remaining < 3])
                        style="--tenant-topnav-columns: {{ min(3, count($group['items'])) }}"
                        x-on:keydown.arrow-down.prevent="moveItem(1)" x-on:keydown.arrow-left.prevent="moveItem(isRtl() ? 1 : -1)"
                        x-on:keydown.arrow-up.prevent="moveItem(-1)" x-on:keydown.arrow-right.prevent="moveItem(isRtl() ? -1 : 1)"
                        x-on:keydown.home.prevent="focusItem(0)" x-on:keydown.end.prevent="focusItem(-1)">
                        {{-- Pages are rows (icon, title, description), so three columns keep a panel inside the screen. --}}
                        @php($panelColumns = min(3, count($group['items'])))
                        @foreach ($group['items'] as $item)
                            @if ($item['url'] === null)
                                <div data-coming-soon aria-disabled="true" class="tenant-topnav-card" @if ($loop->index % $panelColumns === 0) data-row-start @endif>
                                    <span class="tenant-topnav-tile {{ $topnavTiles[$item['tone']] ?? $topnavTiles['blue'] }}" aria-hidden="true"><flux:icon :name="$item['icon']" class="size-6" /></span>
                                    <span class="tenant-topnav-card-title">{{ $item['label'] }}</span>
                                    <span class="tenant-topnav-card-text">{{ $item['description'] }}</span>
                                </div>
                                @continue
                            @endif
                            <a href="{{ $item['url'] }}" wire:navigate data-workspace-title="{{ $item['label'] }}" data-topnav-item
                                class="tenant-topnav-card" @if ($loop->index % $panelColumns === 0) data-row-start @endif @if (request()->routeIs($item['route'])) data-current aria-current="page" @endif>
                                <span class="tenant-topnav-tile {{ $topnavTiles[$item['tone']] ?? $topnavTiles['blue'] }}" aria-hidden="true"><flux:icon :name="$item['icon']" class="size-6" /></span>
                                <span class="tenant-topnav-card-title">{{ $item['label'] }}</span>
                                <span class="tenant-topnav-card-text">{{ $item['description'] }}</span>
                            </a>
                        @endforeach
                    </div>
                </div>
            @endif
        @endforeach
    </div>

    <div class="tenant-topnav-end">
        {{-- Page search: every page the user may open, by name, description or group. --}}
        <div data-tenant-topnav-group class="tenant-topnav-group" x-on:focusout="closeWhenFocusLeaves($event)">
            <button type="button" class="tenant-topnav-button tenant-topnav-search" data-tenant-topnav-search title="ابحث عن صفحة (Ctrl+K)"
                aria-controls="tenant-topnav-panel-search" aria-keyshortcuts="Control+K"
                x-bind:aria-expanded="open === 'search'" x-bind:data-open="open === 'search'"
                x-on:click="open === 'search' ? close() : openSearch()">
                <flux:icon.magnifying-glass class="size-5 shrink-0" aria-hidden="true" />
                <span class="tenant-topnav-label">بحث</span>
                <kbd class="tenant-topnav-kbd" dir="ltr">Ctrl K</kbd>
            </button>
            <div id="tenant-topnav-panel-search" data-tenant-topnav-panel="search" x-cloak x-show="open === 'search'" x-transition.opacity.duration.150ms
                class="tenant-topnav-panel tenant-topnav-panel-end tenant-topnav-search-panel">
                <input type="search" x-ref="searchInput" x-model="query" data-tenant-topnav-search-input
                    aria-label="ابحث عن صفحة" aria-controls="tenant-topnav-search-results" placeholder="ابحث عن صفحة..." autocomplete="off"
                    x-on:keydown.arrow-down.prevent="moveItem(1)"
                    x-on:keydown.enter.prevent="panelItems()[0]?.click()"
                    class="tenant-topnav-search-input" />
                <div id="tenant-topnav-search-results" class="tenant-topnav-search-results"
                    x-on:keydown.arrow-down.prevent="moveItem(1)" x-on:keydown.arrow-up.prevent="moveItem(-1)"
                    x-on:keydown.home.prevent="focusItem(0)" x-on:keydown.end.prevent="focusItem(-1)">
                    @foreach ($topnavGroups as $group)
                        @foreach ($group['items'] as $item)
                            @continue($item['url'] === null)
                            <a href="{{ $item['url'] }}" wire:navigate data-workspace-title="{{ $item['label'] }}" data-topnav-search-item
                                data-search="{{ $item['label'] }} {{ $item['description'] }} {{ $group['label'] }}" x-show="matches($el.dataset.search)"
                                class="tenant-topnav-search-item">
                                <span class="tenant-topnav-search-tile {{ $topnavTiles[$item['tone']] ?? $topnavTiles['blue'] }}" aria-hidden="true"><flux:icon :name="$item['icon']" class="size-5" /></span>
                                <span class="min-w-0">
                                    <span class="tenant-topnav-card-title block truncate">{{ $item['label'] }}</span>
                                    <span class="tenant-topnav-card-text block truncate">{{ $group['label'] }} · {{ $item['description'] }}</span>
                                </span>
                            </a>
                        @endforeach
                    @endforeach
                    <p x-show="! hasResults()" class="tenant-topnav-search-empty" role="status">لا توجد صفحة بهذا الاسم</p>
                </div>
            </div>
        </div>

        {{-- Store and branch: the same switcher, stock alerts and language as the side menu. --}}
        <div data-tenant-topnav-group class="tenant-topnav-group" x-on:focusout="closeWhenFocusLeaves($event)">
            <button type="button" class="tenant-topnav-button tenant-topnav-context" data-tenant-topnav-context title="{{ $topnavBranch ? 'المتجر والفرع: '.$topnavBranch : 'المتجر والفرع' }}"
                aria-controls="tenant-topnav-panel-context"
                x-bind:aria-expanded="open === 'context'" x-bind:data-open="open === 'context'" x-on:click="toggle('context')">
                <flux:icon.building-storefront class="size-5 shrink-0" aria-hidden="true" />
                <span class="tenant-topnav-label">{{ $topnavBranch ?? 'المتجر والفرع' }}</span>
                <flux:icon.chevron-down class="tenant-topnav-chevron size-4 shrink-0" aria-hidden="true" />
            </button>
            <div id="tenant-topnav-panel-context" data-tenant-topnav-panel="context" x-cloak x-show="open === 'context'" x-transition.opacity.duration.150ms
                class="tenant-topnav-panel tenant-topnav-panel-end tenant-topnav-context-panel">
                <livewire:tenant-switcher />
                <livewire:stock-alerts />
                <div class="border-t border-slate-200 pt-2 dark:border-zinc-700">
                    <livewire:layouts::partials.language-switcher />
                </div>
            </div>
        </div>

        <flux:dropdown position="bottom" align="end">
            <button type="button" class="tenant-topnav-button tenant-topnav-user" data-tenant-topnav-user title="{{ auth()->user()->name }}">
                <flux:avatar size="sm" :name="auth()->user()->name" :initials="auth()->user()->initials()" />
                <span class="tenant-topnav-label">{{ auth()->user()->name }}</span>
                <flux:icon.chevron-down class="tenant-topnav-chevron size-4 shrink-0" aria-hidden="true" />
            </button>
            <flux:menu>
                <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                    <flux:avatar :name="auth()->user()->name" :initials="auth()->user()->initials()" />
                    <div class="grid flex-1 text-start text-sm leading-tight">
                        <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                        <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                    </div>
                </div>
                <flux:menu.separator />
                <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>{{ __('Settings') }}</flux:menu.item>
                <form method="POST" action="{{ route('logout') }}" class="w-full">
                    @csrf
                    <flux:menu.item as="button" type="submit" icon="arrow-right-start-on-rectangle" class="w-full cursor-pointer">{{ __('Log out') }}</flux:menu.item>
                </form>
            </flux:menu>
        </flux:dropdown>
    </div>
</nav>
