@extends('layouts.base')
@section('body')
    @parent
    @if (isSubscribed() || !isCloud())
        <livewire:layout-popups />
    @endif
    <!-- Global search component - included once to prevent keyboard shortcut duplication -->
    <livewire:global-search />
    @auth
        <div x-data="{
            open: false,
            collapsed: localStorage.getItem('sidebarCollapsed') === 'true',
            pageWidth: localStorage.getItem('pageWidth') || 'full',
            sidebarReady: false,
            init() {
                this.$nextTick(() => {
                    requestAnimationFrame(() => {
                        this.sidebarReady = true;
                    });
                });
            },
            toggleSidebar() {
                this.collapsed = !this.collapsed;
                localStorage.setItem('sidebarCollapsed', this.collapsed);
            }
        }" @open-global-search.window="open = false" @page-width-changed.window="pageWidth = $event.detail"
            class="gc-shell dark:text-inherit text-black">
            {{-- First stop for the Tab key: jumps over the top bar and the menu. --}}
            <a href="#main-content" data-skip-link
                class="sr-only focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-[1100] focus:rounded-lg focus:bg-blue-600 focus:px-4 focus:py-2 focus:text-[13px] focus:font-medium focus:text-white focus:shadow-lg">
                {{ __('Skip to content') }}
            </a>
            {{-- No x-cloak on this shell: Livewire morph / Alpine toast errors used to leave
                 [x-cloak]{display:none} on the whole app (blank black Keys & Tokens page). --}}
            {{-- Bottom-right activity stack: updates pill at the corner; notice toasts stack above it. --}}
            <div id="gpsh-activity-stack"
                class="pointer-events-none fixed inset-x-3 bottom-20 z-[100] mx-auto flex w-[min(22rem,calc(100%-2rem))] flex-col-reverse gap-2 sm:inset-x-auto sm:right-4 sm:left-auto sm:mx-0">
                <livewire:deployments-indicator />
            </div>

            {{-- ============ DESKTOP TOP BAR ============ --}}
            <header
                x-data="{ resourceActionsOpen: false }"
                @resource-actions-toggled.window="resourceActionsOpen = $event.detail.open"
                :class="{ 'z-[1000]': resourceActionsOpen }"
                class="gc-topbar hidden lg:flex fixed top-0 inset-x-0 z-50 h-12 items-center bg-white/95 dark:bg-panel/95 backdrop-blur">
                {{-- Brand (width tracks sidebar) --}}
                <div class="flex h-full shrink-0 items-center gap-1.5 overflow-hidden border-r border-neutral-200 dark:border-white/[0.06] transition-[width] duration-200"
                    :class="collapsed ? 'w-16 justify-center px-0' : 'w-56 px-4'">
                    <a href="/" {{ wireNavigate() }} title="{{ product_name() }}"
                        class="flex min-w-0 shrink items-center hover:opacity-80 transition-opacity">
                        <img x-show="collapsed" x-cloak src="{{ product_mark_url() }}" alt="{{ product_name() }}"
                            class="size-5 shrink-0 object-contain" />
                        @if (product_logo_path())
                            <img x-show="!collapsed" x-cloak src="{{ product_logo_url() }}" alt="{{ product_name() }}"
                                class="h-7 w-auto min-w-0 max-w-[8.5rem] object-contain object-left" />
                        @else
                            <img x-show="!collapsed" x-cloak src="/brand/logotipo.svg" alt="{{ product_name() }}"
                                class="h-7 w-auto min-w-0 max-w-[8.5rem] object-contain object-left dark:hidden" />
                            <img x-show="!collapsed" x-cloak src="/brand/logotipo-oscuro.svg" alt=""
                                class="hidden h-7 w-auto min-w-0 max-w-[8.5rem] object-contain object-left dark:block" />
                        @endif
                    </a>
                    <x-version x-show="!collapsed"
                        class="shrink-0 !text-[10.5px] font-medium text-neutral-400 dark:text-fg-faint !opacity-100 hover:!opacity-100 dark:hover:text-fg hover:text-black" />
                    @if (isInstanceAdmin() && !isCloud())
                        <div x-show="!collapsed" class="ml-auto shrink-0">
                            @persist('upgrade')
                                <livewire:upgrade />
                            @endpersist
                        </div>
                    @endif
                </div>
                {{-- Path back on inner pages; empty on the main ones --}}
                <div
                    class="flex h-full items-center gap-0.5 min-w-0 flex-1 border-b border-neutral-200 pl-3 pr-4 dark:border-white/[0.06]">
                    <div class="relative flex min-w-0 flex-1 items-center">
                        <x-top-breadcrumb />
                        <div id="server-topbar-context" class="min-w-0"></div>
                    </div>
                    {{-- Dev Server-Timing HUD docks here (local only; empty in production) --}}
                    <div id="server-timing-hud-slot" data-server-timing-hud-slot class="hidden shrink-0 items-center"></div>
                    <div id="configuration-warning-hud-slot" class="relative shrink-0"></div>
                    {{-- Resource actions dock here on desktop. --}}
                    <div id="resource-action-hud-slot" class="hidden shrink-0 items-center xl:flex"></div>
                    @if (isSubscribed() || ! isCloud())
                        <div class="ml-2 flex shrink-0 items-center gap-1.5" data-topbar-actions>
                            <button type="button" @click="$dispatch('open-global-search')"
                                class="topbar-search flex h-8 w-56 items-center gap-2 rounded-lg px-2.5 text-[13px] text-neutral-500 ring-1 ring-neutral-200 transition-colors hover:text-black hover:ring-neutral-300 dark:text-fg-faint dark:ring-white/[0.08] dark:hover:text-fg dark:hover:ring-white/[0.16] 2xl:w-72"
                                title="{{ __('Search') }}">
                                <x-reicon name="search" class="size-3.5 shrink-0" />
                                <span class="flex-1 truncate text-left">{{ __('Search or run…') }}</span>
                                <kbd class="rounded-md bg-neutral-100 px-1.5 py-0.5 text-[11px] font-medium dark:bg-white/[0.06]"
                                    x-data x-text="/Mac|iPhone|iPad/i.test(navigator.platform || navigator.userAgent) ? '⌘K' : 'Ctrl K'">⌘K</kbd>
                            </button>
                            @can('createAnyResource')
                                <button type="button" @click="$dispatch('open-global-search', { query: 'new' })"
                                    class="button button-highlighted h-8! px-3! text-[13px]!" title="{{ __('New') }}">
                                    <x-reicon name="plus" class="size-3.5" />
                                    <span class="topbar-new-label">{{ __('New') }}</span>
                                </button>
                            @endcan
                        </div>
                    @endif
                    <livewire:gpsh-notice-bell key="notice-bell-desktop" :announce="true" />
                </div>
            </header>

            {{-- ============ MOBILE SLIDE-OVER SIDEBAR ============ --}}
            <div class="relative z-[1000] lg:hidden" :class="open ? 'block' : 'hidden'" role="dialog" aria-modal="true">
                <div class="fixed inset-0 bg-black/80" x-on:click="open = false"></div>
                <div class="fixed inset-y-0 right-0 flex h-full">
                    <div
                        class="relative flex h-full w-full max-w-56 min-w-0 flex-col border-l border-neutral-200 bg-white shadow-xl dark:border-white/[0.12] dark:bg-panel">
                        <div class="absolute top-0 right-full flex w-16 justify-center pt-5">
                            <button type="button" class="-m-2.5 p-2.5" x-on:click="open = !open">
                                <span class="sr-only">{{ __('Close sidebar') }}</span>
                                <svg class="h-6 w-6 text-white" fill="none" viewBox="0 0 24 24" stroke-width="1.5"
                                    stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>
                        <div data-mobile-sidebar-brand
                            class="flex h-12 shrink-0 items-center gap-1.5 border-b border-neutral-200 px-4 dark:border-white/[0.06]">
                            <a href="/" {{ wireNavigate() }} title="{{ product_name() }}"
                                class="text-[15px] font-semibold tracking-tight text-black transition-opacity hover:opacity-80 dark:text-white">
                                {{ product_name() }}
                            </a>
                            <x-version class="!text-[10.5px] font-medium text-neutral-400 dark:text-fg-faint !opacity-100 hover:!opacity-100 hover:text-black dark:hover:text-fg" />
                        </div>
                        <div class="flex min-h-0 min-w-0 flex-1 flex-col overflow-y-auto pb-2 scrollbar">
                            <x-navbar />
                        </div>
                    </div>
                </div>
            </div>

            {{-- ============ DESKTOP SIDEBAR (below top bar) ============ --}}
            {{-- overflow-visible: listbox panels (account menu) must escape the sidebar (DESIGN.md).
                 Nav list scroll lives on the ul inside <x-navbar>. z-50 keeps the menu above main. --}}
            <div class="hidden lg:fixed lg:top-12 lg:bottom-0 lg:left-0 lg:z-50 lg:flex lg:h-[calc(100dvh-3rem)] lg:min-h-0 lg:flex-col min-w-0"
                :class="[collapsed ? 'lg:w-16' : 'lg:w-56', sidebarReady ? 'transition-[width] duration-200' : '']">
                <div class="flex h-full min-h-0 min-w-0 flex-col overflow-visible">
                    <x-navbar />
                </div>
            </div>

            {{-- ============ MOBILE TOP BAR ============ --}}
            <div
                class="gc-topbar sticky top-0 z-40 flex items-center justify-between px-4 py-3 gap-x-4 sm:px-6 lg:hidden bg-white/95 dark:bg-panel/95 backdrop-blur-sm border-b border-neutral-200/60 dark:border-white/[0.06]">
                <div class="flex min-w-0 flex-1 items-center gap-2.5">
                    <a href="/"
                        class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-neutral-100 transition-opacity hover:opacity-80 dark:bg-white/[0.06]">
                        <img src="{{ product_mark_url() }}" alt="{{ product_name() }}" class="h-[18px] w-[18px] object-contain" />
                    </a>
                    <span class="min-w-0 truncate text-[15px] font-semibold tracking-tight text-black dark:text-white">{{ product_name() }}</span>
                </div>
                <div class="flex shrink-0 items-center gap-1">
                    {{-- Dev Server-Timing HUD docks here on <lg (desktop uses #server-timing-hud-slot) --}}
                    <div id="server-timing-hud-slot-mobile" data-server-timing-hud-slot
                        class="hidden shrink-0 items-center"></div>
                    <div id="configuration-warning-hud-slot-mobile" class="relative shrink-0"></div>
                    @if (isInstanceAdmin() && !isCloud())
                        <livewire:upgrade key="mobile-upgrade" lazy />
                    @endif
                    @if (isSubscribed() || ! isCloud())
                        <button type="button" @click="$dispatch('open-global-search')" data-mobile-search
                            title="{{ __('Search') }}" aria-label="{{ __('Search') }}"
                            class="flex size-9 items-center justify-center rounded-lg text-neutral-500 transition-colors hover:bg-neutral-100 hover:text-black dark:text-fg-dim dark:hover:bg-white/[0.06] dark:hover:text-fg">
                            <x-reicon name="search" class="size-4" />
                        </button>
                    @endif
                    <livewire:gpsh-notice-bell key="notice-bell-mobile" lazy />
                    <x-top-user-menu />
                </div>
            </div>

            {{-- ============ MOBILE BOTTOM BAR ============ --}}
            {{-- Same places as the sidebar. Billing sits inside Settings here to keep the bar short. --}}
            <nav aria-label="{{ __('Main') }}" data-mobile-tabbar
                class="gc-tabbar fixed inset-x-3 bottom-3 z-40 flex rounded-[1.35rem] border border-neutral-200 bg-white/80 p-1 shadow-lg backdrop-blur-xl lg:hidden dark:border-white/[0.1] dark:bg-panel/85"
                style="padding-bottom: max(0.25rem, env(safe-area-inset-bottom));">
                @php
                    $tabbarClass = 'flex h-14 min-w-0 flex-1 flex-col items-center justify-center gap-0.5 rounded-2xl text-[11px] font-medium transition-colors hover:no-underline';
                    $tabbarIdle = 'text-neutral-500 dark:text-fg-dim';
                    $tabbarActive = 'bg-white text-blue-600 shadow-sm dark:bg-white/[0.08] dark:text-sky-300';
                @endphp
                @if (isSubscribed() || ! isCloud())
                    @foreach (\App\Support\WorkspaceNavigation::sidebar()->reject(fn ($entry) => $entry['key'] === 'billing') as $entry)
                        <a href="{{ $entry['href'] }}" {{ wireNavigate() }} data-tab-item="{{ $entry['key'] }}"
                            @if ($entry['active']) aria-current="page" @endif
                            @class([$tabbarClass, $entry['active'] ? $tabbarActive : $tabbarIdle])>
                            <x-reicon name="{{ $entry['icon'] }}" class="size-5" />
                            <span class="max-w-full truncate">{{ $entry['label'] }}</span>
                        </a>
                    @endforeach
                @else
                    <button type="button" x-on:click="open = true" class="{{ $tabbarClass }} {{ $tabbarIdle }}">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
                            <path d="M4 7h16M4 12h16M4 17h16" />
                        </svg>
                        <span class="sr-only">{{ __('Open sidebar') }}</span>
                        <span aria-hidden="true">{{ __('Menu') }}</span>
                    </button>
                @endif
            </nav>

            {{-- ============ MAIN ============ --}}
            {{-- Body scrolls (not main): sticky settings nav top offsets stay viewport-relative. --}}
            <main id="main-content" tabindex="-1"
                class="gc-main outline-none scroll-mt-20 min-h-screen bg-white dark:bg-panel px-5 py-6 pb-28 sm:px-8 lg:px-10 lg:pt-[calc(3rem+1.75rem)] lg:pb-10"
                :class="[collapsed ? 'lg:ml-16' : 'lg:ml-56', sidebarReady ? 'transition-[margin] duration-200' : '']">
                <div class="w-full" :class="pageWidth === 'centered' ? 'mx-auto max-w-[1400px]' : 'max-w-none'">
                    {{-- components.layout forwards Livewire/<x-layout> via @section('page');
                         direct ->layout('layouts.app') still uses {{ $slot }}. --}}
                    @hasSection('page')
                        @yield('page')
                    @else
                        {{ $slot }}
                    @endif
                </div>
            </main>
            @php
                $supportNumber = preg_replace('/\D+/', '', (string) (instanceSettings()->whatsapp_support_number ?? ''));
            @endphp
            @if ($supportNumber !== '')
                <x-whatsapp-support :number="$supportNumber" />
            @endif
        </div>
    @endauth
@endsection
