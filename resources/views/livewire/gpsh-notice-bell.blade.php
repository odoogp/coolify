{{-- Alpine must not sit on the Livewire root: wire:poll morphs that node and
     leaves x-show/x-text resolving against the layout sidebar scope (open/collapsed),
     which throws "show/title/body is not defined" and breaks the rest of the page. --}}
<div @if ($waiting) wire:poll.5s @else wire:poll.15s @endif>
    <div class="relative"
        x-data="{
            open: false,
            show: false,
            title: '',
            body: '',
            hide: null,
            onToast(event) {
                const detail = event.detail || {};
                this.title = detail.title || '';
                this.body = detail.body || '';
                this.show = true;
                clearTimeout(this.hide);
                this.hide = setTimeout(() => { this.show = false }, (detail.seconds || 8) * 1000);
            },
        }"
        x-on:gpsh-toast.window="onToast($event)"
        @click.outside="open = false">
        <button type="button"
            class="relative flex size-8 items-center justify-center rounded-lg text-neutral-500 hover:bg-neutral-100 hover:text-black dark:text-fg-dim dark:hover:bg-white/[0.06] dark:hover:text-white"
            x-on:click="open = !open" aria-label="{{ __('Notices') }}">
            <x-reicon name="notifications" class="size-4" />
            @if ($unread > 0)
                <span class="absolute right-1 top-1 size-2 rounded-full bg-coollabs dark:bg-warning"></span>
            @endif
        </button>
        <div x-cloak x-show="open"
            class="notice-panel z-[80] overflow-hidden rounded-xl border border-neutral-200 bg-white shadow-lg dark:border-white/[0.08] dark:bg-panel">
            <div class="flex shrink-0 items-center justify-between gap-2 border-b border-neutral-200 px-3 py-2 dark:border-white/[0.06]">
                <span class="min-w-0 truncate text-[13px] font-medium">{{ __('Notices') }}</span>
                <div class="flex shrink-0 items-center gap-2">
                    @if ($unread > 0)
                        <button type="button" wire:click="markAllRead"
                            class="text-[12px] text-neutral-500 hover:text-black dark:text-fg-dim dark:hover:text-white">
                            {{ __('Mark as read') }}
                        </button>
                    @endif
                    @if ($notices->isNotEmpty())
                        <button type="button" wire:click="deleteAll"
                            wire:confirm="{{ __('Clear all notices from this list?') }}"
                            class="text-[12px] text-neutral-500 hover:text-black dark:text-fg-dim dark:hover:text-white">
                            {{ __('Delete all') }}
                        </button>
                    @endif
                </div>
            </div>
            <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain">
                @forelse ($notices as $notice)
                    <button type="button" wire:key="notice-{{ $notice->id }}" wire:click="openNotice({{ $notice->id }})"
                        class="block w-full border-b border-neutral-100 px-3 py-2.5 text-left last:border-b-0 hover:bg-neutral-50 dark:border-white/[0.04] dark:hover:bg-white/[0.03]">
                        <span class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[11px] text-neutral-500 dark:text-fg-faint">
                            @if ($loop->first)
                                <span
                                    class="rounded-full bg-coollabs/15 px-1.5 py-0.5 text-[10px] font-medium text-coollabs dark:bg-warning/15 dark:text-warning">{{ __('Latest') }}</span>
                            @endif
                            <span>{{ $notice->kindLabel() }}</span>
                            <span>{{ $notice->audienceLabel() }}</span>
                        </span>
                        <span class="mt-0.5 flex items-center gap-1.5 text-[13px] font-medium text-black dark:text-white">
                            @if ($notice->progress !== null)
                                <svg data-notice-pending class="size-3 shrink-0 animate-spin text-blue-600 motion-reduce:animate-none dark:text-sky-300" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                                    <path d="M22 12a10 10 0 0 0-10-10" stroke="currentColor" stroke-width="4" stroke-linecap="round" />
                                </svg>
                            @endif
                            <span class="min-w-0 break-words">{{ $notice->title }}</span>
                        </span>
                        <span class="mt-0.5 block break-words text-[12px] leading-5 text-neutral-600 dark:text-fg-dim">{{ str($notice->body)->limit(140) }}</span>
                        @if (filled($notice->actionLabel()))
                            <span class="mt-1 block text-[12px] font-medium text-coollabs dark:text-warning">{{ $notice->actionLabel() }}</span>
                        @endif
                    </button>
                @empty
                    <p class="px-3 py-6 text-center text-[13px] text-neutral-500 dark:text-fg-faint">{{ __('No notices') }}</p>
                @endforelse
            </div>
            @if (isInstanceOwner())
                <a href="{{ route('notifications.center') }}" {{ wireNavigate() }}
                    class="block shrink-0 border-t border-neutral-200 px-3 py-2 text-center text-[12px] font-medium text-black hover:bg-neutral-50 dark:border-white/[0.06] dark:text-white dark:hover:bg-white/[0.03]">
                    {{ __('Notification center') }}
                </a>
            @endif
        </div>
        {{-- Only the announce instance teleports: desktop + mobile bells both listen to
             gpsh-toast.window, so two teleports would show the same card twice. --}}
        @if ($announce)
            <template x-teleport="#gpsh-activity-stack">
                {{-- order-first + flex-col-reverse → toast sits above the updates pill --}}
                <div x-cloak x-show="show" x-transition.opacity.duration.200ms
                    class="pointer-events-auto relative order-first w-full rounded-lg border border-neutral-200 bg-white p-3 pr-10 shadow-lg dark:border-white/[0.08] dark:bg-panel">
                    <button type="button"
                        class="absolute right-2.5 top-2.5 flex size-7 items-center justify-center rounded-md text-neutral-400 transition-colors hover:bg-black/5 hover:text-neutral-700 dark:text-fg-faint dark:hover:bg-white/[0.06] dark:hover:text-fg"
                        x-on:click="clearTimeout(hide); show = false"
                        aria-label="{{ __('Dismiss') }}">
                        <x-reicon name="x" class="size-3.5" />
                    </button>
                    <p class="break-words text-sm font-medium text-black dark:text-white" x-text="title"></p>
                    <p class="mt-1 break-words text-sm text-neutral-600 dark:text-fg-dim" x-text="body"></p>
                </div>
            </template>
        @endif
    </div>
</div>
