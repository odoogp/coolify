<?php

namespace App\Http\Middleware;

use App\Support\EnvironmentAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTokenBelongsToCurrentTeamMember
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();
        $teamId = $token?->team_id;

        if (! $user || ! $token || is_null($teamId)) {
            return response()->json(['message' => 'Invalid token.'], 401);
        }

        $team = $user->teams()
            ->where('teams.id', $teamId)
            ->first();

        if (! $team) {
            return response()->json(['message' => 'Invalid token.'], 401);
        }

        // Same age gate as the web: an account without a birth date cannot use a token either.
        if ($user->needsBirthDate()) {
            return $this->refuse($request, -32004, __('Add your date of birth to continue.'), 409);
        }

        // El API y el MCP responden por todo el equipo: no hay acceso con un límite de ambientes.
        if (EnvironmentAccess::isRestricted($user, (int) $teamId)) {
            return $this->refuse($request, -32003, __('Contact an advisor if you need access to this feature.'), 403);
        }

        $role = $team->pivot?->role;
        // Match ApiAbility::MEMBER_DISALLOWED_ABILITIES — members are read-only.
        $elevated = $token->can('root')
            || $token->can('write')
            || $token->can('write:sensitive')
            || $token->can('deploy')
            || $token->can('read:sensitive');

        if ($elevated && ! in_array($role, ['admin', 'owner'], true)) {
            return $this->refuse($request, -32003, 'Missing required team role.', 403);
        }

        return $next($request);
    }

    private function refuse(Request $request, int $rpcCode, string $message, int $status): Response
    {
        // MCP clients expect JSON-RPC envelopes (often only parsed on HTTP 200).
        // Keep REST API clients on plain JSON with the HTTP status.
        if ($request->is('mcp') || $request->is('mcp/*')) {
            return response()->json([
                'jsonrpc' => '2.0',
                'id' => $request->input('id'),
                'error' => ['code' => $rpcCode, 'message' => $message],
            ]);
        }

        return response()->json(['message' => $message], $status);
    }
}
