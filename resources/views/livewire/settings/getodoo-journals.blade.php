<div>
    <x-application.settings-section title="{{ __('Journals') }}" flush>
        <p class="border-b border-neutral-200 px-4 py-3 text-[13px] leading-5 text-neutral-500 dark:border-white/[0.08] dark:text-fg-dim">
            {{ __('Where the money comes in. Add one for each bank account if you want to tell them apart.') }}
        </p>
        @foreach ($journals as $journal)
            <div class="flex items-center gap-4 border-b border-neutral-200 px-4 py-2.5 text-[13px] dark:border-white/[0.07]"
                wire:key="getodoo-journal-{{ $journal->id }}">
                <div @class(['min-w-0 flex-1', 'opacity-60' => ! $journal->is_active])>
                    <div class="truncate font-medium">{{ $journal->name }}</div>
                    <div class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ $journal->typeLabel() }}</div>
                </div>
                <span class="tabular-nums">${{ number_format((float) ($journalTotals[$journal->id] ?? 0), 2) }}</span>
                <div class="flex w-24 justify-end">
                    @unless ($journal->isGateway())
                        <button type="button" class="button" wire:click="toggleJournal({{ $journal->id }})" wire:loading.attr="disabled"
                            wire:target="toggleJournal({{ $journal->id }})">
                            {{ $journal->is_active ? __('Turn off') : __('Turn on') }}
                        </button>
                    @endunless
                </div>
            </div>
        @endforeach
        <form wire:submit="addJournal" class="flex flex-wrap items-start gap-2 p-4">
            <div class="min-w-48 flex-1">
                <input type="text" wire:model="journalName" maxlength="80" class="input w-full"
                    placeholder="{{ __('New journal, for example the name of your bank') }}" aria-label="{{ __('Name') }}" />
                @error('journalName') <span class="text-[13px] text-red-500">{{ $message }}</span> @enderror
            </div>
            <select wire:model="journalType" class="select w-36" aria-label="{{ __('Type') }}">
                @foreach (array_diff(\App\Models\GetOdooJournal::TYPES, ['gateway']) as $type)
                    <option value="{{ $type }}">{{ \App\Models\GetOdooJournal::labelFor($type) }}</option>
                @endforeach
            </select>
            <button type="submit" class="button" wire:loading.attr="disabled" wire:target="addJournal">{{ __('Add journal') }}</button>
        </form>
    </x-application.settings-section>
</div>
