@php
    $money = fn (float $value): string => '$'.number_format($value, 2);
    $facts = array_filter([
        __('Date') => $payment->paid_at->isoFormat('D MMM YYYY'),
        __('Journal') => $payment->journal->name,
        __('Type') => $payment->journal->typeLabel(),
        __('Origin') => $payment->origin === 'manual' ? __('By hand') : __('Automatic'),
        __('Reference') => $payment->reference,
        __('Note') => $payment->note,
        __('Recorded by') => $payment->user?->name,
    ]);
    $available = $payment->unallocated();
@endphp

<div>
    <x-slot:title>
        {{ $payment->documentNumber() }} | GetCloud
    </x-slot>

    <x-billing.layout active="payments">
        <div class="application-settings-form flex w-full min-w-0 flex-col gap-6">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div class="min-w-0">
                    <a href="{{ route('billing.index', ['tab' => 'payments']) }}" {{ wireNavigate() }}
                        class="text-[13px] text-neutral-500 hover:underline dark:text-fg-dim">{{ __('Back to payments') }}</a>
                    <div class="mt-1 flex flex-wrap items-center gap-3">
                        <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight! tabular-nums">{{ $payment->documentNumber() }}</h1>
                        @if ($payment->isCancelled())
                            <x-status-badge status="{{ __('Cancelled') }}" />
                        @elseif ($available > 0)
                            <x-status-badge status="{{ __('With credit') }}" type="warning" />
                        @else
                            <x-status-badge status="{{ __('Fully applied') }}" type="success" />
                        @endif
                    </div>
                </div>
                @if ($payment->canBeCancelled())
                    <button type="button" class="button" wire:click="cancelPayment"
                        wire:confirm="{{ __('Cancel this payment? Its invoices will be pending again.') }}"
                        wire:loading.attr="disabled" wire:target="cancelPayment">{{ __('Cancel payment') }}</button>
                @endif
            </div>

            <x-application.settings-section title="{{ __('Payment') }}">
                <div class="grid gap-6 text-[13px] sm:grid-cols-2">
                    <div class="min-w-0">
                        <div class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('Client') }}</div>
                        @if ($payment->team)
                            <a href="{{ route('billing.client', $payment->team_id) }}" {{ wireNavigate() }}
                                class="mt-0.5 block truncate text-[15px] font-semibold hover:underline">{{ $payment->client() }}</a>
                        @else
                            <div class="mt-0.5 text-[15px] font-semibold">{{ $payment->client() }}</div>
                        @endif
                        <div class="mt-4 text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('Amount received') }}</div>
                        <div class="mt-0.5 text-[20px] font-semibold tabular-nums">{{ $money((float) $payment->amount) }}</div>
                    </div>
                    <dl class="grid grid-cols-[auto_minmax(0,1fr)] content-start gap-x-4 gap-y-1.5">
                        @foreach ($facts as $label => $value)
                            <dt class="text-neutral-500 dark:text-fg-dim">{{ $label }}</dt>
                            <dd class="break-words text-right font-medium sm:text-left">{{ $value }}</dd>
                        @endforeach
                    </dl>
                </div>
            </x-application.settings-section>

            <x-application.settings-section title="{{ __('Invoices it covers') }}" flush>
                @forelse ($payment->allocations as $allocation)
                    <div @class(['flex items-center gap-4 border-b border-neutral-200 px-4 py-2.5 text-[13px] dark:border-white/[0.07]', 'opacity-60' => $payment->isCancelled()])
                        wire:key="getodoo-allocation-{{ $allocation->id }}">
                        <div class="min-w-0 flex-1">
                            @if ($allocation->invoiceKey())
                                <a href="{{ route('billing.invoice', $allocation->invoiceKey()) }}" {{ wireNavigate() }}
                                    class="font-medium tabular-nums hover:underline">{{ $allocation->invoiceNumber() }}</a>
                            @else
                                <span class="font-medium">{{ $allocation->invoiceNumber() }}</span>
                            @endif
                        </div>
                        <span class="tabular-nums">{{ $money((float) $allocation->amount) }}</span>
                        @unless ($payment->isCancelled() || $allocation->isAutomatic())
                            <button type="button" class="button" wire:click="unapply({{ $allocation->id }})"
                                wire:confirm="{{ __('Separate this payment? The invoice will be pending again and the money stays as a credit.') }}"
                                wire:loading.attr="disabled" wire:target="unapply"
                                aria-label="{{ __('Separate invoice :number', ['number' => $allocation->invoiceNumber()]) }}">{{ __('Separate') }}</button>
                        @endunless
                    </div>
                @empty
                    <p class="border-b border-neutral-200 px-4 py-3 text-[13px] text-neutral-500 dark:border-white/[0.08] dark:text-fg-dim">{{ __('No invoice uses this payment yet.') }}</p>
                @endforelse
                <div class="flex justify-between gap-4 px-4 py-3 text-[13px] font-semibold">
                    <span>{{ __('Available credit') }}</span>
                    <span class="tabular-nums">{{ $money($available) }}</span>
                </div>
            </x-application.settings-section>

            @if ($available > 0)
                <x-application.settings-section title="{{ __('Pending invoices of this client') }}" flush>
                    @if ($pending->isEmpty())
                        <p class="px-4 py-3 text-[13px] text-neutral-500 dark:text-fg-dim">{{ __('There are no pending invoices. The credit stays here until there is one.') }}</p>
                    @else
                        @foreach ($pending as $receipt)
                            <div class="flex items-center gap-4 border-b border-neutral-200 px-4 py-2.5 text-[13px] dark:border-white/[0.07]"
                                wire:key="getodoo-pending-{{ $receipt->key() }}">
                                <input type="checkbox" class="rounded" value="{{ $receipt->key() }}" wire:model.live="selected"
                                    aria-label="{{ __('Select invoice :number', ['number' => $receipt->number()]) }}" />
                                <div class="min-w-0 flex-1">
                                    <a href="{{ route('billing.invoice', $receipt->key()) }}" {{ wireNavigate() }}
                                        class="font-medium tabular-nums hover:underline">{{ $receipt->number() }}</a>
                                    <div class="truncate text-[12px] text-neutral-500 dark:text-fg-dim">{{ $receipt->item() }} · {{ $receipt->dateLabel() }}</div>
                                </div>
                                <span class="tabular-nums">{{ $money($receipt->residual()) }}</span>
                            </div>
                        @endforeach
                        <div class="flex flex-wrap items-center justify-between gap-4 px-4 py-3 text-[13px]">
                            <label class="flex items-center gap-2">
                                <input type="checkbox" wire:model="applyRenew" class="rounded" />
                                <span>{{ __('Renew one month for each plan or renewal fully paid') }}</span>
                            </label>
                            <button type="button" class="button button-highlighted" wire:click="applySelected" @disabled($chosenTotal <= 0)
                                @if ($chosenCreatesServer) wire:confirm="{{ __('This is a new server purchase. When it is fully paid, the server is created and starts to cost you. Continue?') }}" @endif
                                wire:loading.attr="disabled" wire:target="applySelected,selected">
                                {{ __('Apply :amount', ['amount' => $money(min($available, $chosenTotal))]) }}
                            </button>
                        </div>
                    @endif
                </x-application.settings-section>
            @endif
        </div>
    </x-billing.layout>
</div>
