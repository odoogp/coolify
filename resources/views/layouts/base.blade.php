<!DOCTYPE html>
<html data-theme="dark" lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<script data-navigate-once>
    // Immediate theme application - runs before any rendering
    (function () {
        window.themeAccentForeground = (color) => {
            const channels = color.match(/[a-f\d]{2}/gi).map(channel => parseInt(channel, 16) * 0.85 + 255 * 0.15);
            const luminance = channels
                .map(channel => channel / 255)
                .map(channel => channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4)
                .reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);

            return luminance > 0.179 ? '#000000' : '#ffffff';
        };
        window.readThemeAccents = () => {
            const stored = localStorage.getItem('themeAccents');

            if (stored === null) {
                const theme = localStorage.theme === 'purple' ? 'custom' : (localStorage.theme || 'light');
                const seeded = localStorage.themeColor ? { [theme]: true } : {};
                localStorage.setItem('themeAccents', JSON.stringify(seeded));

                return seeded;
            }

            try {
                const parsed = JSON.parse(stored);

                return parsed && typeof parsed === 'object' ? parsed : {};
            } catch (error) {
                return {};
            }
        };
        /** 'original', 'accent' or a #rrggbb color. Until one is chosen it follows the accent of the theme. */
        window.storedBackground = () => {
            const stored = localStorage.background || '';

            if (stored === 'original' || stored === 'accent' || /^#[a-f\d]{6}$/i.test(stored)) {
                return stored;
            }

            const theme = localStorage.theme === 'purple' ? 'custom' : (localStorage.theme || 'light');

            return window.readThemeAccents()[theme] === true ? 'accent' : 'original';
        };
        window.applyStoredTheme = () => {
            const theme = localStorage.theme === 'purple' ? 'custom' : (localStorage.theme || 'light');
            const themeColor = localStorage.themeColor || '#2563EB';
            const usesAccent = window.readThemeAccents()[theme] === true;
            const isDark = theme === 'dark' || theme === 'custom' || theme === 'crystal' || (theme === 'system' && matchMedia('(prefers-color-scheme: dark)').matches);
            const surface = theme === 'custom' ? 'custom' : (theme === 'crystal' ? 'crystal' : (theme === 'crystal-light' ? 'crystal-light' : (isDark ? 'dark' : 'light')));
            const root = document.documentElement;

            localStorage.theme = theme;
            root.classList.toggle('dark', isDark);
            root.dataset.theme = surface;
            root.dataset.accent = usesAccent ? 'on' : 'off';

            if (usesAccent) {
                root.style.setProperty('--theme-base-color', themeColor);
                root.style.setProperty('--theme-accent-foreground', window.themeAccentForeground(themeColor));
            } else {
                root.style.removeProperty('--theme-base-color');
                root.style.removeProperty('--theme-accent-foreground');
            }

            const background = window.storedBackground();
            const tint = background === 'accent' ? themeColor : (background === 'original' ? null : background);

            root.dataset.tint = tint ? 'on' : 'off';
            tint ? root.style.setProperty('--gc-tint', tint) : root.style.removeProperty('--gc-tint');

            document.querySelector('meta[name=theme-color]')?.setAttribute('content', isDark ? '#0B1220' : '#F8FAFC');
        };
        /**
         * Applies the stored theme; going from day to night (or back) it is animated from `origin`,
         * the element that was pressed. Without browser support or with reduced motion it just changes.
         */
        window.changeTheme = (origin = null) => {
            const root = document.documentElement;
            const theme = localStorage.theme || 'light';
            const toDark = !['light', 'crystal-light'].includes(theme) && (theme !== 'system' || matchMedia('(prefers-color-scheme: dark)').matches);

            if (root.classList.contains('dark') === toDark || !document.startViewTransition || matchMedia('(prefers-reduced-motion: reduce)').matches) {
                window.applyStoredTheme();

                return;
            }

            const box = origin?.getBoundingClientRect?.();
            const x = box?.width ? box.left + box.width / 2 : innerWidth / 2;
            const y = box?.width ? box.top + box.height / 2 : innerHeight;
            const radius = Math.hypot(Math.max(x, innerWidth - x), Math.max(y, innerHeight - y));
            const astro = document.createElement('div');
            const size = 120;
            const duration = 1350;

            window.themeTransition?.skipTransition();
            astro.className = toDark ? 'gc-astro is-moon' : 'gc-astro';
            astro.setAttribute('aria-hidden', 'true');
            root.classList.add('gc-theme-switch');

            const transition = window.themeTransition = document.startViewTransition(() => {
                window.applyStoredTheme();
                document.body.append(astro);
            });

            transition.ready.then(() => {
                const at = (left, top, scale) => `translate(${left - size / 2}px, ${top - size / 2}px) scale(${scale})`;
                const topY = Math.max(110, innerHeight * 0.26);

                root.animate(
                    { clipPath: [`circle(0 at ${x}px ${y}px)`, `circle(${radius}px at ${x}px ${y}px)`] },
                    { duration, easing: 'cubic-bezier(.5, 0, .25, 1)', fill: 'both', pseudoElement: '::view-transition-new(root)' },
                );
                root.animate(
                    [
                        { transform: at(x, y, 0.15), opacity: 0 },
                        { transform: at(x + (innerWidth / 2 - x) * 0.45, y + (topY - y) * 0.78, 0.9), opacity: 1, offset: 0.3 },
                        { transform: at(innerWidth / 2, topY, 1), opacity: 1, offset: 0.62 },
                        { transform: at(innerWidth / 2, topY - 6, 1.02), opacity: 1, offset: 0.86 },
                        { transform: at(innerWidth / 2, topY - 26, 1.12), opacity: 0 },
                    ],
                    { duration, easing: 'linear', fill: 'both', pseudoElement: '::view-transition-group(gc-astro)' },
                );
                astro.animate(
                    { background: toDark ? ['#ffd34d', '#f3f5fb'] : ['#f3f5fb', '#ffd34d'] },
                    { duration: duration * 0.6, fill: 'both' },
                );
                astro.animate(
                    { '--gc-shade': toDark ? ['140px', '40px'] : ['40px', '140px'] },
                    { duration: duration * 0.7, easing: 'ease-in-out', fill: 'both' },
                );
            }).catch(() => {});

            transition.finished.catch(() => {}).finally(() => {
                astro.remove();
                if (window.themeTransition === transition) {
                    root.classList.remove('gc-theme-switch');
                }
            });
        };
        window.previewThemeAccent = (color) => {
            const theme = localStorage.theme === 'purple' ? 'custom' : (localStorage.theme || 'light');
            const accents = window.readThemeAccents();

            localStorage.themeColor = color;
            accents[theme] = true;
            localStorage.themeAccents = JSON.stringify(accents);
            window.applyStoredTheme();

            return accents;
        };
        window.resetThemeAccent = (theme) => {
            const accents = window.readThemeAccents();

            accents[theme] = false;
            localStorage.themeAccents = JSON.stringify(accents);
            window.applyStoredTheme();

            return accents;
        };

        document.addEventListener('livewire:navigated', window.applyStoredTheme);
        window.applyStoredTheme();
    })();
