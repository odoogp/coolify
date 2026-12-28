<?php

namespace App\Models\Scopes;

use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\Environment;
use App\Models\Project;
use App\Models\ScheduledTask;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\ServiceDatabase;
use App\Models\User;
use App\Support\EnvironmentAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Oculta lo que está fuera de los ambientes permitidos a la persona conectada. Los trabajos en cola y
 * los webhooks no tienen persona conectada, así que ven todo.
 */
class VisibleEnvironmentScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::user();
        $restrictions = $user instanceof User ? EnvironmentAccess::restrictions($user) : [];
        if ($restrictions === []) {
            return;
        }

        $environments = EnvironmentAccess::visibleEnvironments($restrictions);

        match (true) {
            $model instanceof Environment => $builder->whereIn($model->qualifyColumn('id'), $environments),
            $model instanceof Project => $builder->where(fn (Builder $query) => $query
                ->whereNotIn($model->qualifyColumn('team_id'), array_keys($restrictions))
                ->orWhereIn($model->qualifyColumn('id'), $environments->select('environments.project_id'))),
            $model instanceof ServiceApplication, $model instanceof ServiceDatabase => $builder
                ->whereIn($model->qualifyColumn('service_id'), $this->idsIn(Service::class, $environments)),
            $model instanceof ScheduledTask => $builder->where(fn (Builder $query) => $query
                ->whereIn($model->qualifyColumn('service_id'), $this->idsIn(Service::class, $environments))
                ->orWhereIn($model->qualifyColumn('application_id'), $this->idsIn(Application::class, $environments))),
            // application_id es texto en esa tabla y PostgreSQL no lo compara con un entero.
            $model instanceof ApplicationDeploymentQueue => $builder->whereIn(
                $model->qualifyColumn('application_id'),
                $this->idsIn(Application::class, $environments, 'CAST(id AS VARCHAR(20))'),
            ),
            default => $builder->whereIn($model->qualifyColumn('environment_id'), $environments),
        };
    }

    /**
     * @param  class-string<Application|Service>  $class
     */
    private function idsIn(string $class, Builder $environments, string $column = 'id'): Builder
    {
        return $class::query()->withoutGlobalScopes()->whereIn('environment_id', $environments)->selectRaw($column);
    }
}
