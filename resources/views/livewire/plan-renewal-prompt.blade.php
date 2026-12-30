@php($halfway = \App\Support\PlanRenewal::HALFWAY)
<div class="w-full">
    @if ($stage !== null || $answer === 'not_yet')
        <section aria-live="polite" wire:key="plan-renewal-{{ $stage ?? 'thanks' }}-{{ $answer }}"
            class="pointer-events-auto relative mx-auto flex w-full max-w-lg flex-col gap-4 gc-glass rounded-3xl p-5">
            <button type="button" wire:click="close" aria-label="{{ __('Close') }}"
                class="absolute top-2 right-2 flex size-11 items-center justify-center rounded-full text-neutral-500 hover:bg-neutral-100 hover:text-black dark:text-fg-dim dark:hover:bg-white/[0.07] dark:hover:text-fg">
                <x-reicon name="x" class="size-4" />
            </button>

            @if ($answer === 'not_yet')
                <div class="pr-10">
                    <h2 class="text-[16px]! leading-6! font-semibold!">{{ __('Thank you for telling us') }}</h2>
                    <p class="mt-1 text-[13px] leading-5 text-neutral-600 dark:text-fg-dim">
                        {{ __('Tell us what you are missing and we will help you get it working.') }}
                    </p>
                </div>
                @if ($helpNumber)
                    <button type="button" data-open-support wire:click="close" class="button button-highlighted h-11 justify-center">{{ __('Request help') }}</button>
                @endif
            @elseif ($stage === $halfway && $answer !== 'useful')
                <div class="pr-10">
                    <h2 class="text-[16px]! leading-6! font-semibold!">{{ $text['title'] }}</h2>
                    <p class="mt-1 text-[13px] leading-5 text-neutral-600 dark:text-fg-dim">{{ __('You have been using it for half a month. Your answer helps us improve.') }}</p>
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <button type="button" wire:click="notYet" wire:loading.attr="disabled" class="button h-11 justify-center">{{ __('Not yet') }}</button>
                    <button type="button" wire:click="useful" wire:loading.attr="disabled" class="button button-highlighted h-11 justify-center">{{ __('Yes, it helps me') }}</button>
                </div>
            @else
                <div class="pr-10">
                    <h2 class="text-[16px]! leading-6! font-semibold!">{{ $stage === $halfway ? __('Great. Shall we make your plan monthly?') : $text['title'] }}</h2>
                    <p class="mt-1 text-[13px] leading-5 text-neutral-600 dark:text-fg-dim">
                        {{ $stage === $halfway ? __('Keep your access, your administration and your data without interruptions. You are not charged today: it starts when your current month ends, and you can cancel it in Billing.') : $text['body'] }}
                    </p>
                    <p class="mt-2 text-[13px] font-medium">{{ __(':price a month', ['price' => '$'.$price]) }}</p>
                </div>
                <div class="flex flex-col gap-2 sm:flex-row sm:justify-end">
                    @if ($stage === $halfway)
                        <button type="button" wire:click="close" wire:loading.attr="disabled" class="button h-11 justify-center">{{ __('Not now') }}</button>
                    @elseif ($stage !== \App\Support\PlanRenewal::NEEDS_CARD)
                        <button type="button" wire:click="payPlan" wire:loading.attr="disabled" @class(['button h-11 justify-center', 'button-highlighted' => ! $canBeMonthly])>{{ __('Pay only one month') }}</button>
                    @endif
                    @if ($stage === \App\Support\PlanRenewal::NEEDS_CARD)
                        <button type="button" wire:click="payPlan" wire:loading.attr="disabled" class="button button-highlighted h-11 justify-center">{{ __('Add my card') }}</button>
                    @elseif ($canBeMonthly)
                        <button type="button" wire:click="makeMonthly" wire:loading.attr="disabled" class="button button-highlighted h-11 justify-center">{{ __('Make it monthly') }}</button>
                    @endif
                </div>
            @endif
        </section>
    @endif
</div>
