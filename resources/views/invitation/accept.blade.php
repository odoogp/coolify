<x-layout-simple>
    {{-- Shared by the emailed invitation and the generated sign-in link. --}}
    <x-auth.shell scene="invitation" title="{{ product_name() }}"
        :heading="$alreadyMember ? __('You are already on :team', ['team' => $team->name]) : __('Join :team', ['team' => $team->name])"
        :description="filled($inviterName)
            ? __(':name invited you to collaborate on :product.', ['name' => $inviterName, 'product' => product_name()])
            : __('You have been invited to collaborate on :product.', ['product' => product_name()])">
        <div class="flex flex-col gap-4">
            @if ($isNewAccount && ! $alreadyMember)
                @php($steps = [__('Accept'), __('Your access')])
                <div class="auth-boarding-progress" role="progressbar" aria-valuemin="1" aria-valuemax="{{ count($steps) }}"
                    aria-valuenow="1" aria-label="{{ __('Step :current of :total', ['current' => 1, 'total' => count($steps)]) }}">
                    <p class="auth-boarding-progress-label">
                        {{ __('Step :current of :total', ['current' => 1, 'total' => count($steps)]) }} · <b>{{ $steps[0] }}</b>
                    </p>
                    <ol class="auth-boarding-progress-bar" style="grid-template-columns: repeat({{ count($steps) }}, 1fr)">
                        @foreach ($steps as $index => $step)
                            <li @class(['is-current' => $index === 0])><span class="sr-only">{{ $step }}</span></li>
                        @endforeach
                    </ol>
                </div>
            @endif

            <div class="auth-boarding-person" data-invitation-team>
                <span class="min-w-0">
                    <span class="block truncate font-semibold">{{ $team->name }}</span>
                    <span class="auth-boarding-person-email block truncate">{{ $invitation->email }}</span>
                </span>
                <span class="shrink-0 text-right">
                    <span class="block font-semibold">{{ $roleLabel }}</span>
                </span>
            </div>
            <p class="auth-boarding-person-email -mt-2 text-[12px]">{{ $roleSummary }}</p>

            @if ($alreadyMember)
                <x-auth.alert type="warning">{{ __('You are already a member of this team. Dismiss the invitation to continue.') }}</x-auth.alert>
            @elseif ($isNewAccount)
                <ul class="auth-boarding-plan">
                    <li>
                        <span class="auth-boarding-plan-num">1</span>
                        <span><b>{{ __('Accept the invitation') }}</b>{{ __('You join the team right away.') }}</span>
                    </li>
                    <li>
                        <span class="auth-boarding-plan-num">2</span>
                        <span>
                            <b>{{ $asksBirthDate ? __('Create your password and add your date of birth') : __('Create your password') }}</b>
                            {{ $asksBirthDate
                                ? __('Only people :age or older can use :product.', ['age' => \App\Models\User::MINIMUM_AGE, 'product' => product_name()])
                                : __('You will use it to sign in from now on.') }}
                        </span>
                    </li>
                </ul>
            @endif

            <form method="POST" action="{{ $formAction }}">
                @csrf
                @isset($token)
                    <input type="hidden" name="token" value="{{ $token }}">
                @endisset
                <x-forms.button class="w-full justify-center" type="submit" isHighlighted>
                    {{ $alreadyMember ? __('Dismiss invitation') : __('Accept invitation') }}
                </x-forms.button>
            </form>
        </div>

        @unless ($alreadyMember)
            <x-slot:footer>
                <p class="text-[12px]">
                    {{ trans_choice('{0} This invitation expires today.|{1} This invitation expires in 1 day.|[2,*] This invitation expires in :count days.', $daysLeft, ['count' => $daysLeft]) }}
                    {{ __('If you were not expecting it, you can ignore it.') }}
                </p>
            </x-slot:footer>
        @endunless
    </x-auth.shell>
</x-layout-simple>
