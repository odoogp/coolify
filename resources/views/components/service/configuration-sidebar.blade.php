@props(['service', 'currentRoute', 'panel' => null])

@php
    $service->loadMissing('environment.project.odooProfile');
    $odooIsOdoo = $service->supportsOdooJupyter();
    $serviceRouteParameters = [
        'project_uuid' => $service->environment->project->uuid,
        'environment_uuid' => $service->environment->uuid,
        'service_uuid' => $service->uuid,
    ];
    $odooEnvParameters = [
        'project_uuid' => $serviceRouteParameters['project_uuid'],
        'environment_uuid' => $serviceRouteParameters['environment_uuid'],
    ];
    $backupsRoute = $odooIsOdoo ? 'project.odoo.backups' : 'project.service.volume-backups.index';
    $canMigrate = $odooIsOdoo
        && $service->environment?->project?->odooProfile !== null
        && auth()->user()?->can('update', $service->environment->project);
    $clientOdooNav = $odooIsOdoo && ! isInstanceOwner();

    $configurationItems = collect([
        ['label' => __('Deployments'), 'route' => 'project.service.deployments', 'icon' => 'time-back', 'visible' => $odooIsOdoo],
        ['label' => __('General'), 'route' => 'project.service.configuration', 'icon' => 'settings'],
        ['label' => __('Domains'), 'route' => 'project.service.domains', 'icon' => 'globe'],
        ['label' => __('Keys'), 'route' => 'project.environment.keys', 'icon' => 'keys'],
        ['label' => __('Environment Variables'), 'route' => 'project.service.environment-variables', 'icon' => 'variables', 'hasWarning' => ! $service->isDeployable],
        ['label' => __('Persistent Storage'), 'route' => 'project.service.storages', 'icon' => 'storages'],
        ['label' => __('Migrate'), 'route' => 'project.odoo.migrate', 'icon' => 'layers', 'visible' => $canMigrate],
        ['label' => __('Backups'), 'route' => $backupsRoute, 'icon' => 'database'],
        ['label' => __('Runtime Logs'), 'route' => 'project.service.logs', 'icon' => 'unordered-list', 'navigate' => false],
        ['label' => __('Terminal'), 'route' => 'project.service.command', 'icon' => 'browser-terminal', 'navigate' => false, 'visible' => auth()->user()?->canOpenTerminal($service)],
        ['label' => __('Scheduled Tasks'), 'route' => 'project.service.scheduled-tasks.show', 'icon' => 'calendar'],
        ['label' => __('Webhooks'), 'route' => 'project.service.webhooks', 'icon' => 'notifications'],
        ['label' => __('Resource Operations'), 'route' => 'project.service.resource-operations', 'icon' => 'server-update'],
        ['label' => __('Tags'), 'route' => 'project.service.tags', 'icon' => 'tags'],
        ['label' => __('Danger Zone'), 'route' => 'project.service.danger', 'icon' => 'shield-alert'],
    ])->filter(fn (array $item): bool => $item['visible'] ?? true)
        ->when($clientOdooNav, fn ($items) => $items->filter(fn (array $item): bool => in_array($item['route'], [
            'project.service.deployments',
            'project.service.configuration',
            'project.environment.keys',
            'project.odoo.migrate',
            'project.odoo.backups',
            'project.service.logs',
            'project.service.command',
            'project.service.danger',
        ], true)))
        ->map(fn (array $item): array => [
            ...$item,
            'active' => $currentRoute === $item['route']
                || ($item['route'] === 'project.service.scheduled-tasks.show'
                    && str($currentRoute)->startsWith('project.service.scheduled-tasks'))
                || ($item['route'] === 'project.service.volume-backups.index'
                    && str($currentRoute)->startsWith('project.service.volume-backups'))
                || ($item['route'] === 'project.odoo.backups' && $currentRoute === 'project.odoo.backups')
                || ($item['route'] === 'project.odoo.migrate' && $currentRoute === 'project.odoo.migrate')
                || ($item['route'] === 'project.environment.keys' && $currentRoute === 'project.environment.keys'),
        ]);

    $menuGroups = $clientOdooNav
        ? [
            'Updates' => ['Deployments'],
            'Settings' => ['General', 'Keys'],
            'Observe & troubleshoot' => ['Runtime Logs', 'Terminal'],
            'Automation' => ['Migrate', 'Backups'],
            'Operations' => ['Danger Zone'],
        ]
        : [
            'Updates' => ['Deployments'],
            'Settings' => ['General', 'Domains', 'Keys', 'Environment Variables', 'Persistent Storage'],
            'Observe & troubleshoot' => ['Runtime Logs', 'Terminal'],
            'Automation' => ['Migrate', 'Scheduled Tasks', 'Webhooks', 'Backups'],
            'Operations' => ['Resource Operations', 'Tags', 'Danger Zone'],
        ];

    $groupedItems = collect($menuGroups)
        ->map(fn (array $labels) => collect($labels)
            ->map(fn (string $label) => $configurationItems->firstWhere('label', __($label))
                ?? $configurationItems->firstWhere('label', $label))
            ->filter()
            ->values())
        ->filter(fn ($items) => $items->isNotEmpty());
