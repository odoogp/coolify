<p {{ $attributes->class('text-[13px] leading-5 text-neutral-600 dark:text-fg-dim') }} data-empty-server-note>
    <strong class="font-semibold text-black dark:text-fg">{{ __('The server must be new and empty.') }}</strong>
    {{ __('If it already has a website, cPanel or another app installed, use a different one and then move your data.') }}
    <a href="{{ \App\Support\PublicWebsite::guideUrl('servidor') }}" target="_blank" rel="noopener noreferrer"
        class="font-medium text-coollabs underline dark:text-warning">{{ __('See how') }}</a>
</p>
