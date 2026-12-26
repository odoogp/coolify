@props(['items', 'title' => null])

{{-- Plain list of places to go: icon, name and one line saying what it is for. --}}
<section class="mb-0! min-w-0">
    @if ($title)
        <h2 class="mb-3 text-[15px]! font-semibold! text-black dark:text-fg">{{ $title }}</h2>
    @endif
    <div class="divide-y divide-neutral-200 overflow-hidden rounded-xl border border-neutral-200 bg-white dark:divide-white/[0.08] dark:border-white/[0.08] dark:bg-white/[0.025]">
        @foreach ($items as $item)
            <a href="{{ $item['href'] }}"
                @if ($item['newTab'] ?? false) target="_blank" rel="noopener noreferrer" @elseif (! ($item['fullLoad'] ?? false)) {{ wireNavigate() }} @endif
                class="flex min-h-15 min-w-0 items-center gap-3 px-4 py-2.5 transition-colors hover:bg-neutral-50 hover:no-underline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-blue-600 dark:hover:bg-white/[0.04]">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-neutral-100 text-neutral-600 dark:bg-white/[0.05] dark:text-fg-dim">
                    <x-reicon name="{{ $item['icon'] }}" class="size-4" />
                </span>
                <span class="min-w-0 flex-1">
                    <span class="block text-[13px] font-medium text-black dark:text-fg">{{ $item['label'] }}</span>
                    <span class="block text-[12px] text-neutral-500 dark:text-fg-faint">{{ $item['description'] }}</span>
                </span>
                <x-reicon name="{{ ($item['newTab'] ?? false) ? 'external-link' : 'chevron-down' }}"
                    class="size-3.5 shrink-0 text-neutral-400 dark:text-fg-faint {{ ($item['newTab'] ?? false) ? '' : '-rotate-90' }}" />
            </a>
        @endforeach
    </div>
</section>
