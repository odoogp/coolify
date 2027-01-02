@props(['active'])

{{-- Billing is its own section, only for the platform owner. "active" comes from the page: on a
     Livewire update the request is no longer the page, so the route cannot say where we are. --}}
@php
    $tab = fn (string $tab): string => route('billing.index', ['tab' => $tab]);
    $billingMenuSections = [
        __('Billing') => [
            'clients' => [__('Clients'), 'teams', $tab('clients')],
            'purchases' => [__('Purchases'), 'servers', $tab('purchases')],
            'invoices' => [__('Invoices'), 'calendar', $tab('invoices')],
            'payments' => [__('Payments'), 'database', $tab('payments')],
        ],
        __('Settings') => [
            'journals' => [__('Journals'), 'layers', $tab('journals')],
            'sequences' => [__('Sequences'), 'tags', $tab('sequences')],
            'template' => [__('Receipt template'), 'code', route('billing.receipt-template')],
        ],
    ];
@endphp

<section class="application-settings-workspace w-full max-w-none">
    <div class="grid min-w-0 gap-8 xl:grid-cols-[210px_minmax(0,1fr)] xl:gap-8">
        <aside class="application-settings-navigation min-w-0 xl:self-start">
            <nav aria-label="{{ __('Billing') }}"
                class="grid grid-cols-2 gap-0.5 border-y border-neutral-200 py-3 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-1 xl:border-y-0 xl:py-0 dark:border-white/[0.06]">
                @foreach ($billingMenuSections as $section => $menuItems)
                    <div @class([
                        'nav-section col-span-full hidden xl:block',
                        'mt-5 border-t border-neutral-200 pt-4 dark:border-white/[0.06]' => ! $loop->first,
                    ])>{{ $section }}</div>
                    @foreach ($menuItems as $key => [$label, $icon, $href])
                        <a wire:key="billing-nav-{{ $key }}" href="{{ $href }}" {{ wireNavigate() }}
                            @class(['menu-item', 'menu-item-active' => $active === $key])
                            @if ($active === $key) aria-current="page" @endif>
                            <x-reicon :name="$icon" class="menu-item-icon" />
                            <span class="menu-item-label">{{ $label }}</span>
                        </a>
                    @endforeach
                @endforeach
            </nav>
        </aside>

        <div class="min-w-0">
            {{ $slot }}
        </div>
    </div>
</section>
