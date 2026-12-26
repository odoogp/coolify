<?php

namespace App\Livewire\Workspace;

use App\Support\WorkspaceNavigation;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class Settings extends Component
{
    public function render(): View
    {
        return view('livewire.workspace.settings', [
            'groups' => WorkspaceNavigation::settingsGroups(),
        ]);
    }
}
