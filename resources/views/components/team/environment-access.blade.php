@props(['choices'])

{{-- Limita a la persona a ciertos ambientes. Solo se pinta para el propietario de la plataforma. --}}
<div x-data="{ limited: $wire.entangle('limitEnvironments') }" class="flex flex-col gap-2" data-environment-access>
    <label class="flex items-center gap-2 text-[13px]">
        <input type="checkbox" x-model="limited" @disabled($choices === [])>
        <span>{{ __('Can only see the environments I choose') }}</span>
    </label>
    @if ($choices === [])
        <p class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('This team has no environments yet.') }}</p>
    @endif
    <div x-show="limited" x-cloak class="flex flex-col gap-2 pl-6">
        <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
            {{ __('Everything else in the team stays hidden: other environments, servers, keys and members.') }}
        </p>
        <div class="flex max-h-64 flex-col gap-2 overflow-y-auto">
            @foreach ($choices as $choice)
                <label class="flex items-center gap-2 text-[13px]" wire:key="environment-choice-{{ $choice['id'] }}">
                    <input type="checkbox" value="{{ $choice['id'] }}" wire:model="environmentIds">
                    <span class="min-w-0 truncate">{{ $choice['label'] }}</span>
                </label>
            @endforeach
        </div>
        @error('environmentIds')
            <p class="text-[12px] text-error" role="alert">{{ $message }}</p>
        @enderror
    </div>
</div>