@endphp

@php
    $tabLink = function (array $item) use ($odooEnvParameters, $serviceRouteParameters): string {
        $parameters = in_array($item['route'], ['project.odoo.backups', 'project.odoo.migrate', 'project.environment.keys'], true)
            ? $odooEnvParameters
            : $serviceRouteParameters;

        return route($item['route'], [...$parameters, ...($item['query'] ?? [])]);
    };

    // Livewire updates lose the query string, so the configuration page passes its panel.
    $panel ??= request()->query('odooPanel');
    $tabItems = $configurationItems->values();
    if ($odooIsOdoo) {
        $odooPanels = collect([
            ['label' => __('GitHub'), 'route' => 'project.service.configuration', 'icon' => 'sources', 'query' => ['odooPanel' => 'github'], 'panel' => 'github'],
            isInstanceOwner()
                ? ['label' => __('Owner package'), 'route' => 'project.service.configuration', 'icon' => 'layers', 'query' => ['odooPanel' => 'owner-package'], 'panel' => 'owner-package']
                : null,
        ])->filter()->map(fn (array $item): array => [
            ...$item,
            'active' => $currentRoute === 'project.service.configuration' && $panel === $item['panel'],
        ]);
        $tabItems = $tabItems
            ->map(fn (array $item): array => $item['route'] === 'project.service.configuration'
                ? [...$item, 'active' => $item['active'] && ! in_array($panel, ['github', 'owner-package'], true)]
                : $item)
            ->concat($odooPanels);
    }

    /** One row of the most used pages; everything else waits under More. */
    $primaryRoutes = match (true) {
        $clientOdooNav => ['project.service.deployments', 'github', 'project.service.configuration', 'project.service.logs', 'project.odoo.backups'],
        $odooIsOdoo => ['project.service.deployments', 'github', 'project.service.configuration', 'project.service.domains', 'project.service.logs'],
        default => ['project.service.configuration', 'project.service.domains', 'project.service.environment-variables', 'project.service.logs', $backupsRoute],
    };
    $tabKey = fn (array $item): string => $item['panel'] ?? $item['route'];
    $primaryTabs = collect($primaryRoutes)
        ->map(fn (string $key) => $tabItems->first(fn (array $item): bool => $tabKey($item) === $key))
        ->filter()
        ->values();
    $moreTabs = $tabItems->reject(fn (array $item): bool => in_array($tabKey($item), $primaryRoutes, true))->values();
    $activeMore = $moreTabs->firstWhere('active', true);

    // A fixed way back to where the user came from: the Odoo overview of this environment, or its resource list.
    $backUrl = $odooIsOdoo
        ? route('project.show', ['project_uuid' => $odooEnvParameters['project_uuid'], 'environment' => $odooEnvParameters['environment_uuid']])
        : route('project.resource.index', $odooEnvParameters);
    $backLabel = (string) $service->environment->name;
@endphp

