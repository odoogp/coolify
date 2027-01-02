<?php

use Illuminate\Support\Facades\File;

it('ships every resources folder the app reads in the production image', function () {
    $dockerfile = File::get(base_path('docker/production/Dockerfile'));
    $folders = collect(File::allFiles(app_path()))
        ->flatMap(function ($file): array {
            preg_match_all('/resource_path\(\s*[\'"]([\w-]+)/', $file->getContents(), $found);

            return $found[1];
        })
        ->unique();

    expect($folders)->toContain('documents');

    foreach ($folders as $folder) {
        expect($dockerfile)->toContain("COPY --chown=www-data:www-data resources/{$folder} ./resources/{$folder}");
    }
});
