@php
    $loadingTarget = 'search,toggleStatus,toggleKind,setPeriod,dateFrom,dateTo,clearFilters,groupBy,toggleGroup,previousPage,nextPage';
    $check = 'size-4 shrink-0 cursor-pointer rounded-[5px] border border-neutral-300 bg-white text-coollabs focus:ring-2 focus:ring-coollabs/40 focus:ring-offset-0 dark:border-white/[0.14] dark:bg-white/[0.045] dark:text-warning';
@endphp

<div class="flex flex-col gap-6">
    @include('livewire.settings.partials.getodoo-payment-form')

    <x-application.settings-section title="{{ __('Invoices') }}" flush>
        <p class="border-b border-neutral-200 px-4 py-3 text-[13px] leading-5 text-neutral-500 dark:border-white/[0.08] dark:text-fg-dim">
            {{ __('Server and plan charges. Download each one as a receipt without taxes, or all together in a zip.') }}
        </p>

        @if (! $hasInvoices)
            <x-empty size="sm" title="{{ __('No invoices yet.') }}"
                description="{{ __('Create an invoice from Clients or Purchases.') }}" icon-name="calendar" />
        @else
            <x-table.toolbar class="border-b border-neutral-200 p-3 dark:border-white/[0.08]">
                <x-slot:search>
                    <x-table.search placeholder="{{ __('Search client, item, or amount') }}"
                        loading-target="{{ $loadingTarget }}" wire:model.live.debounce.300ms="search" />
                </x-slot:search>

                <x-table.filter :active-count="$filterCount" reset-action="clearFilters"
                    reset-label="{{ __('Clear filters') }}" panel-class="w-64! overflow-hidden! p-0!">
                    @foreach ([
                        [__('Status'), 'toggleStatus', $statuses, ['paid' => __('Paid'), 'pending' => __('Pending payment'), 'failed' => __('Failed'), 'cancelled' => __('Cancelled')]],
                        [__('Type'), 'toggleKind', $kinds, ['plan' => __('Organization plan'), 'server' => __('Server')]],
                    ] as [$heading, $action, $active, $options])
                        <span class="block px-2 pb-1 pt-2 text-[12px] font-medium text-neutral-500 dark:text-fg-dim">{{ $heading }}</span>
                        @foreach ($options as $value => $label)
                            @php $isActive = in_array($value, $active, true); @endphp
                            <button type="button" class="listbox-option" role="option"
                                aria-selected="{{ $isActive ? 'true' : 'false' }}"
                                wire:click="{{ $action }}('{{ $value }}')">
                                <span>{{ $label }}</span>
                                @if ($isActive)
                                    <x-reicon name="check" class="size-3.5" />
                                @endif
                            </button>
                        @endforeach
                    @endforeach

                    <span class="block px-2 pb-1 pt-2 text-[12px] font-medium text-neutral-500 dark:text-fg-dim">{{ __('Date') }}</span>
                    @foreach (['month' => __('This month'), 'last_month' => __('Last month'), 'year' => __('This year')] as $value => $label)
                        <button type="button" class="listbox-option" wire:click="setPeriod('{{ $value }}')">
                            <span>{{ $label }}</span>
                        </button>
                    @endforeach
                    <div class="flex flex-col gap-2 px-2 py-2" @click.stop>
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

                <div class="w-48">
                    <x-forms.listbox id="groupBy" live :options="[
                        ['value' => 'none', 'label' => __('No grouping')],
                        ['value' => 'client', 'label' => __('Group by client')],
                        ['value' => 'month', 'label' => __('Group by month')],
                        ['value' => 'status', 'label' => __('Group by status')],
                        ['value' => 'kind', 'label' => __('Group by type')],
                    ]" />
                </div>

                <button type="button" class="button" wire:click="exportExcel" wire:loading.attr="disabled"
                    wire:target="exportExcel">
                    {{ __('Export to Excel') }}
                </button>
                @if ($payableSelected > 0)
                    <button type="button" class="button" wire:click="openPaymentForm" wire:loading.attr="disabled"
                        wire:target="openPaymentForm">
                        {{ __('Record payment (:count)', ['count' => $payableSelected]) }}
                    </button>
                @endif
                <button type="button" class="button button-highlighted" wire:click="downloadZip"
                    wire:loading.attr="disabled" wire:target="downloadZip" @disabled($receipts->isEmpty())>
                    <x-reicon name="upload" class="size-3.5 rotate-180" />
                    <span wire:loading.remove wire:target="downloadZip">
                        {{ $selectedCount > 0 ? __('Download :count selected', ['count' => $selectedCount]) : __('Download all (:count)', ['count' => $receipts->count()]) }}
                    </span>
                    <span wire:loading wire:target="downloadZip">{{ __('Preparing…') }}</span>
                </button>
            </x-table.toolbar>

            <div class="relative">
                <x-table.loading target="{{ $loadingTarget }}" text="{{ __('Loading records...') }}" />
                @if ($receipts->isEmpty())
                    <x-empty size="sm" title="{{ __('No invoices match these filters.') }}"
                        description="{{ __('Change the search or clear the filters.') }}" icon-name="search" />
                @else
                    <div class="overflow-x-auto">
                        <div class="data-table">
                            <div class="data-table-header getodoo-owner-billing-invoices-grid">
                                <input type="checkbox" class="{{ $check }}" wire:click="toggleAll"
                                    wire:key="invoice-check-all-{{ $selectedCount === $receipts->count() ? 'on' : 'off' }}"
                                    @checked($selectedCount === $receipts->count())
                                    aria-label="{{ __('Select all') }}" />
                                <span>{{ __('Number') }}</span>
                                <span>{{ __('Date') }}</span>
                                <span>{{ __('Client') }}</span>
                                <span>{{ __('Item') }}</span>
                                <span class="text-right">{{ __('Amount') }}</span>
                                <span>{{ __('Status') }}</span>
                                <span class="sr-only">{{ __('Actions') }}</span>
                            </div>

                            @foreach ($rows as $receipt)
                                @include('livewire.settings.partials.getodoo-invoice-row')
                            @endforeach

                            @foreach ($groups as $group)
                                @php $isOpen = in_array($group['key'], $openGroups, true); @endphp
                                <div class="data-table-row getodoo-owner-billing-invoices-group border-b border-neutral-200 last:border-b-0 dark:border-white/[0.07]"
                                    wire:key="invoice-group-{{ $groupBy }}-{{ $group['key'] }}">
                                    <button type="button" class="flex min-w-0 flex-1 items-center gap-2 text-left text-[13px] font-semibold text-black dark:text-fg"
                                        wire:click="toggleGroup('{{ $group['key'] }}')" aria-expanded="{{ $isOpen ? 'true' : 'false' }}">
                                        <x-reicon name="chevron-down" @class(['size-3 shrink-0 opacity-60 transition-transform', '-rotate-90' => ! $isOpen]) />
                                        <span class="truncate">{{ $group['label'] }}</span>
                                        <span class="shrink-0 font-normal text-neutral-500 dark:text-fg-dim">({{ $group['receipts']->count() }})</span>
                                    </button>
                                    <span class="shrink-0 text-[13px] tabular-nums text-neutral-500 dark:text-fg-dim">
                                        {{ __('Paid') }} <strong class="font-semibold text-black dark:text-fg">${{ number_format($group['paid'], 2) }}</strong>
                                        @if ($group['pending'] > 0)
                                            <span class="ml-3">{{ __('Pending') }} <strong class="font-semibold text-black dark:text-fg">${{ number_format($group['pending'], 2) }}</strong></span>
                                        @endif
                                    </span>
                                    <button type="button" class="button shrink-0" wire:click="downloadZip('{{ $group['key'] }}')"
                                        wire:loading.attr="disabled" wire:target="downloadZip"
                                        aria-label="{{ __('Download the receipts of :name', ['name' => $group['label']]) }}">
                                        <x-reicon name="upload" class="size-3.5 rotate-180" />
                                        ZIP
                                    </button>
                                </div>
                                @if ($isOpen)
                                    @foreach ($group['receipts']->take(\App\Livewire\Settings\GetOdooInvoices::GROUP_ROWS) as $receipt)
                                        @include('livewire.settings.partials.getodoo-invoice-row')
                                    @endforeach
                                    @if ($group['receipts']->count() > \App\Livewire\Settings\GetOdooInvoices::GROUP_ROWS)
                                        <p class="border-b border-neutral-200 px-4 py-3 text-[12px] text-neutral-500 dark:border-white/[0.07] dark:text-fg-dim">
                                            {{ __('Showing the latest :count. The zip includes all of them.', ['count' => \App\Livewire\Settings\GetOdooInvoices::GROUP_ROWS]) }}
                                        </p>
                                    @endif
                                @endif
                            @endforeach
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-end gap-x-5 gap-y-1 border-t border-neutral-200 px-4 py-3 text-[13px] tabular-nums text-neutral-500 dark:border-white/[0.08] dark:text-fg-dim">
                        <span>{{ __('Paid') }} <strong class="font-semibold text-black dark:text-fg">${{ number_format($paidTotal, 2) }}</strong></span>
                        <span>{{ __('Pending') }} <strong class="font-semibold text-black dark:text-fg">${{ number_format($pendingTotal, 2) }}</strong></span>
                    </div>

                    @if ($groupBy === 'none' && $lastPage > 1)
                        <x-table-pagination :from="($page - 1) * \App\Livewire\Settings\GetOdooInvoices::PER_PAGE + 1"
                            :to="min($receipts->count(), $page * \App\Livewire\Settings\GetOdooInvoices::PER_PAGE)"
                            :total="$receipts->count()" :current-page="$page" :last-page="$lastPage"
                            wire-target="previousPage,nextPage" previous-action="previousPage" next-action="nextPage" />
                    @endif
                @endif
            </div>
        @endif
    </x-application.settings-section>
</div>