{{-- Service pages: one row of tabs (most used first) and a More menu for the rest. --}}
<nav aria-label="{{ __('Service settings') }}" data-service-tabs
    class="gc-tabs relative z-20 flex min-w-0 flex-wrap items-center gap-1 rounded-xl border border-neutral-200 bg-white p-1 dark:border-white/[0.08] dark:bg-white/[0.03] xl:col-span-full">
    <a href="{{ $backUrl }}" {{ wireNavigate() }} data-service-back
        title="{{ __('Back to :name', ['name' => $backLabel]) }}"
        class="inline-flex h-9 max-w-48 items-center gap-1.5 rounded-lg px-3 text-[13.5px] font-medium whitespace-nowrap text-neutral-600 transition-colors hover:bg-neutral-100 hover:text-black hover:no-underline dark:text-fg-dim dark:hover:bg-white/[0.06] dark:hover:text-fg">
        <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" /></svg>
        <span class="truncate">{{ $backLabel }}</span>
    </a>
    <span class="mx-0.5 h-5 w-px bg-neutral-200 dark:bg-white/[0.08]" aria-hidden="true"></span>
    @foreach ($primaryTabs as $tab)
        <a href="{{ $tabLink($tab) }}" @if ($tab['navigate'] ?? true) {{ wireNavigate() }} @endif
            @if ($tab['active']) aria-current="page" @endif
            @class([
                'gc-tab inline-flex h-9 items-center gap-2 rounded-lg px-3.5 text-[13.5px] font-medium whitespace-nowrap transition-colors hover:no-underline',
                'bg-neutral-900 text-white hover:text-white! dark:bg-white dark:text-neutral-900 dark:hover:text-neutral-900!' => $tab['active'],
                'text-neutral-600 hover:bg-neutral-100 hover:text-black dark:text-fg-dim dark:hover:bg-white/[0.06] dark:hover:text-fg' => ! $tab['active'],
            ])>
            <x-reicon :name="$tab['icon']" class="size-4 opacity-80" />
            {{ $tab['label'] }}
            @if ($tab['hasWarning'] ?? false)
                <span class="size-2 shrink-0 rounded-full bg-error" title="{{ __('Required environment variables missing') }}"></span>
            @endif
        </a>
    @endforeach
    @if ($moreTabs->isNotEmpty())
        <div class="relative" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false">
            <button type="button" @click="open = ! open" :aria-expanded="open.toString()" aria-haspopup="menu"
                @class([
                    'gc-tab inline-flex h-9 items-center gap-2 rounded-lg px-3.5 text-[13.5px] font-medium whitespace-nowrap transition-colors',
                    'bg-neutral-900 text-white hover:text-white dark:bg-white dark:text-neutral-900 dark:hover:text-neutral-900' => $activeMore,
                    'text-neutral-600 hover:bg-neutral-100 hover:text-black dark:text-fg-dim dark:hover:bg-white/[0.06] dark:hover:text-fg' => ! $activeMore,
                ])>
                {{ $activeMore ? $activeMore['label'] : __('More') }}
                @if ($moreTabs->contains(fn (array $item): bool => $item['hasWarning'] ?? false))
                    <span class="size-2 shrink-0 rounded-full bg-error" title="{{ __('Required environment variables missing') }}"></span>
                @endif
                <x-reicon name="chevron-down" class="size-3 opacity-70" />
            </button>
            <div x-cloak x-show="open" x-transition.origin.top.left role="menu"
                class="listbox-panel top-full! left-0! right-auto! mt-1! w-60! min-w-0!">
                @foreach ($moreTabs as $tab)
                    <a href="{{ $tabLink($tab) }}" role="menuitem" @if ($tab['navigate'] ?? true) {{ wireNavigate() }} @endif
                        @class(['listbox-option justify-start! gap-2.5! hover:no-underline', 'font-semibold' => $tab['active']])>
                        <x-reicon :name="$tab['icon']" class="size-3.5 opacity-70" />
                        <span class="flex-1">{{ $tab['label'] }}</span>
                        @if ($tab['hasWarning'] ?? false)
                            <span class="size-2 shrink-0 rounded-full bg-error"></span>
                        @endif
                    </a>
                @endforeach
            </div>
        </div>
    @endif
</nav>
