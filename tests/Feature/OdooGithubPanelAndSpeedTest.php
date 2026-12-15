<?php

use App\Enums\ProcessStatus;
use App\Models\GpshNoticeSetting;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\StandaloneDocker;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

function speedServices(int $count): array
{
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->firstOrCreate(['id' => 0]));
    $team = Team::factory()->create();
    $server = Server::factory()->create(['team_id' => $team->id]);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::firstOrCreate(
        ['server_id' => $server->id, 'network' => 'coolify'],
        ['uuid' => (string) Str::uuid(), 'name' => 'speed-docker'],
    ));
    $environment = Project::factory()->create(['team_id' => $team->id])->environments()->first();

    return collect(range(1, $count))->map(fn () => Service::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'environment_id' => $environment->id,
    ]))->all();
}

it('shows the linked GitHub panel as a card with branch, commit, project branches and collaborators', function () {
    $view = file_get_contents(resource_path('views/livewire/project/service/configuration.blade.php'));

    expect($view)
        ->toContain('data-github-linked')
        ->toContain("{{ __('Branch in use') }}")
        ->toContain("{{ __('Last applied commit') }}")
        ->toContain('data-github-project-branches')
        ->toContain('data-github-collaborators')
        ->toContain('wire:submit="inviteGithubUser"')
        ->toContain("'hidden' => \$odooGithubLinked && ! \$odooAccountChanged");
});

it('remembers whether a service is starting instead of asking activity_log on every read', function () {
    [$service] = speedServices(1);
    $queries = 0;
    DB::listen(function ($query) use (&$queries) {
        if (str_contains($query->sql, 'activity_log')) {
            $queries++;
        }
    });

    $service->isStarting();
    $service->isStarting();
    $service->isStarting();

    expect($queries)->toBe(1);
});

it('checks a whole page of services with one query and still finds the busy one', function () {
    $services = speedServices(4);
    Activity::query()->create([
        'log_name' => 'default',
        'description' => 'start',
        'properties' => ['type_uuid' => $services[2]->uuid, 'status' => ProcessStatus::IN_PROGRESS->value],
    ]);

    Service::primeStartingState($services);
    $queries = 0;
    DB::listen(function ($query) use (&$queries) {
        if (str_contains($query->sql, 'activity_log')) {
            $queries++;
        }
    });

    expect($services[0]->isStarting())->toBeFalse()
        ->and($services[1]->isStarting())->toBeFalse()
        ->and($services[3]->isStarting())->toBeFalse()
        ->and($services[2]->isStarting())->toBeTrue()
        ->and($queries)->toBe(1);
});

it('reads the notice settings once per request and refreshes after a save', function () {
    $queries = 0;
    GpshNoticeSetting::current();
    DB::listen(function ($query) use (&$queries) {
        if (str_contains($query->sql, 'gpsh_notice_settings')) {
            $queries++;
        }
    });

    GpshNoticeSetting::current();
    GpshNoticeSetting::current();
    expect($queries)->toBe(0);

    GpshNoticeSetting::current()->update(['keep_days' => 3]);
    expect(GpshNoticeSetting::current()->keep_days)->toBe(3);
});

it('prefetches links on hover', function () {
    expect(wireNavigate())->toBe('wire:navigate.hover');
});
