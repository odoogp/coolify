<div>
    <x-application.settings-section title="{{ __('Odoo Enterprise') }}"
        description="{{ __('Private repository with one branch per version (18.0, 19.0, 20.0). Each release is a fixed commit: looking for a new one does not change any environment. It uses the GitHub account of Owner modules.') }}">
        <form wire:submit="save" class="flex max-w-xl items-end gap-2">
            <div class="min-w-0 flex-1">
                <x-forms.input id="repository" label="{{ __('Repository') }}" placeholder="owner/odoo-enterprise"
                    helper="{{ __('Only modules under the Odoo Enterprise licence are used; any other folder is ignored.') }}" />
            </div>
            <x-forms.button type="submit" isHighlighted>{{ __('Save') }}</x-forms.button>
        </form>
        <div class="flex max-w-xl items-end gap-2">
            <div class="min-w-0 flex-1">
                <label class="mb-1.5 block text-sm font-medium" for="enterprise-version">{{ __('Odoo version') }}</label>
                <select id="enterprise-version" wire:model="version" class="input">
                    @foreach ($versions as $option)
                        <option value="{{ $option }}">{{ $option }}.0</option>
                    @endforeach
                </select>
            </div>
            <x-forms.button type="button" wire:click="sync">{{ __('Look for a new release') }}</x-forms.button>
        </div>
        <ul class="max-w-xl divide-y divide-neutral-200 dark:divide-white/10">
            @forelse ($releases as $release)
                <li class="flex items-center justify-between gap-3 py-2 text-sm" wire:key="enterprise-release-{{ $release->id }}">
                    <span class="min-w-0 truncate"><span class="font-medium">{{ $release->version }}.0</span> <span class="font-mono">{{ $release->label() }}</span></span>
                    <span class="shrink-0 text-neutral-500 dark:text-fg-dim">{{ __('Environments: :count', ['count' => $release->environment_branches_count]) }}</span>
                </li>
            @empty
                <li class="py-2 text-sm text-neutral-500">{{ __('No Enterprise releases yet.') }}</li>
            @endforelse
        </ul>
    </x-application.settings-section>
</div>
