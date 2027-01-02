@if ($payReceipts->isNotEmpty())
    @php
        $payTotal = $payReceipts->sum(fn ($receipt) => $receipt->amount());
        $createsServer = $payReceipts->contains(fn ($receipt) => $receipt->kind() === 'server' && $receipt->order->purpose !== 'renewal');
        $canRenew = $payReceipts->contains(fn ($receipt) => $receipt->kind() === 'plan' || $receipt->order->purpose === 'renewal');
    @endphp
    <x-application.settings-section title="{{ __('Record payment') }}" wire:key="getodoo-payment-form-{{ implode('-', $payKeys) }}"
        x-init="$el.scrollIntoView({ block: 'center' })">
        <form wire:submit="registerPayment" class="grid max-w-2xl gap-4">
            <div class="rounded-[10px] bg-neutral-50 px-3 py-2 text-[13px] ring-1 ring-neutral-200/80 dark:bg-white/[0.03] dark:ring-white/[0.08]">
                <div class="font-medium">{{ $payReceipts->first()->client() }}</div>
                @foreach ($payReceipts as $receipt)
                    <div class="mt-1 flex justify-between gap-4 text-neutral-500 dark:text-fg-dim">
                        <span class="min-w-0 truncate">{{ $receipt->number() }} · {{ $receipt->item() }}</span>
                        <span class="shrink-0 tabular-nums">${{ number_format($receipt->amount(), 2) }}</span>
                    </div>
                @endforeach
                <div class="mt-2 flex justify-between gap-4 border-t border-neutral-200 pt-2 font-semibold dark:border-white/[0.08]">
                    <span>{{ __('Total received') }}</span>
                    <span class="tabular-nums">${{ number_format($payTotal, 2) }}</span>
                </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <label class="flex flex-col gap-1 text-[13px]">
                    <span>{{ __('Journal') }}</span>
                    <select wire:model="payJournalId" class="select w-full">
                        @foreach ($payJournals as $journal)
                            <option value="{{ $journal->id }}">{{ $journal->name }}</option>
                        @endforeach
                    </select>
                    @error('payJournalId') <span class="text-red-500">{{ $message }}</span> @enderror
                </label>
                <label class="flex flex-col gap-1 text-[13px]">
                    <span>{{ __('Payment date') }}</span>
                    <input type="date" wire:model="payDate" required class="input w-full" />
                    @error('payDate') <span class="text-red-500">{{ $message }}</span> @enderror
                </label>
                <label class="flex flex-col gap-1 text-[13px]">
                    <span>{{ __('Reference') }}</span>
                    <input type="text" wire:model="payReference" maxlength="255" class="input w-full"
                        placeholder="{{ __('Transfer or receipt number') }}" />
                    @error('payReference') <span class="text-red-500">{{ $message }}</span> @enderror
                </label>
                <label class="flex flex-col gap-1 text-[13px]">
                    <span>{{ __('Note') }}</span>
                    <input type="text" wire:model="payNote" maxlength="500" class="input w-full" />
                    @error('payNote') <span class="text-red-500">{{ $message }}</span> @enderror
                </label>
            </div>

            @if ($canRenew)
                <label class="flex items-start gap-2 text-[13px]">
                    <input type="checkbox" wire:model="payRenew" class="mt-0.5 rounded" />
                    <span>
                        <span class="font-medium">{{ __('Renew one month per invoice') }}</span>
                        <span class="mt-0.5 block text-[12px] text-neutral-500 dark:text-fg-dim">
                            {{ __('Moves the next billing date forward, like an online payment. Turn it off for an extra charge.') }}
                        </span>
                    </span>
                </label>
            @endif

            @if ($createsServer)
                <p class="rounded-[10px] bg-amber-50 px-3 py-2 text-[13px] text-amber-900 ring-1 ring-amber-200 dark:bg-amber-400/10 dark:text-amber-200 dark:ring-amber-400/20">
                    {{ __('This is a new server purchase. When you record the payment, the server is created and starts to cost you.') }}
                </p>
            @endif

            @error('payKeys') <p class="text-[13px] text-red-500" role="alert">{{ $message }}</p> @enderror

            <div class="flex flex-wrap gap-2">
                <button type="submit" class="button button-highlighted" wire:loading.attr="disabled" wire:target="registerPayment">
                    <span wire:loading.remove wire:target="registerPayment">{{ __('Mark as paid') }}</span>
                    <span wire:loading wire:target="registerPayment">{{ __('Recording…') }}</span>
                </button>
                <button type="button" class="button" wire:click="closePaymentForm">{{ __('Cancel') }}</button>
            </div>
        </form>
    </x-application.settings-section>
@endif
