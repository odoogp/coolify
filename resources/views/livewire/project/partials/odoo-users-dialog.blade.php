{{-- "Connect as": pick an internal user. Needs $users, $enterUrl and $closeProperty (the Livewire flag that keeps it open).
     Teleported out of #resource-action-hud-slot: header backdrop-blur makes position:fixed relative to the bar. --}}
<template x-teleport="body">
    <div class="fixed inset-0 z-[1200] flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true"
        aria-label="{{ __('Internal Users') }}"
        x-data="{
            search: '',
            plain(text) { return String(text).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase() },
            matches(text) { return this.plain(text).includes(this.plain(this.search.trim())) },
            get nothingFound() { return this.search.trim() !== '' && ! @js(array_map(fn (array $user): string => $user['name'].' '.$user['login'], $users)).some((text) => this.matches(text)) },
        }"
        x-on:mousedown.self="$wire.$set('{{ $closeProperty }}', false)"
        x-on:keydown.escape.window="$wire.$set('{{ $closeProperty }}', false)">
        <div data-odoo-users
            class="flex max-h-[calc(100dvh-2rem)] w-full max-w-lg flex-col overflow-hidden rounded-xl border border-neutral-200 bg-white text-black shadow-xl dark:border-white/10 dark:bg-[#0f1930] dark:text-fg">
            <div class="shrink-0 border-b border-neutral-200 p-4 dark:border-white/10">
                <div class="flex items-center justify-between gap-3">
                    <h2 class="text-base font-semibold">{{ __('Internal Users') }} ({{ count($users) }})</h2>
                    <button type="button" class="-mr-2 rounded-lg px-2 py-1.5 text-sm font-medium text-neutral-600 hover:bg-neutral-100 dark:text-fg-dim dark:hover:bg-white/[0.06]" wire:click="$set('{{ $closeProperty }}', false)">{{ __('Close') }}</button>
                </div>
                @if (count($users) > 6)
                    <input type="search" class="input mt-3 w-full placeholder:text-neutral-500! dark:placeholder:text-fg-dim!" x-model="search" x-init="$nextTick(() => $el.focus())"
                        placeholder="{{ __('Search by name or email') }}" aria-label="{{ __('Search by name or email') }}">
                @endif
            </div>
            <div class="min-h-0 flex-1 divide-y divide-neutral-200 overflow-y-auto overscroll-contain px-4 dark:divide-white/10">
                @forelse ($users as $user)
                    <div class="flex items-center justify-between gap-3 py-2.5 text-sm" wire:key="odoo-user-{{ $user['login'] }}"
                        x-show="matches(@js($user['name'].' '.$user['login']))">
                        <div class="min-w-0">
                            <p class="truncate font-medium text-black dark:text-fg" title="{{ $user['name'] }}">{{ $user['name'] }}</p>
                            <p class="truncate text-[13px] text-neutral-500 dark:text-fg-dim" title="{{ $user['login'] }}">{{ $user['login'] }}</p>
                        </div>
                        <a class="-mr-2 shrink-0 rounded-lg px-2 py-2 font-medium text-coollabs hover:bg-neutral-100 dark:text-blue-300 dark:hover:bg-white/[0.06]" target="_blank" rel="noopener noreferrer"
                            aria-label="{{ __('Connect as :name', ['name' => $user['name']]) }}"
                            href="{{ $enterUrl }}?login={{ urlencode($user['login']) }}">{{ __('Connect') }}</a>
                    </div>
                @empty
                    <p class="py-4 text-sm text-neutral-500 dark:text-fg-dim">
                        {{ __('Odoo has no internal users yet, or it is still starting.') }}</p>
                @endforelse
                <p x-cloak x-show="nothingFound" class="py-4 text-sm text-neutral-500 dark:text-fg-dim">
                    {{ __('No user matches your search.') }}</p>
            </div>
        </div>
    </div>
</template>
