<?php

use App\Jobs\SyncOdooRepositoryAccessJob;
use App\Livewire\Team\Member;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\OdooEnvironmentBranch;
use App\Models\OdooProfile;
use App\Models\OdooRepositoryGrant;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Support\OdooRepositoryAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::query()->forceCreate(['id' => 0]);
    $this->team = Team::factory()->create();
    $this->owner = User::factory()->create();
    $this->owner->teams()->attach($this->team, ['role' => 'owner']);

    $this->githubApp = GithubApp::create([
        'name' => 'Team GitHub',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 4242,
        'installation_id' => 99,
        'team_id' => $this->team->id,
        'is_public' => false,
    ]);
    $project = Project::factory()->create(['team_id' => $this->team->id]);
    OdooProfile::query()->updateOrCreate(['project_id' => $project->id], [
        'github_app_id' => $this->githubApp->id,
        'repository_id' => 1,
        'git_repository' => 'acme/odoo',
    ]);
    $staging = $project->environments()->create(['name' => 'staging-1']);
    OdooEnvironmentBranch::query()->create([
        'environment_id' => $staging->id,
        'git_branch' => 'main',
        'git_repository' => 'acme/odoo-demo',
        'repository_id' => 2,
    ]);

    // Records the GitHub calls instead of making them.
    $this->github = new class extends OdooRepositoryAccess
    {
        /** @var list<string> */
        public array $calls = [];

        public bool $refuseRemoval = false;

        protected function loginForEmail(GithubApp $app, string $email): ?string
        {
            return str_contains($email, 'private') ? null : 'gh-'.strtok($email, '@');
        }

        protected function addCollaborator(GithubApp $app, string $repository, string $login): bool
        {
            $this->calls[] = "add {$repository} {$login}";

            return true;
        }

        protected function removeCollaborator(GithubApp $app, string $repository, string $login): bool
        {
            $this->calls[] = "remove {$repository} {$login}";

            return ! $this->refuseRemoval;
        }
    };
    app()->instance(OdooRepositoryAccess::class, $this->github);
});

function memberOf(Team $team, string $role, array $abilities = [], string $email = 'dev@example.com'): User
{
    $user = User::factory()->create(['email' => $email]);
    $user->teams()->attach($team, ['role' => $role, 'odoo_abilities' => json_encode($abilities)]);

    return $user;
}

it('gives push on every odoo repository only to people who deploy code', function () {
    $admin = memberOf($this->team, 'admin', email: 'admin@example.com');
    $developer = memberOf($this->team, 'member', ['odoo.staging.deploy'], 'dev@example.com');
    $client = memberOf($this->team, 'member', [], 'client@example.com');
    $backups = memberOf($this->team, 'member', ['odoo.backup.create'], 'consultant@example.com');

    foreach ([$admin, $developer, $client, $backups] as $user) {
        $this->github->sync($user->id, $this->team->id);
    }

    expect($this->github->calls)->toEqualCanonicalizing([
        'add acme/odoo gh-admin', 'add acme/odoo-demo gh-admin',
        'add acme/odoo gh-dev', 'add acme/odoo-demo gh-dev',
    ])->and(OdooRepositoryGrant::query()->where('user_id', $client->id)->exists())->toBeFalse()
        ->and(OdooRepositoryGrant::query()->where('user_id', $developer->id)->pluck('github_login')->unique()->all())->toBe(['gh-dev']);
});

it('takes access back when the person leaves the team or loses the deploy permission', function () {
    $developer = memberOf($this->team, 'member', ['odoo.production.deploy']);
    $this->github->sync($developer->id, $this->team->id);
    $this->github->calls = [];

    $developer->teams()->updateExistingPivot($this->team->id, ['odoo_abilities' => json_encode(['odoo.backup.create'])]);
    $this->github->sync($developer->id, $this->team->id);

    expect($this->github->calls)->toEqualCanonicalizing(['remove acme/odoo gh-dev', 'remove acme/odoo-demo gh-dev'])
        ->and(OdooRepositoryGrant::query()->count())->toBe(0);
});

it('revokes with the remembered login even when the email is private', function () {
    $developer = memberOf($this->team, 'admin', email: 'dev@example.com');
    $this->github->sync($developer->id, $this->team->id);
    $developer->forceFill(['email' => 'private@example.com'])->save();
    $developer->teams()->detach($this->team->id);
    $this->github->calls = [];

    // Any way of leaving (user deleted, team deleted, invitation revoked) is caught here.
    expect($this->github->reconcile())->toBe(2)
        ->and($this->github->calls)->toEqualCanonicalizing(['remove acme/odoo gh-dev', 'remove acme/odoo-demo gh-dev']);
});

it('keeps the grant when github refuses, so the next run retries', function () {
    $developer = memberOf($this->team, 'admin');
    $this->github->sync($developer->id, $this->team->id);
    $developer->delete();
    $this->github->refuseRemoval = true;

    $this->github->reconcile();

    expect(OdooRepositoryGrant::query()->count())->toBe(2);
});

it('queues an access sync when a member is removed or their permissions change', function () {
    Queue::fake();
    $developer = memberOf($this->team, 'member', ['odoo.staging.deploy']);
    $this->actingAs($this->owner);
    session(['currentTeam' => $this->team]);

    Livewire::test(Member::class, ['member' => $developer])
        ->set('odooAbilities', [])
        ->call('saveOdooAbilities')
        ->call('remove');

    Queue::assertPushed(SyncOdooRepositoryAccessJob::class, fn (SyncOdooRepositoryAccessJob $job): bool => $job->userId === $developer->id && $job->teamId === $this->team->id);
});
