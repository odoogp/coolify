<?php

namespace App\Http\Middleware;

use App\Support\EnvironmentAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Quien solo puede ver ciertos ambientes no abre las secciones de todo el equipo (servidores, llaves,
 * miembros, almacenamiento…): ahí aparecen datos de los ambientes que no le tocan.
 */
class HideTeamSectionsFromRestrictedMembers
{
    public function handle(Request $request, Closure $next): Response
    {
        if (EnvironmentAccess::hidesRoute($request->route()?->getName()) && EnvironmentAccess::currentUserIsRestricted()) {
            abort(403);
        }

        return $next($request);
    }
}
