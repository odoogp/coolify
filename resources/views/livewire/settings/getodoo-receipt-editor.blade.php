<div>
    <x-slot:title>
        {{ __('Receipt template') }} | GetCloud
    </x-slot>

    <x-billing.layout active="template">
        <div class="application-settings-form flex w-full min-w-0 flex-col gap-6" x-data="{
            url: null,
            show(base64) {
                const bytes = Uint8Array.from(atob(base64), (char) => char.charCodeAt(0));
                if (this.url) URL.revokeObjectURL(this.url);
                this.url = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }));
            },
            destroy() { if (this.url) URL.revokeObjectURL(this.url); }
        }" x-on:receipt-preview.window="show($event.detail.pdf)" x-init="$wire.preview()">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0">
                    <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">{{ __('Receipt template') }}</h1>
                    <p class="mt-1 max-w-2xl text-[13px] leading-5 text-neutral-500 dark:text-fg-dim">
                        {{ __('The design of the receipts you download. Only the platform owner can change it.') }}
                    </p>
                </div>
                <div class="flex shrink-0 flex-wrap gap-2">
                    @if ($isCustom)
                        <button type="button" class="button" wire:click="restore" wire:loading.attr="disabled" wire:target="restore,save,preview"
                            wire:confirm="{{ __('Go back to the original design? Your changes are deleted.') }}">{{ __('Restore original') }}</button>
                    @endif
                    <button type="button" class="button" wire:click="preview" wire:loading.attr="disabled" wire:target="restore,save,preview">
                        <span wire:loading.remove wire:target="preview">{{ __('Update preview') }}</span>
                        <span wire:loading wire:target="preview">{{ __('Preparing…') }}</span>
                    </button>
                    <button type="button" class="button button-highlighted" wire:click="save" wire:loading.attr="disabled" wire:target="restore,save,preview">{{ __('Save') }}</button>
                </div>
            </div>

            @error('html')
                <p class="rounded-[10px] bg-red-50 px-3 py-2 text-[13px] text-red-700 ring-1 ring-red-200 dark:bg-red-500/10 dark:text-red-300 dark:ring-red-500/20" role="alert">{{ $message }}</p>
            @enderror

            <div class="grid min-w-0 gap-6 2xl:grid-cols-2">
                <x-application.settings-section title="HTML" flush class="min-w-0">
                    <div wire:ignore style="--editor-height: 42rem">
                        <x-forms.monaco-editor id="html" language="html" name="html" readonly="" label="HTML" autofocus="" />
                    </div>
                </x-application.settings-section>

                <x-application.settings-section title="{{ __('PDF preview, with sample data') }}" flush class="min-w-0">
                    <div wire:ignore class="h-[42rem]">
                        <iframe x-show="url" x-cloak :src="url" class="h-full w-full border-0" title="{{ __('PDF preview, with sample data') }}"></iframe>
                    </div>
                </x-application.settings-section>
            </div>

            <x-application.settings-section title="{{ __('Variables you can use') }}">
                <p class="text-[13px] leading-5 text-neutral-500 dark:text-fg-dim">
                    {{ __('To show something only when it has a value:') }}
                    <code class="font-mono text-[12px]">@{{#if client.phone}} … @{{/if}}</code>.
                    {{ __('Use tables for columns: flex and grid do not work in the PDF. Images go inside the HTML as SVG or JPG data, not as links.') }}
                </p>
                <dl class="mt-4 grid gap-x-6 gap-y-2 text-[13px] sm:grid-cols-2">
                    @foreach ($variables as $name => $description)
                        <div class="flex min-w-0 items-baseline justify-between gap-4 border-b border-neutral-200 pb-2 dark:border-white/[0.07]">
                            <dt class="shrink-0 font-mono text-[12px]">{{ '{'.'{ '.$name.' }'.'}' }}</dt>
                            <dd class="min-w-0 text-right text-neutral-500 dark:text-fg-dim">{{ __($description) }}</dd>
                        </div>
                    @endforeach
                </dl>
            </x-application.settings-section>
        </div>
    </x-billing.layout>
</div>
