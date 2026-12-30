<?php

namespace App\Livewire\Server;

use App\Models\Server;
use App\Services\ServerCapacity;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

class Capacity extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public Server $server;

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $capacity = null;

    #[Locked]
    public bool $failed = false;

    public function mount(ServerCapacity $serverCapacity): void
    {
        $this->authorize('view', $this->server);
        $this->capacity = $serverCapacity->cached($this->server);
    }

    public function loadCapacity(ServerCapacity $serverCapacity): void
    {
        $this->authorize('view', $this->server);

        try {
            $capacity = $this->server->isFunctional() ? $serverCapacity->read($this->server) : null;
        } catch (Throwable $e) {
            report($e);
            $capacity = null;
        }

        // A stale figure would look current, so a failed reading replaces it.
        $this->capacity = $capacity;
        $this->failed = $capacity === null;
    }

    public function render(): View
    {
        return view('livewire.server.capacity');
    }
}
