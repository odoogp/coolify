<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Server;
use App\Models\Service;

/**
 * What duplicating an environment adds to its server: the volumes of its services.
 * Images are shared between copies, and the monitor of a copy starts with no history.
 */
class CloneSpaceEstimate
{
    private const COMMAND_TIMEOUT = 60;

    /** Below this share of the disk the copy is risky: it also writes a temporary database dump. */
    private const TIGHT_FREE_SHARE = 0.1;

    public function __construct(private ServerCapacity $serverCapacity) {}

    /**
     * @return array{size: int, free_after: int, total: int, is_tight: bool}|null
     */
    public function for(Environment $environment): ?array
    {
        $services = $environment->services()->get()
            ->filter(fn (Service $service): bool => preg_match('/\A[A-Za-z0-9]+\z/', (string) $service->uuid) === 1);
        $server = $services->first()?->server;
        if (! $server instanceof Server || ! $server->isFunctional()) {
            return null;
        }

        $storage = $this->serverCapacity->read($server)['storage'] ?? null;
        $kilobytes = trim((string) instant_remote_process(
            [$this->command($services->pluck('uuid')->all())],
            $server,
            false,
            timeout: self::COMMAND_TIMEOUT,
        ));
        if ($storage === null || ! ctype_digit($kilobytes)) {
            return null;
        }

        $size = (int) $kilobytes * 1024;
        $freeAfter = $storage['free'] - $size;

        return [
            'size' => $size,
            'free_after' => max($freeAfter, 0),
            'total' => $storage['total'],
            'is_tight' => $freeAfter < $storage['total'] * self::TIGHT_FREE_SHARE,
        ];
    }

    /**
     * Prints the total size, in kilobytes, of the volumes mounted by these compose projects.
     *
     * @param  list<string>  $uuids
     */
    public function command(array $uuids): string
    {
        $script = 'for project in '.implode(' ', $uuids).'; do docker ps -aq --filter "label=com.docker.compose.project=$project"; done'
            .' | xargs -r docker inspect --format \'{{range .Mounts}}{{if eq .Type "volume"}}{{println .Source}}{{end}}{{end}}\''
            .' | grep / | grep -v monitor-data | sort -u | xargs -r du -skc | tail -n 1 | cut -f 1';

        return 'bash -c '.escapeshellarg($script);
    }
}
