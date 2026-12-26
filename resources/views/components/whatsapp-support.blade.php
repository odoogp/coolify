@props(['number'])

@php
    $user = auth()->user();
    $who = trim((string) ($user->name ?? ''));
    if (filled($user?->email)) {
        $who = trim($who.' ('.$user->email.')');
    }
    $topics = [
        __('I cannot sign in'),
        __('I want to launch a project'),
        __('My launch is not working'),
        __('I want to upgrade my plan'),
        __('GitHub'),
        __('Something else'),
    ];
@endphp

{{-- Lives in the activity stack (bottom right, above the phone tab bar and the launch window).
     The pill is not permanent: it shows while something launches and once every few days.
     The user menu opens the same topics through data-open-support. --}}
<div data-support-nudge hidden
    class="pointer-events-auto ml-auto items-center rounded-full bg-[#128C7E] text-white shadow-lg [&:not([hidden])]:flex">
    <button type="button" data-open-support
        class="flex min-h-11 items-center gap-2 rounded-l-full py-2 pr-2 pl-4 text-sm font-medium">
        <svg viewBox="0 0 24 24" fill="currentColor" class="size-5" aria-hidden="true"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 0 1-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 0 1-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 0 1 2.893 6.994c-.003 5.45-4.435 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0 0 12.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 0 0 5.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 0 0-3.48-8.413" /></svg>
        {{ __('Do you need help?') }}
    </button>
    <button type="button" data-support-dismiss aria-label="{{ __('Dismiss') }}"
        class="flex size-11 items-center justify-center rounded-r-full text-white/80 hover:text-white">
        <x-reicon name="x" class="size-4" />
    </button>
</div>

<dialog data-support-topics autofocus aria-labelledby="support-topics-title"
    class="pointer-events-auto m-0 mx-auto outline-none mt-auto w-full max-w-md overflow-hidden rounded-t-3xl border-0 bg-white p-0 text-neutral-900 shadow-2xl backdrop:bg-black/50 sm:my-auto sm:rounded-3xl dark:bg-panel dark:text-fg">
    <div class="p-6 pb-[max(1.5rem,env(safe-area-inset-bottom))]">
        <div class="flex items-start justify-between gap-3">
            <div class="flex min-w-0 items-center gap-3">
                <span class="flex size-11 shrink-0 items-center justify-center rounded-full bg-[#25D366] text-white">
                    <svg viewBox="0 0 24 24" fill="currentColor" class="size-6" aria-hidden="true"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 0 1-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 0 1-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 0 1 2.893 6.994c-.003 5.45-4.435 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0 0 12.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 0 0 5.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 0 0-3.48-8.413" /></svg>
                </span>
                <div class="min-w-0">
                    <h2 id="support-topics-title" class="text-lg font-semibold">{{ __('Request help') }}</h2>
                    <p class="text-sm text-neutral-600 dark:text-fg-dim">{{ __('Which area do you want to talk about?') }}</p>
                </div>
            </div>
            <form method="dialog">
                <button class="-mt-1 -mr-2 flex size-11 items-center justify-center rounded-full text-neutral-500 hover:bg-neutral-100 dark:text-fg-dim dark:hover:bg-white/[0.06]"
                    aria-label="{{ __('Close') }}">
                    <x-reicon name="x" class="size-4" />
                </button>
            </form>
        </div>
        <div class="mt-4 grid gap-1">
            @foreach ($topics as $topic)
                <a data-support-topic
                    class="flex min-h-12 items-center rounded-xl px-3 text-base text-neutral-800 hover:bg-neutral-100 hover:no-underline dark:text-fg dark:hover:bg-white/[0.06]"
                    target="_blank" rel="noopener noreferrer"
                    href="https://wa.me/{{ $number }}?text={{ rawurlencode(__('Hello, I am :who on :product. I need help with: :topic.', ['who' => $who !== '' ? $who : product_name(), 'product' => product_name(), 'topic' => $topic])) }}">
                    {{ $topic }}
                </a>
            @endforeach
        </div>
        <p class="mt-3 text-center text-xs text-neutral-500 dark:text-fg-dim">
            {{ __('Choose an option to continue on WhatsApp') }}
        </p>
    </div>
</dialog>

<script data-navigate-once>
    (function () {
        const second = 1000;
        const hour = 3600 * second;
        const day = 24 * hour;
        const loadedAt = Date.now();
        let launchedAt = null;
        let wasDeploying = false;
        let hideTimer = null;

        // Without storage nothing can remember a dismissal, so the pill stays away.
        const read = (key) => {
            try {
                return Number(localStorage.getItem(key));
            } catch (error) {
                return Infinity;
            }
        };
        const quiet = (launchFor, otherwiseFor) => {
            try {
                localStorage.setItem('gcHelpLaunchAfter', String(Date.now() + launchFor));
                localStorage.setItem('gcHelpAfter', String(Date.now() + otherwiseFor));
            } catch (error) {}
        };
        const hide = () => {
            clearTimeout(hideTimer);
            document.querySelector('[data-support-nudge]')?.setAttribute('hidden', '');
        };
        const show = () => {
            const nudge = document.querySelector('[data-support-nudge]');
            if (!nudge || document.querySelector('[data-support-topics][open]')) {
                return;
            }
            nudge.removeAttribute('hidden');
            quiet(hour, 3 * day);
            clearTimeout(hideTimer);
            hideTimer = setTimeout(hide, 20 * second);
        };

        ['startservice', 'startdatabase', 'startproxy'].forEach((name) => {
            window.addEventListener(name, () => launchedAt = Date.now());
        });
        setInterval(() => {
            const deploying = document.querySelector('[data-deploying]') !== null;
            if (deploying && !wasDeploying) {
                launchedAt = Date.now();
            }
            wasDeploying = deploying;
            if (document.hidden) {
                return;
            }

            const now = Date.now();
            if (launchedAt && now - launchedAt >= 30 * second) {
                launchedAt = null;
                if (now > read('gcHelpLaunchAfter')) {
                    show();
                }
            } else if (now - loadedAt >= 120 * second && now > read('gcHelpAfter')) {
                show();
            }
        }, 5 * second);

        document.addEventListener('click', (event) => {
            const target = event.target;
            if (target.closest?.('[data-support-dismiss]')) {
                quiet(day, 7 * day);
                hide();
            } else if (target.closest?.('[data-open-support]')) {
                hide();
                const topics = document.querySelector('[data-support-topics]');
                document.body.append(topics);
                topics.showModal();
            } else if (target.matches?.('[data-support-topics]') || target.closest?.('[data-support-topic]')) {
                document.querySelector('[data-support-topics]').close();
            }
        });
    })();
</script>
