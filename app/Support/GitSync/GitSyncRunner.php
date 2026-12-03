<?php

namespace App\Support\GitSync;

use App\Models\Server;

/**
 * Runs git-sync shell commands on a server. Bound in the container so tests can record commands.
 */
class GitSyncRunner
{
    /**
     * @param  list<string>  $commands
     */
    public function run(array $commands, Server $server): string
    {
        return (string) instant_remote_process($commands, $server);
    }
}
