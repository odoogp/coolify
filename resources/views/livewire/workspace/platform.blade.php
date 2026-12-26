<div class="application-settings-form w-full">
    <x-slot:title>
        {{ __('Platform') }} | {{ product_name() }}
    </x-slot>

    <div class="flex min-w-0 max-w-3xl flex-col gap-7">
        <header>
            <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">{{ __('Platform') }}</h1>
            <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">{{ __('Only the people who run :product see this.', ['product' => product_name()]) }}</p>
        </header>
        <x-navigation-list :items="$items" />
    </div>
</div>
