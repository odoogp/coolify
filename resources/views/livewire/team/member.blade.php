<div wire:key="team-member-row-{{ $member->id }}"
    x-cloak x-show="isMemberVisible({{ $member->id }})"
    x-bind:style="{ order: memberOrder({{ $member->id }}) }"
    x-data="{ section: null }"
    class="-mb-px border-b border-neutral-200 dark:border-white/[0.07]">
<div @class([
    'data-table-row team-members-table-grid',
    'team-members-table-grid-2fa' => auth()->user()?->can('manageMembers', currentTeam()),
])>
    <div>
        <div class="flex items-center gap-2">
            <div
                class="flex size-7 shrink-0 items-center justify-center rounded-lg bg-neutral-100 text-[11px] font-semibold text-neutral-600 dark:bg-white/[0.06] dark:text-fg-dim">
                {{ Str::upper(Str::substr($member->name ?: $member->email, 0, 1)) }}
            </div>
            <span class="truncate text-[13px] font-medium text-black dark:text-fg">{{ $member->name }}</span>
            @if ($member->id === Auth::id())
                <span
                    class="rounded-full bg-coollabs/10 px-1.5 py-0.5 text-[10px] font-medium text-coollabs dark:bg-warning/15 dark:text-warning">
                    {{ __('You') }}
                </span>
            @endif
        </div>
    </div>
    <div class="truncate text-[12px] text-neutral-500 dark:text-fg-dim">{{ $member->email }}</div>
    <div class="flex flex-wrap items-center gap-1">
        @if (currentTeam()?->isGetOdooPlanTeam() && $memberRole === 'owner')
            <span
                class="inline-flex rounded-full bg-coollabs/10 px-2 py-0.5 text-[10px] font-medium text-coollabs dark:bg-warning/15 dark:text-warning">
                {{ __('Principal') }}
            </span>
        @else
            <span
                class="inline-flex rounded-full bg-neutral-100 px-2 py-0.5 text-[10px] font-medium capitalize text-neutral-600 dark:bg-white/[0.06] dark:text-fg-dim">
                {{ $memberRole }}
            </span>
        @endif
    </div>
    @can('manageMembers', currentTeam())
        <div class="flex items-center">
            <x-two-factor-badge :enabled="filled($member->two_factor_confirmed_at)" />
        </div>
    @endcan
    <div class="flex justify-end">
        @can('manageMembers', currentTeam())
            @if ($member->id !== Auth::id())
                <div class="relative" x-data="{ open: false }" @keydown.escape.window="open = false"
                    @click.outside="open = false">
                    <button type="button" class="button h-7! px-2.5! text-[11px]!" @click="open = !open"
                        aria-haspopup="menu" :aria-expanded="open">
                        {{ __('Manage') }}
                    </button>
                    <div x-show="open" x-cloak role="menu"
                        class="listbox-panel top-full! right-0! left-auto! mt-1! w-36! min-w-0!">
                        @if (Auth::user()->isOwner())
                            @if ($memberRole !== 'owner' && ! currentTeam()?->isGetOdooPlanTeam())
                                <button type="button" class="listbox-option justify-start!" wire:click="makeOwner"
                                    @click="open = false">
                                    {{ __('Make owner') }}
                                </button>
                            @endif
                            @if ($memberRole !== 'admin' && $memberRole !== 'owner')
                                <button type="button" class="listbox-option justify-start!" wire:click="makeAdmin"
                                    @click="open = false">
                                    {{ __('Make admin') }}
                                </button>
                            @endif
                            @if ($memberRole !== 'member' && $memberRole !== 'owner')
                                <button type="button" class="listbox-option justify-start!"
                                    wire:click="makeReadonly" @click="open = false">
                                    {{ __('Make member') }}
                                </button>
                            @endif
                        @elseif (Auth::user()->isAdmin())
                            @if ($memberRole === 'admin')
                                <button type="button" class="listbox-option justify-start!"
                                    wire:click="makeReadonly" @click="open = false">
                                    {{ __('Make member') }}
                                </button>
                            @elseif ($memberRole === 'member')
                                <button type="button" class="listbox-option justify-start!" wire:click="makeAdmin"
                                    @click="open = false">
                                    {{ __('Make admin') }}
                                </button>
                            @endif
                        @endif
                        @if (! (currentTeam()?->isGetOdooPlanTeam() && $memberRole === 'owner'))
                            <div class="my-1 border-t border-neutral-200 dark:border-white/[0.08]"></div>
                            <button type="button" class="listbox-option justify-start! text-error! hover:text-error!"
                                wire:click="remove" @click="open = false">
                                {{ __('Remove member') }}
                            </button>
                        @endif
                    </div>
                </div>
            @endif
        @endcan
    </div>