</script>
<script data-navigate-once>
    // Right after sign-in the app starts hidden and emerges from the login's star veil
    // (resources/js/auth-mission.js bootAppEnter). Auth pages never take this path.
    (function () {
        try {
            if (sessionStorage.getItem('gc-enter') === '1' && !/^\/(login|register|forgot-password|reset-password|two-factor-challenge|email\/verify|user\/confirm-password)(\/|$)/.test(location.pathname)) {
                document.documentElement.classList.add('gc-enter');
            }
        } catch (error) {}
    })();
</script>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#0B1220" id="theme-color-meta" />
    <meta name="color-scheme" content="dark light" />
    @php
        $productDescription = product_description();
        $productOgImage = product_og_image_url();
        $productOgUrl = url()->current();
    @endphp
    <meta name="description" content="{{ $productDescription }}" />
    <meta name="viewport" content="width=device-width,initial-scale=1" />
    <meta name="twitter:card" content="summary_large_image" />
    <meta name="twitter:title" content="{{ product_name() }}" />
    <meta name="twitter:description" content="{{ $productDescription }}" />
    <meta name="twitter:image" content="{{ $productOgImage }}" />
    <meta property="og:type" content="website" />
    <meta property="og:url" content="{{ $productOgUrl }}" />
    <meta property="og:title" content="{{ product_name() }}" />
    <meta property="og:description" content="{{ $productDescription }}" />
    <meta property="og:site_name" content="{{ product_name() }}" />
    <meta property="og:image" content="{{ $productOgImage }}" />
    <meta property="og:image:type" content="image/png" />
    <meta property="og:image:width" content="1200" />
    <meta property="og:image:height" content="630" />
    <meta property="og:image:alt" content="{{ product_name() }}" />
    @use('App\Models\InstanceSettings')
    @php

        $instanceSettings = instanceSettings();
        $name = null;

        $pageTitle = str_replace('Coolify', product_name(), $title ?? product_name());

        if ($instanceSettings) {
            $displayName = $instanceSettings->getTitleDisplayName();

            if (strlen($displayName) > 0) {
                $name = $displayName . ' ';
            }
        }
    @endphp
    <title>{{ $name }}{{ $pageTitle }}</title>
    <link rel="icon" href="{{ product_mark_url() }}" />
    <link rel="icon" href="{{ asset('brand/favicon-32.png') }}" sizes="32x32" type="image/png" />
    <link rel="icon" href="{{ asset('brand/favicon-16.png') }}" sizes="16x16" type="image/png" />
    <link rel="apple-touch-icon" href="{{ asset('brand/icono-app.png') }}" />
    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
    <link rel="apple-touch-icon" href="{{ asset('pwa/icon-180-v2.png') }}">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="GetCloud">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @vite(['resources/js/app.js', 'resources/css/app.css', 'resources/css/letify-light.css', 'resources/css/theme-accent.css', 'resources/css/auth-mission.css'])
    <script data-navigate-once>
        // Update theme-color meta tag (non-critical, can run async)
        (function () {
            var t = localStorage.theme || 'light';
            var isDark = t === 'dark' || t === 'custom' || t === 'crystal' || (t === 'system' && matchMedia('(prefers-color-scheme: dark)').matches);
            document.getElementById('theme-color-meta')?.setAttribute('content', isDark ? '#0B1220' : '#F8FAFC');
        })();
        window.applyFontDelta = function (value) {
            var delta = Number(value);
            if (!Number.isFinite(delta)) {
                delta = 0;
            }
            delta = Math.max(-2, Math.min(4, Math.round(delta)));
            document.documentElement.style.setProperty('--font-delta', String(delta));
        };
        window.applyFontDelta(localStorage.getItem('fontDelta'));
    </script>
    <script data-navigate-once>
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('/sw.js', { scope: '/' });
        }
    </script>
    <style>
        [x-cloak] {
            display: none !important;
        }
    </style>
    @if (config('app.name') == 'Coolify Cloud')
        <script defer data-domain="app.coolify.io" src="https://analytics.coollabs.io/js/plausible.js"></script>
        <script src="https://js.sentry-cdn.com/0f8593910512b5cdd48c6da78d4093be.min.js" crossorigin="anonymous"></script>
    @endif
    @auth
        <script type="text/javascript" src="{{ URL::asset('js/echo.js') }}" data-navigate-once></script>
        <script type="text/javascript" src="{{ URL::asset('js/pusher.js') }}" data-navigate-once></script>
        <script type="text/javascript" src="{{ URL::asset('js/apexcharts.js') }}"></script>
        <script type="text/javascript" src="{{ URL::asset('js/purify.min.js') }}"></script>
    @endauth
