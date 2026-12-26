<div class="application-settings-form w-full">
    <x-slot:title>
        {{ __('Settings') }} | {{ product_name() }}
    </x-slot>

    <div class="flex min-w-0 max-w-3xl flex-col gap-7">
        <header>
            <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">{{ __('Settings') }}</h1>
            <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">{{ __('You set this up once and rarely touch it again.') }}</p>
        </header>
        @foreach ($groups as $title => $items)
            <x-navigation-list :title="$title" :items="$items" />
        @endforeach
    </div>
</div>
