<x-auth.shell scene="confirm" title="{{ product_name() }}" heading="{{ __('Add your date of birth') }}"
    description="{{ __('We need it to keep a complete record of every account. You must be at least :age years old to use :product.', ['age' => \App\Models\User::MINIMUM_AGE, 'product' => product_name()]) }}">
    <form class="flex flex-col gap-4" wire:submit="submit">
        <x-forms.input id="birth_date" type="date" autocomplete="bday" autofocus required
            max="{{ now()->subYears(\App\Models\User::MINIMUM_AGE)->toDateString() }}"
            label="{{ __('Date of birth') }}" />

        <x-forms.button class="w-full justify-center" type="submit" isHighlighted>
            {{ __('Continue') }}
        </x-forms.button>
    </form>

    <x-slot:footer>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="auth-text-link underline">{{ __('Log out') }}</button>
        </form>
    </x-slot:footer>
</x-auth.shell>
