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
    <p data-install-app-help hidden role="status"
        class="px-2 pb-1.5 pl-8 text-xs leading-5 text-neutral-500 dark:text-fg-faint">
        {{ __('Tap Share, then Add to Home Screen.') }}
    </p>
</div>
@once
    <script data-navigate-once>
        (function () {
            // iOS has no install prompt: the option explains the two taps instead.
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
                const button = event.target.closest?.('[data-install-app-open]');
                if (!button) {
                    return;
                }

                if (!installEvent) {
                    const help = button.parentElement.querySelector('[data-install-app-help]');
                    help.hidden = !help.hidden;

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
