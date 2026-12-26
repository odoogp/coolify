<?php

use App\Jobs\SecureRealtimeTerminalJob;
use App\Livewire\GetOdoo\PlanReturn;
use App\Livewire\Project\Service\StackForm;
use App\Livewire\Project\Service\Storage;
use App\Livewire\Project\Shared\Terminal;
use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\GetOdooPlan;
use App\Models\InstanceSettings;
use App\Models\LocalFileVolume;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use App\Support\HostGuard;
use App\Support\RemoteCommandRunner;
use App\Support\TerminalGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::query()->find(0) ?? InstanceSettings::forceCreate(['id' => 0]);

    $this->ownerTeam = Team::find(0) ?? Team::factory()->create(['id' => 0]);
    $this->platformOwner = User::factory()->create();
    $this->platformOwner->teams()->attach($this->ownerTeam, ['role' => 'owner']);
    $this->host = Server::factory()->create(['team_id' => $this->ownerTeam->id]);
    $this->hostDestination = StandaloneDocker::query()->where('server_id', $this->host->id)->firstOrFail();

    $this->clientTeam = Team::factory()->create();
    $this->client = User::factory()->create();
    $this->client->teams()->attach($this->clientTeam, ['role' => 'owner']);

    $this->serviceOn = function (Team $team, Server $server, StandaloneDocker $destination): Service {
        $project = Project::factory()->create(['team_id' => $team->id]);

        return Service::factory()->create([
            'environment_id' => $project->environments()->first()->id,
            'server_id' => $server->id,
            'destination_id' => $destination->id,
            'destination_type' => $destination->getMorphClass(),
            'docker_compose_raw' => "services:\n  web:\n    image: nginx\n",
        ]);
    };
    $this->clientService = ($this->serviceOn)($this->clientTeam, $this->host, $this->hostDestination);
    $this->ownerService = ($this->serviceOn)($this->ownerTeam, $this->host, $this->hostDestination);

    $this->actingAs($this->client);
    session(['currentTeam' => $this->clientTeam]);
});

it('never opens the owner server for a client whose service lives there', function () {
    expect(userCanUseServer($this->host))->toBeTrue()
        ->and($this->client->canOpenTerminal($this->host))->toBeFalse()
        ->and($this->client->canOpenTerminal($this->clientService))->toBeTrue()
        ->and($this->client->canOpenTerminal($this->ownerService))->toBeFalse()
        ->and($this->platformOwner->canOpenTerminal($this->host))->toBeTrue();

    $own = Server::factory()->create(['team_id' => $this->clientTeam->id]);
    expect($this->client->canOpenTerminal($own))->toBeTrue();
});

it('opens only the containers of the person\'s own services', function () {
    expect(TerminalGuard::canOpenContainer($this->client, 'web-'.$this->clientService->uuid))->toBeTrue()
        ->and(TerminalGuard::canOpenContainer($this->client, 'web-'.$this->ownerService->uuid))->toBeFalse()
        ->and(TerminalGuard::canOpenContainer($this->client, $this->clientService->uuid.'-'.$this->ownerService->uuid))->toBeFalse()
        ->and(TerminalGuard::canOpenContainer($this->client, 'coolify-db'))->toBeFalse();
});

it('refuses a terminal on the owner server or in somebody else\'s container', function () {
    Livewire::test(Terminal::class)
        ->call('sendTerminalCommand', false, $this->host->uuid, $this->host->uuid)
        ->assertForbidden();

    foreach (['coolify', 'coolify-db', 'web-'.$this->ownerService->uuid] as $container) {
        Livewire::test(Terminal::class)
            ->call('sendTerminalCommand', true, $container, $this->host->uuid)
            ->assertForbidden();
    }
});

it('signs a command for one person and one text', function () {
    config()->set('broadcasting.connections.pusher.secret', 'secret');
    $this->travelTo('2026-01-01 00:00:00');
    $signature = TerminalGuard::sign('ssh one', $this->client);
    [$expires, $hash] = explode('.', $signature);

    expect((int) $expires)->toBe(now()->getTimestamp() + TerminalGuard::SIGNATURE_TTL_SECONDS)
        ->and($hash)->toBe(hash_hmac('sha256', "terminal|{$expires}|{$this->client->id}|ssh one", 'secret'))
        ->and(TerminalGuard::sign('ssh two', $this->client))->not->toBe($signature)
        ->and(TerminalGuard::sign('ssh one', $this->platformOwner))->not->toBe($signature);
});

it('installs the secured terminal once and does not insist after a rollback', function () {
    config()->set('app.env', 'production');
    if (Server::query()->find(0) === null) {
        Server::factory()->create(['id' => 0, 'team_id' => $this->ownerTeam->id]);
    }
    $runner = new class extends RemoteCommandRunner
    {
        public array $scripts = [];

        public function run(array $commands, Server $server): string
        {
            $this->scripts[] = [$server->id, $commands[0]];

            return 'terminal-rolled-back';
        }
    };

    (new SecureRealtimeTerminalJob)->handle($runner);
    (new SecureRealtimeTerminalJob)->handle($runner);

    expect($runner->scripts)->toHaveCount(1)
        ->and($runner->scripts[0][0])->toBe(0);
    preg_match('/^echo (\S+) \| base64 -d \| bash$/', $runner->scripts[0][1], $match);
    expect(base64_decode($match[1]))
        ->toContain(hash_file('sha256', base_path('docker/coolify-realtime/terminal-server.js')))
        ->toContain('docker restart coolify-realtime');
    expect(file_get_contents(base_path('docker/production/Dockerfile')))
        ->toContain('docker/coolify-realtime/terminal-server.js docker/coolify-realtime/terminal-utils.js ./docker/coolify-realtime/');

    $nonRoot = new Server(['user' => 'ubuntu']);
    expect(parseCommandsByLineForSudo(collect([$runner->scripts[0][1]]), $nonRoot)[0])
        ->toBe($runner->scripts[0][1]);
});

