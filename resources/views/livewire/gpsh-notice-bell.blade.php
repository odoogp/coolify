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
            tone: 'info',
            hide: null,
            onToast(event) {
                const detail = event.detail || {};
                this.title = detail.title || '';
                this.body = detail.body || '';
                this.tone = ['success', 'warning', 'error', 'progress'].includes(detail.tone) ? detail.tone : 'info';
                this.show = true;
                this.hideIn(detail.seconds || 8);
            },
            hideIn(seconds) {
                clearTimeout(this.hide);
                this.hide = setTimeout(() => { this.show = false }, seconds * 1000);
            },
        }"
        x-on:gpsh-toast.window="onToast($event)"
        @click.outside="open = false" x-on:keydown.escape.window="open = false">
        <button type="button"
            class="relative flex size-8 items-center justify-center rounded-lg text-neutral-500 hover:bg-neutral-100 hover:text-black dark:text-fg-dim dark:hover:bg-white/[0.06] dark:hover:text-white"
            x-on:click="open = !open" :aria-expanded="open" aria-label="{{ __('Notices') }}">
            <x-reicon name="notifications" class="size-4" />
            @if ($unread > 0)
                <span class="absolute right-1 top-1 size-2 rounded-full bg-coollabs dark:bg-warning"></span>
            @endif
        </button>
        <div x-cloak x-show="open" x-transition.opacity.duration.150ms
            class="notice-panel notice-surface z-[80] overflow-hidden rounded-2xl">
            <div class="flex shrink-0 items-center justify-between gap-3 px-4 pb-2.5 pt-3.5">
                <span class="min-w-0 truncate text-[15px] font-semibold text-neutral-950 dark:text-white">{{ __('Notices') }}</span>
                <div class="flex shrink-0 items-center gap-3">
                    @if ($unread > 0)
                        <button type="button" wire:click="markAllRead"
                            class="text-[12px] font-medium text-coollabs hover:underline dark:text-warning">
                            {{ __('Mark as read') }}
                        </button>
                    @endif
                    @if ($notices->isNotEmpty())
                        <button type="button" wire:click="deleteAll"
                            wire:confirm="{{ __('Clear all notices from this list?') }}"
                            class="text-[12px] font-medium text-neutral-600 hover:text-black hover:underline dark:text-fg-dim dark:hover:text-white">
                            {{ __('Delete all') }}
                        </button>
                    @endif
                </div>
            </div>
            <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-2 pb-2">
                @forelse ($notices as $notice)
                    <button type="button" wire:key="notice-{{ $notice->id }}" wire:click="openNotice({{ $notice->id }})"
                        class="flex w-full gap-3 rounded-xl px-2 py-2.5 text-left transition-colors hover:bg-black/[0.04] dark:hover:bg-white/[0.06]">
                        <x-notice-icon :tone="$notice->tone()" />
                        <span class="min-w-0 flex-1">
                            <span class="block break-words text-[13px] font-semibold leading-5 text-neutral-950 dark:text-white">{{ $notice->title }}</span>
                            <span class="mt-0.5 line-clamp-3 break-words text-[12px] leading-[1.125rem] text-neutral-600 dark:text-fg-dim">{{ $notice->body }}</span>
                            <span class="mt-1.5 flex flex-wrap items-center gap-x-2 text-[12px] text-neutral-500 dark:text-fg-dim">
                                @if (filled($notice->actionLabel()))
                                    <span class="font-semibold text-coollabs dark:text-warning">{{ $notice->actionLabel() }}</span>
                                @endif
                                @if ($loop->first)
                                    <span>{{ __('Latest') }}</span>
                                @endif
                                <span>{{ $notice->created_at?->diffForHumans() }}</span>
                            </span>
                        </span>
                    </button>
                @empty
                    <div class="flex flex-col items-center gap-2.5 px-4 pb-8 pt-6 text-center">
                        <x-notice-icon />
                        <p class="text-[13px] text-neutral-600 dark:text-fg-dim">{{ __('No notices') }}</p>
                    </div>
                @endforelse
            </div>
            @if (isInstanceOwner())
                <a href="{{ route('notifications.center') }}" {{ wireNavigate() }}
                    class="block shrink-0 border-t border-black/[0.07] px-4 py-3 text-center text-[13px] font-medium text-neutral-900 hover:bg-black/[0.03] dark:border-white/[0.08] dark:text-white dark:hover:bg-white/[0.04]">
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
                    role="status" x-on:mouseenter="clearTimeout(hide)" x-on:mouseleave="hideIn(3)"
                    class="notice-surface pointer-events-auto relative order-first flex w-full gap-3 rounded-2xl p-3.5 pr-11">
                    <button type="button"
                        class="absolute right-2.5 top-2.5 flex size-7 items-center justify-center rounded-md text-neutral-400 transition-colors hover:bg-black/5 hover:text-neutral-700 dark:text-fg-faint dark:hover:bg-white/[0.06] dark:hover:text-fg"
                        x-on:click="clearTimeout(hide); show = false"
                        aria-label="{{ __('Dismiss') }}">
                        <x-reicon name="x" class="size-3.5" />
                    </button>
                    @foreach (['info', 'success', 'warning', 'error', 'progress'] as $toastTone)
                        <x-notice-icon :tone="$toastTone" x-show="tone === '{{ $toastTone }}'" />
                    @endforeach
                    <div class="min-w-0 flex-1 self-center">
                        <p class="break-words text-sm font-semibold leading-5 text-neutral-950 dark:text-white" x-text="title"></p>
                        <p x-show="body" class="mt-0.5 line-clamp-4 break-words text-[13px] leading-[1.15rem] text-neutral-600 dark:text-fg-dim" x-text="body"></p>
                    </div>
                </div>
            </template>
        @endif
    </div>
</div>
