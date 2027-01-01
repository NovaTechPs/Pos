{{-- The side menu (and the «فتح قسم» panel); the top bar on computer screens lists the same groups from App\Services\TenantNavigation. --}}
<div data-tenant-navigation class="space-y-0.5 px-1 pb-3">
    @foreach (\App\Services\TenantNavigation::groups(auth()->user()) as $group)
        @php($groupIsCurrent = collect($group['items'])->contains(fn (array $item): bool => request()->routeIs($item['route'])))
        <details data-tenant-navigation-group @if ($groupIsCurrent || $loop->first) open @endif class="overflow-hidden border-b border-(--ui-border) last:border-0">
            <summary
                title="{{ $group['label'] }}"
                x-on:click="if ($el.closest('[data-flux-sidebar-collapsed-desktop]')) $dispatch('flux-sidebar-toggle')"
                class="flex cursor-pointer list-none items-center justify-between gap-3 rounded-md px-3 py-2 text-sm font-bold text-(--ui-text) transition hover:bg-(--ui-primary-soft) hover:text-(--ui-primary-text) [&::-webkit-details-marker]:hidden"
            >
                <span class="flex min-w-0 items-center gap-2.5">
                    <flux:icon :name="$group['icon']" class="size-5 shrink-0 text-(--ui-primary-text)" />
                    <span class="truncate">{{ $group['label'] }}</span>
                </span>
                <svg data-tenant-navigation-chevron class="h-4 w-4 shrink-0 text-(--ui-text-muted) transition-transform" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.168l3.71-3.938a.75.75 0 1 1 1.09 1.03l-4.25 4.51a.75.75 0 0 1-1.09 0l-4.25-4.51a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd" />
                </svg>
            </summary>

            <div class="grid gap-0.5 px-1 pb-2 pt-1">
                @foreach ($group['items'] as $item)
                    @if ($item['url'] === null)
                        <div data-coming-soon aria-disabled="true" class="flex cursor-not-allowed select-none items-center gap-3 rounded-md px-3 py-2 text-sm font-medium text-(--ui-text-muted) opacity-60">
                            <flux:icon :name="$item['icon']" class="size-4 shrink-0" aria-hidden="true" />
                            <span class="truncate">{{ $item['label'] }}</span>
                        </div>
                        @continue
                    @endif
                    <flux:sidebar.item class="rounded-md" :icon="$item['icon']" :href="$item['url']" :current="request()->routeIs($item['route'])" wire:navigate>
                        {{ $item['label'] }}
                    </flux:sidebar.item>
                @endforeach
            </div>
        </details>
    @endforeach
</div>