it('keeps the compose file of a client service on the owner server', function () {
    $evil = "services:\n  web:\n    image: nginx\n    volumes:\n      - /:/host\n";
    $before = $this->clientService->docker_compose_raw;

    Livewire::test(StackForm::class, ['service' => $this->clientService])
        ->call('saveCompose', $evil)
        ->assertDispatched('error');
    Livewire::test(StackForm::class, ['service' => $this->clientService])
        ->set('dockerComposeRaw', $evil)
        ->set('dockerCompose', $evil)
        ->call('instantSave');

    expect($this->clientService->fresh()->docker_compose_raw)->toBe($before)
        ->and($this->clientService->fresh()->docker_compose)->not->toBe($evil)
        ->and(HostGuard::mayTouchHost($this->clientService))->toBeFalse();

    $own = Server::factory()->create(['team_id' => $this->clientTeam->id]);
    $ownService = ($this->serviceOn)($this->clientTeam, $own, StandaloneDocker::query()->where('server_id', $own->id)->first());
    expect(HostGuard::mayTouchHost($ownService))->toBeTrue();
});

it('does not mount folders or volumes of others from the owner server', function () {
    $application = ServiceApplication::create(['name' => 'web', 'service_id' => $this->clientService->id, 'image' => 'nginx']);

    Livewire::test(Storage::class, ['resource' => $application])
        ->set('file_storage_directory_source', '/data/coolify')
        ->set('file_storage_directory_destination', '/x')
        ->call('submitFileStorageDirectory');
    expect(LocalFileVolume::query()->where('mount_path', '/x')->exists())->toBeFalse();

    HostGuard::ensureOwnVolumeName($application, $this->clientService->uuid.'-data');
    expect(fn () => HostGuard::ensureOwnVolumeName($application, $this->ownerService->uuid.'-data'))
        ->toThrow(RuntimeException::class);
});

it('shows a deployment only inside its own application', function () {
    $make = fn (Team $team): Application => Application::factory()->create([
        'environment_id' => Project::factory()->create(['team_id' => $team->id])->environments()->first()->id,
        'destination_id' => $this->hostDestination->id,
        'destination_type' => $this->hostDestination->getMorphClass(),
    ]);
    $mine = $make($this->clientTeam);
    $theirs = $make($this->ownerTeam);
    ApplicationDeploymentQueue::create([
        'application_id' => $theirs->id,
        'deployment_uuid' => 'deployment-of-the-owner',
        'status' => 'finished',
        'logs' => '[]',
    ]);

    $parameters = [
        'project_uuid' => $mine->environment->project->uuid,
        'environment_uuid' => $mine->environment->uuid,
        'application_uuid' => $mine->uuid,
    ];
    $this->get(route('project.application.deployment.show', [...$parameters, 'deployment_uuid' => 'deployment-of-the-owner']))
        ->assertRedirect(route('project.application.deployment.index', $parameters));
});

it('does not open a paid account from the return address alone', function () {
    auth()->logout();
    $plan = GetOdooPlan::query()->create(['name' => 'Inicial', 'price' => 50]);
    $signup = $plan->signups()->create([
        'name' => 'Ana', 'organization' => 'Acme', 'email' => $this->client->email, 'amount' => 50,
        'payment_gateway' => 'n1co', 'status' => 'paid', 'user_id' => $this->client->id,
    ]);
    $url = route('getodoo.plan.return', ['plan' => $plan->uuid, 'signup' => $signup->uuid]);

    $this->get($url)->assertRedirect(route('login'));
    $this->assertGuest();

    $this->withSession([PlanReturn::sessionKey($signup) => true])->get($url)->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($this->client);

    auth()->logout();
    $this->get($url)->assertRedirect(route('login'));
    $this->assertGuest();
});

it('never gives a client the address of GetCloud or of another team on the same server', function () {
    instanceSettings()->update(['fqdn' => 'https://panel.example.com', 'public_website_url' => 'https://www.example.com']);
    $owners = ServiceApplication::create(['name' => 'web', 'service_id' => $this->ownerService->id, 'image' => 'nginx', 'fqdn' => 'https://www.example.com,https://shop.example.com']);
    $clients = ServiceApplication::create(['name' => 'web', 'service_id' => $this->clientService->id, 'image' => 'nginx']);

    foreach (['https://panel.example.com', 'http://PANEL.example.com/login', 'https://www.example.com', 'https://free.example.com,https://shop.example.com:8080'] as $address) {
        expect(fn () => $clients->fresh()->update(['fqdn' => $address]))->toThrow(RuntimeException::class);
    }
    expect($clients->fresh()->fqdn)->toBeNull();

    $clients->fresh()->update(['fqdn' => 'https://my-shop.example.com']);
    expect($clients->fresh()->fqdn)->toBe('https://my-shop.example.com')
        ->and($owners->fresh()->fqdn)->toContain('https://shop.example.com');

    $own = Server::factory()->create(['team_id' => $this->clientTeam->id]);
    $elsewhere = ($this->serviceOn)($this->clientTeam, $own, StandaloneDocker::query()->where('server_id', $own->id)->first());
    $other = ServiceApplication::create(['name' => 'web', 'service_id' => $elsewhere->id, 'image' => 'nginx', 'fqdn' => 'https://shop.example.com']);
    expect($other->exists)->toBeTrue();
});
