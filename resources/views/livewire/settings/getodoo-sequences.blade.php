<div class="flex flex-col gap-6">
    @if ($showForm)
        <x-application.settings-section title="{{ $editingId ? __('Edit sequence') : __('New sequence') }}" wire:key="getodoo-sequence-form-{{ $editingId ?? 'new' }}"
            x-init="$el.scrollIntoView({ block: 'center' })">
            <form wire:submit="save" class="grid max-w-2xl gap-4 sm:grid-cols-2">
                @foreach ([
                    'name' => [__('Name'), 'text', __('For example, Invoices')],
                    'prefix' => [__('Prefix'), 'text', 'FAC-{year}-'],
                    'padding' => [__('Digits'), 'number', '5'],
                    'nextNumber' => [__('Next number'), 'number', '1'],
                ] as $field => [$label, $type, $placeholder])
                    <label class="flex flex-col gap-1 text-[13px]">
                        <span>{{ $label }}</span>
                        <input type="{{ $type }}" wire:model="{{ $field }}" required class="input w-full" placeholder="{{ $placeholder }}"
                            @if ($type === 'number') min="1" @endif />
                        @error($field) <span class="text-red-500">{{ $message }}</span> @enderror
                    </label>
                @endforeach
                <label class="flex items-start gap-2 text-[13px] sm:col-span-2">
                    <input type="checkbox" wire:model="resetsYearly" class="mt-0.5 rounded" />
                    <span>
                        <span class="font-medium">{{ __('Start again from 1 every year') }}</span>
                        <span class="mt-0.5 block text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('The prefix accepts {year} and {month}. They are replaced by the date of the document.') }}</span>
                    </span>
                </label>
                <div class="flex flex-wrap gap-2 sm:col-span-2">
                    <button type="submit" class="button button-highlighted" wire:loading.attr="disabled" wire:target="save">{{ __('Save') }}</button>
                    <button type="button" class="button" wire:click="closeForm">{{ __('Cancel') }}</button>
                </div>
            </form>
        </x-application.settings-section>
    @endif

    <x-application.settings-section title="{{ __('Sequences') }}" flush>
        <x-slot:actions>
            <button type="button" class="button" wire:click="create" wire:loading.attr="disabled" wire:target="create">{{ __('New sequence') }}</button>
        </x-slot:actions>
        <div class="overflow-x-auto">
            <div class="data-table">
                <div class="data-table-header getodoo-owner-billing-sequences-grid">
                    <span>{{ __('Name') }}</span>
                    <span>{{ __('Prefix') }}</span>
                    <span>{{ __('Next document') }}</span>
                    <span>{{ __('Every year') }}</span>
                    <span class="sr-only">{{ __('Actions') }}</span>
                </div>
                @foreach ($sequences as $sequence)
                    <div class="data-table-row getodoo-owner-billing-sequences-grid border-b border-neutral-200 text-[13px] last:border-b-0 dark:border-white/[0.07]"
                        wire:key="getodoo-sequence-{{ $sequence->id }}">
                        <div class="truncate font-medium">{{ $sequence->name }}</div>
                        <div class="truncate tabular-nums">{{ $sequence->prefix }}</div>
                        <div class="truncate tabular-nums">{{ $sequence->preview() }}</div>
                        <div class="truncate">{{ $sequence->resets_yearly ? __('Starts again') : __('Continues') }}</div>
                        <div class="flex justify-end">
                            <button type="button" class="button" wire:click="edit({{ $sequence->id }})" wire:loading.attr="disabled"
                                wire:target="edit({{ $sequence->id }})" aria-label="{{ __('Edit sequence') }} {{ $sequence->name }}">{{ __('Edit') }}</button>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </x-application.settings-section>

    @foreach ([
        [__('Sequence of each kind of invoice'), $documentTypes, 'documentSequences'],
        [__('Sequence of each payment journal'), $journals, 'journalSequences'],
    ] as [$title, $documents, $model])
        <x-application.settings-section title="{{ $title }}" flush>
            @foreach ($documents as $document)
                <label class="flex flex-wrap items-center gap-x-4 gap-y-2 border-b border-neutral-200 px-4 py-2.5 text-[13px] last:border-b-0 dark:border-white/[0.07]"
                    wire:key="getodoo-{{ $model }}-{{ $document->id }}">
                    <span class="min-w-0 flex-1">
                        <span class="block truncate font-medium">{{ $model === 'documentSequences' ? $document->label() : $document->name }}</span>
                        @if ($model === 'journalSequences')
                            <span class="block text-[12px] text-neutral-500 dark:text-fg-dim">{{ $document->typeLabel() }}</span>
                        @endif
                    </span>
                    <select class="select w-full sm:w-72" wire:model.live="{{ $model }}.{{ $document->id }}">
                        @foreach ($sequences as $sequence)
                            <option value="{{ $sequence->id }}">{{ $sequence->name }} ({{ $sequence->prefix }})</option>
                        @endforeach
                    </select>
                </label>
            @endforeach
        </x-application.settings-section>
    @endforeach
</div>
