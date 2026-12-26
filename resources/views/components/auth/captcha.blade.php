@props([
    // Livewire property that receives the token. Plain forms get a hidden field instead.
    'model' => null,
    'siteKey' => app(\App\Services\Turnstile::class)->siteKey(),
    // Livewire method called with the token as soon as the person passes.
    'call' => null,
])

@if (filled($siteKey))
    <div wire:ignore {{ $attributes }} x-data="{
        widget: null,
        failed: false,
        init() {
            const src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
            if (!document.querySelector(`script[src='${src}']`)) {
                const script = document.createElement('script');
                script.src = src;
                script.async = true;
                document.head.appendChild(script);
            }
            let tries = 0;
            const start = () => {
                if (!window.turnstile) {
                    this.failed = ++tries > 60;
                    return setTimeout(start, 150);
                }
                this.failed = false;
                this.widget = window.turnstile.render(this.$refs.box, {
                    sitekey: @js($siteKey),
                    size: 'flexible',
                    language: @js(app()->getLocale()),
                    theme: this.$root.closest('.auth-shell-mission') || document.documentElement.classList.contains('dark') ? 'dark' : 'light',
                    callback: (token) => this.passed(token),
                    'expired-callback': () => this.passed(''),
                });
            };
            start();
        },
        passed(token) {
            @if ($model) this.$wire.set(@js($model), token, false); @endif
            @if ($call) if (token) this.$wire.call(@js($call), token); @endif
        },
        reset() {
            this.passed('');
            if (this.widget !== null) window.turnstile.reset(this.widget);
        },
    }" x-on:captcha-reset.window="reset()">
        <div x-ref="box" class="min-h-[65px]"></div>
        <p x-show="failed" x-cloak class="text-[12px] leading-4 text-neutral-500 dark:text-fg-dim">
            {{ __('The robot check did not load. Turn off the ad blocker for this page and reload it.') }}
        </p>
    </div>
    @error('captcha')
        @if ($model)
            <p class="text-[12px] text-red-600 dark:text-red-400">{{ $message }}</p>
        @endif
    @enderror
@endif
