{{-- "Install the app" option of the user menu. Shown only while the browser can install the panel and it is not
     installed yet: the script marks <html data-can-install>, so every copy of the menu follows it. --}}
<div class="hidden [[data-can-install]_&]:block" data-install-app>
    <button type="button" data-install-app-open class="listbox-option w-full">
        <span class="flex items-center gap-2">
            <svg class="size-4 opacity-80" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"
                stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M12 4v11m0 0 4-4m-4 4-4-4M5 20h14" />
            </svg>
            {{ __('Install the app') }}
        </span>
    </button>
</div>
@once
    {{-- iPhone and iPad: Apple only installs from the Share menu, so this sheet shows the steps. --}}
    <dialog data-install-app-steps aria-labelledby="install-app-title"
        class="m-0 mx-auto mt-auto w-full max-w-md rounded-t-3xl border-0 bg-white p-0 text-neutral-900 shadow-2xl backdrop:bg-black/50 sm:my-auto sm:rounded-3xl dark:bg-panel dark:text-fg">
        <div class="p-6 pb-[max(1.5rem,env(safe-area-inset-bottom))]">
            <h2 id="install-app-title" class="text-xl font-semibold">{{ __('Install GetCloud on your iPhone') }}</h2>
            <p class="mt-1 text-sm text-neutral-600 dark:text-fg-dim">{{ __('Apple asks you to do it from the browser. It takes three taps.') }}</p>
            <ol class="mt-5 grid gap-4">
                @foreach ([
                    ['title' => __('Tap Share'), 'hint' => __('If you do not see it, tap the three dots of the browser first.'), 'icon' => 'M12 15V3m0 0L8 7m4-4 4 4M7 11H5v10h14V11h-2'],
                    ['title' => __('Choose Add to Home Screen'), 'hint' => __('Scroll the list down if it does not show up.'), 'icon' => 'M4 4h16v16H4zM12 8v8M8 12h8'],
                    ['title' => __('Tap Add'), 'hint' => __('GetCloud appears next to your other apps. Sign in again the first time.'), 'icon' => 'm5 13 4.5 4.5L19 7'],
                ] as $step)
                    <li class="flex items-start gap-3.5">
                        <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-blue-600 dark:bg-white/[0.08] dark:text-fg">
                            <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"
                                stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="{{ $step['icon'] }}" />
                            </svg>
                        </span>
                        <span class="min-w-0">
                            <span class="block text-base font-semibold">{{ $loop->iteration }}. {{ $step['title'] }}</span>
                            <span class="block text-sm text-neutral-600 dark:text-fg-dim">{{ $step['hint'] }}</span>
                        </span>
                    </li>
                @endforeach
            </ol>
            <p class="mt-5 text-sm text-neutral-600 dark:text-fg-dim">{{ __('If the option is missing, open this page in Safari.') }}</p>
            <form method="dialog" class="mt-5">
                <button class="min-h-12 w-full rounded-full bg-blue-600 px-5 text-base font-semibold text-white hover:bg-blue-700">{{ __('Got it') }}</button>
            </form>
        </div>
    </dialog>
    <script data-navigate-once>
        (function () {
            // iOS has no install prompt: the option opens the steps instead.
            const isIos = /iphone|ipad|ipod/i.test(navigator.userAgent)
                || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
            const isInstalled = () => matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
            let installEvent = null;

            const refresh = () => {
                document.documentElement.toggleAttribute('data-can-install', !isInstalled() && Boolean(installEvent || isIos));
            };

            window.addEventListener('beforeinstallprompt', (event) => {
                event.preventDefault();
                installEvent = event;
                refresh();
            });
            window.addEventListener('appinstalled', () => {
                installEvent = null;
                refresh();
            });
            document.addEventListener('livewire:navigated', refresh);
            document.addEventListener('click', async (event) => {
                if (event.target.matches?.('[data-install-app-steps]')) {
                    event.target.close();

                    return;
                }

                if (!event.target.closest?.('[data-install-app-open]')) {
                    return;
                }

                if (!installEvent) {
                    // The menu that holds the sheet may be hidden, and a hidden parent would hide it too.
                    const steps = document.querySelector('[data-install-app-steps]');
                    document.body.append(steps);
                    steps.showModal();

                    return;
                }

                // The browser allows one prompt per event; a new event arrives if the person says no.
                const prompt = installEvent;
                installEvent = null;
                await prompt.prompt();
                refresh();
            });

            refresh();
        })();
    </script>
@endonce
