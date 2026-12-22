<?php

test('resource table subtitle shows description only and never falls back to uuid', function () {
    $view = file_get_contents(resource_path('views/livewire/project/resource/index.blade.php'));

    expect($view)
        ->toContain('x-show="item.description"')
        ->toContain('x-text="item.description"')
        ->not->toContain('item.description || item.fqdn || item.uuid')
        ->not->toContain('item.fqdn || item.uuid');
});

test('environment header and empty state speak to clients in their language', function () {
    $view = file_get_contents(resource_path('views/livewire/project/resource/index.blade.php'));
    $spanish = json_decode(file_get_contents(lang_path('es.json')), true);

    expect($view)
        ->toContain("{{ __('in :project', ['project' => \$project->name]) }}")
        ->toContain("@js(__('apps'))")
        ->not->toContain("'resource' : 'resources'")
        ->not->toContain('recommended hook')
        ->and($spanish['Pick an app from the catalog and launch it in one click.'])->toBe('Elige una app del catálogo y lánzala en un clic.')
        ->and($spanish['in :project'])->toBe('en :project');
});
