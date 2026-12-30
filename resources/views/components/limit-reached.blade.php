@php
    $planServerLimit = $name === 'servers' ? currentTeam()?->getodooPlan?->max_servers : null;
@endphp
@if ($planServerLimit !== null)
    <x-empty title="{{ __('Your plan allows :limit connected servers and you already use them all.', ['limit' => $planServerLimit]) }}"
        description="{{ __('To connect another one, ask your advisor for a plan with more servers or remove one you no longer use.') }}"
        icon-name="servers" />
@else
<div class="flex flex-col items-center justify-center h-32">
    <span class="text-xl font-bold dark:text-white">You have reached the limit of {{ $name }} you can create.</span>
    <span>{{ __('Please') }} <a class="dark:text-white underline" {{ wireNavigate() }} href="{{ route('subscription.show') }}">upgrade your
            subscription</a> to create more
        {{ $name }}.</span>
</div>
@endif
