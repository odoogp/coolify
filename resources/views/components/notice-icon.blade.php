@props(['tone' => 'info'])
@php
    [$icon, $colors] = match ($tone) {
        'success' => ['check-circle', 'bg-emerald-500/12 text-emerald-700 dark:text-emerald-300'],
        'warning' => ['alert-triangle', 'bg-amber-500/15 text-amber-800 dark:text-amber-300'],
        'error' => ['alert-circle', 'bg-red-500/12 text-red-700 dark:text-red-300'],
        'progress' => [null, 'bg-coollabs/10 text-coollabs dark:bg-warning/15 dark:text-warning'],
        default => ['notifications', 'bg-coollabs/10 text-coollabs dark:bg-warning/15 dark:text-warning'],
    };
@endphp
<span {{ $attributes->merge(['class' => 'flex size-9 shrink-0 items-center justify-center rounded-[10px] '.$colors]) }} aria-hidden="true">
    @if ($icon === null)
        <svg data-notice-pending class="spinner-current size-4 animate-spin motion-reduce:animate-none" viewBox="0 0 24 24" fill="none">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" />
            <path d="M22 12a10 10 0 0 0-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
        </svg>
    @else
        <x-reicon :name="$icon" class="size-[18px]" />
    @endif
</span>
