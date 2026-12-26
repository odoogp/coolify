<?php

namespace App\Support;

use App\Models\Environment;
use App\Models\Project;
use App\Models\Server;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Decides which containers a person may open and signs the command the browser carries
 * to the realtime container, so nobody can send a command GetCloud did not write.
 */
class TerminalGuard
{
    /** The browser replays the last command when the connection drops, so it stays valid for a session. */
    public const SIGNATURE_TTL_SECONDS = 8 * 60 * 60;

    /** Sent by a realtime container that checks signatures. */
    public const GUARD_HEADER = 'X-Terminal-Guard';

    public static function sign(string $command, User $user): string
    {
        $secret = (string) config('broadcasting.connections.pusher.secret');
        if ($secret === '') {
            throw new RuntimeException('The terminal needs the realtime secret (PUSHER_APP_SECRET).');
        }

        $expires = now()->addSeconds(self::SIGNATURE_TTL_SECONDS)->getTimestamp();

        return $expires.'.'.hash_hmac('sha256', "terminal|{$expires}|{$user->id}|{$command}", $secret);
    }

    /**
     * A container carries the uuid of its resource in the name. Every resource named there must be
     * one the person can open; a container GetCloud cannot place is refused.
     */
    public static function canOpenContainer(User $user, string $container): bool
    {
        $teamIds = $user->teams->pluck('id')->map(fn ($id): int => (int) $id);
        $resources = collect(preg_split('/[-_]/', ltrim($container, '/')) ?: [])
            ->filter(fn (string $token): bool => strlen($token) >= 20)
            ->unique()
            ->map(fn (string $token): mixed => queryResourcesByUuid($token))
            ->filter(fn (mixed $resource): bool => $resource instanceof Model);

        return $resources->isNotEmpty() && $resources->every(
            fn (Model $resource): bool => $teamIds->contains((int) self::teamId($resource)) && $user->canOpenTerminal($resource)
        );
    }

    public static function teamId(mixed $resource): ?int
    {
        $teamId = match (true) {
            $resource instanceof Server, $resource instanceof Project => $resource->team_id,
            $resource instanceof Environment => $resource->project?->team_id,
            default => data_get($resource, 'environment.project.team_id')
                ?? data_get($resource, 'service.environment.project.team_id'),
        };

        return $teamId === null ? null : (int) $teamId;
    }
}
