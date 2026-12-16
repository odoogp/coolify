<div>
    <x-slot:title>
        {{ data_get_str($service, 'name')->limit(10) }} > Configuration | {{ product_name() }}
    </x-slot>

    <livewire:project.service.heading :service="$service" :parameters="$parameters" :query="$query" />

    @php
        $serviceRouteParameters = [
            'project_uuid' => $project->uuid,
            'environment_uuid' => $environment->uuid,
            'service_uuid' => $service->uuid,
        ];

        $clientOdooNav = $odooIsOdoo && ! isInstanceOwner();
        $configurationItems = collect([
            ['label' => __('Deployments'), 'route' => 'project.service.deployments', 'icon' => 'time-back', 'visible' => $odooIsOdoo],
            ['label' => __('General'), 'route' => 'project.service.configuration', 'icon' => 'settings'],
            ['label' => __('Domains'), 'route' => 'project.service.domains', 'icon' => 'globe'],
            ['label' => __('Environment Variables'), 'route' => 'project.service.environment-variables', 'icon' => 'variables', 'hasWarning' => ! $service->isDeployable],
            ['label' => __('Persistent Storage'), 'route' => 'project.service.storages', 'icon' => 'storages'],
            ['label' => __('Backups'), 'route' => $odooIsOdoo ? 'project.odoo.backups' : 'project.service.volume-backups.index', 'icon' => 'database'],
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
                'project.odoo.backups',
                'project.service.logs',
                'project.service.command',
                'project.service.danger',
            ], true)))
            ->map(fn (array $item): array => [
                ...$item,
                'active' => $currentRoute === $item['route']
                    || ($item['route'] === 'project.service.scheduled-tasks.show'
                        && str($currentRoute)->startsWith('project.service.scheduled-tasks')),
            ]);

        $menuGroups = $clientOdooNav
            ? [
                'Updates' => ['Deployments'],
                'Settings' => ['General'],
                'Observe & troubleshoot' => ['Runtime Logs', 'Terminal'],
                'Automation' => ['Backups'],
                'Operations' => ['Danger Zone'],
            ]
            : [
                'Updates' => ['Deployments'],
                'Settings' => ['General', 'Domains', 'Environment Variables', 'Persistent Storage'],
                'Observe & troubleshoot' => ['Runtime Logs', 'Terminal'],
                'Automation' => ['Scheduled Tasks', 'Webhooks', 'Backups'],
                'Operations' => ['Resource Operations', 'Tags', 'Danger Zone'],
            ];

        $groupedItems = collect($menuGroups)
            ->map(fn (array $labels) => collect($labels)
                ->map(fn (string $label) => $configurationItems->firstWhere('label', __($label))
                    ?? $configurationItems->firstWhere('label', $label))
                ->filter()
                ->values())
            ->filter(fn ($items) => $items->isNotEmpty());

        $storageSections = $applications
            ->concat($databases)
            ->map(fn ($resource): array => [
                'id' => 'storage-service-'.$resource->uuid,
                'label' => Str::headline($resource->name),
            ]);
    @endphp

    <section class="application-settings-workspace mt-4 w-full max-w-none lg:mt-0">
        <div class="grid min-w-0 gap-8 xl:grid-cols-[210px_minmax(0,1fr)] xl:gap-8">
            <x-service.configuration-sidebar :service="$service" :current-route="$currentRoute" :panel="$odooPanel" />

            <div class="min-w-0">
                @if ($currentRoute === 'project.service.configuration')
                    @if ($odooIsOdoo && $odooPanel === 'github')
                        <section class="application-settings-section mb-6">
                            <div class="application-settings-section-body flex flex-col gap-4">
                                @php
                                    $githubBranch = (string) ($environment->odooBranch?->git_branch ?? '');
                                    $linkedRepository = \App\Support\OdooGit::environmentGitRepository($environment);
                                    $odooGithubLinked = $githubBranch !== '' && filled($linkedRepository);
                                    $odooGithubUrl = $odooGithubLinked
                                        ? \App\Support\OdooGit::repositoryUrl((string) $linkedRepository, $githubBranch)
                                        : '';
                                @endphp
                                @if ($choosingGithubAccount)
                                    <div class="rounded-xl border border-neutral-200 bg-white p-4 dark:border-white/[0.08] dark:bg-white/[0.03]">
                                        <div class="flex items-start justify-between gap-3">
                                            <div>
                                                <p class="text-sm font-medium">{{ __('Your GitHub accounts') }}</p>
                                                <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">
                                                    {{ __('Choose the account for this project. GitHub only opens to connect another account.') }}
                                                </p>
                                            </div>
                                            <button type="button" class="button" wire:click="$set('choosingGithubAccount', false)">{{ __('Cancel') }}</button>
                                        </div>
                                        <div class="mt-3 flex flex-col gap-2">
                                            @foreach ($myGithubAccounts as $account)
                                                <button type="button" wire:key="github-account-{{ $account['id'] }}"
                                                    wire:click="useOdooGithubAccount({{ $account['id'] }})"
                                                    @class([
                                                        'flex items-center justify-between rounded-lg border px-3 py-2 text-left text-[13px]',
                                                        'border-neutral-900 dark:border-white/60' => (int) $account['id'] === (int) $odooGithubAppId,
                                                        'border-neutral-200 hover:border-neutral-400 dark:border-white/[0.08]' => (int) $account['id'] !== (int) $odooGithubAppId,
                                                    ])>
                                                    <span class="inline-flex items-center gap-2"><x-reicon name="sources" class="size-4 opacity-60" />{{ $account['label'] }}</span>
                                                    @if ((int) $account['id'] === (int) $odooGithubAppId)
                                                        <span class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('In use') }}</span>
                                                    @endif
                                                </button>
                                            @endforeach
                                        </div>
                                        <x-forms.button type="button" class="mt-3" wire:click="connectAnotherGithubAccount" canGate="update" :canResource="$service">
                                            {{ __('Connect another GitHub account') }}
                                        </x-forms.button>
                                    </div>
                                @endif
                                @unless ($odooGithubLinked && ! $odooAccountChanged)
                                    <div>
                                        <p class="text-sm font-medium">{{ __('GitHub') }}</p>
                                        <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">
                                            {{ __('The environment name and the GitHub branch are stored separately. A push updates the addon folder.') }}
                                        </p>
                                    </div>
                                @endunless
                                @if ($odooGithubLinked && ! $odooAccountChanged)
                                    @php
                                        $odooBranchRecord = $environment->odooBranch;
                                        $githubHost = rtrim((string) ($project->odooProfile?->githubApp?->html_url ?: 'https://github.com'), '/');
                                        $lastSha = (string) ($odooBranchRecord?->last_commit_sha ?? '');
                                        $branchState = (string) ($odooBranchRecord?->status ?? 'idle');
                                        [$branchStateLabel, $branchStateClass] = match ($branchState) {
                                            'updating', 'running', 'pending' => [__('Updating'), 'bg-sky-50 text-sky-700 ring-sky-200 dark:bg-sky-400/10 dark:text-sky-300 dark:ring-sky-400/20'],
                                            'failed', 'missing', 'unreachable' => [__('Needs a look'), 'bg-red-50 text-red-700 ring-red-200 dark:bg-red-500/10 dark:text-red-300 dark:ring-red-400/20'],
                                            default => [__('Up to date'), 'bg-emerald-50 text-emerald-700 ring-emerald-200 dark:bg-emerald-400/10 dark:text-emerald-300 dark:ring-emerald-400/20'],
                                        };
                                        $projectBranches = $project->environments()
                                            ->with('odooBranch')
                                            ->get()
                                            ->filter(fn ($candidate) => filled($candidate->odooBranch?->git_branch))
                                            ->map(fn ($candidate) => [
                                                'name' => (string) $candidate->name,
                                                'branch' => (string) $candidate->odooBranch->git_branch,
                                                'repository' => (string) (\App\Support\OdooGit::environmentGitRepository($candidate) ?? ''),
                                                'sha' => substr((string) $candidate->odooBranch->last_commit_sha, 0, 7),
                                                'current' => $candidate->id === $environment->id,
                                            ])
                                            ->sortByDesc('current')
                                            ->values();
                                        // Only environments that follow this same repository; other repositories are other projects.
                                        $currentRepository = strtolower((string) ($projectBranches->firstWhere('current', true)['repository'] ?? ''));
                                        $projectBranches = $projectBranches
                                            ->filter(fn (array $row): bool => $currentRepository !== '' && strtolower($row['repository']) === $currentRepository)
                                            ->values();
                                    @endphp
                                    {{-- Linked: what this environment follows, then the project's branches, then people. --}}
                                    <div class="gc-github-card rounded-xl border border-neutral-200 bg-white dark:border-white/[0.08] dark:bg-white/[0.025]" data-github-linked>
                                        <div class="flex flex-wrap items-start gap-4 p-5">
                                            <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-neutral-900 text-white dark:bg-white dark:text-neutral-900">
                                                <x-reicon name="sources" class="size-5" />
                                            </span>
                                            <div class="min-w-0 flex-1">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <a href="{{ $odooGithubUrl ?: '#' }}" target="_blank" rel="noopener noreferrer"
                                                        class="truncate text-[17px] font-semibold text-black hover:underline dark:text-fg">{{ $linkedRepository }}</a>
                                                    <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[12px] font-medium ring-1 {{ $branchStateClass }}">{{ $branchStateLabel }}</span>
                                                </div>
                                                <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">
                                                    {{ __('A push to the branch updates the addons of :environment.', ['environment' => $environment->name]) }}
                                                </p>
                                            </div>
                                            <div class="flex shrink-0 flex-wrap gap-2">
                                                @if ($odooGithubUrl !== '')
                                                    <a class="button" href="{{ $odooGithubUrl }}" target="_blank" rel="noopener noreferrer">
                                                        {{ __('Open on GitHub') }}
                                                    </a>
                                                @endif
                                                <x-forms.button type="button" wire:click="changeOdooGithubAccount" canGate="update" :canResource="$service">
                                                    {{ __('Change account') }}
                                                </x-forms.button>
                                            </div>
                                        </div>
                                        <dl class="grid grid-cols-1 border-t border-neutral-200 sm:grid-cols-3 dark:border-white/[0.08]">
                                            <div class="px-5 py-3.5">
                                                <dt class="text-[12px] text-neutral-500 dark:text-fg-faint">{{ __('Branch in use') }}</dt>
                                                <dd class="mt-1 inline-flex items-center gap-1.5 rounded-md bg-neutral-100 px-2 py-0.5 font-mono text-[13px] text-black dark:bg-white/[0.06] dark:text-fg">
                                                    <x-reicon name="sources" class="size-3.5 opacity-60" />{{ $githubBranch }}
                                                </dd>
                                            </div>
                                            <div class="border-t border-neutral-200 px-5 py-3.5 sm:border-t-0 sm:border-l dark:border-white/[0.08]">
                                                <dt class="text-[12px] text-neutral-500 dark:text-fg-faint">{{ __('Last applied commit') }}</dt>
                                                <dd class="mt-1 min-w-0 text-[13px] text-black dark:text-fg">
                                                    @if ($lastSha !== '')
                                                        <a href="{{ $githubHost.'/'.$linkedRepository.'/commit/'.$lastSha }}" target="_blank" rel="noopener noreferrer"
                                                            class="font-mono text-blue-600 hover:underline dark:text-sky-300">{{ substr($lastSha, 0, 7) }}</a>
                                                        <span class="block truncate text-neutral-600 dark:text-fg-dim" title="{{ $odooBranchRecord?->last_commit_message }}">{{ str($odooBranchRecord?->last_commit_message)->limit(60) }}</span>
                                                        @if ($odooBranchRecord?->last_synced_at)
                                                            <span class="text-[12px] text-neutral-500 dark:text-fg-faint">{{ $odooBranchRecord->last_commit_author ? $odooBranchRecord->last_commit_author.', ' : '' }}{{ $odooBranchRecord->last_synced_at->diffForHumans() }}</span>
                                                        @endif
                                                    @else
                                                        <span class="text-neutral-500 dark:text-fg-dim">{{ __('No push yet') }}</span>
                                                    @endif
                                                </dd>
                                            </div>
                                            <div class="border-t border-neutral-200 px-5 py-3.5 sm:border-t-0 sm:border-l dark:border-white/[0.08]">
                                                <dt class="text-[12px] text-neutral-500 dark:text-fg-faint">{{ __('GitHub account') }}</dt>
                                                <dd class="mt-1 text-[13px] text-black dark:text-fg">
                                                    {{ $odooGithubLogin !== '' ? $odooGithubLogin : __('this account') }}
                                                    <span class="block truncate text-[12px] text-neutral-500 dark:text-fg-faint">{{ __('Linked to :user', ['user' => auth()->user()->email]) }}</span>
                                                </dd>
                                            </div>
                                        </dl>
                                    </div>

                                    @if ($projectBranches->count() > 1)
                                        <div class="overflow-hidden rounded-xl border border-neutral-200 bg-white dark:border-white/[0.08] dark:bg-white/[0.025]" data-github-project-branches>
                                            <div class="flex items-center justify-between gap-3 px-5 py-3.5">
                                                <p class="text-[15px] font-semibold text-black dark:text-fg">{{ __('Branches of this repository') }}</p>
                                                <p class="text-[12px] text-neutral-500 dark:text-fg-faint">{{ __('Each environment follows its own branch.') }}</p>
                                            </div>
                                            <div class="overflow-x-auto">
                                                <table class="w-full min-w-[24rem] text-left text-[13px]">
                                                    <thead class="border-y border-neutral-200 bg-neutral-50 text-[12px] text-neutral-500 dark:border-white/[0.08] dark:bg-white/[0.02] dark:text-fg-faint">
                                                        <tr>
                                                            <th class="px-5 py-2 font-medium">{{ __('Environment') }}</th>
                                                            <th class="px-5 py-2 font-medium">{{ __('Branch') }}</th>
                                                            <th class="px-5 py-2 font-medium">{{ __('Commit') }}</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody class="divide-y divide-neutral-200 dark:divide-white/[0.06]">
                                                        @foreach ($projectBranches as $row)
                                                            <tr @class(['bg-blue-50/60 dark:bg-sky-400/[0.05]' => $row['current']])>
                                                                <td class="px-5 py-2.5 font-medium text-black dark:text-fg">
                                                                    {{ $row['name'] }}
                                                                    @if ($row['current'])
                                                                        <span class="ml-1.5 text-[12px] font-normal text-blue-600 dark:text-sky-300">{{ __('this one') }}</span>
                                                                    @endif
                                                                </td>
                                                                <td class="px-5 py-2.5 font-mono text-black dark:text-fg">{{ $row['branch'] }}</td>
                                                                <td class="px-5 py-2.5 font-mono text-neutral-600 dark:text-fg-dim">{{ $row['sha'] ?: '—' }}</td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    @endif

                                    <div class="rounded-xl border border-neutral-200 bg-white dark:border-white/[0.08] dark:bg-white/[0.025]" data-github-collaborators>
                                        <div class="flex flex-wrap items-end justify-between gap-4 px-5 pt-4 pb-3">
                                            <div>
                                                <p class="text-[15px] font-semibold text-black dark:text-fg">{{ __('Collaborators') }}</p>
                                                <p class="mt-0.5 text-[13px] text-neutral-500 dark:text-fg-dim">
                                                    {{ __('Invite a GitHub username to this repository. Removing someone asks for confirmation.') }}
                                                </p>
                                            </div>
                                            <form wire:submit="inviteGithubUser" class="flex w-full max-w-md items-end gap-2">
                                                <div class="min-w-0 flex-1">
                                                    <x-forms.input canGate="update" :canResource="$service" id="githubLogin" label="{{ __('GitHub username') }}"
                                                        placeholder="ronaldleongg" />
                                                </div>
                                                <x-forms.button type="submit" canGate="update" :canResource="$service" isHighlighted>
                                                    {{ __('Invite') }}
                                                </x-forms.button>
                                            </form>
                                        </div>
                                        <ul class="divide-y divide-neutral-200 border-t border-neutral-200 dark:divide-white/[0.06] dark:border-white/[0.08]">
                                            @forelse ($odooCollaborators as $collaborator)
                                                <li class="flex items-center gap-3 px-5 py-2.5 text-[13px]" wire:key="github-collaborator-{{ $collaborator['login'] }}">
                                                    <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-neutral-100 text-[12px] font-semibold uppercase text-neutral-600 dark:bg-white/[0.06] dark:text-fg-dim">{{ substr($collaborator['login'], 0, 1) }}</span>
                                                    <span class="min-w-0 flex-1 truncate font-mono text-black dark:text-fg">{{ $collaborator['login'] }}</span>
                                                    <button type="button" class="rounded-md px-2 py-1 text-[13px] text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-500/10"
                                                        wire:click="removeGithubUser('{{ $collaborator['login'] }}')"
                                                        wire:confirm="{{ __('Remove :login from this GitHub repository?', ['login' => $collaborator['login']]) }}">
                                                        {{ __('Remove') }}
                                                    </button>
                                                </li>
                                            @empty
                                                <li class="px-5 py-4 text-[13px] text-neutral-500 dark:text-fg-dim">{{ __('No collaborators yet.') }}</li>
                                            @endforelse
                                        </ul>
                                    </div>
                                @endif
                                @if (! $odooGithubConnected)
                                    <div>
                                        <x-forms.button type="button" wire:click="connectOdooGithub" canGate="update" :canResource="$service">
                                            {{ __('Connect GitHub') }}
                                        </x-forms.button>
                                    </div>
                                @else
                                    <div @class(['flex flex-wrap items-center justify-between gap-3 rounded-xl border border-neutral-200 bg-neutral-50/70 px-4 py-3 dark:border-white/[0.08] dark:bg-white/[0.03]', 'hidden' => $odooGithubLinked && ! $odooAccountChanged])>
                                        <div class="flex min-w-0 items-center gap-3">
                                            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-white ring-1 ring-neutral-200 dark:bg-white/[0.06] dark:ring-white/[0.08]">
                                                <x-reicon name="sources" class="size-4 opacity-70" />
                                            </span>
                                            <div class="min-w-0">
                                                <p class="truncate text-[14px] font-semibold text-black dark:text-fg">
                                                    {{ $odooGithubLogin !== '' ? $odooGithubLogin : __('this account') }}
                                                </p>
                                                <p class="truncate text-[12px] text-neutral-500 dark:text-fg-dim">
                                                    {{ __('Connected by :user', ['user' => $odooGithubOwnerEmail !== '' ? $odooGithubOwnerEmail : auth()->user()->email]) }}
                                                </p>
                                            </div>
                                        </div>
                                        <button type="button" class="button" wire:click="changeOdooGithubAccount" @cannot('update', $service) disabled @endcannot>
                                            {{ __('Change account') }}
                                        </button>
                                    </div>
                                    @if (! $odooGithubLinked || $odooAccountChanged)
                                    @if ($odooAccountChanged)
                                        <p class="text-[13px] text-neutral-500 dark:text-fg-dim">
                                            {{ __('This GitHub account is not the one linked to the repository. Associate a new repository, or choose an existing repository and a branch.') }}
                                        </p>
                                    @elseif ($associatingWithoutGithub)
                                        <p class="text-[13px] text-neutral-500 dark:text-fg-dim">
                                            {{ $odooGithubIsPersonal
                                                ? __('This project started without GitHub. On a personal GitHub account, create the repository yourself, then associate it here so custom addons can be pushed.')
                                                : __('This project started without GitHub. Create a repository and push the custom addons that are already on the instance.') }}
                                        </p>
                                    @else
                                        <p class="text-[13px] text-neutral-500 dark:text-fg-dim">
                                            {{ $awaitingRepositoryChoice
                                                ? __('GitHub is connected. Launch production on a new repository, or search an existing one.')
                                                : __('Choose the GitHub repository and branch for this environment. You only set this once.') }}
                                        </p>
                                    @endif
                                    @if ($awaitingRepositoryChoice && filled($service->environment?->odooBranch?->odoo_version ?: $project->odooProfile?->odoo_version))
                                        <p class="rounded-lg border border-amber-200/80 bg-amber-50 px-3 py-2.5 text-[12px] text-amber-950 dark:border-amber-500/25 dark:bg-amber-500/10 dark:text-amber-100">
                                            {{ __('This environment installs Odoo :version. Launch another environment from the project if you need a different Compose.', ['version' => $service->environment?->odooBranch?->odoo_version ?: $project->odooProfile->odoo_version]) }}
                                        </p>
                                    @endif
                                    @php
                                        // Create is a separate path (org + no project repo yet). Personal / already-linked → existing only.
                                        $canCreateOdooRepository = ! $odooGithubIsPersonal && blank($project->odooProfile?->git_repository);
                                        $showCreateOdooRepository = $canCreateOdooRepository && $odooRepoMode === 'new';
                                        $takenGithubBranches = $this->takenOdooGithubBranches();
                                    @endphp
                                    @if ($canCreateOdooRepository)
                                        <div class="flex flex-wrap gap-4 text-sm">
                                            <label class="inline-flex items-center gap-2">
                                                <input type="radio" wire:model.live="odooRepoMode" value="new" class="rounded-full">
                                                {{ __('Create a new repository') }}
                                            </label>
                                            <label class="inline-flex items-center gap-2">
                                                <input type="radio" wire:model.live="odooRepoMode" value="existing" class="rounded-full">
                                                {{ __('Use an existing repository') }}
                                            </label>
                                        </div>
                                    @else
                                        <p class="text-[13px] font-medium">{{ __('Associate an existing repository') }}</p>
                                    @endif
                                    @if ($showCreateOdooRepository)
                                        <p class="text-[13px] text-neutral-500 dark:text-fg-dim">
                                            @if ($environment->isProduction())
                                                {{ __('The new repository is named :name. This environment tracks its default branch.', ['name' => \App\Support\OdooGit::repositoryName($project)]) }}
                                            @else
                                                {{ __('The new repository is named :name. This environment gets the branch :branch.', ['name' => \App\Support\OdooGit::repositoryName($project), 'branch' => $environment->name]) }}
                                            @endif
                                        </p>
                                    @else
                                        @php
                                            $repositoryQuery = strtolower(trim($odooRepositoryQuery));
                                            $repositoryMatches = collect($odooRepositories)
                                                ->filter(fn (array $repository): bool => $repositoryQuery === '' || str_contains(strtolower($repository['full_name']), $repositoryQuery))
                                                ->take(20);
                                        @endphp
                                        <div class="w-full max-w-xl space-y-3">
                                            <div>
                                                <label class="mb-1.5 block text-[13px] font-medium" for="odoo-repository-query">{{ __('Repository') }}</label>
                                                <div class="relative">
                                                    <x-reicon name="search" class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 opacity-50" />
                                                    <input id="odoo-repository-query" type="search" wire:model.live.debounce.200ms="odooRepositoryQuery"
                                                        placeholder="{{ __('Search repositories') }}" class="input w-full !pr-11 !pl-9" autocomplete="off">
                                                    <button type="button" wire:click="reloadOdooRepositories" title="{{ __('Refresh repositories') }}"
                                                        aria-label="{{ __('Refresh repositories') }}"
                                                        class="absolute top-1/2 right-1.5 flex size-8 -translate-y-1/2 items-center justify-center rounded-md text-neutral-500 hover:bg-neutral-100 hover:text-black dark:text-fg-dim dark:hover:bg-white/[0.06] dark:hover:text-fg"
                                                        @cannot('update', $service) disabled @endcannot>
                                                        <x-reicon name="refresh" class="size-4" wire:loading.class="animate-spin" wire:target="reloadOdooRepositories" />
                                                    </button>
                                                </div>
                                            </div>
                                            <div class="overflow-hidden rounded-xl border border-neutral-200 dark:border-white/[0.08]">
                                                <div wire:loading.flex wire:target="reloadOdooRepositories,odooRepoMode"
                                                    class="items-center gap-2 px-3 py-3 text-[13px] text-neutral-500 dark:text-fg-dim">
                                                    <x-reicon name="refresh" class="size-4 animate-spin" />{{ __('Loading repositories…') }}
                                                </div>
                                                <div wire:loading.remove wire:target="reloadOdooRepositories,odooRepoMode">
                                                    @if ($repositoryMatches->isNotEmpty())
                                                        <ul class="max-h-64 divide-y divide-neutral-100 overflow-y-auto dark:divide-white/[0.05]">
                                                            @foreach ($repositoryMatches as $repository)
                                                                @php $isPicked = (int) $odooRepositoryId === (int) $repository['id']; @endphp
                                                                <li wire:key="odoo-repo-{{ $repository['id'] }}">
                                                                    <button type="button" wire:click="pickOdooRepository({{ $repository['id'] }})"
                                                                        @class([
                                                                            'flex w-full items-center justify-between gap-3 px-3 py-2.5 text-left text-[13px] transition',
                                                                            'bg-neutral-100 dark:bg-white/[0.07]' => $isPicked,
                                                                            'hover:bg-neutral-50 dark:hover:bg-white/[0.04]' => ! $isPicked,
                                                                        ])>
                                                                        <span class="min-w-0 truncate">
                                                                            <span class="text-neutral-500 dark:text-fg-dim">{{ $repository['owner'] ?? '' }}/</span><span class="font-medium text-black dark:text-fg">{{ $repository['name'] ?? $repository['full_name'] }}</span>
                                                                        </span>
                                                                        @if ($isPicked)
                                                                            <x-reicon name="check" class="size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                                                        @endif
                                                                    </button>
                                                                </li>
                                                            @endforeach
                                                        </ul>
                                                        @if (count($odooRepositories) > $repositoryMatches->count())
                                                            <p class="border-t border-neutral-100 px-3 py-2 text-[12px] text-neutral-500 dark:border-white/[0.05] dark:text-fg-dim">
                                                                {{ __('Showing :shown of :total. Type to narrow the list.', ['shown' => $repositoryMatches->count(), 'total' => count($odooRepositories)]) }}
                                                            </p>
                                                        @endif
                                                    @else
                                                        <p class="px-3 py-3 text-[13px] text-neutral-500 dark:text-fg-dim">
                                                            {{ $odooRepositoriesLoaded ? __('No matching repositories.') : __('Press refresh to load your repositories.') }}
                                                        </p>
                                                    @endif
                                                </div>
                                            </div>
                                            @if ($odooGithubBranches !== [])
                                                <x-forms.searchable-listbox id="odooBranch" label="{{ __('GitHub branch') }}"
                                                    searchPlaceholder="{{ __('Search branches') }}"
                                                    emptyText="{{ __('No matching branch') }}"
                                                    :options="collect($odooGithubBranches)->map(function (string $branch) use ($takenGithubBranches): array {
                                                        $taken = in_array($branch, $takenGithubBranches, true);

                                                        return [
                                                            'value' => $branch,
                                                            'label' => $taken ? $branch.' ('.__('in use').')' : $branch,
                                                            'disabled' => $taken,
                                                        ];
                                                    })->all()" />
                                                @if ($takenGithubBranches !== [])
                                                    <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
                                                        {{ __('Each environment needs its own tip on the same repository. The same branch name on another repository is fine.') }}
                                                    </p>
                                                @endif
                                            @endif
                                        </div>
                                    @endif
                                    @if ($associateError)
                                        <div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 text-[13px] text-red-900 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-100">
                                            <p>{{ __($associateError) }}</p>
                                            <button type="button" class="mt-2 text-[12px] underline" wire:click="dismissAssociateError">
                                                {{ __('Dismiss') }}
                                            </button>
                                        </div>
                                    @endif
                                    <div class="flex flex-wrap items-center gap-3"
                                        @if ($associateRunning) wire:poll.2s="refreshAssociateProgress" @endif>
                                        <x-forms.button type="button" wire:click="associateOdooRepository" canGate="update" :canResource="$service" isHighlighted
                                            :disabled="$associateRunning || ($showCreateOdooRepository && $odooGithubIsPersonal)">
                                            {{ $showCreateOdooRepository
                                                ? ($associatingWithoutGithub ? __('Create repository') : __('Create repository and launch'))
                                                : __('Associate repository') }}
                                        </x-forms.button>
                                        @unless ($associatingWithoutGithub || ($needsEnvironmentGithubLink && filled($project->odooProfile?->git_repository)))
                                        <x-forms.button type="button" wire:click="launchWithoutGithub" canGate="update" :canResource="$service">
                                            {{ __('Launch without GitHub') }}
                                        </x-forms.button>
                                        @endunless
                                        @if ($associateRunning)
                                            <p class="inline-flex items-center gap-1.5 text-[13px]">
                                                <span class="size-1.5 animate-pulse rounded-full bg-sky-500"></span>
                                                {{ $showCreateOdooRepository ? __('Creating the repository…') : __('Linking repository…') }}
                                            </p>
                                        @else
                                            <p wire:loading wire:target="associateOdooRepository" class="text-[13px]">
                                                {{ $showCreateOdooRepository ? __('Creating the repository…') : __('Linking repository…') }}
                                            </p>
                                        @endif
                                    </div>
                                    @endif
                                @endif
                            </div>
                        </section>
                    @endif
                    @if ($odooIsOdoo && $odooPanel === 'owner-package' && isInstanceOwner())
                        <section class="application-settings-section mb-6">
                            <div class="application-settings-section-body flex flex-col gap-4">
                                <div>
                                    <p class="text-sm font-medium">{{ __('Owner package') }}</p>
                                    <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">
                                        {{ __('Copy a branch of the house package into this project’s addon volume. Only the instance owner sees this. Client addons stay untouched.') }}
                                    </p>
                                </div>
                                @if ($ownerPackageRepository === '')
                                    <p class="text-sm text-neutral-500 dark:text-fg-dim">
                                        {{ __('Set the owner package repository in Settings → Odoo first.') }}
                                    </p>
                                @else
                                    <p class="text-sm">
                                        <span class="text-neutral-500 dark:text-fg-dim">{{ __('Repository') }}:</span>
                                        <span class="font-mono">{{ $ownerPackageRepository }}</span>
                                    </p>
                                    @if (filled($environment->odooBranch?->owner_package_branch))
                                        <p class="text-sm">
                                            <span class="text-neutral-500 dark:text-fg-dim">{{ __('Installed branch') }}:</span>
                                            <span class="font-mono">{{ $environment->odooBranch->owner_package_branch }}</span>
                                        </p>
                                    @endif
                                    <div class="flex max-w-xl items-end gap-2">
                                        <div class="min-w-0 flex-1">
                                            @if ($ownerPackageBranches !== [])
                                                <label class="mb-1.5 block text-sm font-medium" for="owner-package-branch">{{ __('Branch') }}</label>
                                                <select id="owner-package-branch" wire:model="ownerPackageBranch" class="input">
                                                    @foreach ($ownerPackageBranches as $branch)
                                                        <option value="{{ $branch }}">{{ $branch }}</option>
                                                    @endforeach
                                                </select>
                                            @else
                                                <x-forms.input id="ownerPackageBranch" label="{{ __('Branch') }}" placeholder="19.0" />
                                            @endif
                                        </div>
                                        <x-forms.button type="button" wire:click="loadOwnerPackageBranches">{{ __('Load branches') }}</x-forms.button>
                                    </div>
                                    <div>
                                        <x-forms.button type="button" wire:click="installOwnerPackage" canGate="update"
                                            :canResource="$service" isHighlighted
                                            wire:confirm="{{ __('Copy this owner package branch into the project volume and restart Odoo?') }}">
                                            {{ __('Install into project') }}
                                        </x-forms.button>
                                        <p wire:loading wire:target="installOwnerPackage" class="mt-2 text-[13px]">
                                            {{ __('Queuing the owner package install…') }}
                                        </p>
                                    </div>
                                @endif
                            </div>
                        </section>
                    @endif
                    @if (! $odooIsOdoo || $odooPanel === 'mounted')
                    <livewire:project.service.stack-form :service="$service" />
                    @unless ($odooIsOdoo)
                        <livewire:project.service.git-sync :service="$service" :key="'git-sync-'.$service->uuid" />
                    @endunless

                    <div class="mt-8" x-data="{
                        viewMode: localStorage.getItem('service-compose-resources-view') || 'table',
                        setViewMode(mode) {
                            this.viewMode = mode;
                            localStorage.setItem('service-compose-resources-view', mode);
                        }
                    }">
                        <div class="mb-3 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <h2 class="text-base font-semibold text-black dark:text-fg">{{ __('Compose resources') }}</h2>
                                <p class="mt-1 text-sm text-neutral-500 dark:text-fg-dim">
                                    {{ __('Applications and databases defined in this service.') }}
                                </p>
                            </div>
                            <div class="flex w-full items-center justify-between gap-2 sm:w-auto sm:justify-start">
                                <div
                                    class="flex h-9 items-center rounded-lg border border-neutral-200 bg-white p-0.5 dark:border-white/[0.08] dark:bg-white/[0.06]">
                                    <button type="button" x-on:click="setViewMode('table')"
                                        class="flex size-7.5 items-center justify-center rounded-md transition-colors"
                                        :class="viewMode === 'table'
                                            ? 'control-selected'
                                            : 'text-neutral-400 hover:bg-neutral-100 hover:text-black dark:text-fg-faint dark:hover:bg-white/[0.06] dark:hover:text-fg'"
                                        aria-label="{{ __('Table view') }}" title="{{ __('Table view') }}">
                                        <x-reicon name="unordered-list" class="size-3.5" />
                                    </button>
                                    <button type="button" x-on:click="setViewMode('grid')"
                                        class="flex size-7.5 items-center justify-center rounded-md transition-colors"
                                        :class="viewMode === 'grid'
                                            ? 'control-selected'
                                            : 'text-neutral-400 hover:bg-neutral-100 hover:text-black dark:text-fg-faint dark:hover:bg-white/[0.06] dark:hover:text-fg'"
                                        aria-label="{{ __('Grid view') }}" title="{{ __('Grid view') }}">
                                        <x-reicon name="grid" class="size-3.5" />
                                    </button>
                                </div>
                                <a class="button" target="_blank" href="{{ $service->documentation() }}">
                                    {{ __('Documentation') }}
                                    <x-reicon name="external-link" class="size-4" />
                                </a>
                            </div>
                        </div>

                        <div :class="viewMode === 'grid'
                            ? 'grid grid-cols-1 gap-3 sm:grid-cols-2'
                            : 'overflow-hidden rounded-xl border border-neutral-200 bg-white shadow-sm dark:border-white/[0.08] dark:bg-white/[0.025]'">
                            @if ($applications->isNotEmpty() || $databases->isNotEmpty())
                                <div x-cloak x-show="viewMode === 'table'"
                                    class="grid grid-cols-[minmax(0,1fr)_auto] gap-3 border-b border-neutral-200 bg-neutral-50 px-4 py-2.5 text-[11px] font-medium text-neutral-500 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_8rem_5rem] dark:border-white/[0.08] dark:bg-white/[0.025] dark:text-fg-faint">
                                    <div>{{ __('Resource') }}</div>
                                    <div class="hidden sm:block">{{ __('Image') }}</div>
                                    <div class="justify-self-start">{{ __('Status') }}</div>
                                    <div></div>
                                </div>
                            @endif

                            @if ($applications->isEmpty() && $databases->isEmpty())
                                <div
                                    class="application-settings-section overflow-hidden sm:col-span-2">
                                    <x-empty title="{{ __('No compose resources') }}"
                                        description="{{ __('No applications or databases are defined in this Docker Compose file.') }}"
                                        icon-name="grid" />
                                </div>
                            @endif

                            @foreach ($applications as $application)
                                <livewire:project.service.resource-card :service="$service" :resource="$application"
                                    :parameters="$parameters"
                                    wire:key="service-application-card-{{ $application->id }}" />
                            @endforeach
                            @foreach ($databases as $database)
                                <livewire:project.service.resource-card :service="$service" :resource="$database"
                                    :parameters="$parameters"
                                    wire:key="service-database-card-{{ $database->id }}" />
                            @endforeach
                        </div>
                    </div>
                    @endif
                @elseif ($currentRoute === 'project.service.domains')
                    <livewire:project.service.domains :service="$service" />
                @elseif ($currentRoute === 'project.service.environment-variables')
                    <livewire:project.shared.environment-variable.all :resource="$service" />
                @elseif ($currentRoute === 'project.service.storages')
                    <div class="space-y-6">
                        <div
                            class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-[13px] leading-5 text-amber-800 dark:border-warning/15 dark:bg-warning/[0.07] dark:text-amber-300/90">
                            {{ __('Service volume mounts are read-only here. Edit the Docker Compose file and reload it to change volumes.') }}
                        </div>
                        @foreach ($applications as $application)
                            <livewire:project.service.storage wire:key="application-{{ $application->id }}"
                                :resource="$application" />
                        @endforeach
                        @foreach ($databases as $database)
                            <livewire:project.service.storage wire:key="database-{{ $database->id }}"
                                :resource="$database" />
                        @endforeach
                    </div>
                @elseif ($currentRoute === 'project.service.scheduled-tasks.show')
                    <livewire:project.shared.scheduled-task.all :resource="$service" />
                @elseif ($currentRoute === 'project.service.scheduled-tasks')
                    <livewire:project.shared.scheduled-task.show />
                @elseif ($currentRoute === 'project.service.webhooks')
                    <livewire:project.shared.webhooks :resource="$service" />
                @elseif ($currentRoute === 'project.service.resource-operations')
                    <livewire:project.shared.resource-operations :resource="$service" />
                @elseif ($currentRoute === 'project.service.tags')
                    <livewire:project.shared.tags :resource="$service" />
                @elseif ($currentRoute === 'project.service.danger')
                    <livewire:project.shared.danger :resource="$service" />
                @endif
            </div>
        </div>
    </section>
</div>
