<div class="application-settings-form w-full">
    <x-slot:title>
        {{ __('Dashboard | Coolify') }}
    </x-slot>

    @if (session('error'))
        <span x-data x-init="$wire.dispatch('error', @js(session('error')))" />
    @endif

    @php
        $dashboardItemLimit = 3;
        $dashboardServers = $servers->sortBy('name', SORT_NATURAL)->take($dashboardItemLimit);
    @endphp

    @php
        $runningRows = $resourceRows->where('state', \App\Support\ResourceOverview::RUNNING);
        $attentionRows = $resourceRows->whereIn('state', [\App\Support\ResourceOverview::STOPPED, \App\Support\ResourceOverview::ATTENTION, \App\Support\ResourceOverview::STARTING])->values();
        $needsLookCount = $resourceRows->whereIn('state', [\App\Support\ResourceOverview::STOPPED, \App\Support\ResourceOverview::ATTENTION])->count();
        $startingCount = $resourceRows->where('state', \App\Support\ResourceOverview::STARTING)->count();
        $startingMessage = trans_choice(':count resource is starting.|:count resources are starting.', $startingCount, ['count' => $startingCount]);
        $readyServers = $servers->filter(fn ($server) => (bool) data_get($server, 'settings.is_reachable') && (bool) data_get($server, 'settings.is_usable'))->count();
        $stateDot = [
            'running' => 'bg-emerald-500',
            'stopped' => 'bg-amber-400',
            'starting' => 'bg-sky-400 animate-pulse',
            'attention' => 'bg-red-500',
        ];
        $stateLabel = [
            'running' => __('Running'),
            'stopped' => __('Stopped'),
            'starting' => __('Starting'),
            'attention' => __('Needs a look'),
        ];
    @endphp

    <div class="flex min-w-0 flex-col gap-8" data-dashboard-overview>
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div class="min-w-0">
                {{-- The hour comes from the visitor's device; the server only knows UTC. --}}
                <h1 x-data="{ hour: new Date().getHours() }"
                    x-on:visibilitychange.document="hour = new Date().getHours()"
                    class="text-2xl! leading-tight! font-semibold! tracking-tight text-black dark:text-fg">
                    <span
                        x-text="hour >= 5 && hour < 12 ? @js(__('Good morning')) : (hour >= 12 && hour < 19 ? @js(__('Good afternoon')) : @js(__('Good evening')))">{{ __('Hello') }}</span>, {{ str(auth()->user()?->name)->before(' ') }}
                </h1>
                <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-faint">
                    @if ($needsLookCount > 0 && $needsLookCount === $resourceRows->count())
                        {{ trans_choice(':count resource needs attention.|:count resources need attention.', $needsLookCount, ['count' => $needsLookCount]) }}
                    @elseif ($needsLookCount > 0)
                        {{ trans_choice(':count resource needs attention. Everything else is fine.|:count resources need attention. Everything else is fine.', $needsLookCount, ['count' => $needsLookCount]) }}
                    @elseif ($startingCount > 0)
                        {{ $startingMessage }}
                    @elseif ($resourceRows->isEmpty())
                        {{ __('Launch your first app to see it here.') }}
                    @else
                        {{ __('Everything is running.') }}
                    @endif
                </p>
            </div>
            @can('createAnyResource')
                <button type="button" class="button button-highlighted" @click="$dispatch('open-global-search', { query: 'new' })">
                    <x-reicon name="plus" class="size-3.5" />
                    {{ __('New resource') }}
                </button>
            @endcan
        </div>

        @php
            $attentionLimit = 4;
            // The big box holds what needs a look and the projects: fewer projects when both are there.
            $dashboardProjects = $projects->sortBy('name', SORT_NATURAL)->take($attentionRows->isEmpty() ? 5 : $dashboardItemLimit);
            $statCards = [];
            $statCards[] = [
                'label' => __('Apps running'),
                'value' => $runningRows->count(),
                'suffix' => __('of').' '.$resourceRows->count(),
                'icon' => $needsLookCount > 0 ? 'alert-triangle' : 'play-circle',
                'tone' => $needsLookCount > 0 ? 'amber' : 'emerald',
                'detail' => match (true) {
                    $needsLookCount > 0 => null,
                    $resourceRows->isEmpty() => __('Launch your first app to see it here.'),
                    $startingCount > 0 => $startingMessage,
                    default => __('Everything is running.'),
                },
                'href' => $needsLookCount > 0 ? '#needs-attention' : null,
                'link' => __('See which ones'),
            ];
            if ($showServers) {
                $statCards[] = [
                    'label' => __('Servers'), 'value' => $readyServers, 'suffix' => '/ '.$servers->count().' '.__('ready'),
                    'icon' => 'servers', 'tone' => 'slate', 'detail' => null,
                    'href' => route('server.index'), 'link' => __('View servers'),
                ];
            }
            if ($planTeam) {
                $planPaidUntil = $planTeam->getodoo_plan_paid_until;
                $planOverdue = $planPaidUntil && $planPaidUntil->copy()->endOfDay()->isPast();
                $statCards[] = [
                    'label' => __('Your plan'), 'value' => $planTeam->getodooPlan?->name ?: __('Plan'), 'suffix' => null, 'isText' => true,
                    'icon' => 'calendar', 'tone' => $planOverdue ? 'amber' : 'blue',
                    'detail' => match (true) {
                        ! $planPaidUntil => __('Not billed yet'),
                        $planOverdue => __('It expired on :date', ['date' => $planPaidUntil->isoFormat('D MMM')]),
                        default => __('Next payment: :date', ['date' => $planPaidUntil->isoFormat('D MMM')]),
                    },
                    'href' => route('server.billing'), 'link' => __('Open Billing'),
                ];
            }
            if ($showBackup) {
                $statCards[] = [
                    'label' => __('Last backup'),
                    'value' => match (true) {
                        ! $lastBackup => __('None yet'),
                        $lastBackup['failed'] => __('It failed'),
                        default => str($lastBackup['at']->diffForHumans())->ucfirst(),
                    },
                    'suffix' => null, 'isText' => true,
                    'icon' => 'storages', 'tone' => $lastBackup && $lastBackup['failed'] ? 'amber' : 'sky',
                    'detail' => match (true) {
                        ! $lastBackup => __('You turn them on inside each app.'),
                        $lastBackup['failed'] => $lastBackup['at']->diffForHumans(),
                        default => __('It was saved correctly.'),
                    },
                    'href' => $lastBackup && $lastBackup['project'] ? $lastBackup['project']->navigateTo() : null,
                    'link' => $lastBackup && $lastBackup['project'] ? $lastBackup['project']->name : null,
                ];
            }
            if (count($statCards) % 2 === 1) {
                $statCards[] = [
                    'label' => __('Projects'), 'value' => $projects->count(), 'suffix' => null, 'icon' => 'projects', 'tone' => 'blue',
                    'detail' => null, 'href' => route('project.index'), 'link' => __('View projects'),
                ];
            }
            $statTone = [
                'blue' => 'bg-blue-50 text-blue-600 ring-blue-100 dark:bg-blue-500/10 dark:text-blue-300 dark:ring-blue-400/20',
                'sky' => 'bg-sky-50 text-sky-600 ring-sky-100 dark:bg-sky-400/10 dark:text-sky-300 dark:ring-sky-400/20',
                'slate' => 'bg-slate-100 text-slate-600 ring-slate-200 dark:bg-white/[0.06] dark:text-fg-dim dark:ring-white/[0.1]',
                'amber' => 'bg-amber-50 text-amber-600 ring-amber-100 dark:bg-amber-400/10 dark:text-amber-300 dark:ring-amber-400/20',
                'emerald' => 'bg-emerald-50 text-emerald-600 ring-emerald-100 dark:bg-emerald-400/10 dark:text-emerald-300 dark:ring-emerald-400/20',
            ];
        @endphp

        {{-- One big box with what matters now, and small ones around it. --}}
        <div class="mb-0! grid min-w-0 grid-cols-1 gap-3 xl:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)]" data-dashboard-bento>
            <section class="mb-0! flex min-w-0 flex-col gap-5 rounded-2xl border border-neutral-200 bg-white p-4 sm:p-5 dark:border-white/[0.08] dark:bg-white/[0.025]">
                @if ($attentionRows->isNotEmpty())
                    <div class="min-w-0 scroll-mt-24" id="needs-attention" data-needs-attention>
                        <h2 class="mb-1 text-[15px]! font-semibold! text-black dark:text-fg">{{ $needsLookCount > 0 ? __('Needs attention') : __('Starting') }}</h2>
                        <div class="divide-y divide-neutral-900/[0.07] dark:divide-white/[0.08]">
                            @foreach ($attentionRows->take($attentionLimit) as $row)
                                <div class="flex min-w-0 items-center gap-3 py-2.5" wire:key="attention-{{ $row['uuid'] }}">
                                    <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-neutral-100 text-neutral-500 dark:bg-white/[0.05] dark:text-fg-dim">
                                        <x-reicon name="{{ $row['kind'] === 'service' ? 'projects' : 'servers' }}" class="size-4" />
                                    </span>
                                    <a href="{{ $row['url'] }}" {{ wireNavigate() }} class="min-w-0 flex-1 hover:no-underline">
                                        <span class="block truncate text-[13px] font-medium text-black dark:text-fg" title="{{ $row['raw_name'] }}">{{ $row['name'] }}</span>
                                        <span class="block truncate text-[12px] text-neutral-500 dark:text-fg-faint">{{ $row['project'] }}, {{ $row['environment'] }}</span>
                                        <span class="mt-0.5 flex items-center gap-1.5 text-[12px] text-neutral-600 sm:hidden dark:text-fg-dim" data-mobile-state>
                                            <span class="size-1.5 shrink-0 rounded-full {{ $stateDot[$row['state']] }}"></span>{{ $stateLabel[$row['state']] }}
                                        </span>
                                    </a>
                                    <span class="hidden shrink-0 items-center gap-1.5 text-[12px] text-neutral-600 sm:inline-flex dark:text-fg-dim">
                                        <span class="size-1.5 rounded-full {{ $stateDot[$row['state']] }}"></span>{{ $stateLabel[$row['state']] }}
                                    </span>
                                    @if ($row['state'] === 'stopped')
                                        <button type="button" class="button shrink-0" wire:click="startResource('{{ $row['kind'] }}', '{{ $row['uuid'] }}')"
                                            wire:loading.attr="disabled" wire:target="startResource('{{ $row['kind'] }}', '{{ $row['uuid'] }}')">
                                            <x-reicon name="play-circle" class="size-3.5" />
                                            {{ __('Start') }}
                                        </button>
                                    @else
                                        <a href="{{ $row['url'] }}" {{ wireNavigate() }} class="button shrink-0">{{ __('Open') }}</a>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                        @if ($attentionRows->count() > $attentionLimit)
                            <p class="pt-1 text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('And :count more, inside your projects.', ['count' => $attentionRows->count() - $attentionLimit]) }}</p>
                        @endif
                    </div>
                @endif

                <div class="flex min-w-0 flex-1 flex-col">
                    <div class="mb-1 flex items-center justify-between gap-4">
                        <h2 class="text-[15px]! font-semibold! text-black dark:text-fg">{{ __('Projects') }}</h2>
                        @if ($projects->isNotEmpty())
                            <a href="{{ route('project.index') }}" {{ wireNavigate() }}
                                class="inline-flex shrink-0 items-center gap-1 text-[13px] font-medium text-blue-600 hover:text-blue-700 dark:text-sky-300 dark:hover:text-sky-200">
                                {{ $projects->count() > $dashboardProjects->count() ? __('View all projects').' ('.$projects->count().')' : __('View all projects') }}
                                <x-reicon name="arrow-right" class="size-3" />
                            </a>
                        @endif
                    </div>

                    @if ($dashboardProjects->isEmpty())
                        <div class="flex flex-1 flex-col items-center justify-center px-4 py-8 text-center">
                            <p class="text-[14px] font-semibold text-black dark:text-fg">{{ __('No projects yet') }}</p>
                            <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">{{ __('Use New to create your first deployment workspace.') }}</p>
                        </div>
                    @else
                        <div class="divide-y divide-neutral-900/[0.07] dark:divide-white/[0.08]">
                            @foreach ($dashboardProjects as $project)
                                @php
                                    $firstEnvironment = $project->environments->first();
                                    $projectRows = $resourceRowsByProject[$project->id] ?? collect();
                                @endphp
                                <article class="group relative flex min-w-0 items-center gap-3 py-3"
                                    wire:key="dashboard-project-{{ $project->uuid }}">
                                    <a href="{{ $project->navigateTo() }}" {{ wireNavigate() }} class="absolute inset-0 rounded-lg"
                                        aria-label="Open {{ $project->name }}"></a>
                                    <span class="flex size-9 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-blue-50 text-blue-600 dark:bg-blue-500/10 dark:text-blue-300">
                                        @if ($project->icon_path)
                                            <img src="{{ route('project.icon', ['project_uuid' => $project->uuid, 'v' => $project->updated_at->timestamp]) }}"
                                                alt="{{ $project->name }} icon" class="h-full w-full object-cover">
                                        @else
                                            <x-reicon name="projects" class="size-4" />
                                        @endif
                                    </span>
                                    <div class="min-w-0 flex-1">
                                        <h3 class="text-[14px]! leading-5! font-semibold! group-hover:underline feature-tile-title break-words text-black dark:text-fg">{{ $project->name }}</h3>
                                        <p class="text-[12px] feature-tile-copy break-words text-neutral-500 dark:text-fg-faint">{{ $project->description ?: __('No description') }}</p>
                                    </div>
                                    @if ($projectRows->isNotEmpty())
                                        <div class="relative z-10 flex max-w-[45%] flex-wrap justify-end gap-1.5" data-project-resource-dots>
                                            @foreach ($projectRows->take(3) as $row)
                                                <a href="{{ $row['url'] }}" {{ wireNavigate() }} title="{{ $row['raw_name'] }}: {{ $stateLabel[$row['state']] }}"
                                                    class="inline-flex max-w-full items-center gap-1.5 rounded-md bg-neutral-900/[0.05] px-2 py-0.5 text-[12px] text-neutral-600 hover:no-underline hover:text-black dark:bg-white/[0.07] dark:text-fg-dim dark:hover:text-fg">
                                                    <span class="size-1.5 shrink-0 rounded-full {{ $stateDot[$row['state']] }}"></span>
                                                    <span class="truncate">{{ $row['name'] }}</span>
                                                </a>
                                            @endforeach
                                            @if ($projectRows->count() > 3)
                                                <span class="px-1 text-[12px] text-neutral-500 dark:text-fg-faint">+{{ $projectRows->count() - 3 }}</span>
                                            @endif
                                        </div>
                                    @elseif ($firstEnvironment)
                                        @can('createAnyResource')
                                            <a href="{{ route('project.resource.create', ['project_uuid' => $project->uuid, 'environment_uuid' => $firstEnvironment->uuid]) }}"
                                                {{ wireNavigate() }} class="button relative z-10 shrink-0">
                                                <x-reicon name="plus" class="size-3" />
                                                {{ __('Add resource') }}
                                            </a>
                                        @endcan
                                    @endif
                                </article>
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>

            <section @class(['mb-0! grid min-w-0 auto-rows-fr grid-cols-2 gap-3 xl:grid-cols-2', 'md:grid-cols-4' => count($statCards) === 4])
                aria-label="{{ __('Status') }}" data-status-strip>
                @foreach ($statCards as $card)
                    <div class="gc-stat flex min-w-0 flex-col gap-3 rounded-2xl border border-neutral-200 bg-white p-4 dark:border-white/[0.08] dark:bg-white/[0.025]">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-xl ring-1 {{ $statTone[$card['tone']] }}">
                            <x-reicon name="{{ $card['icon'] }}" class="size-5" />
                        </span>
                        <div class="min-w-0">
                            <p class="text-[13px] text-neutral-500 dark:text-fg-faint">{{ $card['label'] }}</p>
                            <p @class(['break-words font-semibold leading-tight tabular-nums text-black dark:text-fg', 'text-lg' => $card['isText'] ?? false, 'text-2xl' => ! ($card['isText'] ?? false)])>
                                {{ $card['value'] }}@if ($card['suffix'])<span class="text-[13px] font-medium text-neutral-500 dark:text-fg-faint"> {{ $card['suffix'] }}</span>@endif
                            </p>
                            @if ($card['detail'])
                                <p class="mt-1 text-[12px] leading-4 text-neutral-500 dark:text-fg-dim">{{ $card['detail'] }}</p>
                            @endif
                        </div>
                        @if ($card['href'])
                            <a href="{{ $card['href'] }}" @if (! str_starts_with($card['href'], '#')) {{ wireNavigate() }} @endif
                                class="mt-auto inline-flex w-fit max-w-full items-center gap-1 text-[13px] font-medium text-blue-600 hover:text-blue-700 dark:text-sky-300 dark:hover:text-sky-200">
                                <span class="min-w-0 truncate">{{ $card['link'] }}</span>
                                <x-reicon name="arrow-right" class="size-3 shrink-0" />
                            </a>
                        @endif
                    </div>
                @endforeach
            </section>
        </div>

        @php
            $capacityServers = $showServers
                ? $servers->filter(fn ($server) => $server->isFunctional() && ! $server->isTransferredAway())->sortBy('name', SORT_NATURAL)
                : collect();
        @endphp
        @if ($capacityServers->isNotEmpty())
            <section class="mb-0! min-w-0" data-capacity-widget>
                <h2 class="mb-3 text-[15px]! font-semibold! text-black dark:text-fg">{{ __('Server capacity') }}</h2>
                <div class="divide-y divide-neutral-200 overflow-hidden rounded-xl border border-neutral-200 bg-white dark:divide-white/[0.08] dark:border-white/[0.08] dark:bg-white/[0.025]">
                    @foreach ($capacityServers->take($dashboardItemLimit) as $server)
                        <div class="grid min-w-0 gap-4 p-4 lg:grid-cols-[200px_minmax(0,1fr)] lg:items-center lg:gap-6" wire:key="capacity-{{ $server->uuid }}">
                            <a href="{{ route('server.show', ['server_uuid' => $server->uuid]) }}" {{ wireNavigate() }}
                                class="flex min-w-0 items-center gap-3 hover:no-underline">
                                <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-neutral-100 text-neutral-500 dark:bg-white/[0.05] dark:text-fg-dim">
                                    <x-reicon name="servers" class="size-4" />
                                </span>
                                <span class="truncate text-[13px] font-medium text-black dark:text-fg" title="{{ $server->name }}">{{ $server->name }}</span>
                            </a>
                            <livewire:server.capacity :server="$server" :key="'dashboard-capacity-'.$server->uuid" />
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        <livewire:dashboard.active-deployments />

        @if ($showServers)
        <section class="mb-0! min-w-0">
            <div class="mb-3 flex items-end justify-between gap-4">
                <div>
                    <h2 class="text-xl! leading-6! font-semibold! tracking-tight text-black dark:text-fg">
                        {{ __('Servers') }}
                    </h2>
                    <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-faint">
                        {{ __('Infrastructure available for deployments') }}
                    </p>
                </div>
                <a href="{{ route('server.index') }}" {{ wireNavigate() }}
                    class="inline-flex shrink-0 items-center gap-1 text-[12px] font-medium text-neutral-500 transition-colors hover:text-black dark:text-fg-dim dark:hover:text-fg">
                    {{ __('View all') }}
                    <x-reicon name="arrow-right" class="size-3" />
                </a>
            </div>

            @if ($dashboardServers->isEmpty())
                @cannot('create', App\Models\Server::class)
                    <x-empty title="{{ __('No servers assigned') }}"
                        description="{{ __('No servers are assigned yet. Contact an advisor to get access.') }}"
                        icon-name="servers" size="sm" />
                @elseif ($privateKeys->isEmpty())
                    <x-empty title="{{ __('A private key is required') }}"
                        description="{{ __('Add an SSH private key before connecting your first server.') }}"
                        icon-name="keys" size="sm">
                        @can('create', App\Models\PrivateKey::class)
                            <x-slot:contents>
                                <a href="{{ route('security.private-key.index') }}" {{ wireNavigate() }}
                                    class="button button-highlighted">
                                    <x-reicon name="plus" class="size-3.5" />
                                    {{ __('Add private key') }}
                                </a>
                            </x-slot:contents>
                        @endcan
                    </x-empty>
                @else
                    <x-empty title="{{ __('No servers yet') }}"
                        description="{{ __('Connect infrastructure for your deployments.') }}"
                        icon-name="servers" size="sm">
                        @can('create', App\Models\Server::class)
                            <x-slot:contents>
                                <a href="{{ route('server.create') }}" {{ wireNavigate() }}
                                    class="button button-highlighted">
                                    <x-reicon name="plus" class="size-3.5" />
                                    {{ __('New server') }}
                                </a>
                            </x-slot:contents>
                        @endcan
                    </x-empty>
                @endif
            @else
                <div class="grid min-w-0 grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3" data-crystal-shift>
                    @foreach ($dashboardServers as $server)
                        @php
                            $proxyNeedsAttention = $server->proxySet() && ($server->proxy->status !== 'running' || $server->hasCurrentTraefikOutdatedInfo());
                            $sentinelNeedsAttention = $server->isSentinelEnabled() && ! $server->isSentinelLive();

                            [$serverStatus, $serverStatusType] = match (true) {
                                $server->settings->force_disabled => ['Disabled', 'error'],
                                ! $server->settings->is_reachable && ! $server->settings->is_usable => ['Unavailable', 'error'],
                                ! $server->settings->is_reachable => ['Unreachable', 'error'],
                                ! $server->settings->is_usable => ['Not ready', 'warning'],
                                $proxyNeedsAttention || $sentinelNeedsAttention => ['Attention required', 'warning'],
                                default => ['Ready', 'success'],
                            };
                        @endphp

                        <a href="{{ route('server.show', ['server_uuid' => $server->uuid]) }}"
                            {{ wireNavigate() }} aria-label="Open {{ $server->name }}"
                            class="feature-tile group relative flex min-w-0 flex-col rounded-xl border border-neutral-200 bg-white p-4 shadow-sm motion-tile hover:border-neutral-300 hover:shadow-md dark:border-white/[0.08] dark:bg-white/[0.025] dark:hover:border-white/[0.14]">
                            @if ($server->isMetricsEnabled())
                                <livewire:dashboard.server-metrics-chart :server="$server"
                                    :key="'dashboard-server-metrics-'.$server->uuid" />
                            @endif

                            <div class="relative z-10 flex min-w-0 items-start gap-3">
                                <div
                                    class="flex size-8 shrink-0 items-center justify-center rounded-lg border border-neutral-200 bg-neutral-50 text-neutral-500 dark:border-white/[0.1] dark:bg-white/[0.04] dark:text-fg-dim">
                                    <x-reicon name="servers" class="size-4" />
                                </div>
                                <div class="min-w-0 flex-1">
                                    <h3
                                        class="feature-tile-title truncate text-black dark:text-fg">
                                        {{ $server->name }}
                                    </h3>
                                    <p class="feature-tile-copy truncate text-neutral-500 dark:text-fg-faint">
                                        {{ $server->description ?: __('No description') }}
                                    </p>
                                </div>
                                @if ($serverStatusType !== 'success')
                                    <span data-tooltip="{{ $serverStatus }}"
                                        aria-label="Server status: {{ $serverStatus }}"
                                        @class([
                                            'flex size-6 shrink-0 items-center justify-center rounded-md',
                                            'text-orange-500 dark:text-amber-300' => $serverStatusType === 'warning',
                                            'text-red-500 dark:text-red-400' => $serverStatusType === 'error',
                                        ])>
                                        <x-reicon name="alert-triangle" class="size-4" />
                                    </span>
                                @endif
                            </div>
                        </a>
                    @endforeach
                </div>
            @endif
        </section>
        @endif
    </div>
</div>
