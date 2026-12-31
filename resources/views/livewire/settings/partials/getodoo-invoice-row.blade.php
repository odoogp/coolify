<div class="data-table-row getodoo-owner-billing-invoices-grid border-b border-neutral-200 last:border-b-0 dark:border-white/[0.07]"
    wire:key="getodoo-invoice-{{ $receipt->key() }}">
    <input type="checkbox" class="{{ $check }}" value="{{ $receipt->key() }}" wire:model.live="selected"
        aria-label="{{ __('Select invoice :number', ['number' => $receipt->number()]) }}" />
    <div data-cell="number" class="text-[13px] tabular-nums">{{ $receipt->number() }}</div>
    <div data-cell="date" class="text-[13px]">{{ $receipt->dateLabel() }}</div>
    <div data-cell="client">
        <div class="truncate text-[13px] font-medium" title="{{ $receipt->client() }}">{{ $receipt->client() }}</div>
        @if ($receipt->principal())
            <div class="truncate text-[12px] text-neutral-500 dark:text-fg-dim">{{ $receipt->principal()->email }}</div>
        @endif
    </div>
    <div data-cell="item">
        <div class="truncate text-[13px]" title="{{ $receipt->item() }}">{{ $receipt->item() }}</div>
        <div class="truncate text-[12px] text-neutral-500 dark:text-fg-dim">{{ $receipt->kindLabel() }}</div>
    </div>
    <div data-cell="amount" class="text-right text-[13px] tabular-nums">${{ number_format($receipt->amount(), 2) }}</div>
    <div data-cell="status"><x-status-badge :status="$receipt->order->statusLabel()" :type="$receipt->order->statusType()" /></div>
    <button type="button" data-cell="download" class="button" wire:click="downloadReceipt('{{ $receipt->key() }}')"
        wire:loading.attr="disabled" wire:target="downloadReceipt('{{ $receipt->key() }}')"
        aria-label="{{ __('Download receipt :number', ['number' => $receipt->number()]) }}">
        <x-reicon name="upload" class="size-3.5 rotate-180" />
        PDF
    </button>
</div>
