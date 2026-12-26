{{-- Team list inside the account menu; only rendered for people with several teams. --}}
<div class="mx-1 grid grid-cols-1 gap-0.5 pb-1">
    @php($currentTeam = auth()->user()->currentTeam())
    <div class="px-2 pt-1 pb-0.5 text-[11px] text-neutral-500 dark:text-fg-faint">{{ __('Switch team') }}</div>
    <div class="grid max-h-44 grid-cols-1 gap-0.5 overflow-y-auto scrollbar">
        @foreach (auth()->user()->teams as $team)
            <button type="button" wire:click="switch_to({{ $team->id }}, window.location.href)"
                @if ($team->id === $currentTeam->id) aria-current="true" @endif
                class="listbox-option w-full {{ $team->id === $currentTeam->id ? 'bg-neutral-100 font-medium text-black dark:bg-white/[0.07] dark:text-fg' : '' }}">
                <span class="min-w-0 flex-1 truncate text-left">{{ $team->name }}</span>
                @if ($team->id === $currentTeam->id)
                    <x-reicon name="check" class="size-3.5 shrink-0 text-blue-600 dark:text-sky-300" />
                @endif
            </button>
        @endforeach
    </div>
    @can('create', \App\Models\Team::class)
        <x-modal-input title="{{ __('New Team') }}">
            <x-slot:content>
                <button type="button" class="listbox-option w-full" @click="closePanel()">
                    <x-reicon name="plus" class="size-3.5 shrink-0" />
                    <span class="min-w-0 flex-1 text-left">{{ __('New team') }}</span>
                </button>
            </x-slot:content>
            <livewire:team.create :key="'team-switcher-create'" lazy />
        </x-modal-input>
    @endcan
</div>
