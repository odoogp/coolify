<div class="overflow-x-auto">
    <div class="data-table">
        <div class="data-table-header getodoo-owner-billing-payments-grid">
            <span>{{ __('Number') }}</span>
            <span>{{ __('Date') }}</span>
            <span>{{ __('Client') }}</span>
            <span>{{ __('Journal') }}</span>
            <span>{{ __('Invoices') }}</span>
            <span>{{ __('Reference') }}</span>
            <span class="text-right">{{ __('Amount') }}</span>
            <span class="sr-only">{{ __('Actions') }}</span>
        </div>
        @foreach ($payments as $payment)
            <div class="data-table-row getodoo-owner-billing-payments-grid border-b border-neutral-200 last:border-b-0 dark:border-white/[0.07]"
                wire:key="getodoo-payment-{{ $payment->id }}">
                <div class="text-[13px] tabular-nums">
                    <a class="font-medium hover:underline" href="{{ route('billing.payment', $payment->id) }}" {{ wireNavigate() }}>{{ $payment->documentNumber() }}</a>
                </div>
                <div class="text-[13px]">{{ $payment->paid_at->isoFormat('D MMM YYYY') }}</div>
                <div>
                    @if ($payment->team_id)
                        <a class="block truncate text-[13px] font-medium hover:underline" title="{{ $payment->client() }}"
                            href="{{ route('billing.client', $payment->team_id) }}" {{ wireNavigate() }}>{{ $payment->client() }}</a>
                    @else
                        <div class="truncate text-[13px] font-medium">{{ $payment->client() }}</div>
                    @endif
                </div>
                <div>
                    <div class="truncate text-[13px]">{{ $payment->journal->name }}</div>
                    <div class="truncate text-[12px] text-neutral-500 dark:text-fg-dim">
                        {{ $payment->journal->typeLabel() === $payment->journal->name ? '' : $payment->journal->typeLabel().' · ' }}{{ $payment->origin === 'manual' ? __('By hand') : __('Automatic') }}
                    </div>
                </div>
                <div>
                    <div class="truncate text-[13px] tabular-nums">{{ $payment->allocations->map->invoiceNumber()->join(', ') ?: '-' }}</div>
                    @if ($payment->unallocated() > 0)
                        <div class="text-[12px] text-amber-700 dark:text-amber-300">{{ __('Credit :amount', ['amount' => '$'.number_format($payment->unallocated(), 2)]) }}</div>
                    @endif
                </div>
                <div title="{{ trim($payment->reference.' '.$payment->note) }}">
                    <div class="truncate text-[13px]">{{ $payment->reference ?: '-' }}</div>
                    @if ($payment->note || $payment->user)
                        <div class="truncate text-[12px] text-neutral-500 dark:text-fg-dim">{{ $payment->note ?: $payment->user->name }}</div>
                    @endif
                </div>
                <div @class(['text-right text-[13px] tabular-nums', 'line-through opacity-60' => $payment->isCancelled()])>${{ number_format((float) $payment->amount, 2) }}</div>
                <div class="flex justify-end">
                    @if ($payment->isCancelled())
                        <x-status-badge status="{{ __('Cancelled') }}" />
                    @elseif ($payment->canBeCancelled())
                        <button type="button" class="button" wire:click="cancelPayment({{ $payment->id }})"
                            wire:confirm="{{ __('Cancel this payment? Its invoices will be pending again.') }}"
                            wire:loading.attr="disabled" wire:target="cancelPayment"
                            aria-label="{{ __('Cancel payment :number', ['number' => $payment->documentNumber()]) }}">
                            {{ __('Undo') }}
                        </button>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
</div>
