<?php

namespace App\Livewire\Project\Shared;

use App\Helpers\SshMultiplexingHelper;
use App\Models\Server;
use App\Models\Service;
use App\Support\OdooGit;
use App\Support\TerminalAccess;
use App\Support\ValidationPatterns;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\On;
use Livewire\Component;

class Terminal extends Component
{
    use AuthorizesRequests;

    public bool $hasShell = true;

    public bool $isTerminalConnected = false;

    public bool $autoStart = false;

    public string $variant = 'default';

    private function checkShellAvailability(Server $server, string $container): bool
    {
        $escapedContainer = escapeshellarg($container);
        try {
            instant_remote_process([
                "docker exec {$escapedContainer} bash -c 'exit 0' 2>/dev/null || ".
                "docker exec {$escapedContainer} sh -c 'exit 0' 2>/dev/null",
            ], $server);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    #[On('send-terminal-command')]
    public function sendTerminalCommand($isContainer, $identifier, $serverUuid)
    {
        $this->authorize('canAccessTerminal');

        $server = Server::query()->whereUuid($serverUuid)->firstOrFail();
        $this->authorize('view', $server);
        $odooService = $isContainer ? OdooGit::serviceForTerminalContainer((string) $identifier) : null;
        $odooServerId = $odooService?->server_id;
        if ($odooServerId === null) {
            $odooService?->loadMissing('destination');
            $odooServerId = $odooService?->destination?->server_id;
        }
        $odooShellAllowed = $odooService instanceof Service
            && $odooServerId !== null
            && (int) $odooServerId === (int) $server->id
            && auth()->user()?->canOpenTerminal($odooService);
        $user = auth()->user();
        $containerAllowed = $isContainer
            && $user !== null
            && TerminalAccess::canOpenContainer($user, (string) $identifier);
        if (! $odooShellAllowed && ! $containerAllowed && ! $user?->canOpenTerminal($server)) {
            abort(403);
        }

        if (! $server->isTerminalEnabled() || $server->isForceDisabled()) {
            abort(403, 'Terminal access is disabled on this server.');
        }

        if ($isContainer) {
            // Validate container identifier format (alphanumeric, dashes, and underscores only)
            if (! ValidationPatterns::isValidContainerName($identifier)) {
                throw new \InvalidArgumentException('Invalid container identifier format');
            }

            // Verify container exists and belongs to the user's team
            $status = getContainerStatus($server, $identifier);
            if ($status !== 'running') {
                $this->dispatch('terminal-start-failed', message: __('The container is not running.'));

                return;
            }

            // Check shell availability
            $this->hasShell = $this->checkShellAvailability($server, $identifier);
            if (! $this->hasShell) {
                $this->dispatch('terminal-start-failed', message: __('This container has no shell.'));

                return;
            }

            // Escape the identifier for shell usage
            $escapedIdentifier = escapeshellarg($identifier);
            $odooShell = OdooGit::terminalShell($identifier);
            if ($odooShell !== null) {
                $payload = base64_encode($odooShell);
                $inner = 'printf %s '.escapeshellarg($payload).' | base64 -d > /tmp/gpsh-shell.sh && exec /bin/bash --noprofile --rcfile /tmp/gpsh-shell.sh -i';
                $dockerCommand = "docker exec -it -u odoo {$escapedIdentifier} bash -c ".escapeshellarg($inner);
            } else {
                $shellCommand = 'PATH=$PATH:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin && '.
                                'if [ -f ~/.profile ]; then . ~/.profile; fi && '.
                                'if [ -n "$SHELL" ] && [ -x "$SHELL" ]; then exec $SHELL; else sh; fi';

                $dockerCommand = "docker exec -it {$escapedIdentifier} sh -c '{$shellCommand}'";
            }
            if ($server->isNonRoot()) {
                $dockerCommand = "sudo {$dockerCommand}";
            }

            $command = SshMultiplexingHelper::generateSshCommand(
                $server,
                $dockerCommand,
                commandTimeout: (int) config('constants.terminal.command_timeout')
            );
        } else {
            $shellCommand = 'PATH=$PATH:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin && '.
                            'if [ -f ~/.profile ]; then . ~/.profile; fi && '.
                            'if [ -n "$SHELL" ] && [ -x "$SHELL" ]; then exec $SHELL; else sh; fi';
            $command = SshMultiplexingHelper::generateSshCommand(
                $server,
                $shellCommand,
                commandTimeout: (int) config('constants.terminal.command_timeout')
            );
        }
        // ssh command is sent back to frontend then to websocket
        // this is done because the websocket connection is not available here
        // a better solution would be to remove websocket on NodeJS and work with something like
        // 1. Laravel Pusher/Echo connection (not possible without a sdk)
        // 2. Ratchet / Revolt / ReactPHP / Event Loop (possible but hard to implement and huge dependencies)
        // 3. Just found out about this https://github.com/sirn-se/websocket-php, perhaps it can be used
        // 4. Follow-up discussions here:
        //     - https://github.com/coollabsio/coolify/issues/2298
        //     - https://github.com/coollabsio/coolify/discussions/3362
        // The realtime container only runs commands that carry this signature.
        $this->dispatch('send-back-command', $command, TerminalAccess::sign($command, $user));
    }

    #[On('terminalConnected')]
    public function markTerminalConnected(): void
    {
        $this->isTerminalConnected = true;
    }

    #[On('terminalDisconnected')]
    public function markTerminalDisconnected(): void
    {
        $this->isTerminalConnected = false;
    }

    public function keepTerminalPageAlive(): void
    {
        $this->isTerminalConnected = true;
    }

    public function render()
    {
        return view('livewire.project.shared.terminal');
    }
}
