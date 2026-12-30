@props(['section', 'title', 'summary'])

{{-- Abre o cierra un panel del miembro. El componente padre guarda en "section" cuál está abierto. --}}
<button type="button" data-member-section-toggle="{{ $section }}"
    x-on:click="section = section === @js($section) ? null : @js($section)"
    x-bind:aria-expanded="(section === @js($section)).toString()" aria-expanded="false"
    {{ $attributes->class('inline-flex min-h-8 max-w-full items-center gap-1.5 rounded-lg border border-neutral-200 px-2.5 py-1 text-left text-[12px] text-black transition-colors hover:bg-neutral-100 dark:border-white/[0.08] dark:text-fg dark:hover:bg-white/[0.07]') }}>
    <span class="font-medium">{{ $title }}</span>
    <span class="text-neutral-500 dark:text-fg-dim">{{ $summary }}</span>
    <span class="flex shrink-0 opacity-55 transition-transform motion-reduce:transition-none"
        x-bind:class="section === @js($section) && 'rotate-180'">
        <x-reicon name="chevron-down" class="size-3" />
    </span>
</button>
