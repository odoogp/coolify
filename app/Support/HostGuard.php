<?php

namespace App\Support;

use App\Models\Server;
use App\Models\ServiceApplication;
use App\Models\ServiceDatabase;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Some services live on a server that belongs to another team (the plans hosted by GetCloud). Their
 * people manage the service, but a compose file or a host path would reach the server itself and
 * everybody else on it, so only the people of the server's team may write those.
 */
class HostGuard
{
    public static function mayTouchHost(?Model $resource): bool
    {
        $user = auth()->user();
        if ($user === null || $user->isInstanceOwner()) {
            return true;
        }

        $server = self::serverOf($resource);

        return $server === null || $user->isAdminOfTeam((int) $server->team_id);
    }

    public static function ensureMayTouchHost(?Model $resource): void
    {
        if (! self::mayTouchHost($resource)) {
            throw new RuntimeException(self::message());
        }
    }

    /**
     * A volume name is shared by the whole server: without this, a service could mount the data of another one.
     */
    public static function ensureOwnVolumeName(?Model $resource, string $name): void
    {
        if (self::mayTouchHost($resource)) {
            return;
        }

        $uuids = array_filter([
            data_get($resource, 'uuid'),
            data_get($resource, 'service.uuid'),
        ]);
        foreach ($uuids as $uuid) {
            if (str_starts_with($name, $uuid.'-') || str_starts_with($name, $uuid.'_')) {
                return;
            }
        }

        throw new RuntimeException(self::message());
    }

    public static function message(): string
    {
        return __('This service lives on a GetCloud server. Only GetCloud can change its compose file or mount folders of the server.');
    }

    private static function serverOf(?Model $resource): ?Server
    {
        if ($resource instanceof ServiceApplication || $resource instanceof ServiceDatabase) {
            $resource = $resource->service;
        }

        $server = data_get($resource, 'destination.server') ?? data_get($resource, 'server');

        return $server instanceof Server ? $server : null;
    }
}
