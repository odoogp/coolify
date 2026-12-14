<x-auth.shell scene="reset" :title="product_name()"
    :heading="$joinedTeamName ? __('Create your access') : __('Set a new password')"
    :description="$joinedTeamName
        ? __('You are now on :team. Choose the password you will use to sign in.', ['team' => $joinedTeamName])
        : __('Your password must be updated before you can continue to the dashboard.')">
    <form class="flex flex-col gap-4" wire:submit="submit">
        @if ($joinedTeamName)
            <div class="auth-boarding-progress" role="progressbar" aria-valuemin="1" aria-valuemax="2" aria-valuenow="2"
                aria-label="{{ __('Step :current of :total', ['current' => 2, 'total' => 2]) }}">
                <p class="auth-boarding-progress-label">
                    {{ __('Step :current of :total', ['current' => 2, 'total' => 2]) }} · <b>{{ __('Your access') }}</b>
                </p>
                <ol class="auth-boarding-progress-bar" style="grid-template-columns: repeat(2, 1fr)">
                    <li class="is-done"><span class="sr-only">{{ __('Accept') }}</span></li>
                    <li class="is-current"><span class="sr-only">{{ __('Your access') }}</span></li>
                </ol>
            </div>
        @endif
        <x-forms.input id="email" type="email" readonly label="{{ __('Email') }}" />
        @if ($asksBirthDate)
            <x-forms.input id="birth_date" type="date" autocomplete="bday" required
                max="{{ now()->subYears(\App\Models\User::MINIMUM_AGE)->toDateString() }}"
                label="{{ __('Date of birth') }}"
                helper="{{ __('You must be at least :age years old.', ['age' => \App\Models\User::MINIMUM_AGE]) }}" />
        @endif
        <x-forms.input id="password" type="password" autocomplete="new-password" autofocus label="{{ __('New password') }}"
            required />
        <x-forms.input id="password_confirmation" type="password" autocomplete="new-password"
            label="{{ __('Confirm new password') }}" required />

        <div class="auth-guidance">
            <x-reicon name="info-circle" class="mt-0.5 size-4 shrink-0" />
            <p>{{ __('Use at least 8 characters with uppercase, lowercase, number, and symbol.') }}</p>
        </div>

        <x-forms.button class="w-full justify-center" type="submit" isHighlighted>
            {{ $joinedTeamName ? __('Enter :product', ['product' => product_name()]) : __('Reset password') }}
        </x-forms.button>
    </form>
</x-auth.shell>
