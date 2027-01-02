@php $loadingTarget = 'search,journalFilter,typeFilter,dateFrom,dateTo,clearFilters,previousPage,nextPage'; @endphp

<div class="flex flex-col gap-6">
    @include('livewire.settings.partials.getodoo-payment-form')

    <x-application.settings-section title="{{ __('Payments') }}" flush>
        <x-slot:actions>
            <button type="button" class="button" wire:click="openCreditForm" wire:loading.attr="disabled" wire:target="openCreditForm">{{ __('Record payment') }}</button>
        </x-slot:actions>
        <p class="border-b border-neutral-200 px-4 py-3 text-[13px] leading-5 text-neutral-500 dark:border-white/[0.08] dark:text-fg-dim">
            {{ __('Money received, where it came in, and which invoices it paid. Open a payment to apply it to one or several invoices.') }}
        </p>
        @if (! $hasPayments)
            <x-empty size="sm" title="{{ __('No payments yet.') }}"
                description="{{ __('Online payments appear here by themselves.') }}" icon-name="calendar" />
        @else
            <x-table.toolbar class="border-b border-neutral-200 p-3 dark:border-white/[0.08]">
                <x-slot:search>
                    <x-table.search placeholder="{{ __('Search client, reference, or note') }}"
                        loading-target="{{ $loadingTarget }}" wire:model.live.debounce.300ms="search" />
                </x-slot:search>
                <x-table.filter :active-count="$filterCount" reset-action="clearFilters"
                    reset-label="{{ __('Clear filters') }}" panel-class="w-64! overflow-hidden! p-0!">
                    <div class="flex flex-col gap-2 px-2 py-2" @click.stop>
                        <label class="flex flex-col gap-1 text-[12px] text-neutral-500 dark:text-fg-dim">
                            <span>{{ __('Journal') }}</span>
                            <select class="select w-full" wire:model.live="journalFilter">
                                <option value="">{{ __('All journals') }}</option>
                                @foreach ($journals as $journal)
                                    <option value="{{ $journal->id }}">{{ $journal->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="flex flex-col gap-1 text-[12px] text-neutral-500 dark:text-fg-dim">
                            <span>{{ __('Payment type') }}</span>
                            <select class="select w-full" wire:model.live="typeFilter">
                                <option value="">{{ __('All types') }}</option>
                                @foreach (\App\Models\GetOdooJournal::TYPES as $type)
                                    <option value="{{ $type }}">{{ \App\Models\GetOdooJournal::labelFor($type) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="flex flex-col gap-1 text-[12px] text-neutral-500 dark:text-fg-dim">
                            <span>{{ __('Start date') }}</span>
                            <input type="date" class="input w-full" wire:model.live="dateFrom" />
                        </label>
                        <label class="flex flex-col gap-1 text-[12px] text-neutral-500 dark:text-fg-dim">
                            <span>{{ __('End date') }}</span>
                            <input type="date" class="input w-full" wire:model.live="dateTo" />
                        </label>
                    </div>
                </x-table.filter>
            </x-table.toolbar>
            <div class="relative">
                <x-table.loading target="{{ $loadingTarget }}" text="{{ __('Loading records...') }}" />
                @if ($payments->isEmpty())
                    <x-empty size="sm" title="{{ __('No payments match these filters.') }}"
                        description="{{ __('Change the search or clear the filters.') }}" icon-name="search" />
                @else
                    @include('livewire.settings.partials.getodoo-payments-table')
                    <div class="flex justify-end border-t border-neutral-200 px-4 py-3 text-[13px] tabular-nums text-neutral-500 dark:border-white/[0.08] dark:text-fg-dim">
                        <span>{{ __('Total received') }} <strong class="font-semibold text-black dark:text-fg">${{ number_format($received, 2) }}</strong></span>
                    </div>
                    @if ($lastPage > 1)
                        <x-table-pagination :from="($page - 1) * \App\Livewire\Settings\GetOdooPayments::PER_PAGE + 1"
                            :to="min($total, $page * \App\Livewire\Settings\GetOdooPayments::PER_PAGE)"
                            :total="$total" :current-page="$page" :last-page="$lastPage"
                            wire-target="previousPage,nextPage" previous-action="previousPage" next-action="nextPage" />
                    @endif
                @endif
            </div>
        @endif
    </x-application.settings-section>
</div>
