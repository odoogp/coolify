<?php

namespace App\Support;

use App\Models\Environment;
use App\Models\Scopes\VisibleEnvironmentScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use WeakMap;

/**
 * Qué ambientes ve una persona dentro de un equipo. El propietario de la plataforma puede limitar a un
 * miembro a ciertos ambientes (team_user.environment_ids); VisibleEnvironmentScope aplica ese límite en
 * los modelos, así que lo demás no existe para esa persona en ninguna pantalla ni enlace.
 */
class EnvironmentAccess
{
    /** Secciones del equipo o de sus servidores: nombran o contienen cosas de otros ambientes. */
    private const HIDDEN_ROUTES = [
        'admin.*', 'destination.*', 'getodoo.wompi.return', 'getodoo.n1co.return', 'getodoo.plan.order.return',
        'gpsh.owner-jupyter', 'notifications.*', 'platform.*', 'security.*', 'server.*', 'settings.*', 'billing.*',
        'shared-variables.*', 'source.*', 'storage.*', 'subscription.*', 'tags.*', 'team.admin-view',
        'team.danger-zone', 'team.index', 'team.member.*', 'terminal', 'workspace.*',
    ];

    /** @var WeakMap<User, array<int, list<int>>>|null */
    private static ?WeakMap $resolved = null;

    /**
     * Límites de la persona, por equipo. Un equipo que no aparece se ve completo.
     *
     * Se consulta una vez por petición y no pasa por $user->teams: el filtro corre en casi cada
     * consulta y dejaría cargada esa relación antes de tiempo.
     *
     * @return array<int, list<int>>
     */
    public static function restrictions(User $user): array
    {
        self::$resolved ??= new WeakMap;
        if (isset(self::$resolved[$user])) {
            return self::$resolved[$user];
        }

        $memberships = DB::table('team_user')->where('user_id', $user->id)->get(['team_id', 'role', 'environment_ids']);
        $ownsPlatform = $memberships->contains(
            fn (object $membership): bool => (int) $membership->team_id === 0 && $membership->role === 'owner'
        );

        $restrictions = [];
        foreach ($ownsPlatform ? [] : $memberships as $membership) {
            $ids = self::decode($membership->environment_ids);
            if ($ids !== null) {
                $restrictions[(int) $membership->team_id] = $ids;
            }
        }

        return self::$resolved[$user] = $restrictions;
    }

    public static function isRestricted(?User $user, ?int $teamId): bool
    {
        return $user !== null && $teamId !== null && array_key_exists($teamId, self::restrictions($user));
    }

    /**
     * La persona conectada está limitada en el equipo que tiene abierto.
     */
    public static function currentUserIsRestricted(): bool
    {
        $user = auth()->user();
        if (! $user instanceof User || self::restrictions($user) === []) {
            return false;
        }

        return self::isRestricted($user, currentTeam()?->id);
    }

    public static function hidesRoute(?string $routeName): bool
    {
        return $routeName !== null && str($routeName)->is(self::HIDDEN_ROUTES);
    }

    /**
     * @return list<int>|null null cuando no hay límite
     */
    public static function decode(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        $decoded = is_string($value) ? json_decode($value, true) : $value;
        if ($decoded === null && $value === 'null') {
            return null;
        }

        // Un valor ilegible cierra el acceso en lugar de abrirlo.
        return is_array($decoded) ? array_values(array_map('intval', $decoded)) : [];
    }

    /**
     * Ids de ambientes visibles bajo esos límites, para usar como subconsulta.
     *
     * @param  array<int, list<int>>  $restrictions
     * @return Builder<Environment>
     */
    public static function visibleEnvironments(array $restrictions): Builder
    {
        return Environment::query()
            ->withoutGlobalScope(VisibleEnvironmentScope::class)
            ->join('projects', 'projects.id', '=', 'environments.project_id')
            ->where(function (Builder $query) use ($restrictions): void {
                $query->whereNotIn('projects.team_id', array_keys($restrictions));
                foreach ($restrictions as $teamId => $environmentIds) {
                    $query->orWhere(fn (Builder $query) => $query
                        ->where('projects.team_id', $teamId)
                        ->whereIn('environments.id', $environmentIds));
                }
            })
            ->select('environments.id');
    }

    /**
     * Ambientes del equipo que se pueden elegir.
     *
     * @return list<array{id: int, label: string}>
     */
    public static function options(int $teamId): array
    {
        return Environment::query()
            ->whereRelation('project', 'team_id', $teamId)
            ->with('project:id,name')
            ->get()
            ->map(fn (Environment $environment): array => [
                'id' => (int) $environment->id,
                'label' => $environment->project?->name.' / '.$environment->name,
            ])
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * Valida la elección: al menos un ambiente y todos de ese equipo.
     *
     * @param  array<mixed>  $environmentIds
     * @return list<int>
     */
    public static function validated(int $teamId, array $environmentIds): array
    {
        $wanted = array_values(array_unique(array_map('intval', $environmentIds)));
        $allowed = array_column(self::options($teamId), 'id');

        if ($wanted === [] || array_diff($wanted, $allowed) !== []) {
            throw ValidationException::withMessages([
                'environmentIds' => __('Choose at least one environment of this team.'),
            ]);
        }

        return $wanted;
    }
}
