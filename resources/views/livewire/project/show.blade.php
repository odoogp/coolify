{{-- Fast poll while a launch/clone or a build (GitHub push) is in flight; slow safety net otherwise in case WebSockets drop. --}}
<div @if ($workRunning) wire:poll.2s="refreshCloneProgress" @elseif ($environmentsBusy) wire:poll.4s="refreshCloneProgress" @else wire:poll.30s.visible="refreshCloneProgress" @endif>
    <x-slot:title>
        {{ data_get_str($project, 'name')->limit(10) }} > {{ __('Environments') }} | {{ product_name() }}
    </x-slot>
    <div x-data="projectEnvironments()" class="w-full">
        <header class="mb-5 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0">
                <h1 class="truncate text-[24px]! leading-7! font-semibold! tracking-tight!">{{ $project->name }}</h1>
                <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">
                    @if ($project->odooProfile)
                        <span
                            x-text="`${environments.length} ${environments.length === 1 ? @js(__('branch')) : @js(__('branches'))}`"></span>
                        {{ __('in this project') }}
                        @if (filled($project->odooProfile->odoo_version))
                            · Odoo {{ $project->odooProfile->odoo_version }}
                        @endif
                    @else
                    <span
                        x-text="`${environments.length} ${environments.length === 1 ? @js(__('environment')) : @js(__('environments'))}`"></span>
                    {{ __('in this project') }}
                    @endif
                </p>
            </div>

            <div class="compact-actions flex w-fit shrink-0 flex-wrap items-center gap-2">
            @can('update', $project)
                    <a href="{{ route('project.edit', ['project_uuid' => $project->uuid]) }}"
                        {{ wireNavigate() }}
                        class="button"
                        title="{{ __('Project settings') }}"
                        aria-label="Open settings for {{ $project->name }}">
                        <x-reicon name="settings" class="size-3.5" />
                        {{ __('Settings') }}
                    </a>
            @endcan
            @can('createAnyResource')
                @if ($hasProduction || ! $project->odooProfile)
                    <x-modal-input title="{{ __('New') }}" :wireIgnore="false">
                        <x-slot:content>
                            <button type="button" class="button whitespace-nowrap button-highlighted">
                                <x-reicon name="plus" class="size-3.5" />
                                {{ __('New') }}
                            </button>
                        </x-slot:content>
                        <div class="flex flex-col gap-4">
                            @if ($needsServer)
                                <p class="text-[13px]">{{ __('Do you want to create a server?') }}</p>
                                @if ($canAddServer)
                                    <a href="{{ route('server.create') }}" class="button button-highlighted" {{ wireNavigate() }}>
                                        {{ __('Create a new server') }}
                                    </a>
                                @else
                                    <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
                                        {{ __('The owner has to add a server, or allow you to add servers, before you can create a project.') }}
                                    </p>
                                @endif
                            @else
                                @if ($projectServerLocked && filled($projectServerName))
                                    <p class="text-[13px] text-neutral-500 dark:text-fg-dim">
                                        {{ __('Runs on :server, the server already used by this project.', ['server' => $projectServerName]) }}
                                    </p>
                                @elseif ($serverChoices !== [])
                                    <x-forms.listbox id="serverId" portal
                                        label="{{ $hasOtherServers ? __('Which server should run this?') : __('Do you want to create a new server?') }}"
                                        :options="$serverChoices" />
                                @endif
                                {{-- Deferred (no live): GPSH — selecting only updates client value until Launch. --}}
                                <x-forms.searchable-listbox id="selectedService" label="{{ __('Service') }}" portal ignoreMorph
                                    searchPlaceholder="{{ __('Search the catalog') }}"
                                    emptyText="{{ __('No matching service') }}"
                                    :options="$serviceOptions" />
                                @include('livewire.project.partials.catalog-environment-role-fields', [
                                    'environmentRoleOptions' => $environmentRoleOptions,
                                ])
                                @if ($offersDuplicate)
                                    <button type="button" wire:key="offer-duplicate" data-offer-duplicate
                                        x-on:click="modalOpen = false; startDuplicateGuide()"
                                        class="flex w-full items-center justify-between gap-3 rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-left text-[13px] font-medium text-blue-700 hover:border-blue-300 dark:border-sky-400/25 dark:bg-sky-400/10 dark:text-sky-200 dark:hover:border-sky-400/40">
                                        {{ __('Are you looking to duplicate an environment?') }}
                                        <x-reicon name="arrow-right" class="size-3.5 shrink-0" />
                                    </button>
                                @endif
                                <x-forms.input id="environmentName" label="{{ __('Environment name') }}"
                                    placeholder="{{ __('e.g. main, cliente-a, staging-demo') }}" required />
                                <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
                                    {{ __('This is the display name on the project list. It is not the GitHub branch.') }}
                                </p>
                                @include('livewire.project.partials.catalog-version-fields', [
                                    'selectedService' => $selectedService,
                                    'versionOptions' => $versionOptions,
                                    'needsVersionChoice' => $needsVersionChoice,
                                    'lockedOdooVersion' => $lockedOdooVersion,
                                ])
                                <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
                                    {{ __('Creates a new environment for this service. Choose Production or Staging first. Pick the version when asked. Odoo may also ask for GitHub. Other catalog services open configuration on this project’s server.') }}
                                </p>
                                <footer class="flex flex-wrap items-center justify-end gap-2 border-t border-neutral-200 pt-4 dark:border-white/[0.08]">
                                    <x-forms.button type="button" wire:click="launchService" wire:target="launchService" isHighlighted>
                                        {{ __('Launch') }}
                                    </x-forms.button>
                                </footer>
                            @endif
                        </div>
                    </x-modal-input>
                @endif
            @endcan
            @can('update', $project)
                    @if ($project->odooProfile && ! $hasProduction)
                    <button type="button" class="button button-highlighted" wire:click="continueOdoo">
                        {{ __('Launch without GitHub') }}
                    </button>
                    @if ($odooGithubReady)
                    <button type="button" class="button" wire:click="continueOdoo(true)">
                        {{ __('Choose a repository') }}
                    </button>
                    @else
                    <button type="button" class="button" wire:click="connectOdooGithub">
                        {{ __('Connect GitHub') }}
                    </button>
                    @endif
                    @endif

                    @if (! $project->odooProfile)
                    <x-modal-input title="{{ __('New Environment') }}">
                        <x-slot:content>
                            <button type="button"
                                class="button button-highlighted">
                                <x-reicon name="plus" class="size-3.5" />
                                {{ __('New environment') }}
                            </button>
                        </x-slot:content>

                        <form class="space-y-4" wire:submit="submit">
                            <x-creation-quota :quota="$creationQuota" />
                            <x-forms.input placeholder="{{ __('staging') }}" id="name" label="{{ __('Name') }}" required />

                            <footer
                                class="flex justify-end border-t border-neutral-200 pt-4 dark:border-white/[0.08]">
                                <x-forms.button type="submit"
                                    defaultClass="button button-highlighted">
                                    {{ __('Create environment') }}
                                </x-forms.button>
                            </footer>
                        </form>
                    </x-modal-input>
                    @endif
            @endcan
                </div>
        </header>

        @if ($project->environments->isEmpty())
            <x-empty title="{{ __('No environments yet') }}"
                description="{{ $project->odooProfile ? __('Create the production environment and install Odoo. GitHub stays optional.') : __('Add an environment to start organizing this project\'s resources.') }}"
                icon-name="layers">
                @if ($project->odooProfile)
                    @can('update', $project)
                        <x-slot:contents>
                            <div class="compact-actions mt-4 flex flex-wrap justify-center gap-2">
                                <button type="button" class="button button-highlighted" wire:click="continueOdoo">
                                    {{ __('Launch without GitHub') }}
                                </button>
                                @if ($odooGithubReady)
                                    <button type="button" class="button" wire:click="continueOdoo(true)">
                                        {{ __('Choose a repository') }}
                                    </button>
                                @else
                                    <button type="button" class="button" wire:click="connectOdooGithub">
                                        {{ __('Connect GitHub') }}
                                    </button>
                                @endif
                            </div>
                        </x-slot:contents>
                    @endcan
                @endif
            </x-empty>
        @else
            <div class="mb-3 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="relative w-full sm:max-w-sm">
                    <x-reicon name="search"
                        class="pointer-events-none absolute top-1/2 left-2.5 z-10 size-3.5 -translate-y-1/2 text-neutral-400 dark:text-fg-faint" />
                    <input x-model.debounce.150ms="search" x-on:input="page = 1" type="search"
                        placeholder="{{ __('Search environments') }}"
                        class="h-8! w-full rounded-lg! border-neutral-200! bg-white! py-0! pr-8! pl-8! text-[12px]! shadow-none! placeholder:text-neutral-400 focus:border-accent! focus:ring-0! dark:border-white/[0.08]! dark:bg-white/[0.035]! dark:text-fg! dark:placeholder:text-fg-faint">
                    <button x-cloak x-show="search" x-on:click="search = ''; page = 1" type="button"
                        class="absolute top-1/2 right-2 flex size-5 -translate-y-1/2 items-center justify-center rounded text-neutral-400 transition-colors hover:bg-neutral-100 hover:text-black dark:text-fg-faint dark:hover:bg-white/[0.07] dark:hover:text-fg"
                        aria-label="{{ __('Clear search') }}">
                        <span class="text-sm leading-none">×</span>
                    </button>
                </div>

                <div class="compact-actions flex flex-wrap items-center gap-2">
                    <x-table.dropdown panel-class="w-48!">
                        <x-slot:trigger>
                            <button type="button" class="button" aria-haspopup="listbox" :aria-expanded="open">
                            <svg class="size-3.5 opacity-65" viewBox="0 0 24 24" fill="none"
                                aria-hidden="true">
                                <path d="M8 5v14m0 0-3-3m3 3 3-3M16 19V5m0 0-3 3m3-3 3 3"
                                    stroke="currentColor" stroke-width="1.7" stroke-linecap="round"
                                    stroke-linejoin="round" />
                            </svg>
                            {{ __('Sort') }}
                            </button>
                        </x-slot:trigger>
                            <template x-for="option in sortOptions" :key="option.value">
                                <button type="button"
                                    class="flex h-9 w-full items-center rounded-md px-2 text-left text-[12px] text-neutral-600 transition-colors hover:bg-neutral-100 hover:text-black dark:text-fg-dim dark:hover:bg-white/[0.06] dark:hover:text-fg"
                                    x-on:click="sortBy = option.value; close(); page = 1">
                                    <span class="flex-1" x-text="option.label"></span>
                                    <svg x-show="sortBy === option.value" class="size-3.5 text-warning"
                                        viewBox="0 0 12 12" fill="none" aria-hidden="true">
                                        <path d="m2.5 6.25 2.1 2.1 4.9-5" stroke="currentColor"
                                            stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" />
                                    </svg>
                                </button>
                            </template>
                    </x-table.dropdown>

                    <div
                        class="flex h-9 items-center rounded-lg border border-neutral-200 bg-white p-0.5 dark:border-white/[0.08] dark:bg-white/[0.06]">
                        <button type="button" x-on:click="setViewMode('table')"
                            class="flex size-7.5 items-center justify-center rounded-md transition-colors"
                            :class="viewMode === 'table'
                                ?
                                'control-selected' :
                                'text-neutral-400 hover:bg-neutral-100 hover:text-black dark:text-fg-faint dark:hover:bg-white/[0.06] dark:hover:text-fg'"
                            aria-label="{{ __('Table view') }}" title="{{ __('Table view') }}">
                            <x-reicon name="unordered-list" class="size-3.5" />
                        </button>
                        <button type="button" x-on:click="setViewMode('grid')"
                            class="flex size-7.5 items-center justify-center rounded-md transition-colors"
                            :class="viewMode === 'grid'
                                ?
                                'control-selected' :
                                'text-neutral-400 hover:bg-neutral-100 hover:text-black dark:text-fg-faint dark:hover:bg-white/[0.06] dark:hover:text-fg'"
                            aria-label="{{ __('Grid view') }}" title="{{ __('Grid view') }}">
                            <x-reicon name="grid" class="size-3.5" />
                        </button>
                    </div>
                </div>
            </div>

            {{-- Always present and keyed: when this bar came and went, the morph swapped the table with the grid. --}}
            <div wire:key="environment-selection" x-ref="selectionBar" x-show="viewMode === 'table' || selected" class="scroll-mt-24">
            @if ($selectedEnvironment)
                <div
                    class="mb-3 flex min-h-14 flex-col gap-3 rounded-xl border border-neutral-200 bg-white p-3 dark:border-white/[0.08] dark:bg-white/[0.025] sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1">
                        <p class="truncate text-[13px] font-semibold">{{ __('Selected: :name', ['name' => $selectedEnvironment->name]) }}</p>
                        <button type="button" class="shrink-0 text-[13px] font-medium text-blue-600 hover:underline dark:text-sky-300"
                            x-on:click="selectEnvironment(null)">
                            {{ __('Clear selection') }}
                        </button>
                        <p x-cloak x-show="duplicateGuide" role="status" class="text-[13px] text-neutral-500 dark:text-fg-dim">
                            {{ __('Now press Duplicate.') }}
                        </p>
                    </div>
                    <div class="compact-actions flex flex-wrap items-center gap-2">
                        @php
                            $selectedOdoo = $project->odooProfile
                                ? $selectedEnvironment->services->first(fn ($service) => $service->supportsOdooJupyter())
                                : null;
                            $openOdooUrl = $selectedOdoo instanceof \App\Models\Service && \App\Support\OdooGit::canOpen($selectedOdoo)
                                ? \App\Support\OdooGit::enterUrl($selectedOdoo)
                                : '';
                        @endphp
                        @unless (($activities[$selectedEnvironment->uuid] ?? null) || $cloneRunning)
                            @can('update', $project)
                                @if ($selectedOdoo || $selectedEnvironment->services->isNotEmpty())
                                    <button type="button" class="button button-highlighted" wire:click="openCloneWizard"
                                        x-on:click="duplicateGuide = false">
                                        {{ __('Clone') }}
                                    </button>
                                @endif
                            @endcan
                            @php
                                $selectedService = $selectedOdoo ?? $selectedEnvironment->services->first();
                            @endphp
                            <a class="button" {{ wireNavigate() }}
                                href="{{ $selectedService
                                    ? route('project.service.configuration', [
                                        'project_uuid' => $project->uuid,
                                        'environment_uuid' => $selectedEnvironment->uuid,
                                        'service_uuid' => $selectedService->uuid,
                                    ])
                                    : route('project.resource.index', [
                                        'project_uuid' => $project->uuid,
                                        'environment_uuid' => $selectedEnvironment->uuid,
                                    ]) }}">
                                {{ $selectedService ? __('Open environment') : __('Go to configuration') }}
                            </a>
                        @endunless
                        @if ($openOdooUrl !== '')
                            <livewire:project.odoo-connect :project-uuid="$project->uuid" :environment-uuid="$selectedEnvironment->uuid"
                                :service-uuid="$selectedOdoo->uuid" :key="'odoo-connect-'.$selectedOdoo->uuid" />
                        @endif
                    </div>
                </div>
                @if ($showCloneWizard)
                    {{-- Closes only when the press starts on the backdrop: picking a branch hides the list, and the release lands here. --}}
                    <div x-data="{ pressedBackdrop: false }"
                        x-on:mousedown.capture="pressedBackdrop = $event.target === $el"
                        x-on:click.self="if (pressedBackdrop) $wire.closeCloneWizard()"
                        class="fixed inset-0 z-99 flex items-center justify-center bg-black/50 p-4 backdrop-blur-[2px]">
                    <div
                        class="w-full max-w-lg space-y-3 rounded-xl border border-neutral-200 bg-white p-6 dark:border-white/[0.08] dark:bg-white/[0.025]">
                        <h2 class="text-base font-semibold">{{ __('Clone') }}</h2>
                        <p class="text-[13px] font-medium">
                            @if ($project->odooProfile)
                                {{ __('This copies the selected environment into a new one and starts Odoo. It copies the database and files, then neutralizes that copy. Choose whether the new environment is Production or Staging.') }}
                            @else
                                {{ __('This copies every service from the selected environment into a new one and starts them when the server is ready. Choose whether the new environment is Production or Staging.') }}
                            @endif
                        </p>
                        <div wire:init="loadCloneEstimate" class="rounded-xl border border-neutral-200 bg-neutral-50/80 p-3 text-[13px] dark:border-white/[0.08] dark:bg-white/[0.025]" data-clone-estimate>
                            @if ($cloneEstimate === null)
                                <p class="text-neutral-500 dark:text-fg-dim">{{ __('Calculating the space it needs') }}</p>
                            @elseif ($cloneEstimate === [])
                                <p class="text-neutral-500 dark:text-fg-dim">{{ __('We could not calculate the space it needs. Check the server capacity before you continue.') }}</p>
                            @else
                                <p>{{ __('This environment uses :size. After duplicating it, about :free of :total would be left on the server.', [
                                    'size' => formatBytes($cloneEstimate['size'], 1),
                                    'free' => formatBytes($cloneEstimate['free_after'], 1),
                                    'total' => formatBytes($cloneEstimate['total'], 1),
                                ]) }}</p>
                                @if ($cloneEstimate['is_tight'])
                                    <p class="mt-1 font-medium text-amber-700 dark:text-amber-300">{{ __('Space is tight. Free some up first, or the copy could fill the server.') }}</p>
                                @endif
                            @endif
                        </div>
                        @include('livewire.project.partials.catalog-environment-role-fields', [
                            'environmentRoleOptions' => $environmentRoleOptions,
                            'roleModel' => 'cloneEnvironmentRole',
                            'roleLabel' => __('New environment type'),
                        ])
                        @if ($cloneRepository !== '')
                            <div class="space-y-2 rounded-xl border border-neutral-200 bg-neutral-50/80 p-3 dark:border-white/[0.08] dark:bg-white/[0.025]">
                                <p class="text-sm font-medium">{{ __('GitHub branch') }}</p>
                                <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
                                    {{ __('Same repository (:repository). Each environment tracks its own branch — staging cannot reuse production’s branch.', ['repository' => $cloneRepository]) }}
                                </p>
                                <div class="flex flex-col gap-2 text-[13px]">
                                    <label class="inline-flex items-center gap-2">
                                        <input type="radio" wire:model.live="cloneBranchMode" value="create" class="rounded-full">
                                        {{ __('Create a new branch') }}
                                    </label>
                                    <label class="inline-flex items-center gap-2">
                                        <input type="radio" wire:model.live="cloneBranchMode" value="existing" class="rounded-full"
                                            @disabled($cloneBranches === [])>
                                        {{ __('Use an existing branch') }}
                                    </label>
                                </div>
                                @if ($cloneBranchMode === 'existing')
                                    <div class="max-w-sm">
                                        <x-forms.searchable-listbox id="stagingBranch" portal label="{{ __('Branch') }}"
                                            searchPlaceholder="{{ __('Search branches') }}"
                                            emptyText="{{ __('No matching branch') }}"
                                            :options="collect($cloneBranches)->map(fn (string $branch): array => ['value' => $branch, 'label' => $branch])->all()" />
                                    </div>
                                    <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
                                        {{ __('Staging will use the addons from that branch as they are. Production data is still copied and neutralized.') }}
                                    </p>
                                @else
                                    <div class="max-w-sm">
                                        <x-forms.input id="stagingBranch" label="{{ __('New branch name') }}"
                                            placeholder="{{ \App\Domain\Odoo\OdooStaging::nextName($project) }}" />
                                    </div>
                                    <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
                                        @if (filled($productionGitBranch))
                                            {{ __('Created from production’s branch :branch.', ['branch' => $productionGitBranch]) }}
                                        @else
                                            {{ __('Created from the repository default branch.') }}
                                        @endif
                                    </p>
                                @endif
                                <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
                                    {{ __('Already used: :branches.', ['branches' => $usedBranches === [] ? '—' : implode(', ', $usedBranches)]) }}
                                </p>
                            </div>
                            @if ($cloneBranchMode === 'create')
                                <label class="flex items-center gap-2 text-[13px]">
                                    <input type="radio" wire:model.live="cloneAddons" value="copy" class="rounded-full">
                                    {{ __('Copy addons') }}
                                </label>
                                <label class="flex items-center gap-2 text-[13px]">
                                    <input type="radio" wire:model.live="cloneAddons" value="empty" class="rounded-full">
                                    {{ __('New, without modules') }}
                                </label>
                                @if ($cloneAddons === 'empty')
                                    <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
                                        {{ __('The GitHub branch is created, but the staging addons folder starts empty until you push or sync.') }}
                                    </p>
                                @endif
                            @endif
                        @elseif ($project->odooProfile)
                            <label class="flex items-center gap-2 text-[13px]">
                                <input type="radio" wire:model="cloneAddons" value="copy" class="rounded-full">
                                {{ __('Copy addons') }}
                            </label>
                            <label class="flex items-center gap-2 text-[13px]">
                                <input type="radio" wire:model="cloneAddons" value="empty" class="rounded-full">
                                {{ __('New, without modules') }}
                            </label>
                            <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
                                {{ __('Without a repository, the new staging is empty. Addons stay in the production Jupyter folder until that staging has its own service.') }}
                            </p>
                        @else
                            <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
                                {{ __('Every service on the selected environment is copied into the new environment and started when the server is ready.') }}
                            </p>
                        @endif
                        <div class="flex justify-end gap-2">
                            <button type="button" class="button" wire:click="closeCloneWizard">{{ __('Cancel') }}</button>
                            <button type="button" class="button button-highlighted" wire:click="cloneToStaging">
                                {{ __('Clone') }}
                            </button>
                        </div>
                    </div>
                    </div>
                @endif
            @else
                <div class="mb-3 flex min-h-14 items-center rounded-xl border border-neutral-200 bg-white px-4 py-3 text-[13px] text-neutral-500 dark:border-white/[0.08] dark:bg-white/[0.025] dark:text-fg-dim">
                    <p x-show="!duplicateGuide">{{ __('Select an environment to see what you can do with it.') }}</p>
                    <p x-cloak x-show="duplicateGuide" role="status" class="font-medium text-black dark:text-fg">
                        {{ __('Select the environment you want to duplicate in the list, then press Duplicate.') }}
                    </p>
                </div>
            @endif
            </div>

            <div x-cloak x-show="viewMode === 'grid'" wire:key="environments-grid">
                <div class="grid min-w-0 grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                    <template x-for="environment in paginatedEnvironments" :key="environment.uuid">
                        <article
                            :data-drag-item="environment.uuid"
                            :class="dragging === environment.uuid ? 'is-drag-slot' : ''"
                            class="group relative flex min-h-28 flex-col rounded-xl border border-neutral-200 bg-white p-3 shadow-sm transition-all hover:-translate-y-px hover:border-neutral-300 hover:shadow-md dark:border-white/[0.08] dark:bg-white/[0.025] dark:hover:border-white/[0.14]">
                            <a x-show="!environment.odoo" :href="environment.href" {{ wireNavigate() }} class="absolute inset-0 rounded-xl"
                                :aria-label="`Open ${environment.name}`"></a>

                            <div class="flex items-start gap-3">
                                <div class="-ml-1 mt-1">@include('livewire.project.environment-drag-handle')</div>
                                <div
                                    class="flex size-8 shrink-0 items-center justify-center rounded-lg border border-neutral-200 bg-neutral-50 text-neutral-500 dark:border-white/[0.08] dark:bg-white/[0.04] dark:text-fg-dim">
                                    <x-reicon name="layers" class="size-4" />
                                </div>
                                <div class="min-w-0 flex-1">
                                    <div class="flex min-w-0 items-center gap-1.5">
                                        <a x-show="!environment.activity"
                                            :href="environment.odoo ? environment.environmentHref : environment.href"
                                            {{ wireNavigate() }}
                                            class="relative z-10 block truncate text-[13px] font-semibold text-black hover:underline dark:text-fg"
                                            x-text="environment.name"></a>
                                        <span x-show="environment.activity"
                                            class="block truncate text-[13px] font-semibold text-black opacity-70 dark:text-fg"
                                            x-text="environment.name"></span>
                                        <span class="shrink-0 rounded px-1 py-0.5 text-[10px] font-medium uppercase tracking-wide"
                                            :class="environment.role === 'production'
                                                ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400'
                                                : 'bg-neutral-500/10 text-neutral-600 dark:text-fg-dim'"
                                            x-text="environment.role_label"></span>
                                    </div>
                                    <p class="mt-0.5 break-words text-[11px] text-neutral-500 dark:text-fg-faint"
                                        x-text="sourceLabel(environment) || environment.description || @js(__('Environment'))"></p>
                                </div>
                            </div>

                            <div class="mt-auto flex flex-col gap-2 pt-4">
                                <p class="min-w-0 truncate text-[11px] text-neutral-500 dark:text-fg-dim"
                                    x-text="environment.odoo
                                        ? [environment.version ? ('Odoo ' + environment.version) : null, environment.statusLabel, displayDomain(environment)].filter(Boolean).join(' · ') || @js(__('Branch'))
                                        : `${environment.resourceCount} ${environment.resourceCount === 1 ? @js(__('resource')) : @js(__('resources'))}`">
                                </p>

                                <div class="compact-actions relative z-10 flex w-full items-center justify-end gap-0.5" x-show="!environment.activity">
                                    @include('livewire.project.environment-shortcuts')
                                    @include('livewire.project.odoo-open')
                                    <a x-show="environment.serviceHref && !environment.odoo && !environment.enterHref"
                                        :href="environment.serviceHref"
                                        {{ wireNavigate() }}
                                        class="button h-7 px-2 text-[11px]"
                                        title="{{ __('Open') }}">{{ __('Open') }}</a>
                                    <a x-show="environment.addResourceHref" :href="environment.addResourceHref"
                                        {{ wireNavigate() }}
                                        class="flex size-7.5 items-center justify-center rounded-md text-neutral-400 transition-colors hover:bg-neutral-100 hover:text-black dark:text-fg-faint dark:hover:bg-white/[0.06] dark:hover:text-fg"
                                        title="{{ __('Add resource') }}" :aria-label="`Add resource to ${environment.name}`">
                                        <x-reicon name="plus" class="size-3" />
                                    </a>
                                    <a x-show="environment.settingsHref" :href="environment.settingsHref"
                                        {{ wireNavigate() }}
                                        class="flex size-7.5 items-center justify-center rounded-md text-neutral-400 transition-colors hover:bg-neutral-100 hover:text-black dark:text-fg-faint dark:hover:bg-white/[0.06] dark:hover:text-fg"
                                        title="{{ __('Environment settings') }}"
                                        :aria-label="`Open settings for ${environment.name}`">
                                        <x-reicon name="settings" class="size-3" />
                                    </a>
                                </div>
                                @include('livewire.project.environment-activity')
                            </div>
                        </article>
                    </template>
                </div>
                <x-client-pagination x-show="filteredEnvironments.length > 0" class="mt-3 rounded-xl border border-neutral-200 bg-white shadow-sm dark:border-white/[0.08] dark:bg-white/[0.025]"
                    summary="`${rangeStart}-${rangeEnd} {{ __('of') }} ${filteredEnvironments.length}`" page-size-model="pageSize"
                    storage-key="coolify.page-size.project-environments" :options="[12, 24, 48, 96]" />
            </div>

            <div x-show="viewMode === 'table'" wire:key="environments-table"
                class="overflow-hidden rounded-xl border border-neutral-200 bg-white shadow-sm dark:border-white/[0.08] dark:bg-white/[0.025]">
                <div
                    class="environments-table-grid border-b border-neutral-200 bg-neutral-50 px-4 py-2.5 text-[11px] font-medium text-neutral-500 dark:border-white/[0.08] dark:bg-white/[0.025] dark:text-fg-faint">
                    <div>{{ __('Environment') }}</div>
                    <div class="environment-resource-count">{{ $project->odooProfile ? __('Status') : __('Resources') }}</div>
                    <div class="environment-description">{{ $project->odooProfile ? __('Repository / domain') : __('Description') }}</div>
                    <div class="environment-actions-header"></div>
                </div>

                <template x-for="environment in paginatedEnvironments" :key="environment.uuid">
                    <div
                        class="environments-table-grid group relative min-h-14 cursor-pointer items-center border-b border-neutral-200 px-4 py-2.5 transition-colors last:border-b-0 hover:bg-neutral-50 dark:border-white/[0.07] dark:hover:bg-white/[0.025]"
                        :class="[selected === environment.uuid ? 'bg-neutral-100 dark:bg-white/[0.06]' : '', dragging === environment.uuid ? 'is-drag-slot' : '']"
                        :data-drag-item="environment.uuid"
                        x-on:click="selectEnvironment(environment.uuid)">
                        <div class="flex min-w-0 items-center gap-3">
                            @include('livewire.project.environment-drag-handle')
                            <span class="flex size-4 shrink-0 items-center justify-center rounded-full border"
                                :class="selected === environment.uuid ? 'border-accent bg-accent' : 'border-neutral-300 dark:border-white/20'"
                                aria-hidden="true"></span>
                            <div
                                class="flex size-8 shrink-0 items-center justify-center rounded-lg border border-neutral-200 bg-neutral-50 text-neutral-500 dark:border-white/[0.08] dark:bg-white/[0.035] dark:text-fg-dim">
                                <x-reicon name="layers" class="size-4" />
                            </div>
                            <div class="min-w-0 flex-1">
                                <div class="flex min-w-0 items-center gap-1.5">
                                    <button type="button" x-show="!environment.activity"
                                        x-on:click.stop="selectEnvironment(environment.uuid)"
                                        :aria-pressed="selected === environment.uuid"
                                        class="relative block truncate text-left text-[13px] font-semibold text-black dark:text-fg"
                                        x-text="environment.name"></button>
                                    <span x-show="environment.activity"
                                        class="block truncate text-[13px] font-semibold text-black opacity-70 dark:text-fg"
                                        x-text="environment.name"></span>
                                    <span class="shrink-0 rounded px-1 py-0.5 text-[10px] font-medium uppercase tracking-wide"
                                        :class="environment.role === 'production'
                                            ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400'
                                            : 'bg-neutral-500/10 text-neutral-600 dark:text-fg-dim'"
                                        x-text="environment.role_label"></span>
                                </div>
                                <p class="environment-mobile-meta mt-0.5 truncate text-[11px] text-neutral-500 dark:text-fg-dim"
                                    x-text="environment.odoo
                                        ? [sourceLabel(environment), displayDomain(environment)].filter(Boolean).join(' · ') || environment.statusLabel || '-'
                                        : (environment.branch || environment.description || '-')"></p>
                            </div>
                        </div>

                        <div class="environment-resource-count min-w-0">
                            <template x-if="environment.odoo">
                                <span class="inline-flex max-w-full items-center gap-1.5 rounded-full border px-2 py-0.5 text-[11px] font-medium"
                                    :class="statusTone(environment.status).pill">
                                    <span class="size-1.5 shrink-0 rounded-full" :class="statusTone(environment.status).dot"></span>
                                    <span class="truncate" x-text="environment.statusLabel || (environment.version ? ('Odoo ' + environment.version) : '—')"></span>
                                </span>
                            </template>
                            <span x-show="!environment.odoo" class="text-[12px] tabular-nums text-neutral-600 dark:text-fg-dim"
                                x-text="environment.resourceCount"></span>
                        </div>
                        <div class="environment-description min-w-0">
                            <template x-if="environment.odoo">
                                <div class="min-w-0">
                                    <div x-show="environment.repository || environment.branch"
                                        class="flex min-w-0 items-center gap-1.5 text-[12px]">
                                        <svg x-show="environment.repository" class="size-3.5 shrink-0 text-neutral-400 dark:text-fg-faint"
                                            viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
                                            <path d="M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27s1.36.09 2 .27c1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.01 8.01 0 0 0 16 8c0-4.42-3.58-8-8-8Z" />
                                        </svg>
                                        <span x-show="environment.repository" class="truncate font-medium text-neutral-700 dark:text-fg"
                                            :title="environment.repository" x-text="environment.repository"></span>
                                        <span x-show="environment.branch"
                                            class="inline-flex shrink-0 items-center gap-1 rounded-md border border-neutral-200 bg-neutral-50 px-1.5 py-px font-mono text-[11px] text-neutral-600 dark:border-white/[0.08] dark:bg-white/[0.04] dark:text-fg-dim">
                                            <svg class="size-3 opacity-70" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                                                <circle cx="4.5" cy="3.5" r="1.5" stroke="currentColor" stroke-width="1.3" />
                                                <circle cx="4.5" cy="12.5" r="1.5" stroke="currentColor" stroke-width="1.3" />
                                                <circle cx="11.5" cy="5" r="1.5" stroke="currentColor" stroke-width="1.3" />
                                                <path d="M4.5 5v6M11.5 6.5c0 2.5-2.5 3-5.5 4.2" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" />
                                            </svg>
                                            <span x-text="environment.branch"></span>
                                        </span>
                                        <a x-show="environment.commit" x-cloak :href="environment.commit?.url || '#'"
                                            target="_blank" rel="noopener noreferrer" @click.stop
                                            :title="[environment.commit?.message, environment.commit?.author].filter(Boolean).join(' · ')"
                                            class="shrink-0 font-mono text-[11px] text-neutral-400 hover:text-black hover:underline dark:text-fg-faint dark:hover:text-fg"
                                            x-text="'@ ' + (environment.commit?.short || '')"></a>
                                    </div>
                                    <p class="truncate font-mono text-[11px] text-neutral-500 dark:text-fg-dim"
                                        :class="environment.repository || environment.branch ? 'mt-0.5' : ''"
                                        :title="environment.domain || ''"
                                        x-text="displayDomain(environment) || '—'"></p>
                                </div>
                            </template>
                            <p x-show="!environment.odoo" class="truncate text-[12px] text-neutral-500 dark:text-fg-dim"
                                x-text="sourceLabel(environment) || environment.description || '-'"></p>
                        </div>

                        <div class="compact-actions relative flex items-center justify-end gap-0.5" x-show="!environment.activity">
                            @include('livewire.project.environment-shortcuts')
                            @include('livewire.project.odoo-open')
                            <a x-show="environment.serviceHref && !environment.odoo && !environment.enterHref"
                                :href="environment.serviceHref" {{ wireNavigate() }}
                                class="button h-7 px-2 text-[11px]">{{ __('Open') }}</a>
                            <a x-show="environment.addResourceHref" :href="environment.addResourceHref"
                                {{ wireNavigate() }}
                                class="flex size-7 items-center justify-center rounded-md text-neutral-400 transition-colors hover:bg-neutral-100 hover:text-black dark:text-fg-faint dark:hover:bg-white/[0.06] dark:hover:text-fg"
                                title="{{ __('Add resource') }}" :aria-label="`Add resource to ${environment.name}`">
                                <x-reicon name="plus" class="size-3.5" />
                            </a>
                            <a x-show="environment.settingsHref" :href="environment.settingsHref" {{ wireNavigate() }}
                                class="flex size-7 items-center justify-center rounded-md text-neutral-400 transition-colors hover:bg-neutral-100 hover:text-black dark:text-fg-faint dark:hover:bg-white/[0.06] dark:hover:text-fg"
                                title="{{ __('Environment settings') }}"
                                :aria-label="`Open settings for ${environment.name}`">
                                <x-reicon name="settings" class="size-3.5" />
                            </a>
                        </div>
                        @include('livewire.project.environment-activity')
                    </div>
                </template>
                <x-client-pagination x-show="filteredEnvironments.length > 0"
                    summary="`${rangeStart}-${rangeEnd} {{ __('of') }} ${filteredEnvironments.length}`" page-size-model="pageSize"
                    storage-key="coolify.page-size.project-environments" :options="[12, 24, 48, 96]" />
            </div>

            <div x-show="filteredEnvironments.length === 0"
                class="flex min-h-52 flex-col items-center justify-center rounded-xl border border-neutral-200 bg-white px-6 text-center dark:border-white/[0.08] dark:bg-white/[0.025]">
                <x-reicon name="search" class="mb-3 size-6 text-neutral-300 dark:text-fg-faint" />
                <p class="text-[13px] font-medium">{{ __('No matching environments') }}</p>
                <p class="mt-1 text-[12px] text-neutral-500 dark:text-fg-dim">
                    {{ __('Try a different search.') }}
                </p>
            </div>

            @if ($resourceRows->isNotEmpty())
                @php
                    $resourceStateDot = [
                        'running' => 'bg-emerald-500',
                        'stopped' => 'bg-amber-400',
                        'starting' => 'bg-sky-400 animate-pulse',
                        'attention' => 'bg-red-500',
                    ];
                    $resourceStateLabel = [
                        'running' => __('Running'),
                        'stopped' => __('Stopped'),
                        'starting' => __('Starting'),
                        'attention' => __('Needs a look'),
                    ];
                @endphp
                {{-- Every app and service in the project at a glance: state, environment and where it answers. --}}
                <section class="mt-8 min-w-0" data-project-resources>
                    <h2 class="mb-3 text-[15px]! font-semibold! text-black dark:text-fg">{{ __('Resources') }}</h2>
                    <div class="overflow-x-auto rounded-xl border border-neutral-200 bg-white shadow-sm dark:border-white/[0.08] dark:bg-white/[0.025]">
                        <table class="w-full min-w-[640px] text-left text-[13px]">
                            <thead class="border-b border-neutral-200 bg-neutral-50 text-[11px] font-medium text-neutral-500 dark:border-white/[0.08] dark:bg-white/[0.025] dark:text-fg-faint">
                                <tr>
                                    <th class="px-4 py-2.5 font-medium">{{ __('Resource') }}</th>
                                    <th class="px-4 py-2.5 font-medium">{{ __('Status') }}</th>
                                    <th class="px-4 py-2.5 font-medium">{{ __('Environment') }}</th>
                                    <th class="px-4 py-2.5 font-medium">{{ __('Domain') }}</th>
                                    <th class="px-4 py-2.5"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-neutral-200 dark:divide-white/[0.07]">
                                @foreach ($resourceRows as $row)
                                    <tr class="transition-colors hover:bg-neutral-50 dark:hover:bg-white/[0.025]" wire:key="project-resource-{{ $row['uuid'] }}">
                                        <td class="px-4 py-2.5">
                                            <a href="{{ $row['url'] }}" {{ wireNavigate() }} class="block min-w-0 hover:no-underline">
                                                <span class="block truncate font-medium text-black dark:text-fg">{{ $row['name'] }}</span>
                                                @if ($row['raw_name'] !== $row['name'])
                                                    <span class="block truncate font-mono text-[11px] text-neutral-400 dark:text-fg-faint">{{ $row['raw_name'] }}</span>
                                                @endif
                                            </a>
                                        </td>
                                        <td class="px-4 py-2.5">
                                            <span class="inline-flex items-center gap-1.5 text-neutral-600 dark:text-fg-dim">
                                                <span class="size-1.5 rounded-full {{ $resourceStateDot[$row['state']] }}"></span>{{ $resourceStateLabel[$row['state']] }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-2.5 text-neutral-600 dark:text-fg-dim">{{ $row['environment'] }}</td>
                                        <td class="max-w-[16rem] truncate px-4 py-2.5 font-mono text-[12px] text-neutral-500 dark:text-fg-dim">{{ $row['domain'] ?? '-' }}</td>
                                        <td class="px-4 py-2.5 text-right">
                                            <a href="{{ $row['url'] }}" {{ wireNavigate() }} class="button h-7! px-2.5! text-[11px]!">{{ __('Open') }}</a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif
        @endif
        @if ($odooUsersOpen)
            @include('livewire.project.partials.odoo-users-dialog', ['users' => $odooUsers, 'enterUrl' => $odooConnectUrl, 'closeProperty' => 'odooUsersOpen'])
        @endif
    </div>
</div>

<script>
    function projectEnvironments() {
        return {
            search: '',
            order: @entangle('environmentOrder'),
            sortBy: @js($environmentOrder !== []) ? 'manual' : 'name-asc',
            dragging: null,
            sortOpen: false,
            selected: @entangle('selectedEnvironmentUuid'),
            duplicateGuide: false,
            viewMode: @js($project->odooProfile !== null) ? 'table' : (localStorage.getItem('project-environments-view') || 'grid'),
            page: 1,
            pageSize: 12,
            openError: null,
            environments: @entangle('environmentPayload'),
            sortOptions: [{
                    value: 'manual',
                    label: @js(__('Custom order'))
                },
                {
                    value: 'name-asc',
                    label: 'Name A–Z'
                },
                {
                    value: 'name-desc',
                    label: 'Name Z–A'
                },
                {
                    value: 'resources',
                    label: 'Most resources'
                },
            ],
            get filteredEnvironments() {
                const query = this.search.trim().toLowerCase();
                const environments = this.environments.filter((environment) => {
                    const searchable = [environment.name, environment.description, environment.repository, environment.branch, environment.domain]
                        .filter(Boolean)
                        .join(' ')
                        .toLowerCase();

                    return !query || searchable.includes(query);
                });

                return environments.sort((first, second) => {
                    if (this.sortBy === 'manual') {
                        const rank = (environment) => {
                            const index = this.order.indexOf(environment.uuid);

                            return index === -1 ? Number.MAX_SAFE_INTEGER : index;
                        };

                        return rank(first) - rank(second) || first.name.localeCompare(second.name);
                    }
                    if (this.sortBy === 'name-desc') {
                        return second.name.localeCompare(first.name);
                    }
                    if (this.sortBy === 'resources') {
                        return second.resourceCount - first.resourceCount ||
                            first.name.localeCompare(second.name);
                    }

                    return first.name.localeCompare(second.name);
                });
            },
            get totalPages() {
                return Math.max(1, Math.ceil(this.filteredEnvironments.length / this.pageSize));
            },
            get paginatedEnvironments() {
                if (this.page > this.totalPages) {
                    this.page = this.totalPages;
                }

                const start = (this.page - 1) * this.pageSize;
                return this.filteredEnvironments.slice(start, start + this.pageSize);
            },
            get rangeStart() {
                return this.filteredEnvironments.length === 0 ? 0 : ((this.page - 1) * this.pageSize) + 1;
            },
            get rangeEnd() {
                return Math.min(this.page * this.pageSize, this.filteredEnvironments.length);
            },
            sourceLabel(environment) {
                return [environment.repository, environment.branch].filter(Boolean).join(' · ');
            },
            displayDomain(environment) {
                return (environment.domain || '').replace(/^https?:\/\//, '').replace(/\/$/, '');
            },
            statusTone(status) {
                if (status === 'ready') {
                    return {
                        pill: 'border-emerald-500/25 bg-emerald-500/10 text-emerald-700 dark:text-emerald-400',
                        dot: 'bg-emerald-500'
                    };
                }
                if (['updating', 'starting', 'queued', 'in_progress'].includes(status)) {
                    return {
                        pill: 'border-sky-500/25 bg-sky-500/10 text-sky-700 dark:text-sky-300',
                        dot: 'bg-sky-400 animate-pulse'
                    };
                }
                if (status === 'failed') {
                    return {
                        pill: 'border-red-500/25 bg-red-500/10 text-red-700 dark:text-red-400',
                        dot: 'bg-red-500'
                    };
                }

                return {
                    pill: 'border-neutral-200 bg-neutral-50 text-neutral-600 dark:border-white/[0.08] dark:bg-white/[0.04] dark:text-fg-dim',
                    dot: 'bg-neutral-400 dark:bg-white/40'
                };
            },
            /** Uuids in the order on screen now: the start point of a drag or a ↑/↓ move. */
            currentOrder() {
                const search = this.search;
                this.search = '';
                const uuids = this.filteredEnvironments.map((environment) => environment.uuid);
                this.search = search;

                return uuids;
            },
            /**
             * Drags the whole row (or card): a copy follows the pointer, the others open a gap and
             * it drops into place. The real rows only move when it is released, so nothing jumps.
             */
            startDrag(event, uuid) {
                if (event.button !== 0 || this.dragging) {
                    return;
                }
                const source = event.target.closest('[data-drag-item]');
                const items = [...source.parentElement.querySelectorAll(':scope > [data-drag-item]')];
                const from = items.indexOf(source);
                if (items.length < 2 || from === -1) {
                    return;
                }
                event.preventDefault();
                event.target.closest('button')?.focus({ preventScroll: true });

                const isGrid = this.viewMode === 'grid';
                const ease = matchMedia('(prefers-reduced-motion: reduce)').matches ? '0s' : '.2s cubic-bezier(.22, 1, .36, 1)';
                const boxOf = (element) => {
                    const box = element.getBoundingClientRect();

                    return { left: box.left + scrollX, top: box.top + scrollY, width: box.width, height: box.height };
                };
                const slots = items.map(boxOf);
                const start = { x: event.clientX, y: event.clientY };
                const grip = { x: start.x + scrollX - slots[from].left, y: start.y + scrollY - slots[from].top };
                const pointer = { ...start };
                let ghost = null;
                let to = from;
                let frame = 0;

                const sequence = () => {
                    const order = items.map((item, index) => index).filter((index) => index !== from);
                    order.splice(to, 0, from);

                    return order;
                };
                /** Where each row goes: cards take the cell of their new turn, rows stack by height. */
                const targets = () => {
                    const result = [];
                    let top = slots[0].top;
                    sequence().forEach((index, turn) => {
                        result[index] = isGrid ? slots[turn] : { left: slots[index].left, top };
                        top += slots[index].height;
                    });

                    return result;
                };
                const openGap = () => targets().forEach((target, index) => {
                    items[index].style.transition = `transform ${ease}`;
                    items[index].style.transform = `translate(${target.left - slots[index].left}px, ${target.top - slots[index].top}px)`;
                });
                const lift = () => {
                    ghost = source.cloneNode(true);
                    ghost.setAttribute('x-ignore', '');
                    ghost.setAttribute('aria-hidden', 'true');
                    ghost.inert = true;
                    ghost.classList.add('gc-drag-ghost');
                    Object.assign(ghost.style, { width: `${slots[from].width}px`, height: `${slots[from].height}px` });
                    document.body.append(ghost);
                    document.documentElement.classList.add('gc-dragging');
                    this.dragging = uuid;
                };
                const follow = () => {
                    const left = isGrid ? pointer.x - grip.x : slots[from].left - scrollX;
                    const top = pointer.y - grip.y;
                    ghost.style.transform = `translate(${left}px, ${top}px)`;

                    const x = left + scrollX + slots[from].width / 2;
                    const y = top + scrollY + slots[from].height / 2;
                    let next = to;
                    if (isGrid) {
                        const cell = slots.findIndex((slot) => x > slot.left && x < slot.left + slot.width && y > slot.top && y < slot.top + slot.height);
                        next = cell === -1 ? to : cell;
                    } else {
                        // Half of a neighbour's height is enough to swap with it.
                        next = slots.filter((slot, index) => index !== from && (index < from
                            ? y - slots[from].height / 2 > slot.top + slot.height / 2
                            : y + slots[from].height / 2 > slot.top + slot.height / 2)).length;
                    }
                    if (next !== to) {
                        to = next;
                        openGap();
                    }
                };
                /** Near the top or bottom of the window the page scrolls by itself. */
                const tick = () => {
                    const edge = 90;
                    const speed = pointer.y < edge ? pointer.y - edge : Math.max(0, pointer.y - (innerHeight - edge));
                    if (speed !== 0) {
                        scrollBy({ top: speed / 6, behavior: 'instant' });
                    }
                    follow();
                    frame = requestAnimationFrame(tick);
                };
                const move = (moveEvent) => {
                    if (moveEvent.pointerId !== event.pointerId) {
                        return;
                    }
                    pointer.x = moveEvent.clientX;
                    pointer.y = moveEvent.clientY;
                    if (!ghost && Math.hypot(pointer.x - start.x, pointer.y - start.y) > 4) {
                        lift();
                        tick();
                    }
                };
                const finish = async (save) => {
                    cancelAnimationFrame(frame);
                    removeEventListener('pointermove', move);
                    removeEventListener('pointerup', drop);
                    removeEventListener('pointercancel', cancel);
                    removeEventListener('keydown', escape, true);
                    if (!ghost) {
                        return;
                    }
                    // Releasing also fires a click on the row below the pointer, which would select it.
                    const swallow = (clickEvent) => {
                        clickEvent.preventDefault();
                        clickEvent.stopPropagation();
                    };
                    addEventListener('click', swallow, { capture: true, once: true });
                    setTimeout(() => removeEventListener('click', swallow, true), 50);
                    if (!save) {
                        to = from;
                        openGap();
                    }
                    const target = targets()[from];
                    ghost.classList.add('is-landing');
                    ghost.style.transform = `translate(${target.left - scrollX}px, ${target.top - scrollY}px)`;
                    await new Promise((resolve) => setTimeout(resolve, ease === '0s' ? 0 : 200));

                    if (to !== from) {
                        const uuids = items.map((item) => item.dataset.dragItem);
                        const visible = sequence().map((index) => uuids[index]);
                        // Rows on other pages, or hidden by the search, keep their place.
                        const order = this.currentOrder().map((item) => uuids.includes(item) ? visible.shift() : item);
                        this.sortBy = 'manual';
                        this.order = order;
                        this.$wire.saveEnvironmentOrder(order);
                    }
                    this.dragging = null;
                    await this.$nextTick();
                    items.forEach((item) => Object.assign(item.style, { transition: '', transform: '' }));
                    ghost.remove();
                    document.documentElement.classList.remove('gc-dragging');
                };
                const drop = (upEvent) => upEvent.pointerId === event.pointerId && finish(true);
                const cancel = (cancelEvent) => cancelEvent.pointerId === event.pointerId && finish(false);
                const escape = (keyEvent) => {
                    if (keyEvent.key === 'Escape') {
                        keyEvent.preventDefault();
                        keyEvent.stopPropagation();
                        finish(false);
                    }
                };
                addEventListener('pointermove', move);
                addEventListener('pointerup', drop);
                addEventListener('pointercancel', cancel);
                addEventListener('keydown', escape, true);
            },
            moveBy(uuid, step) {
                const order = this.sortBy === 'manual' && this.order.length ? [...this.order] : this.currentOrder();
                const from = order.indexOf(uuid);
                const to = from + step;
                if (from === -1 || to < 0 || to >= order.length) {
                    return;
                }
                order.splice(to, 0, order.splice(from, 1)[0]);
                this.sortBy = 'manual';
                this.order = order;
                this.$wire.saveEnvironmentOrder(order);
                this.$nextTick(() => document.activeElement?.focus());
            },
            /** Marks the row at once; the server then renders the actions of that environment. */
            selectEnvironment(uuid) {
                this.selected = this.selected === uuid ? null : uuid;
                this.$wire.$refresh();
            },
            /** From New > Staging: point at the list, where duplicating really happens. */
            startDuplicateGuide() {
                this.viewMode = 'table';
                this.search = '';
                this.duplicateGuide = true;
                this.$nextTick(() => this.$refs.selectionBar?.scrollIntoView({
                    behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
                    block: 'start',
                }));
            },
            setViewMode(mode) {
                this.viewMode = mode;
                this.page = 1;
                localStorage.setItem('project-environments-view', mode);
            },
            previousPage() {
                this.page = Math.max(1, this.page - 1);
            },
            nextPage() {
                this.page = Math.min(this.totalPages, this.page + 1);
            },
        };
    }
</script>