</head>
@section('body')

<body class="overflow-y-scroll dark:text-inherit text-black">
    <x-toast />
    <x-icon-tooltip />
    @php
        $gpshStringsUrl = \App\Http\Controllers\LocaleStringsController::urlFor(app()->getLocale());
    @endphp
    @if ($gpshStringsUrl)
        {{-- Cached for a year (versioned URL) instead of ~470 KB inline on every page. --}}
        <script src="{{ $gpshStringsUrl }}" defer data-navigate-once></script>
    @endif
    <script data-navigate-once>
        // Global HTML sanitization function using DOMPurify
        window.sanitizeHTML = function (html) {
            if (!html) return '';
            const URL_RE = /^(https?:|mailto:)/i;
            const config = {
                ALLOWED_TAGS: ['a', 'b', 'br', 'code', 'del', 'div', 'em', 'i', 'mark', 'p', 'pre', 's', 'span', 'strong',
                    'u'
                ],
                ALLOWED_ATTR: ['class', 'href', 'target', 'title', 'rel'],
                ALLOW_DATA_ATTR: false,
                FORBID_TAGS: ['script', 'object', 'embed', 'applet', 'iframe', 'form', 'input', 'button', 'select',
                    'textarea', 'details', 'summary', 'dialog', 'style'
                ],
                FORBID_ATTR: ['onerror', 'onload', 'onclick', 'onmouseover', 'onfocus', 'onblur', 'onchange',
                    'onsubmit', 'ontoggle', 'style'
                ],
                KEEP_CONTENT: true,
                RETURN_DOM: false,
                RETURN_DOM_FRAGMENT: false,
                SANITIZE_DOM: true,
                SANITIZE_NAMED_PROPS: true,
                SAFE_FOR_TEMPLATES: true,
                ALLOWED_URI_REGEXP: URL_RE
            };

            // One-time hook registration (idempotent pattern)
            if (!window.__dpLinkHook) {
                DOMPurify.addHook('afterSanitizeAttributes', node => {
                    // Remove Alpine.js directives to prevent XSS
                    if (node.hasAttributes && node.hasAttributes()) {
                        const attrs = Array.from(node.attributes);
                        attrs.forEach(attr => {
                            // Remove x-* attributes (Alpine directives)
                            if (attr.name.startsWith('x-')) {
                                node.removeAttribute(attr.name);
                            }
                            // Remove @* attributes (Alpine event shorthand)
                            if (attr.name.startsWith('@')) {
                                node.removeAttribute(attr.name);
                            }
                            // Remove :* attributes (Alpine binding shorthand)
                            if (attr.name.startsWith(':')) {
                                node.removeAttribute(attr.name);
                            }
                        });
                    }

                    // Existing link sanitization
                    if (node.nodeName === 'A' && node.hasAttribute('href')) {
                        const href = node.getAttribute('href') || '';
                        if (!URL_RE.test(href)) node.removeAttribute('href');
                        if (node.getAttribute('target') === '_blank') {
                            node.setAttribute('rel', 'noopener noreferrer');
                        }
                    }
                });
                window.__dpLinkHook = true;
            }
            return DOMPurify.sanitize(html, config);
        };

        // Initialize theme if not set
        if (!('theme' in localStorage)) {
            localStorage.theme = 'light';
        }

        let theme = localStorage.theme
        let cpuColor = '#1e90ff'
        let ramColor = '#00ced1'
        let textColor = '#ffffff'
        let editorBackground = '#181818'
        let editorTheme = 'blackboard'

        function checkTheme() {
            theme = localStorage.theme
            if (theme == 'system') {
                theme = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'
            }
            if (theme == 'dark' || theme == 'custom' || theme == 'crystal') {
                cpuColor = '#1e90ff'
                ramColor = '#00ced1'
                textColor = '#ffffff'
                editorBackground = '#181818'
                editorTheme = 'blackboard'
            } else {
                cpuColor = '#1e90ff'
                ramColor = '#00ced1'
                textColor = '#000000'
                editorBackground = '#ffffff'
                editorTheme = null
            }
        }
        @auth
            window.gpshBindEcho = function () {
                if (window.Echo && typeof window.Echo.private === 'function') {
                    return;
                }

                var library = (typeof Echo !== 'undefined' && (typeof Echo === 'function' || (Echo && Echo.default))) ? Echo : window.Echo;
                var EchoConstructor = library && (typeof library === 'function' ? library : library.default);
                if (typeof EchoConstructor !== 'function' || typeof Pusher === 'undefined') {
                    return;
                }

                window.Pusher = Pusher;
                window.Echo = new EchoConstructor({
                    broadcaster: 'pusher',
                    cluster: "{{ config('constants.pusher.host') }}" || window.location.hostname,
                    key: "{{ config('constants.pusher.app_key') }}" || 'coolify',
                    wsHost: "{{ config('constants.pusher.host') }}" || window.location.hostname,
                    wsPort: "{{ getRealtime() }}",
                    wssPort: "{{ getRealtime() }}",
                    forceTLS: window.location.protocol === 'https:',
                    encrypted: true,
                    enableStats: false,
                    enableLogging: true,
                    enabledTransports: ['ws', 'wss'],
                    disableStats: true,
                    disabledTransports: ['sockjs', 'xhr_streaming', 'xhr_polling'],
                    autoReconnect: true,
                    reconnectionDelay: 1000,
                    maxReconnectionDelay: 1000,
                    reconnectionDelayGrowth: 1,
                    maxAttempts: 15
                });
            };
            window.gpshBindEcho();
            document.addEventListener('livewire:navigated', window.gpshBindEcho);
        @endauth
        let checkHealthInterval = null;
        let checkIfIamDeadInterval = null;

        async function copyToClipboard(text) {
            try {
                if (navigator.clipboard?.writeText && window.isSecureContext) {
                    await navigator.clipboard.writeText(text);
                } else {
                    const textarea = document.createElement('textarea');
                    textarea.value = text;
                    textarea.setAttribute('readonly', '');
                    textarea.style.position = 'fixed';
                    textarea.style.left = '-9999px';
                    document.body.appendChild(textarea);
                    textarea.select();
                    const copied = document.execCommand('copy');
                    document.body.removeChild(textarea);
                    if (!copied) {
                        throw new Error('Copy command was rejected.');
                    }
                }
                window.Livewire.dispatch('success', 'Copied to clipboard.');
            } catch (error) {
                window.Livewire.dispatch('error', 'Failed to copy to clipboard.');
            }
        }
        window.copyToClipboard = copyToClipboard;
        window.gpshText = (value) => {
            if (typeof value !== 'string' || value === '' || !window.gpshStrings) {
                return value;
            }

            if (Object.prototype.hasOwnProperty.call(window.gpshStrings, value)) {
                return window.gpshStrings[value];
            }

            const wrapped = value.match(/^(.*?) \((.*)\)$/);

            if (wrapped) {
                const detail = wrapped[2].split(', ').map((part) => window.gpshText(part)).join(', ');

                return `${window.gpshText(wrapped[1])} (${detail})`;
            }

            let prefix = '';

            Object.keys(window.gpshStrings).forEach((key) => {
                if ((key.endsWith(': ') || key.endsWith(' ')) && value.startsWith(key) && key.length > prefix.length) {
                    prefix = key;
                }
            });

            if (prefix !== '') {
                return window.gpshStrings[prefix] + value.slice(prefix.length);
            }

            return value;
        };
        document.addEventListener('livewire:init', () => {
            window.gpshBindEcho?.()

            const dismissLivewireError = () => {
                document.getElementById('livewire-error')?.remove()
            }

            window.Livewire.hook('request', ({ fail }) => {
                fail(({ status, content, preventDefault }) => {
                    const body = typeof content === 'string' ? content.trim() : ''
                    const dropped = status === 0 || body === '' || document.documentElement.dataset.upgrading === '1'
                    if (!dropped) {
                        return
                    }

                    preventDefault()
                    dismissLivewireError()

                    // Empty/cut responses during wire:navigate can leave a shell-less
                    // document (no <main>). Recover with one hard reload, not a loop.
                    if (document.documentElement.dataset.upgrading === '1') {
                        return
                    }
                    if (document.querySelector('main')) {
                        return
                    }
                    if (sessionStorage.getItem('gpshShellReload') === '1') {
                        return
                    }
                    sessionStorage.setItem('gpshShellReload', '1')
                    window.location.reload()
                })
            })

            document.addEventListener('livewire:navigated', () => {
                if (document.querySelector('main')) {
                    sessionStorage.removeItem('gpshShellReload')
                }
            })

            window.Livewire.on('reloadWindow', (timeout) => {
                if (timeout) {
                    setTimeout(() => {
                        window.location.reload();
                    }, timeout);
                    return;
                } else {
                    window.location.reload();
                }
            })
            window.Livewire.on('info', (message) => {
                if (typeof message === 'string') {
                    window.toast(window.gpshText('Info'), {
                        type: 'info',
                        description: window.gpshText(message),
                    })
                    return;
                }
                if (message.length == 1) {
                    window.toast(window.gpshText('Info'), {
                        type: 'info',
                        description: window.gpshText(message[0]),
                    })
                } else if (message.length == 2) {
                    window.toast(window.gpshText(message[0]), {
                        type: 'info',
                        description: window.gpshText(message[1]),
                    })
                }
            })
            window.Livewire.on('error', (message) => {
                if (typeof message === 'string') {
                    window.toast(window.gpshText('Error'), {
                        type: 'danger',
                        description: window.gpshText(message),
                    })
                    return;
                }
                if (message.length == 1) {
                    window.toast(window.gpshText('Error'), {
                        type: 'danger',
                        description: window.gpshText(message[0]),
                    })
                } else if (message.length == 2) {
                    window.toast(window.gpshText(message[0]), {
                        type: 'danger',
                        description: window.gpshText(message[1]),
                    })
                }
            })
            window.Livewire.on('warning', (message) => {
                if (typeof message === 'string') {
                    window.toast(window.gpshText('Warning'), {
                        type: 'warning',
                        description: window.gpshText(message),
                    })
                    return;
                }
                if (message.length == 1) {
                    window.toast(window.gpshText('Warning'), {
                        type: 'warning',
                        description: window.gpshText(message[0]),
                    })
                } else if (message.length == 2) {
                    window.toast(window.gpshText(message[0]), {
                        type: 'warning',
                        description: window.gpshText(message[1]),
                    })
                }
            })
            window.Livewire.on('success', (message) => {
                if (typeof message === 'string') {
                    window.toast(window.gpshText('Success'), {
                        type: 'success',
                        description: window.gpshText(message),
                    })
                    return;
                }
                if (message.length == 1) {
                    window.toast(window.gpshText('Success'), {
                        type: 'success',
                        description: window.gpshText(message[0]),
                    })
                } else if (message.length == 2) {
                    window.toast(window.gpshText(message[0]), {
                        type: 'success',
                        description: window.gpshText(message[1]),
                    })
                }
            })
        });
    </script>
</body>
@show

</html>
