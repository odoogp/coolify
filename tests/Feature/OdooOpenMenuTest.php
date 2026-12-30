<?php

it('places the open odoo menu inside the viewport on desktop and mobile', function () {
    $views = [
        resource_path('views/livewire/project/odoo-connect.blade.php'),
        resource_path('views/livewire/project/odoo-open.blade.php'),
    ];

    foreach ($views as $view) {
        $contents = file_get_contents($view);

        expect($contents)
            ->toContain('getBoundingClientRect')
            ->toContain('position: fixed')
            ->toContain('window.innerWidth')
            ->toContain('listbox-panel fixed! right-auto! bottom-auto! z-[90]!')
            ->not->toContain('listbox-panel top-full! right-0! left-auto!');
    }
});

it('teleports the connect-as users dialog to body so the top-bar blur does not clip it', function () {
    $dialog = file_get_contents(resource_path('views/livewire/project/partials/odoo-users-dialog.blade.php'));

    expect($dialog)
        ->toContain('x-teleport="body"')
        ->toContain('z-[1200]')
        ->toContain("__('Internal Users')");
    foreach (['odoo-connect', 'show'] as $view) {
        expect(file_get_contents(resource_path("views/livewire/project/{$view}.blade.php")))
            ->toContain('livewire.project.partials.odoo-users-dialog');
    }
});

it('keeps the connect-as dialog inside the screen and searchable with many users', function () {
    $users = array_map(fn (int $number): array => ['name' => 'Persona '.$number, 'login' => "persona{$number}@example.test"], range(1, 40));
    $render = fn (array $users): string => view('livewire.project.partials.odoo-users-dialog', [
        'users' => $users,
        'enterUrl' => 'https://panel.example.test/enter',
        'closeProperty' => 'open',
    ])->render();

    expect($render($users))
        ->toContain('max-h-[calc(100dvh-2rem)]')
        ->toContain('overflow-y-auto')
        ->toContain('x-model="search"')
        ->toContain('?login=persona40%40example.test')
        ->and($render(array_slice($users, 0, 3)))->not->toContain('x-model="search"');
});
