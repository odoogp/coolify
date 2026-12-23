<section class="application-settings-section mb-6">
    <div class="application-settings-section-body flex flex-col gap-4">
        <div>
            <p class="text-sm font-medium">{{ __('Odoo Enterprise') }}</p>
            <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">
                {{ __('This environment stays on the release you choose until you change it here. Only the instance owner sees this.') }}
            </p>
        </div>
        <p class="text-sm">
            <span class="text-neutral-500 dark:text-fg-dim">{{ __('Current release') }}:</span>
            <span class="font-mono">{{ $current?->label() ?? __('Community') }}</span>
        </p>
        @if ($releases->isEmpty())
            <p class="text-sm text-neutral-500 dark:text-fg-dim">
                {{ __('There are no Enterprise releases for Odoo :version. Add one in Settings → Odoo.', ['version' => $version]) }}
            </p>
        @else
            <label class="flex items-center gap-2 text-sm">
                <input type="checkbox" wire:model.live="enabled">
                {{ __('Use Odoo Enterprise') }}
            </label>
            @if ($enabled)
                <div class="max-w-xl">
                    <label class="mb-1.5 block text-sm font-medium" for="enterprise-release">{{ __('Release') }}</label>
                    <select id="enterprise-release" wire:model="releaseId" class="input">
                        @foreach ($releases as $release)
                            <option value="{{ $release->id }}">{{ $release->label() }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
        @endif
        @if ($releases->isNotEmpty() || $current)
            <p class="text-[13px] text-neutral-500 dark:text-fg-dim">
                {{ __('Make a backup first. Turning Enterprise off while its modules are installed leaves menus that open with an error.') }}
            </p>
            <div>
                <x-forms.button type="button" wire:click="apply" canGate="update" :canResource="$service" isHighlighted
                    wire:confirm="{{ __('Apply this change and restart Odoo?') }}">
                    {{ __('Apply and restart') }}
                </x-forms.button>
            </div>
        @endif
    </div>
</section>
