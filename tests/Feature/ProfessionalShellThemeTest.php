<?php

test('the signed-in shell uses the GetCloud palette', function () {
    $styles = file_get_contents(resource_path('css/app.css'));

    expect($styles)
        ->toContain('--color-accent: #38BDF8;')
        ->toContain('--color-panel: #0B1220;')
        ->toContain('background-color: #F8FAFC;')
        ->toContain('linear-gradient(90deg, #2563EB, #3b82f6)')
        ->toContain('--color-coollabs: #2563EB;')
        ->toContain('backdrop-filter: blur(40px) saturate(1.6);')
        ->toMatch('/\.empty-state::before \{[^}]*backdrop-filter: blur\(40px\) saturate\(1\.6\);/s')
        ->not->toMatch('/\.empty-state \{[^}]*backdrop-filter:/s')
        ->toContain('color: #1d1d1f;')
        ->toContain('color: #f5f5f7;')
        ->toContain('.empty-state')
        ->toContain('.notice-panel')
        ->toContain('left: 0.75rem;')
        ->toContain('width: 20rem;')
        ->toContain('--shell-radius: 0.75rem;')
        ->toContain('border-radius: 0 0 var(--shell-radius) var(--shell-radius);')
        ->toContain('color: var(--theme-accent-foreground, #ffffff);')
        ->toContain('border-radius: 28px;')
        ->not->toContain('linear-gradient(165deg, #ffb199 0%, #e25b45 55%, #9a3412 100%)')
        ->not->toContain('--color-accent: #fcd452;');
});

test('crystal is its own appearance and keeps readable type on colored glass', function () {
    $menu = file_get_contents(resource_path('views/components/top-user-menu.blade.php'));
    $appearance = file_get_contents(resource_path('views/livewire/profile/appearance.blade.php'));
    $layout = file_get_contents(resource_path('views/layouts/base.blade.php'));
    $styles = file_get_contents(resource_path('css/app.css'));

    expect($menu)
        ->toContain("['value' => 'light', 'label' => __('Letify Light')]")
        ->toContain("['value' => 'dark', 'label' => __('Midnight Dark')]")
        ->toContain("['value' => 'crystal', 'label' => __('Crystal Dark')]")
        ->toContain("['value' => 'crystal-light', 'label' => __('Crystal Light')]")
        ->and($appearance)
        ->toContain("['value' => 'crystal', 'label' => __('Crystal Dark')")
        ->and($layout)
        ->toContain("theme === 'crystal'")
        ->toContain("theme === 'crystal-light'")
        ->and($styles)
        ->toContain('html[data-theme="crystal"]')
        ->toContain('radial-gradient(90% 75% at var(--spot-x) var(--spot-y), #ff9a7a 0%, rgb(226 85 60 / 0.28) 42%, transparent 68%)')
        ->toContain('color: #ffffff;')
        ->toContain('--spot-x: 28%;')
        ->toContain('html[data-theme="crystal-light"]')
        ->toContain('color: #1d1d1f;')
        ->and(file_get_contents(resource_path('js/app.js')))
        ->toContain('placeTileSpot')
        ->toContain('is-pressed');
});

test('letify light is a named light theme and does not restyle dark appearances', function () {
    $styles = file_get_contents(resource_path('css/letify-light.css'));
    $layout = file_get_contents(resource_path('views/layouts/base.blade.php'));

    $menu = file_get_contents(resource_path('views/components/top-user-menu.blade.php'));

    $accent = file_get_contents(resource_path('css/theme-accent.css'));

    expect($styles)
        ->toContain('html[data-theme="light"]')
        ->toContain('--letify-primary: #2563EB;')
        ->toContain('linear-gradient(135deg, var(--letify-primary)')
        ->toContain('--shell-radius: 0.75rem;')
        ->toContain('border-radius: var(--shell-radius);')
        ->toContain('border-radius: 28px;')
        ->toContain('min-height: 2rem;')
        ->toContain('height: 2rem;')
        ->toContain('.application-heading-actions .button:not(:disabled)')
        ->toContain('.compact-actions .button:not(:disabled)')
        ->toContain('min-height: 2rem;')
        ->toContain('[class*="text-error"]')
        ->toContain('background: transparent;')
        ->toContain('html[data-theme="light"] .listbox-panel')
        ->toContain('border-radius: 12px;')
        ->and($accent)
        ->toContain('html[data-theme="light"][data-accent="on"]')
        ->toContain('var(--theme-base-color, #1b2c6f)')
        ->toContain('html[data-accent="on"][data-theme="dark"]')
        ->toContain('html[data-accent="on"][data-theme="crystal"]')
        ->toContain('@property --card-border-angle')
        ->toContain('var(--theme-base-color, var(--color-accent, #7b3ff2))')
        ->toContain('conic-gradient(')
        ->toContain('from var(--card-border-angle)')
        ->toContain('inset: calc((var(--card-border-width, 0px) + 2px) * -1);')
        ->toContain('animation: card-border-spin 4.5s linear infinite')
        ->not->toContain('outline: 2px solid color-mix(in srgb, var(--card-border-accent) 55%, transparent);')
        ->not->toContain('main .grid > :is(a, article).rounded-xl.shadow-sm:not(.coolbox-loading):hover::after')
        ->toContain('.box')
        ->toContain('.coolbox')
        ->toContain('.empty-state')
        ->and($menu)
        ->toContain('previewAccent')
        ->toContain('resetAccent')
        ->not->toContain('previewLetifyColor')
        ->not->toContain('html[data-theme="crystal"]')
        ->not->toContain('html.dark')
        ->and($layout)
        ->toContain('resources/css/letify-light.css')
        ->toContain('resources/css/theme-accent.css')
        ->toContain('window.resetThemeAccent');
});

test('the light theme glass never blurs cards or relies on a scrolling layer', function () {
    $styles = file_get_contents(resource_path('css/letify-light.css'));
    $glass = substr($styles, strpos($styles, 'Letify glass'));

    expect($glass)
        ->toMatch('/\.listbox-panel,\s*html\[data-theme="light"\] \.top-user-menu-panel \{[^}]*background: var\(--letify-glass-panel\);[^}]*backdrop-filter: blur\(24px\) saturate\(1\.6\);/s')
        ->not->toContain('-webkit-backdrop-filter: blur(24px)')
        ->not->toMatch('/\.application-settings-section,\s*html\[data-theme="light"\] \.box,[^{]*\{[^}]*backdrop-filter/s')
        ->not->toMatch('/\.modal-box \{[^}]*backdrop-filter/s')
        ->not->toContain('::before');
});

test('the active service tab keeps its white label on hover', function () {
    $view = file_get_contents(resource_path('views/components/service/configuration-sidebar.blade.php'));

    expect($view)->toContain("'bg-neutral-900 text-white hover:text-white! dark:bg-white dark:text-neutral-900 dark:hover:text-neutral-900!' => \$tab['active'],");
});
