<div class="data-table-row getodoo-owner-billing-invoices-grid border-b border-neutral-200 last:border-b-0 dark:border-white/[0.07]"
    wire:key="getodoo-invoice-{{ $receipt->key() }}">
    <input type="checkbox" class="{{ $check }}" value="{{ $receipt->key() }}" wire:model.live="selected"
        aria-label="{{ __('Select invoice :number', ['number' => $receipt->number()]) }}" />
    <div data-cell="number" class="text-[13px] tabular-nums">
        <a class="font-medium hover:underline" href="{{ route('billing.invoice', $receipt->key()) }}" {{ wireNavigate() }}>{{ $receipt->number() }}</a>
    </div>
    <div data-cell="date" class="text-[13px]">{{ $receipt->dateLabel() }}</div>
    <div data-cell="client">
        @if ($receipt->order->team_id)
            <a class="block truncate text-[13px] font-medium hover:underline" title="{{ $receipt->client() }}"
                href="{{ route('billing.client', $receipt->order->team_id) }}" {{ wireNavigate() }}>{{ $receipt->client() }}</a>
        @else
            <div class="truncate text-[13px] font-medium">{{ $receipt->client() }}</div>
        @endif
        @if ($receipt->principal())
            <div class="truncate text-[12px] text-neutral-500 dark:text-fg-dim">{{ $receipt->principal()->email }}</div>
        @endif
    </div>
    <div data-cell="item">
        <div class="truncate text-[13px]" title="{{ $receipt->item() }}">{{ $receipt->item() }}</div>
        <div class="truncate text-[12px] text-neutral-500 dark:text-fg-dim">{{ $receipt->kindLabel() }}</div>
    </div>
    <div data-cell="amount" class="text-right text-[13px] tabular-nums">${{ number_format($receipt->amount(), 2) }}
        @if ($receipt->isPartial())
            <div class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ __('Due :amount', ['amount' => '$'.number_format($receipt->residual(), 2)]) }}</div>
        @endif
    </div>
    <div data-cell="status"><x-status-badge :status="$receipt->statusLabel()" :type="$receipt->statusType()" />
        @if ($payment = $receipt->order->activePayment())
            <div class="mt-1 truncate text-[12px] text-neutral-500 dark:text-fg-dim">{{ $payment->journal->name }} · {{ $payment->paid_at->isoFormat('D MMM YYYY') }}</div>
        @endif
    </div>
    <div data-cell="download" class="flex items-center justify-end gap-1.5">
        @if ($receipt->order->acceptsManualPayment())
            <button type="button" class="button" wire:click="openPaymentForm('{{ $receipt->key() }}')"
                wire:loading.attr="disabled" wire:target="openPaymentForm"
                aria-label="{{ __('Record the payment of invoice :number', ['number' => $receipt->number()]) }}">
                {{ __('Record payment') }}
            </button>
        @endif
        <button type="button" class="button" wire:click="downloadReceipt('{{ $receipt->key() }}')"
            wire:loading.attr="disabled" wire:target="downloadReceipt('{{ $receipt->key() }}')"
            aria-label="{{ __('Download receipt :number', ['number' => $receipt->number()]) }}">
            <x-reicon name="upload" class="size-3.5 rotate-180" />
            PDF
        </button>
    </div>
</div>
