@php
    $money = fn (float $value): string => '$'.number_format($value, 2);
    $team = $order->team;
    $profile = $team?->clientProfile;
    $server = $receipt->kind() === 'server' ? $order->server : null;
    $facts = array_filter([
        __('Date') => $receipt->dateLabel(),
        __('Type') => $receipt->kindLabel(),
        __('Server') => $server?->name,
        __('Issued for') => $receipt->principal()?->email,
    ]);
    $clientLines = array_filter([
        $profile?->legal_name,
        $profile?->tax_id,
        $profile?->email ?: $receipt->principal()?->email,
        $profile?->phone,
        collect([$profile?->address, $profile?->city, $profile?->country])->filter()->join(', '),
    ]);
@endphp

<div>
    <x-slot:title>
        {{ $receipt->number() }} | GetCloud
    </x-slot>

    <x-billing.layout active="invoices">
        <div class="application-settings-form flex w-full min-w-0 flex-col gap-6">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div class="min-w-0">
                    <a href="{{ route('billing.index', ['tab' => 'invoices']) }}" {{ wireNavigate() }}
                        class="text-[13px] text-neutral-500 hover:underline dark:text-fg-dim">{{ __('Back to invoices') }}</a>
                    <div class="mt-1 flex flex-wrap items-center gap-3">
                        <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight! tabular-nums">{{ $receipt->number() }}</h1>
                        <x-status-badge :status="$receipt->statusLabel()" :type="$receipt->statusType()" />
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    @if ($payable)
                        <button type="button" class="button button-highlighted" wire:click="openPaymentForm('{{ $receipt->key() }}')"
                            wire:loading.attr="disabled" wire:target="openPaymentForm">{{ __('Record payment') }}</button>
                    @endif
                    <button type="button" class="button" wire:click="downloadReceipt" wire:loading.attr="disabled" wire:target="downloadReceipt">
                        <x-reicon name="upload" class="size-3.5 rotate-180" />
                        PDF
                    </button>
                </div>
            </div>

            @include('livewire.settings.partials.getodoo-payment-form')

            <x-application.settings-section title="{{ __('Invoice') }}">
                <div class="grid gap-6 text-[13px] sm:grid-cols-2">
                    <div class="min-w-0">
                        <div class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('Client') }}</div>
                        @if ($team)
                            <a href="{{ route('billing.client', $team->id) }}" {{ wireNavigate() }}
                                class="mt-0.5 block truncate text-[15px] font-semibold hover:underline">{{ $receipt->client() }}</a>
                        @else
                            <div class="mt-0.5 text-[15px] font-semibold">{{ $receipt->client() }}</div>
                        @endif
                        @foreach ($clientLines as $line)
                            <div class="mt-0.5 break-words text-neutral-500 dark:text-fg-dim">{{ $line }}</div>
                        @endforeach
                    </div>
                    <dl class="grid grid-cols-[auto_minmax(0,1fr)] content-start gap-x-4 gap-y-1.5">
                        @foreach ($facts as $label => $value)
                            <dt class="text-neutral-500 dark:text-fg-dim">{{ $label }}</dt>
                            <dd class="truncate text-right font-medium sm:text-left" title="{{ $value }}">{{ $value }}</dd>
                        @endforeach
                    </dl>
                </div>

                <div class="mt-6 flex justify-between gap-4 border-y border-neutral-200 py-3 text-[13px] dark:border-white/[0.08]">
                    <span class="min-w-0 font-medium">{{ $receipt->item() }}</span>
                    <span class="shrink-0 tabular-nums">{{ $money($receipt->amount()) }}</span>
                </div>

                <div class="ml-auto mt-3 flex w-full max-w-md flex-col gap-2 text-[13px]">
                    <div class="flex justify-between gap-4 font-semibold">
                        <span>{{ __('Total') }}</span>
                        <span class="tabular-nums">{{ $money($receipt->amount()) }}</span>
                    </div>
                    @foreach ($allocations as $allocation)
                        <div class="flex items-center justify-between gap-4" wire:key="getodoo-allocation-{{ $allocation->id }}">
                            <div class="min-w-0">
                                <a href="{{ route('billing.payment', $allocation->payment_id) }}" {{ wireNavigate() }}
                                    class="font-medium tabular-nums hover:underline">{{ $allocation->payment->documentNumber() }}</a>
                                <div class="truncate text-[12px] text-neutral-500 dark:text-fg-dim">
                                    {{ $allocation->payment->journal->name }} · {{ $allocation->payment->paid_at->isoFormat('D MMM YYYY') }}
                                </div>
                            </div>
                            <div class="flex shrink-0 items-center gap-3">
                                <span class="tabular-nums">- {{ $money((float) $allocation->amount) }}</span>
                                @unless ($allocation->isAutomatic())
                                    <button type="button" class="button" wire:click="unapply({{ $allocation->id }})"
                                        wire:confirm="{{ __('Separate this payment? The invoice will be pending again and the money stays as a credit.') }}"
                                        wire:loading.attr="disabled" wire:target="unapply"
                                        aria-label="{{ __('Separate payment :number', ['number' => $allocation->payment->documentNumber()]) }}">{{ __('Separate') }}</button>
                                @endunless
                            </div>
                        </div>
                    @endforeach
                    <div class="flex justify-between gap-4 border-t border-neutral-200 pt-2 text-[15px] font-semibold dark:border-white/[0.08]">
                        <span>{{ __('Balance due') }}</span>
                        <span class="tabular-nums">{{ $money($receipt->residual()) }}</span>
                    </div>
                </div>
            </x-application.settings-section>

            @if ($credits->isNotEmpty())
                <x-application.settings-section title="{{ __('Credits of this client') }}" flush>
                    <p class="border-b border-neutral-200 px-4 py-3 text-[13px] leading-5 text-neutral-500 dark:border-white/[0.08] dark:text-fg-dim">
                        {{ __('Money already received that no invoice uses. Apply it here to cover the balance.') }}
                    </p>
                    @if ($receipt->kind() === 'plan' || $order->purpose === 'renewal')
                        <label class="flex items-center gap-2 border-b border-neutral-200 px-4 py-3 text-[13px] dark:border-white/[0.08]">
                            <input type="checkbox" wire:model="applyRenew" class="rounded" />
                            <span>{{ __('Renew one month when the invoice is fully paid') }}</span>
                        </label>
                    @endif
                    @foreach ($credits as $credit)
                        <div class="flex items-center gap-4 border-b border-neutral-200 px-4 py-2.5 text-[13px] last:border-b-0 dark:border-white/[0.07]"
                            wire:key="getodoo-credit-{{ $credit->id }}">
                            <div class="min-w-0 flex-1">
                                <a href="{{ route('billing.payment', $credit->id) }}" {{ wireNavigate() }}
                                    class="font-medium tabular-nums hover:underline">{{ $credit->documentNumber() }}</a>
                                <div class="truncate text-[12px] text-neutral-500 dark:text-fg-dim">
                                    {{ collect([$credit->journal->name, $credit->paid_at->isoFormat('D MMM YYYY'), $credit->reference])->filter()->join(' · ') }}
                                </div>
                            </div>
                            <span class="tabular-nums">{{ $money($credit->unallocated()) }}</span>
                            <button type="button" class="button" wire:click="applyPayment({{ $credit->id }})"
                                @if ($createsServer) wire:confirm="{{ __('This is a new server purchase. When it is fully paid, the server is created and starts to cost you. Continue?') }}" @endif
                                wire:loading.attr="disabled" wire:target="applyPayment"
                                aria-label="{{ __('Apply payment :number', ['number' => $credit->documentNumber()]) }}">{{ __('Apply') }}</button>
                        </div>
                    @endforeach
                </x-application.settings-section>
            @endif
        </div>
    </x-billing.layout>
</div>
