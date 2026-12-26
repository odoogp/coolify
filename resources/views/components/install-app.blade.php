{{-- Floating "Install the app" pill. Hidden until the browser can install and the app is not installed yet.
     Signed in, it sits beside the WhatsApp button on desktop and above the tab bar on phones.
     On the login screen of a phone it goes to the top, so it never covers the form or its links. --}}
<div data-install-app hidden @class([
    'fixed z-40 items-end gap-2 [&:not([hidden])]:flex',
    'flex-col right-4 bottom-24 lg:right-[5.5rem] lg:bottom-5' => auth()->check(),
    'flex-col-reverse top-12 right-4 lg:top-auto lg:bottom-4 lg:flex-col' => ! auth()->check(),
])>
    <p data-install-app-help="ios" hidden role="status"
        class="w-64 rounded-xl border border-neutral-200 bg-white p-3 text-[13px] leading-5 text-neutral-800 shadow-lg dark:border-white/10 dark:bg-panel dark:text-fg">
        {{ __('Tap Share, then Add to Home Screen.') }}
    </p>
    <p data-install-app-help="menu" hidden role="status"
        class="w-64 rounded-xl border border-neutral-200 bg-white p-3 text-[13px] leading-5 text-neutral-800 shadow-lg dark:border-white/10 dark:bg-panel dark:text-fg">
        {{ __('Open your browser menu and choose Install or Add to Home Screen.') }}
    </p>
    <div class="flex items-center rounded-full bg-blue-600 text-white shadow-lg">
        <button type="button" data-install-app-open
            class="flex min-h-11 items-center gap-2 rounded-l-full py-2 pr-2 pl-4 text-[14px] font-medium hover:bg-blue-700">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M12 4v11m0 0 4-4m-4 4-4-4M5 20h14" />
            </svg>
            {{ __('Install the app') }}
        </button>
        <button type="button" data-install-app-dismiss aria-label="{{ __('Not now') }}"
            class="flex size-11 items-center justify-center rounded-r-full text-white/80 hover:bg-blue-700 hover:text-white">
            <x-reicon name="x" class="size-4" />
        </button>
    </div>
</div>
<script data-navigate-once>
    (function () {
        const snoozeKey = 'gcInstallSnoozedUntil';
        const snoozeDays = 14;
        const asked = new URLSearchParams(location.search).get('install') === '1';
        const isIos = /iphone|ipad|ipod/i.test(navigator.userAgent)
            || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        let installEvent = null;
        let dismissed = false;

        const isInstalled = () => matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
        const isSnoozed = () => {
            try {
                return Number(localStorage.getItem(snoozeKey)) > Date.now();
            } catch (error) {
                return false;
            }
        };
        // Readable by the public website (a subdomain), so its own button hides once the app is installed.
        const remember = (installed) => {
            document.cookie = `gc_app=1; path=/; domain=${location.hostname}; samesite=lax; max-age=${installed ? 31536000 : 0}`
                + (location.protocol === 'https:' ? '; secure' : '');
        };
        const refresh = () => {
            const root = document.querySelector('[data-install-app]');
            if (root) {
                root.hidden = dismissed || isInstalled() || (!asked && isSnoozed()) || !(installEvent || isIos || asked);
            }
        };

        window.addEventListener('beforeinstallprompt', (event) => {
            event.preventDefault();
            installEvent = event;
            remember(false);
            refresh();
        });
        window.addEventListener('appinstalled', () => {
            installEvent = null;
            dismissed = true;
            remember(true);
            refresh();
        });
        document.addEventListener('livewire:navigated', refresh);
        document.addEventListener('click', async (event) => {
            const root = event.target.closest?.('[data-install-app]');
            if (!root) {
                return;
            }

            if (event.target.closest('[data-install-app-dismiss]')) {
                dismissed = true;
                try {
                    localStorage.setItem(snoozeKey, String(Date.now() + snoozeDays * 86400000));
                } catch (error) {}
                refresh();
            } else if (event.target.closest('[data-install-app-open]')) {
                if (!installEvent) {
                    const help = root.querySelector(`[data-install-app-help="${isIos ? 'ios' : 'menu'}"]`);
                    help.hidden = !help.hidden;

                    return;
                }

                // The browser allows one prompt per event; a new event arrives if the person says no.
                const prompt = installEvent;
                installEvent = null;
                await prompt.prompt();
                refresh();
            }
        });

        if (isInstalled()) {
            remember(true);
        }
        refresh();
    })();
</script>
