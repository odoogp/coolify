<?php

namespace App\Livewire\Workspace;

use App\Support\WorkspaceNavigation;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class Platform extends Component
{
    public function render(): View
    {
        $items = WorkspaceNavigation::platformItems();
        abort_if($items->isEmpty(), 403);

        return view('livewire.workspace.platform', ['items' => $items]);
    }
}
