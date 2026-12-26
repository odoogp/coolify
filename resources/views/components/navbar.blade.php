<nav class="app-sidebar flex h-full min-h-0 flex-col flex-1 bg-white border-r border-neutral-200 dark:border-white/[0.06] dark:bg-panel pt-2"
    :class="collapsed ? 'px-2 lg:px-3 sidebar-collapsed' : 'px-2 lg:px-3'"
    @mouseover="
        if (!collapsed) return;
        const el = $event.target.closest('.menu-item, .menu-subitem');
        if (!el) { tooltip.show = false; return; }
        const text = el.getAttribute('title') || el.getAttribute('aria-label') || '';
        if (!text) return;
        const rect = el.getBoundingClientRect();
        const shift = new DOMMatrix(getComputedStyle(el).transform).m42 || 0;
        const lift = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : -6;
        tooltip.text = text;
        tooltip.x = rect.right + 8;
        tooltip.y = rect.top + rect.height / 2 + (lift - shift);
        tooltip.show = true;
    "
    @mouseleave="tooltip.show = false"
    x-data="{
        tooltip: { text: '', x: 0, y: 0, show: false },
        // macOS/iOS use ⌘; Windows/Linux use Ctrl+
        modKeyLabel: (() => {
            const platform = navigator.userAgentData?.platform || navigator.platform || '';
            const ua = navigator.userAgent || '';
            return /Mac|iPhone|iPad|iPod/i.test(platform) || /Mac OS X|Macintosh/i.test(ua) ? '⌘' : 'Ctrl+';
        })(),
        init() {
                window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', e => {
                    const userSettings = localStorage.getItem('theme');
                    if (userSettings !== 'system') { return; }
                    document.documentElement.classList.toggle('dark', e.matches);
                    document.documentElement.dataset.theme = e.matches ? 'dark' : 'light';
                });
                this.queryTheme();
            },
            queryTheme() {
                const darkModePreference = window.matchMedia('(prefers-color-scheme: dark)').matches;
                const userSettings = localStorage.getItem('theme') || 'light';
                localStorage.setItem('theme', userSettings);
                let isDark = false;
                if (userSettings === 'dark' || userSettings === 'custom' || userSettings === 'crystal') {
                    document.documentElement.classList.add('dark');
                    isDark = true;
                } else if (userSettings === 'light' || userSettings === 'crystal-light') {
                    document.documentElement.classList.remove('dark');
                } else if (darkModePreference) {
                    document.documentElement.classList.add('dark');
                    isDark = true;
                } else {
                    document.documentElement.classList.remove('dark');
                }
                document.documentElement.dataset.theme = userSettings === 'custom' ? 'custom' : (userSettings === 'crystal' ? 'crystal' : (userSettings === 'crystal-light' ? 'crystal-light' : (isDark ? 'dark' : 'light')));
                document.querySelector('meta[name=theme-color]')?.setAttribute('content', isDark ? '#0B1220' : '#F8FAFC');
            }
    }">
    {{-- Search is only useful when workspace resources are available --}}
    @if (isSubscribed() || ! isCloud())
        {{-- Desktop search lives in the top bar; the sidebar keeps it for the mobile drawer. --}}
        <div class="px-1 pb-3 lg:hidden">
            <button @click="$dispatch('open-global-search')" type="button"
                :title="@js(__('Search')) + ' (' + @js(__('Press / or')) + ' ' + modKeyLabel + 'K)'"
                class="menu-item justify-between !bg-neutral-100 dark:!bg-white/[0.04] hover:!bg-neutral-200 dark:hover:!bg-white/[0.07] !text-fg-faint"
                :class="collapsed && 'lg:w-8 lg:justify-center lg:px-0'">
                <span class="flex items-center gap-2.5 min-w-0">
                    <x-reicon name="search" class="menu-item-icon" />
                    <span class="menu-item-label" :class="collapsed && 'lg:hidden'">{{ __('Search') }}</span>
                </span>
                <kbd class="px-1.5 py-0.5 text-[11px] font-medium text-fg-faint bg-neutral-200 dark:bg-white/[0.06] rounded-md border border-transparent dark:border-white/5"
                    :class="collapsed && 'lg:hidden'" x-text="modKeyLabel + 'K'"></kbd>
            </button>
        </div>
    @endif

    <ul role="list" class="-mx-1 flex min-h-0 flex-1 flex-col gap-y-0.5 overflow-y-auto px-1 pb-2 scrollbar">
        @if (isSubscribed() || ! isCloud())
            {{-- Everything else lives in Settings and Platform; see App\Support\WorkspaceNavigation. --}}
            @foreach (\App\Support\WorkspaceNavigation::sidebar() as $entry)
                <li @class(['mt-auto' => $entry['pushed']])>
                    <a title="{{ $entry['label'] }}" href="{{ $entry['href'] }}" {{ wireNavigate() }}
                        data-nav-item="{{ $entry['key'] }}" @if ($entry['active']) aria-current="page" @endif
                        @class(['menu-item', 'menu-item-active' => $entry['active']])
                        :class="collapsed && 'lg:justify-center lg:px-0'">
                        <x-reicon name="{{ $entry['icon'] }}" class="menu-item-icon" />
                        <span class="menu-item-label" :class="collapsed && 'lg:hidden'">{{ $entry['label'] }}</span>
                    </a>
                </li>
            @endforeach
        @endif
        @if (isCloud() && ! isSubscribed())
            {{-- Unsubscribed cloud has no workspace items — keep these at the top of the list. --}}
            <li class="nav-section" :class="collapsed && 'lg:hidden'">{{ __('Account') }}</li>
            <li>
                <a title="{{ __('Subscription') }}" {{ wireNavigate() }}
                    class="{{ request()->is('subscription*') ? 'menu-item-active menu-item' : 'menu-item' }}"
                    :class="collapsed && 'lg:justify-center lg:px-0'"
                    href="{{ isSubscriptionOnGracePeriod() ? route('subscription.show') : route('subscription.index') }}">
                    <x-reicon name="subscription" class="menu-item-icon" />
                    <span class="menu-item-label" :class="collapsed && 'lg:hidden'">{{ __('Subscription') }}</span>
                </a>
            </li>
            @if (auth()->id() === 0)
                <li>
                    <a title="{{ __('Admin') }}" {{ wireNavigate() }}
                        class="{{ request()->is('admin') ? 'menu-item-active menu-item' : 'menu-item' }}"
                        :class="collapsed && 'lg:justify-center lg:px-0'" href="{{ route('admin.index') }}">
                        <x-reicon name="fire" class="menu-item-icon text-pink-500" />
                        <span class="menu-item-label" :class="collapsed && 'lg:hidden'">{{ __('Admin') }}</span>
                    </a>
                </li>
            @endif
            @if (auth()->user()->teams()->get()->count() > 1)
                <li class="mt-2">
                    <livewire:navbar-delete-team />
                </li>
            @endif
        @endif
    </ul>
    {{-- Sticky sidebar collapser (desktop only; mobile uses a temporary slide-over) --}}
    <div class="relative z-[110] sticky bottom-0 mt-auto -mx-2 hidden items-center gap-1 bg-white px-2 py-2 dark:bg-panel lg:-mx-3 lg:flex lg:px-3"
        :class="collapsed ? 'flex-col-reverse justify-center' : 'justify-between'">
        <x-top-user-menu sidebar />
        {{-- Quick day/night switch; the user menu keeps the full theme list. --}}
        <button type="button" data-theme-toggle
            x-data="{ dark: document.documentElement.classList.contains('dark') }"
            @click="dark = ! dark; localStorage.setItem('theme', dark ? 'dark' : 'light'); window.applyStoredTheme?.()"
            :title="dark ? @js(__('Light mode')) : @js(__('Dark mode'))"
            :aria-label="dark ? @js(__('Light mode')) : @js(__('Dark mode'))"
            class="menu-item w-8 shrink-0 justify-center px-0">
            <svg x-show="! dark" class="menu-item-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5Z" />
            </svg>
            <svg x-show="dark" x-cloak class="menu-item-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true">
                <circle cx="12" cy="12" r="4" />
                <path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4" />
            </svg>
        </button>
        <button type="button" @click="toggleSidebar()" title="{{ __('Toggle sidebar') }}" aria-label="{{ __('Toggle sidebar') }}"
            class="menu-item w-8 shrink-0 justify-center px-0">
            <svg class="menu-item-icon" viewBox="0 0 24 24" fill="none">
                <rect x="3" y="4" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.6" />
                <path d="M9 4v16" stroke="currentColor" stroke-width="1.6" />
            </svg>
        </button>
    </div>
    <div x-show="collapsed && tooltip.show" x-cloak x-transition.opacity.duration.150ms
        :style="`left: ${tooltip.x}px; top: ${tooltip.y}px; transform: translateY(-50%);`"
        class="app-sidebar-tip fixed z-[10000] max-lg:hidden px-2 py-1 text-[11px] font-medium leading-none rounded-md whitespace-nowrap pointer-events-none shadow-lg border bg-neutral-900 text-white border-neutral-700 dark:bg-white dark:text-neutral-900 dark:border-neutral-200"
        x-text="tooltip.text"></div>
</nav>
