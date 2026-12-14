{{-- Drag to reorder; ↑/↓ on the focused handle does the same without a mouse. --}}
<button type="button" draggable="true"
    class="relative z-10 flex size-6 shrink-0 cursor-grab items-center justify-center rounded-md text-neutral-400 transition-colors hover:bg-neutral-100 hover:text-black active:cursor-grabbing dark:text-fg-faint dark:hover:bg-white/[0.06] dark:hover:text-fg"
    :aria-label="@js(__('Move :name', ['name' => '__NAME__'])).replace('__NAME__', environment.name)"
    title="{{ __('Drag to reorder') }}"
    x-on:click.stop
    x-on:dragstart.stop="startDrag($event, environment.uuid)"
    x-on:dragend="endDrag()"
    x-on:keydown.arrow-up.prevent.stop="moveBy(environment.uuid, -1)"
    x-on:keydown.arrow-down.prevent.stop="moveBy(environment.uuid, 1)">
    <svg class="size-3.5" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
        <circle cx="5.5" cy="3.5" r="1.25" /><circle cx="10.5" cy="3.5" r="1.25" />
        <circle cx="5.5" cy="8" r="1.25" /><circle cx="10.5" cy="8" r="1.25" />
        <circle cx="5.5" cy="12.5" r="1.25" /><circle cx="10.5" cy="12.5" r="1.25" />
    </svg>
</button>
