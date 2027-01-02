<?php

use Illuminate\Support\Facades\Blade;

test('the header and the mobile menu show the version badge', function () {
    $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));

    expect($layout)
        ->toContain('class="shrink-0 !text-[10.5px]')
        ->toContain('data-mobile-sidebar-brand')
        ->toContain('<x-version class="!text-[10.5px]');
});

test('the badge shows the GetCloud version, not the Coolify base or its releases', function () {
    config(['getcloud.version' => '1.2.3', 'constants.coolify.version' => '4.3.1']);

    expect(Blade::render('<x-version />'))
        ->toContain('v1.2.3')
        ->not->toContain('4.3.1')
        ->not->toContain('href=');
});
