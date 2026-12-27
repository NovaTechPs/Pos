@props(['id', 'model', 'next'])

{{-- Searchable expense type: writes to the Livewire property `model`, then moves to the field with the id `next`. --}}
<div
    class="relative"
    data-expense-category-search
    x-data="{
        open: false,
        typed: false,
        query: $wire[@js($model)] || '',
        activeName: '',

        normalize(text) {
            return (text || '').toLowerCase().replace(/[\u064B-\u065F\u0640]/g, '').replace(/[أإآ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي').trim();
        },

        get names() {
            const all = JSON.parse(this.$root.dataset.names);
            const words = this.typed ? this.normalize(this.query).split(/\s+/).filter(Boolean) : [];

            return all.filter(name => words.every(word => this.normalize(name).includes(word)));
        },

        openList() {
            if (this.open) {
                return;
            }

            this.open = true;
            this.typed = false;
            this.activeName = $wire[@js($model)] || this.names[0];
            this.$refs.categoryInput.select();
            this.scrollActiveIntoView();
        },

        closeList() {
            this.open = false;
            this.typed = false;
            this.query = $wire[@js($model)] || '';
        },

        search() {
            this.open = true;
            this.typed = true;
            this.activeName = this.names[0] || '';
        },

        move(step) {
            if (! this.open) {
                this.openList();
                return;
            }

            const names = this.names;

            if (names.length) {
                this.activeName = names[(names.indexOf(this.activeName) + step + names.length) % names.length];
                this.scrollActiveIntoView();
            }
        },

        choose(name) {
            if (! name) {
                return;
            }

            $wire[@js($model)] = name;
            this.closeList();
            document.getElementById(@js($next))?.focus();
        },

        scrollActiveIntoView() {
            this.$nextTick(() => this.$refs.categoryList.querySelector('[aria-selected=true]')?.scrollIntoView({ block: 'nearest' }));
        }
    }"
    data-names="{{ json_encode(\App\Models\Payment::EXPENSE_CATEGORIES, JSON_UNESCAPED_UNICODE) }}"
    x-effect="if (! open) { query = $wire[@js($model)] || '' }"
    x-on:click.outside="closeList()"
>
    <input
        x-ref="categoryInput"
        id="{{ $id }}"
        type="text"
        role="combobox"
        aria-autocomplete="list"
        aria-controls="{{ $id }}-options"
        :aria-expanded="open"
        x-model="query"
        x-on:focus="openList()"
        x-on:click="openList()"
        x-on:input="search()"
        x-on:keydown.arrow-down.prevent="move(1)"
        x-on:keydown.arrow-up.prevent="move(-1)"
        x-on:keydown.enter.prevent.stop="open ? choose(activeName) : openList()"
        x-on:keydown.escape="if (open) { $event.preventDefault(); $event.stopPropagation(); closeList() }"
        x-on:keydown.tab="closeList()"
        placeholder="ابحث أو اختر نوع المصروف…"
        autocomplete="off"
        {{ $attributes->class(['pe-9 text-sm']) }}
    />
    <flux:icon.magnifying-glass class="pointer-events-none absolute inset-y-0 end-3 my-auto size-4 text-(--ui-text-muted)" />

    <div
        x-show="open"
        x-cloak
        x-ref="categoryList"
        id="{{ $id }}-options"
        role="listbox"
        aria-label="أنواع المصروف"
        class="absolute inset-x-0 top-full z-50 mt-1 max-h-52 overflow-y-auto overscroll-contain rounded-lg border border-(--ui-border) bg-(--ui-surface) shadow-2xl"
    >
        @foreach (\App\Models\Payment::EXPENSE_CATEGORIES as $category)
            <button
                type="button"
                role="option"
                tabindex="-1"
                data-expense-option="{{ $category }}"
                wire:key="{{ $id }}-option-{{ $loop->index }}"
                x-show="names.includes($el.dataset.expenseOption)"
                :aria-selected="activeName === $el.dataset.expenseOption ? 'true' : 'false'"
                x-on:mousedown.prevent
                x-on:click="choose($el.dataset.expenseOption)"
                x-on:mouseenter="activeName = $el.dataset.expenseOption"
                x-bind:class="activeName === $el.dataset.expenseOption ? 'search-result-active' : ''"
                class="block w-full border-b border-(--ui-border) px-3 py-2 text-start text-sm font-semibold text-(--ui-text)"
            >{{ $category }}</button>
        @endforeach
        <p x-show="! names.length" class="px-3 py-3 text-center text-sm text-(--ui-text-muted)">لا يوجد نوع مصروف مطابق.</p>
    </div>
    {{-- Reports subtract payroll payments on their own, so the same salary in both places counts twice. --}}
    <p x-show="$wire[@js($model)] === 'رواتب'" x-cloak data-salary-expense-hint class="mt-1.5 text-xs font-semibold leading-5 text-(--ui-warning-text)">
        إذا صُرف الراتب من شاشة «الرواتب» فلا تسجّله هنا مرة ثانية، حتى لا يُخصم من الربح مرتين.
    </p>
</div>
