<?php

namespace App\Support;

use App\Models\Server;

/**
 * Runs shell commands on a server and returns their output. Resolved from the container
 * so tests can answer without SSH.
 */
class RemoteCommandRunner
{
    /**
     * @param  list<string>  $commands
     */
    public function run(array $commands, Server $server): string
    {
        return (string) instant_remote_process($commands, $server);
    }
}
