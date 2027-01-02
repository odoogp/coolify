@php
    $check = 'size-4 shrink-0 cursor-pointer rounded-[5px] border border-neutral-300 bg-white text-coollabs focus:ring-2 focus:ring-coollabs/40 focus:ring-offset-0 dark:border-white/[0.14] dark:bg-white/[0.045] dark:text-warning';
    $summary = [
        [__('Plan'), $team->getodooPlan?->name ?: __('No plan'), $team->isGetOdooPlanTeam() ? '$'.number_format($team->getodooPlanMonthlyAmount(), 2).' / '.__('month') : null],
        [__('Next billing'), $nextBilling?->isoFormat('D MMM YYYY') ?: '-', $nextBilling?->copy()->endOfDay()->isPast() ? __('Overdue') : null],
        [__('Pending payment'), '$'.number_format($pendingTotal, 2), null],
        [__('Total received'), '$'.number_format($received, 2), null],
    ];
@endphp

<div>
    <x-slot:title>
        {{ $team->name }} | GetCloud
    </x-slot>

    <x-billing.layout active="clients">
        <div class="application-settings-form flex w-full min-w-0 flex-col gap-6">
            <div>
                <a href="{{ route('billing.index') }}" {{ wireNavigate() }}
                    class="text-[13px] text-neutral-500 hover:underline dark:text-fg-dim">{{ __('Back to clients') }}</a>
                <h1 class="mt-1 text-[24px]! leading-7! font-semibold! tracking-tight!">{{ $team->name }}</h1>
                @if ($principal)
                    <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">{{ $principal->name }} · {{ $principal->email }}</p>
                @endif
            </div>

            <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
                @foreach ($summary as [$label, $value, $detail])
                    <div class="rounded-xl border border-neutral-200 bg-white px-4 py-3.5">
                        <div class="text-[12px] font-medium text-neutral-500 dark:text-fg-dim">{{ $label }}</div>
                        <div class="mt-1 truncate text-[18px] font-semibold tracking-tight">{{ $value }}</div>
                        @if ($detail)
                            <div class="mt-0.5 text-[12px] text-neutral-500 dark:text-fg-dim">{{ $detail }}</div>
                        @endif
                    </div>
                @endforeach
            </div>

            @include('livewire.settings.partials.getodoo-payment-form')

            <x-application.settings-section title="{{ __('Invoices') }}" flush>
                @if ($payableSelected > 0)
                    <x-slot:actions>
                        <button type="button" class="button" wire:click="openPaymentForm" wire:loading.attr="disabled" wire:target="openPaymentForm">
                            {{ __('Record payment (:count)', ['count' => $payableSelected]) }}
                        </button>
                    </x-slot:actions>
                @endif
                @if ($receipts->isEmpty())
                    <x-empty size="sm" title="{{ __('No invoices yet.') }}"
                        description="{{ __('Create an invoice from Clients or Purchases.') }}" icon-name="calendar" />
                @else
                    <div class="overflow-x-auto">
                        <div class="data-table">
                            <div class="data-table-header getodoo-owner-billing-invoices-grid">
                                <span></span>
                                <span>{{ __('Number') }}</span>
                                <span>{{ __('Date') }}</span>
                                <span>{{ __('Client') }}</span>
                                <span>{{ __('Item') }}</span>
                                <span class="text-right">{{ __('Amount') }}</span>
                                <span>{{ __('Status') }}</span>
                                <span class="sr-only">{{ __('Actions') }}</span>
                            </div>
                            @foreach ($receipts as $receipt)
                                @include('livewire.settings.partials.getodoo-invoice-row')
                            @endforeach
                        </div>
                    </div>
                @endif
            </x-application.settings-section>

            <x-application.settings-section title="{{ __('Payments') }}" flush>
                <x-slot:actions>
                    <button type="button" class="button" wire:click="openCreditForm" wire:loading.attr="disabled" wire:target="openCreditForm">{{ __('Record payment') }}</button>
                </x-slot:actions>
                @if ($payments->isEmpty())
                    <x-empty size="sm" title="{{ __('No payments yet.') }}"
                        description="{{ __('Online payments appear here by themselves.') }}" icon-name="calendar" />
                @else
                    @include('livewire.settings.partials.getodoo-payments-table')
                @endif
            </x-application.settings-section>

            <x-application.settings-section title="{{ __('Servers') }}" flush>
                @forelse ($servers as $server)
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-1 border-b border-neutral-200 px-4 py-3 text-[13px] last:border-b-0 dark:border-white/[0.07]"
                        wire:key="getodoo-client-server-{{ $server->id }}">
                        <div class="min-w-0 flex-1">
                            <div class="truncate font-medium">{{ $server->name }}</div>
                            <div class="truncate text-[12px] text-neutral-500 dark:text-fg-dim">
                                {{ $server->ip }} ·
                                {{ $server->getodoo_offer_id !== null ? __('Sold by GetCloud') : __('Connected by the client') }}
                            </div>
                        </div>
                        @if ($server->getodoo_offer_id !== null)
                            <div class="text-right">
                                <div class="tabular-nums">${{ number_format((float) $server->getodoo_monthly_price, 2) }} / {{ __('month') }}</div>
                                @if ($server->getodoo_paid_until)
                                    <div class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('Paid until :date', ['date' => $server->getodoo_paid_until->isoFormat('D MMM YYYY')]) }}</div>
                                @endif
                            </div>
                        @endif
                        <x-status-badge :status="$server->settings?->is_reachable ? __('Connected') : __('No connection')"
                            :type="$server->settings?->is_reachable ? 'success' : 'error'" />
                    </div>
                @empty
                    <x-empty size="sm" title="{{ __('No servers yet.') }}"
                        description="{{ __('The servers this client buys or connects appear here.') }}" icon-name="servers" />
                @endforelse
            </x-application.settings-section>

            <x-application.settings-section title="{{ __('Client details') }}">
                <form wire:submit="saveProfile" class="grid gap-4 sm:grid-cols-2">
                    @foreach ([
                        'legal_name' => [__('Legal name'), 'text'],
                        'tax_id' => [__('Tax ID'), 'text'],
                        'contact_name' => [__('Contact person'), 'text'],
                        'phone' => [__('Phone'), 'tel'],
                        'email' => [__('Billing email'), 'email'],
                        'country' => [__('Country'), 'text'],
                        'city' => [__('City'), 'text'],
                        'address' => [__('Address'), 'text'],
                    ] as $field => [$label, $type])
                        <label class="flex flex-col gap-1 text-[13px]" wire:key="client-field-{{ $field }}">
                            <span>{{ $label }}</span>
                            <input type="{{ $type }}" wire:model="profile.{{ $field }}" class="input w-full" />
                            @error('profile.'.$field) <span class="text-red-500">{{ $message }}</span> @enderror
                        </label>
                    @endforeach
                    <label class="flex flex-col gap-1 text-[13px] sm:col-span-2">
                        <span>{{ __('Private notes') }}</span>
                        <textarea wire:model="profile.notes" rows="3" class="input h-auto! w-full py-2"></textarea>
                        @error('profile.notes') <span class="text-red-500">{{ $message }}</span> @enderror
                    </label>
                    <div class="sm:col-span-2">
                        <button type="submit" class="button button-highlighted" wire:loading.attr="disabled" wire:target="saveProfile">{{ __('Save') }}</button>
                    </div>
                </form>
            </x-application.settings-section>

            <x-application.settings-section title="{{ __('People with access') }}" flush>
                @foreach ($team->members as $member)
                    <div class="flex items-center justify-between gap-4 border-b border-neutral-200 px-4 py-2.5 text-[13px] last:border-b-0 dark:border-white/[0.07]"
                        wire:key="getodoo-client-member-{{ $member->id }}">
                        <div class="min-w-0">
                            <div class="truncate font-medium">{{ $member->name }}</div>
                            <div class="truncate text-[12px] text-neutral-500 dark:text-fg-dim">{{ $member->email }}</div>
                        </div>
                        <span class="text-neutral-500 dark:text-fg-dim">{{ __(ucfirst((string) $member->pivot->role)) }}</span>
                    </div>
                @endforeach
            </x-application.settings-section>
        </div>
    </x-billing.layout>
</div>
