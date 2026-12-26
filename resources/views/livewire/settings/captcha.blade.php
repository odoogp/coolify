<div>
    <x-slot:title>
        {{ __('Robot check | Coolify') }}
    </x-slot>

    <x-settings.layout>
        <form wire:submit="test" class="application-settings-form flex w-full min-w-0 flex-col gap-6">
            <x-application.settings-section title="{{ __('Robot check') }}"
                description="{{ __('Protects sign in, password recovery, registration and plan purchases from programs that try passwords or create fake accounts.') }}">
                <div class="flex max-w-xl flex-col gap-4">
                    @if ($active)
                        <x-auth.alert type="success">{{ __('The robot check is on.') }}</x-auth.alert>
                    @else
                        <p class="text-[13px] font-medium text-neutral-800 dark:text-fg">{{ __('The robot check is off until you paste the two keys.') }}</p>
                    @endif

                    <ol class="list-decimal space-y-1 pl-5 text-[13px] leading-5 text-neutral-600 dark:text-fg-dim">
                        <li>
                            <a class="underline underline-offset-2" target="_blank" rel="noopener noreferrer"
                                href="https://dash.cloudflare.com/?to=/:account/turnstile">{{ __('Open Turnstile in Cloudflare') }}</a>
                            {{ __('and choose Add widget. It is free.') }}
                        </li>
                        <li>{{ __('In Hostname write :host and leave the mode in Managed.', ['host' => request()->getHost()]) }}</li>
                        <li>{{ __('Paste here the two keys that Cloudflare shows.') }}</li>
                    </ol>

                    @if (! $testing)
                        <x-forms.input id="siteKey" required autocomplete="off" label="{{ __('Site key') }}" />
                        <x-forms.input id="secretKey" type="password" required autocomplete="off"
                            label="{{ __('Secret key') }}"
                            helper="{{ __('It is stored encrypted and never shown again.') }}" />
                        <div class="flex flex-wrap gap-2">
                            <x-forms.button type="submit" isHighlighted>{{ __('Test and turn on') }}</x-forms.button>
                            @if ($active)
                                <x-forms.button type="button" wire:click="disable">{{ __('Turn off') }}</x-forms.button>
                            @endif
                        </div>
                    @else
                        <p class="text-[13px] text-neutral-700 dark:text-fg">
                            {{ __('Complete the check. When you pass it, the protection turns on.') }}
                        </p>
                        <x-auth.captcha wire:key="captcha-test-{{ $siteKey }}" :siteKey="$siteKey" call="activate" />
                        <div>
                            <x-forms.button type="button" wire:click="$set('testing', false)">{{ __('Change the keys') }}</x-forms.button>
                        </div>
                    @endif
                </div>
            </x-application.settings-section>
        </form>
    </x-settings.layout>
</div>