</div>
@if ($canEditLimits || $canGrantOdoo || $environmentChoices !== null)
    <div class="flex flex-wrap gap-2 px-4 pb-3 sm:pl-[3.25rem]">
        @if ($canEditLimits)
            <x-team.member-section-toggle section="limits" title="{{ __('Limits') }}" :summary="$limitsSummary" />
        @endif
        @if ($canGrantOdoo)
            <x-team.member-section-toggle section="odoo" title="{{ __('Odoo permissions') }}" :summary="$odooSummary" />
        @endif
        @if ($environmentChoices !== null)
            <x-team.member-section-toggle section="environments" title="{{ __('Environments') }}" :summary="$environmentSummary" />
        @endif
    </div>
@endif
@if ($canEditLimits)
    <form wire:submit="saveCreationLimits" x-show="section === 'limits'" x-cloak
        class="flex flex-col gap-3 border-t border-neutral-200 px-4 py-4 sm:pl-[3.25rem] dark:border-white/[0.07]">
        <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
            {{ __('These limits belong to this admin. Leave a field empty for no limit. A member never receives servers or S3.') }}
        </p>
        <div class="grid gap-3 sm:grid-cols-3">
            <div>
                <x-forms.input id="maxProjects" type="number" min="0" label="{{ __('Projects') }}" />
                <p class="mt-1 text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('In use: :count. How many projects this admin can create.', ['count' => $usage['projects']]) }}</p>
            </div>
            <div>
                <x-forms.input id="maxEnvironments" type="number" min="0" label="{{ __('Environments') }}" />
                <p class="mt-1 text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('In use: :count. Production and staging together.', ['count' => $usage['environments']]) }}</p>
            </div>
            <div>
                <x-forms.input id="maxMembers" type="number" min="0" label="{{ __('Members') }}" />
                <p class="mt-1 text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('In use: :count. People this admin can invite.', ['count' => $usage['members']]) }}</p>
            </div>
            <div>
                <x-forms.input id="maxProductionBranches" type="number" min="0" label="{{ __('Production branches') }}" />
                <p class="mt-1 text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('In use: :count. One production Odoo per project.', ['count' => $usage['production_branches']]) }}</p>
            </div>
            <div>
                <x-forms.input id="maxStagingBranches" type="number" min="0" label="{{ __('Staging branches') }}" />
                <p class="mt-1 text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('In use: :count. Staging uses the same Odoo version as production.', ['count' => $usage['staging_branches']]) }}</p>
            </div>
            <div>
                <x-forms.input id="maxServices" type="number" min="0" label="{{ __('Services') }}" />
                <p class="mt-1 text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('In use: :count. Services this admin can create.', ['count' => $usage['services']]) }}</p>
            </div>
            <div>
                <x-forms.listbox id="githubAppId" label="{{ __('GitHub account') }}" :options="$githubApps" />
                <p class="mt-1 text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('The GitHub account this admin uses when launching Odoo.') }}</p>
            </div>
            <div class="sm:col-span-2 flex flex-col gap-2">
                <x-forms.checkbox id="canAddServers" label="{{ __('Can add servers') }}" />
                <p class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('Off unless you turn it on. A member cannot receive it.') }}</p>
            </div>
            <div class="flex items-end">
                <x-forms.button type="submit">
                    {{ __('Save limits') }}
                </x-forms.button>
            </div>
        </div>
    </form>
@endif
@if ($canGrantOdoo)
    <form wire:submit="saveOdooAbilities" x-show="section === 'odoo'" x-cloak
        class="flex flex-col items-start gap-2 border-t border-neutral-200 px-4 py-4 sm:pl-[3.25rem] dark:border-white/[0.07]">
        <p class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('What this member can do in Odoo. Servers and S3 stay with the owner.') }}</p>
        @foreach ($grantableOdooAbilities as $ability)
            <label class="flex items-center gap-2 text-[13px]">
                <input type="checkbox" value="{{ $ability }}" wire:model="odooAbilities">
                <span>{{ \App\Domain\Odoo\OdooAbilities::label($ability) }}</span>
            </label>
        @endforeach
        <x-forms.button type="submit" class="mt-1">{{ __('Save Odoo abilities') }}</x-forms.button>
    </form>
@endif
@if ($environmentChoices !== null)
    <form wire:submit="saveEnvironmentAccess" x-show="section === 'environments'" x-cloak
        class="flex flex-col items-start gap-3 border-t border-neutral-200 px-4 py-4 sm:pl-[3.25rem] dark:border-white/[0.07]">
        <x-team.environment-access :choices="$environmentChoices" />
        <x-forms.button type="submit">{{ __('Save access') }}</x-forms.button>
    </form>
@endif
</div>
