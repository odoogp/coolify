@php
    $team = auth()->user()?->currentTeam();
    $projectUuid = request()->route('project_uuid');
    $environmentUuid = request()->route('environment_uuid');
    $currentProject = $projectUuid && $team ? $team->projects()->where('uuid', $projectUuid)->first() : null;
    $environments = $currentProject ? $currentProject->environments()->get() : collect();
    $currentEnvironment = $environmentUuid ? $environments->firstWhere('uuid', $environmentUuid) : null;
    $odooProject = (bool) $currentProject?->odooProfile()->exists();
    // Shared variables also carry a project in the URL, but belong to Settings.
    $inSharedVariables = request()->routeIs('shared-variables.*');
    $trail = \App\Support\WorkspaceNavigation::trail();
    $applicationUuid = request()->route('application_uuid');
    $currentApplication = $currentEnvironment && $applicationUuid
        ? $currentEnvironment->applications()->where('uuid', $applicationUuid)->first()
        : null;
    $databaseUuid = request()->route('database_uuid');
    $currentDatabase = $currentEnvironment && $databaseUuid
        ? $currentEnvironment->databases()->firstWhere('uuid', $databaseUuid)
        : null;
    $serviceUuid = request()->route('service_uuid');
    $currentService = $currentEnvironment && $serviceUuid
        ? $currentEnvironment->services()->where('uuid', $serviceUuid)->first()
        : null;
    $currentResource = $currentApplication ?? $currentDatabase ?? $currentService;
    $projectHref = $currentProject
        ? route($inSharedVariables ? 'shared-variables.project.show' : 'project.show', ['project_uuid' => $currentProject->uuid])
        : null;
    $environmentLink = fn ($environment): string => match (true) {
        $inSharedVariables => route('shared-variables.environment.show', ['project_uuid' => $currentProject->uuid, 'environment_uuid' => $environment->uuid]),
        $odooProject => route('project.show', ['project_uuid' => $currentProject->uuid, 'environment' => $environment->uuid]),
        default => route('project.resource.index', ['project_uuid' => $currentProject->uuid, 'environment_uuid' => $environment->uuid]),
    };
    $routeName = (string) request()->route()?->getName();
    $currentSection = $odooProject && $currentEnvironment
        ? match (true) {
            $routeName === 'project.service.configuration' => request()->query('odooPanel') === 'github' ? 'GitHub' : __('General'),
            $routeName === 'project.service.deployments' => __('Deployments'),
            $routeName === 'project.service.domains' => __('Domains'),
            $routeName === 'project.service.logs' => __('Runtime Logs'),
            $routeName === 'project.service.command' => __('Terminal'),
            $routeName === 'project.service.resources' => __('Resources'),
            $routeName === 'project.service.environment-variables' => __('Environment Variables'),
            $routeName === 'project.service.storages' => __('Persistent Storage'),
            str_starts_with($routeName, 'project.service.scheduled-tasks') => __('Scheduled Tasks'),
            $routeName === 'project.service.webhooks' => __('Webhooks'),
            $routeName === 'project.service.resource-operations' => __('Resource Operations'),
            $routeName === 'project.service.tags' => __('Tags'),
            $routeName === 'project.service.danger' => __('Danger Zone'),
            $routeName === 'project.odoo.migrate' => __('Migrate'),
            $routeName === 'project.odoo.backups',
            str_contains($routeName, 'backup') => __('Backups'),
            default => null,
        }
        : null;
    $resourceItems = $currentResource && ! $odooProject
        ? collect()
            ->concat($currentEnvironment->applications->map(fn ($application) => [
                'type' => 'application',
                'resource' => $application,
            ]))
            ->concat($currentEnvironment->databases()->map(fn ($database) => [
                'type' => 'database',
                'resource' => $database,
            ]))
            ->concat($currentEnvironment->services->map(fn ($service) => [
                'type' => 'service',
                'resource' => $service,
            ]))
            ->sortBy(fn ($item) => strtolower($item['resource']->name))
            ->map(fn ($item) => [
                'label' => $item['resource']->name,
                'href' => match ($item['type']) {
                    'application' => route('project.application.configuration', [
                        'project_uuid' => $currentProject->uuid,
                        'environment_uuid' => $currentEnvironment->uuid,
                        'application_uuid' => $item['resource']->uuid,
                    ]),
                    'database' => route('project.database.configuration', [
                        'project_uuid' => $currentProject->uuid,
                        'environment_uuid' => $currentEnvironment->uuid,
                        'database_uuid' => $item['resource']->uuid,
                    ]),
                    'service' => route('project.service.configuration', [
                        'project_uuid' => $currentProject->uuid,
                        'environment_uuid' => $currentEnvironment->uuid,
                        'service_uuid' => $item['resource']->uuid,
                    ]),
                },
                'active' => $item['resource']->uuid === $currentResource?->uuid,
            ])
            ->values()
        : collect();
    $storageUuid = request()->route('storage_uuid');
    $storages = $storageUuid && $team ? \App\Models\S3Storage::ownedByCurrentTeam()->orderBy('name')->get() : collect();
    $currentStorage = $storages->firstWhere('uuid', $storageUuid);
    $githubAppUuid = request()->route('github_app_uuid');
    $gitlabAppUuid = request()->route('gitlab_app_uuid');
    $sourceUuid = $githubAppUuid ?? $gitlabAppUuid;
    $sources = $sourceUuid && $team ? $team->sources()->sortBy('name')->values() : collect();
    $currentSource = $sources->firstWhere('uuid', $sourceUuid);
    $destinationUuid = request()->route('destination_uuid');
    $destinations = $destinationUuid && $team
        ? \App\Models\Server::isUsable()
            ->with(['standaloneDockers', 'swarmDockers'])
            ->get()
            ->flatMap(fn ($server) => $server->standaloneDockers->concat($server->swarmDockers))
            ->sortBy('name')
            ->values()
        : collect();
    $currentDestination = $destinations->firstWhere('uuid', $destinationUuid);
    $tagName = request()->route('tagName');
    $tags = $tagName && $team
        ? \App\Models\Tag::ownedByCurrentTeam()->orderBy('name')->get()->unique('name')->values()
        : collect();
    $currentTag = $tags->firstWhere('name', $tagName);
    $linkClass = 'inline-flex h-8 min-w-0 items-center rounded-md px-2 opacity-70 transition-[background-color,opacity] hover:bg-neutral-100 hover:opacity-100 hover:no-underline dark:hover:bg-white/[0.05]';
    $hasDetail = $currentProject || $currentStorage || $currentDestination || $currentSource || $currentTag;
