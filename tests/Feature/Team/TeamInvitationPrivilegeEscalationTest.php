<?php

use App\Http\Middleware\VerifyCsrfToken;
use App\Livewire\Team\InviteLink;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->updateOrCreate(['id' => 0], ['fqdn' => null]));

    // Create a team with owner, admin, and member
    $this->team = Team::factory()->create();

    $this->owner = User::factory()->create();
    $this->admin = User::factory()->create();
    $this->member = User::factory()->create();

    $this->team->members()->attach($this->owner->id, ['role' => 'owner']);
    $this->team->members()->attach($this->admin->id, ['role' => 'admin']);
    $this->team->members()->attach($this->member->id, ['role' => 'member']);
});

function actAsPlatformOwnerOnTeam(User $user, Team $team): void
{
    $rootTeam = Team::find(0) ?? Team::factory()->create(['id' => 0, 'name' => 'Root Team', 'personal_team' => false]);
    $user->teams()->syncWithoutDetaching([$rootTeam->id => ['role' => 'owner']]);
    $user->unsetRelation('teams');
    test()->actingAs($user->fresh(['teams']));
    session(['currentTeam' => $team]);
}

describe('privilege escalation prevention', function () {
    test('member cannot invite admin (SECURITY FIX)', function () {
        // Login as member
        $this->actingAs($this->member);
        session(['currentTeam' => $this->team]);

        // Attempt to invite someone as admin
        Livewire::test(InviteLink::class)
            ->set('email', 'newadmin@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('role', 'admin')
            ->call('viaLink')
            ->assertDispatched('error');
    });

    test('member cannot invite owner (SECURITY FIX)', function () {
        // Login as member
        $this->actingAs($this->member);
        session(['currentTeam' => $this->team]);

        // Attempt to invite someone as owner
        Livewire::test(InviteLink::class)
            ->set('email', 'newowner@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('role', 'owner')
            ->call('viaLink')
            ->assertDispatched('error');
    });

    test('admin cannot invite owner', function () {
        // Login as admin
        $this->actingAs($this->admin);
        session(['currentTeam' => $this->team]);

        // Attempt to invite someone as owner
        Livewire::test(InviteLink::class)
            ->set('email', 'newowner@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('role', 'owner')
            ->call('viaLink')
            ->assertDispatched('error');
    });

    test('admin can invite member', function () {
        // Login as admin
        $this->actingAs($this->admin);
        session(['currentTeam' => $this->team]);

        // Invite someone as member
        Livewire::test(InviteLink::class)
            ->set('email', 'newmember@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('role', 'member')
            ->call('viaLink')
            ->assertDispatched('success');

        // Verify invitation was created
        $this->assertDatabaseHas('team_invitations', [
            'email' => 'newmember@example.com',
            'role' => 'member',
            'team_id' => $this->team->id,
        ]);
    });

    test('admin can invite admin', function () {
        // Login as admin
        $this->actingAs($this->admin);
        session(['currentTeam' => $this->team]);

        // Invite someone as admin
        Livewire::test(InviteLink::class)
            ->set('email', 'newadmin@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('role', 'admin')
            ->call('viaLink')
            ->assertDispatched('success');

        // Verify invitation was created
        $this->assertDatabaseHas('team_invitations', [
            'email' => 'newadmin@example.com',
            'role' => 'admin',
            'team_id' => $this->team->id,
        ]);
    });

    test('owner can invite member', function () {
        // Login as owner
        $this->actingAs($this->owner);
        session(['currentTeam' => $this->team]);

        // Invite someone as member
        Livewire::test(InviteLink::class)
            ->set('email', 'newmember@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('role', 'member')
            ->call('viaLink')
            ->assertDispatched('success');

        // Verify invitation was created
        $this->assertDatabaseHas('team_invitations', [
            'email' => 'newmember@example.com',
            'role' => 'member',
            'team_id' => $this->team->id,
        ]);
    });

    test('owner can invite admin', function () {
        // Login as owner
        $this->actingAs($this->owner);
        session(['currentTeam' => $this->team]);

        // Invite someone as admin
        Livewire::test(InviteLink::class)
            ->set('email', 'newadmin@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('role', 'admin')
            ->call('viaLink')
            ->assertDispatched('success');

        // Verify invitation was created
        $this->assertDatabaseHas('team_invitations', [
            'email' => 'newadmin@example.com',
            'role' => 'admin',
            'team_id' => $this->team->id,
        ]);
    });

    test('owner can invite owner', function () {
        // Login as owner
        $this->actingAs($this->owner);
        session(['currentTeam' => $this->team]);

        // Invite someone as owner
        Livewire::test(InviteLink::class)
            ->set('email', 'newowner@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('role', 'owner')
            ->call('viaLink')
            ->assertDispatched('success');

        // Verify invitation was created
        $this->assertDatabaseHas('team_invitations', [
            'email' => 'newowner@example.com',
            'role' => 'owner',
            'team_id' => $this->team->id,
        ]);
    });

    test('new user invitation magic link uses instance fqdn when configured', function () {
        InstanceSettings::unguarded(fn () => InstanceSettings::query()->updateOrCreate(
            ['id' => 0],
            ['fqdn' => 'https://coolify.example.com']
        ));

        $this->actingAs($this->owner);
        session(['currentTeam' => $this->team]);

        Livewire::test(InviteLink::class)
            ->set('email', 'fqdn-invitee@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('role', 'member')
            ->call('viaLink')
            ->assertDispatched('success');

        $invitation = TeamInvitation::whereEmail('fqdn-invitee@example.com')->firstOrFail();

        expect($invitation->link)->toStartWith('https://coolify.example.com/auth/link?token=');
    });

    test('new user invitation magic link falls back to route url when instance fqdn is not configured', function () {
        InstanceSettings::unguarded(fn () => InstanceSettings::query()->updateOrCreate(
            ['id' => 0],
            ['fqdn' => null]
        ));

        $this->actingAs($this->owner);
        session(['currentTeam' => $this->team]);

        Livewire::test(InviteLink::class)
            ->set('email', 'fallback-invitee@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('role', 'member')
            ->call('viaLink')
            ->assertDispatched('success');

        $invitation = TeamInvitation::whereEmail('fallback-invitee@example.com')->firstOrFail();

        $expectedPrefix = route('auth.link', ['token' => '']);
        expect($invitation->link)->toStartWith($expectedPrefix);
    });

    test('member cannot bypass policy by calling viaEmail', function () {
        // Login as member
        $this->actingAs($this->member);
        session(['currentTeam' => $this->team]);

        // Attempt to invite someone as admin via email
        Livewire::test(InviteLink::class)
            ->set('email', 'newadmin@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('role', 'admin')
            ->call('viaEmail')
            ->assertDispatched('error');
    });

    test('a client team owner cannot grant platform permissions while inviting', function () {
        $this->actingAs($this->owner);
        session(['currentTeam' => $this->team]);

        Livewire::test(InviteLink::class)
            ->set('role', 'admin')
            ->assertDontSee(__('Can add servers'))
            ->assertDontSee(__('Can launch instances on the server where GPSH is installed'))
            ->set('email', 'client-owner-invite@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('maxStagingBranches', 2)
            ->set('canAddServers', true)
            ->set('canLaunchOnInstanceServer', true)
            ->call('viaLink')
            ->assertDispatched('success');

        $invitation = TeamInvitation::whereEmail('client-owner-invite@example.com')->firstOrFail();
        expect((bool) data_get($invitation->membership, 'can_add_servers'))->toBeFalse()
            ->and((bool) data_get($invitation->membership, 'can_launch_on_instance_server'))->toBeFalse()
            ->and(data_get($invitation->membership, 'max_staging_branches'))->toBeNull();
    });

    test('the platform owner assigns client permissions when the user is created', function () {
        actAsPlatformOwnerOnTeam($this->owner, $this->team);

        Livewire::test(InviteLink::class)
            ->set('email', 'client-admin@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('role', 'admin')
            ->set('maxStagingBranches', 2)
            ->set('canAddServers', true)
            ->set('canLaunchOnInstanceServer', false)
            ->call('viaLink')
            ->assertDispatched('success');

        $invited = User::whereEmail('client-admin@example.com')->firstOrFail();
        $invitation = TeamInvitation::whereEmail('client-admin@example.com')->firstOrFail();
        expect($invited->teams()->where('teams.id', $this->team->id)->exists())->toBeFalse()
            ->and((int) ($invitation->membership['max_staging_branches'] ?? 0))->toBe(2);

        $invited->forceFill(['email_verified_at' => now(), 'force_password_reset' => false])->save();
        $this->actingAs($invited);
        $this->withoutMiddleware(VerifyCsrfToken::class)
            ->post(route('team.invitation.accept', ['uuid' => $invitation->uuid]))
            ->assertRedirect(route('team.index'));

        $pivot = $invited->fresh()->teams()->where('teams.id', $this->team->id)->firstOrFail()->pivot;
        expect($pivot->role)->toBe('admin')
            ->and((int) $pivot->max_staging_branches)->toBe(2)
            ->and((bool) $pivot->can_add_servers)->toBeTrue()
            ->and((bool) $pivot->can_launch_on_instance_server)->toBeFalse();
    });

    test('a member is created with the limits chosen before the sign-in link', function () {
        actAsPlatformOwnerOnTeam($this->owner, $this->team);

        Livewire::test(InviteLink::class)
            ->set('email', 'client-member@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('role', 'member')
            ->set('maxProjects', 1)
            ->set('maxProductionBranches', 1)
            ->set('maxStagingBranches', 2)
            ->set('maxServices', 3)
            ->set('canAddServers', true)
            ->set('odooAbilities', ['odoo.staging.deploy'])
            ->call('viaLink')
            ->assertDispatched('success');

        $invited = User::whereEmail('client-member@example.com')->firstOrFail();
        $invitation = TeamInvitation::whereEmail('client-member@example.com')->firstOrFail();
        expect($invited->teams()->where('teams.id', $this->team->id)->exists())->toBeFalse();

        $invited->forceFill(['email_verified_at' => now(), 'force_password_reset' => false])->save();
        $this->actingAs($invited);
        $this->withoutMiddleware(VerifyCsrfToken::class)
            ->post(route('team.invitation.accept', ['uuid' => $invitation->uuid]))
            ->assertRedirect(route('team.index'));

        $pivot = $invited->fresh()->teams()->where('teams.id', $this->team->id)->firstOrFail()->pivot;
        expect($pivot->role)->toBe('member')
            ->and((int) $pivot->max_projects)->toBe(1)
            ->and((int) $pivot->max_production_branches)->toBe(1)
            ->and((int) $pivot->max_staging_branches)->toBe(2)
            ->and((int) $pivot->max_services)->toBe(3)
            ->and((bool) $pivot->can_add_servers)->toBeFalse()
            ->and($pivot->odoo_abilities)->toContain('odoo.staging.deploy');
    });

    test('an admin cannot grant server access while inviting', function () {
        $this->actingAs($this->admin);
        session(['currentTeam' => $this->team]);

        Livewire::test(InviteLink::class)
            ->set('email', 'limited-admin@example.com')
            ->set('birthDate', '1990-05-10')
            ->set('role', 'admin')
            ->set('canAddServers', true)
            ->call('viaLink')
            ->assertDispatched('success');

        $invited = User::whereEmail('limited-admin@example.com')->firstOrFail();
        $invitation = TeamInvitation::whereEmail('limited-admin@example.com')->firstOrFail();
        expect($invited->teams()->where('teams.id', $this->team->id)->exists())->toBeFalse();

        $invited->forceFill(['email_verified_at' => now(), 'force_password_reset' => false])->save();
        $this->actingAs($invited);
        $this->withoutMiddleware(VerifyCsrfToken::class)
            ->post(route('team.invitation.accept', ['uuid' => $invitation->uuid]))
            ->assertRedirect(route('team.index'));

        $pivot = $invited->fresh()->teams()->where('teams.id', $this->team->id)->firstOrFail()->pivot;
        expect((bool) $pivot->can_add_servers)->toBeFalse();
    });
});
