@php
    $highUsage = 80;
    $storage = $capacity['storage'] ?? null;
    $cpu = $capacity['cpu'] ?? null;
    $memory = $capacity['memory'] ?? null;
    $amountLeft = fn (?array $amounts) => $amounts
        ? __(':free free of :total', ['free' => formatBytes($amounts['free'], 1), 'total' => formatBytes($amounts['total'], 1)])
        : null;
    $meters = [
        ['key' => 'storage', 'label' => __('Storage'), 'icon' => 'disk', 'percent' => $storage['percent'] ?? null, 'detail' => $amountLeft($storage)],
        ['key' => 'cpu', 'label' => __('CPU'), 'icon' => 'cpu', 'percent' => $cpu['percent'] ?? null, 'detail' => $cpu === null ? null : collect([
            __(':percent% free', ['percent' => round(100 - $cpu['percent'])]),
            $cpu['cores'] ? trans_choice(':count core|:count cores', $cpu['cores'], ['count' => $cpu['cores']]) : null,
        ])->filter()->join(', ')],
        ['key' => 'memory', 'label' => __('RAM memory'), 'icon' => 'memory', 'percent' => $memory['percent'] ?? null, 'detail' => $amountLeft($memory)],
    ];
@endphp
<div wire:init="loadCapacity" wire:poll.60s.visible="loadCapacity" class="min-w-0" data-server-capacity>
    @if ($failed)
        <p class="text-[13px] text-neutral-500 dark:text-fg-dim">
            {{ __('We could not read this server right now. We will try again in a minute.') }}
        </p>
    @else
        <div class="grid min-w-0 grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-3">
            @foreach ($meters as $meter)
                @php
                    $percent = $meter['percent'];
                    $isHigh = $percent !== null && $percent >= $highUsage;
                @endphp
                <div class="min-w-0" data-capacity-meter="{{ $meter['key'] }}">
                    <div class="flex items-center justify-between gap-2 text-[13px]">
                        <span class="flex min-w-0 items-center gap-1.5 text-neutral-500 dark:text-fg-dim">
                            <x-reicon name="{{ $meter['icon'] }}" class="size-3.5 shrink-0" />
                            <span class="truncate">{{ $meter['label'] }}</span>
                        </span>
                        <span class="shrink-0 font-semibold tabular-nums text-black dark:text-fg">
                            {{ $percent === null ? '-' : round($percent).'%' }}
                        </span>
                    </div>
                    <div class="mt-2 h-2 overflow-hidden rounded-full bg-neutral-200/70 dark:bg-white/[0.08]"
                        role="meter" aria-label="{{ $meter['label'] }}" aria-valuemin="0" aria-valuemax="100"
                        @if ($percent !== null) aria-valuenow="{{ round($percent) }}" @endif
                        aria-valuetext="{{ $meter['detail'] ?? __('Reading') }}">
                        <div @class([
                            'h-full rounded-full transition-[width] duration-500 motion-reduce:transition-none',
                            'bg-amber-500 dark:bg-amber-400' => $isHigh,
                            'bg-blue-600 dark:bg-sky-400' => ! $isHigh,
                        ]) style="width: {{ $percent ?? 0 }}%"></div>
                    </div>
                    <p class="mt-1.5 text-[12px] text-neutral-500 dark:text-fg-dim">
                        @if ($meter['detail'] !== null)
                            {{ $meter['detail'] }}@if ($isHigh)<span class="font-medium text-amber-700 dark:text-amber-300">. {{ __('Running low') }}</span>@endif
                        @else
                            {{ $capacity === null ? __('Reading') : __('Not available') }}
                        @endif
                    </p>
                </div>
            @endforeach
        </div>
    @endif
</div>