@endphp
<div class="flex min-w-0 items-center gap-0.5 text-[13px]">
    {{-- Main pages show nothing here: the sidebar already says where you are. --}}
    @if ($trail)
        <a href="{{ $trail['href'] }}" {{ wireNavigate() }} data-breadcrumb-link="area" class="{{ $linkClass }}">
            <span class="min-w-0 truncate font-semibold text-black dark:text-fg">{{ $trail['label'] }}</span>
        </a>
        <span class="shrink-0 px-0.5 text-neutral-300 dark:text-fg-faint">/</span>
        @if ($hasDetail)
            <a href="{{ $trail['item']['href'] }}" {{ wireNavigate() }} data-breadcrumb-link="list" class="{{ $linkClass }}">
                <span class="min-w-0 truncate font-semibold text-black dark:text-fg">{{ $trail['item']['label'] }}</span>
            </a>
        @else
            <span data-breadcrumb-current aria-current="page" class="min-w-0 truncate px-2 font-semibold text-black dark:text-fg">{{ $trail['item']['label'] }}</span>
        @endif
    @elseif ($currentProject)
        <a href="{{ route('project.index') }}" {{ wireNavigate() }} data-breadcrumb-link="area" class="{{ $linkClass }}">
            <span class="min-w-0 truncate font-semibold text-black dark:text-fg">{{ __('Projects') }}</span>
        </a>
    @elseif (request()->route('server_uuid'))
        {{-- The server name docks right after this from livewire/server/navbar. --}}
        <a href="{{ route('server.index') }}" {{ wireNavigate() }} data-breadcrumb-link="area" class="{{ $linkClass }}">
            <span class="min-w-0 truncate font-semibold text-black dark:text-fg">{{ __('Servers') }}</span>
        </a>
    @endif

    @if ($currentStorage)
        <x-breadcrumb-switcher title="{{ __('S3 Storage') }}" :label="$currentStorage->name" :items="$storages->map(fn ($storage) => [
            'label' => $storage->name,
            'href' => route('storage.show', ['storage_uuid' => $storage->uuid]),
            'active' => $storage->uuid === $currentStorage->uuid,
        ])">
            <x-slot:meta>
                <span class="inline-flex h-[22px] shrink-0 items-center gap-1.5 rounded-full border border-neutral-200 bg-neutral-100 px-2.5 text-xs font-medium text-black dark:border-white/[0.12] dark:bg-white/[0.08] dark:text-fg"
                    x-data="{ usable: @js((bool) $currentStorage->is_usable) }"
                    @storage-status-changed.window="usable = $event.detail.isUsable">
                    <span class="size-1.5 rounded-full" :class="usable ? 'bg-[#3fb950]' : 'bg-red-500'"></span>
                    <span x-text="usable ? @js(__('Connected')) : @js(__('Not usable'))"></span>
                </span>
            </x-slot:meta>
        </x-breadcrumb-switcher>
    @endif

    @if ($currentSource)
        @php
            $sourceConnected = $currentSource instanceof \App\Models\GithubApp
                ? filled($currentSource->installation_id)
                : filled($currentSource->access_token);
        @endphp
        <x-breadcrumb-switcher title="{{ __('Sources') }}" :label="$currentSource->name ?: 'Source'" :items="$sources->map(fn ($source) => [
            'label' => $source->name ?: class_basename($source),
            'href' => $source instanceof \App\Models\GithubApp
                ? route('source.github.show', ['github_app_uuid' => $source->uuid])
                : route('source.gitlab.show', ['gitlab_app_uuid' => $source->uuid]),
            'active' => $source->getMorphClass() === $currentSource->getMorphClass() && $source->uuid === $currentSource->uuid,
        ])">
            <x-slot:meta>
                <span class="inline-flex h-[22px] shrink-0 items-center gap-1.5 rounded-full border border-neutral-200 bg-neutral-100 px-2.5 text-xs font-medium text-black dark:border-white/[0.12] dark:bg-white/[0.08] dark:text-fg">
                <span @class([
                    'size-1.5 rounded-full',
                    'bg-[#3fb950]' => $sourceConnected,
                    'bg-amber-400' => ! $sourceConnected,
                ])></span>
                    {{ $sourceConnected ? __('Connected') : __('Setup incomplete') }}
                </span>
            </x-slot:meta>
        </x-breadcrumb-switcher>
    @endif

    @if ($currentDestination)
        <x-breadcrumb-switcher title="{{ __('Destinations') }}" :label="$currentDestination->name" :items="$destinations->map(fn ($destination) => [
            'label' => $destination->name,
            'href' => route('destination.show', ['destination_uuid' => $destination->uuid]),
            'active' => $destination->getMorphClass() === $currentDestination->getMorphClass() && $destination->uuid === $currentDestination->uuid,
        ])">
            <x-slot:meta>
                <span class="inline-flex h-[22px] shrink-0 items-center gap-1.5 rounded-full border border-neutral-200 bg-neutral-100 px-2.5 text-xs font-medium text-black dark:border-white/[0.12] dark:bg-white/[0.08] dark:text-fg">
                <span @class([
                    'size-1.5 rounded-full',
                    'bg-[#3fb950]' => $currentDestination->getMorphClass() === 'App\\Models\\StandaloneDocker',
                    'bg-amber-400' => $currentDestination->getMorphClass() !== 'App\\Models\\StandaloneDocker',
                ])></span>
                    {{ $currentDestination->getMorphClass() === 'App\\Models\\StandaloneDocker' ? __('Docker') : __('Deprecated') }}
                </span>
            </x-slot:meta>
        </x-breadcrumb-switcher>
    @endif

    @if ($currentTag)
        <x-breadcrumb-switcher title="{{ __('Tags') }}" :label="$currentTag->name" :items="collect([[
            'label' => __('All tags'),
            'href' => route('tags.show'),
            'active' => false,
        ]])->concat($tags->map(fn ($tag) => [
            'label' => $tag->name,
            'href' => route('tags.show', ['tagName' => $tag->name]),
            'active' => $tag->name === $currentTag->name,
        ]))" />
    @endif

    @if ($currentProject)
        <span class="shrink-0 px-0.5 text-neutral-300 dark:text-fg-faint">/</span>
        <a href="{{ $projectHref }}" {{ wireNavigate() }} data-breadcrumb-link="project" class="{{ $linkClass }}">
            <span class="min-w-0 truncate font-semibold text-black dark:text-fg">{{ $currentProject->name }}</span>
        </a>
    @endif

    @if ($currentProject && $currentEnvironment)
        <span class="shrink-0 px-0.5 text-neutral-300 dark:text-fg-faint">/</span>
        {{-- The environment is the only step that can be switched in place. --}}
        <div class="relative min-w-0 shrink" x-data="{ open: false }" @keydown.escape.window="open = false">
            <div class="flex min-w-0 items-center" @click.outside="open = false">
                <a href="{{ $environmentLink($currentEnvironment) }}" {{ wireNavigate() }} data-breadcrumb-link="environment" class="{{ $linkClass }}">
                    <span class="min-w-0 truncate font-semibold text-black dark:text-fg">{{ $currentEnvironment->name }}</span>
                </a>
                @if ($environments->count() > 1)
                    <button type="button" @click="open = !open" :aria-expanded="open" data-switch-environment
                        title="{{ __('Switch environment') }}" aria-label="{{ __('Switch environment') }}"
                        class="flex h-8 shrink-0 items-center rounded-md px-1 opacity-70 transition-[background-color,opacity] hover:bg-neutral-100 hover:opacity-100 dark:hover:bg-white/[0.05]">
                        <x-reicon name="chevron-down" class="size-3 text-neutral-500 dark:text-fg-dim" />
                    </button>
                @endif
            </div>
            @if ($environments->count() > 1)
                <div x-show="open" x-cloak x-transition.opacity.duration.120ms
                    class="listbox-panel scrollbar left-0! z-[90]! max-h-80! min-w-52 max-w-72">
                    @foreach ($environments as $environment)
                        <a href="{{ $environmentLink($environment) }}" {{ wireNavigate() }} @click="open = false"
                            class="listbox-option {{ $environment->uuid === $currentEnvironment->uuid ? 'bg-neutral-100 font-medium text-black dark:bg-white/[0.07] dark:text-fg' : '' }}">
                            <span class="min-w-0 flex-1 truncate">{{ $environment->name }}</span>
                        </a>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    @if ($currentSection)
        <span class="shrink-0 text-neutral-300 dark:text-fg-faint px-0.5">/</span>
        <span data-breadcrumb-current aria-current="page" class="min-w-0 truncate px-2 font-semibold text-black dark:text-fg">{{ $currentSection }}</span>
    @endif

    @if ($currentResource && ! $odooProject)
        <x-breadcrumb-switcher title="{{ __('Resources') }}" :label="$currentResource->name" :items="$resourceItems">
            <x-slot:meta>
                @if ($currentApplication)
                    <livewire:project.application.status :application="$currentApplication"
                        :wire:key="'application-status-'.$currentApplication->uuid" />
                @elseif ($currentDatabase)
                    <livewire:project.database.status :database="$currentDatabase"
                        :wire:key="'database-status-'.$currentDatabase->uuid" />
                @else
                    <livewire:project.service.status :service="$currentService"
                        :wire:key="'service-status-'.$currentService->uuid" />
                @endif
            </x-slot:meta>
        </x-breadcrumb-switcher>
    @endif
</div>
