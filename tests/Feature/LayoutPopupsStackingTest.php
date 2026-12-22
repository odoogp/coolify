<?php

it('keeps the reminder popups under confirmation dialogs so they never cover dialog buttons', function () {
    $popups = file_get_contents(resource_path('views/livewire/layout-popups.blade.php'));
    $modal = file_get_contents(resource_path('views/components/modal-confirmation.blade.php'));

    preg_match('/fixed inset-x-0 bottom-0 z-\[(\d+)\]/', $popups, $popupLayer);
    preg_match('/fixed inset-0 z-(\d+) flex min-h-full/', $modal, $modalLayer);

    expect($popupLayer)->toHaveKey(1)
        ->and($modalLayer)->toHaveKey(1)
        ->and((int) $popupLayer[1])->toBeLessThan((int) $modalLayer[1]);
});
