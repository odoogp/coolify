<?php

use App\Http\Controllers\Controller;
use App\Http\Middleware\CheckForcePasswordReset;
use App\Http\Middleware\DecideWhatToDoWithUser;
use App\Livewire\ForcePasswordReset;
use App\Livewire\Team\InviteLink;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Once;
use Livewire\Livewire;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->withoutMiddleware([DecideWhatToDoWithUser::class, CheckForcePasswordReset::class]);
    Once::flush();
    Config::set('app.maintenance.driver', 'file');
    Config::set('cache.default', 'array');
    Config::set('session.driver', 'array');

    if (! InstanceSettings::find(0)) {
        $settings = new InstanceSettings;
        $settings->id = 0;
        $settings->saveQuietly();
    }
});

function createInvitationLinkFixture(array $invitationAttributes = []): array
{
    $team = Team::factory()->create();
    $password = 'temporary-password-123';
    $user = User::factory()->create([
        'email' => $invitationAttributes['email'] ?? 'invitee@example.com',
        'password' => Hash::make($password),
        'force_password_reset' => true,
        'email_verified_at' => null,
    ]);
    $uuid = (string) new Cuid2(32);
    $token = Crypt::encryptString("{$user->email}@@@{$uuid}@@@{$password}");
    $link = route('auth.link', ['token' => $token]);

    $invitation = TeamInvitation::create(array_merge([
        'team_id' => $team->id,
        'uuid' => $uuid,
        'email' => $user->email,
        'role' => 'member',
        'link' => $link,
        'via' => 'link',
    ], $invitationAttributes));

    return [$team, $user, $password, $token, $invitation];
}

it('shows a valid magic link invitation without consuming it', function () {
    [$team, $user, $password, $token] = createInvitationLinkFixture();

    $this->get(route('auth.link', ['token' => $token]))
        ->assertSuccessful()
        ->assertViewIs('invitation.accept')
        ->assertSee($team->name)
        ->assertSee('Accept invitation');

    $this->assertGuest();
    $this->assertDatabaseHas('team_invitations', ['email' => $user->email]);
    expect($user->teams()->where('team_id', $team->id)->exists())->toBeFalse();

    $user->refresh();
    expect(Hash::check($password, $user->password))->toBeTrue();
});

it('shows the generated link on the mission scene with who invited and the steps ahead', function () {
    $inviter = User::factory()->create(['name' => 'Marta Ruiz']);
    [$team, $user, $password, $token] = createInvitationLinkFixture(['invited_by' => $inviter->id, 'role' => 'admin']);
    $user->forceFill(['birth_date' => null])->save();

    $this->get(route('auth.link', ['token' => $token]))
        ->assertSuccessful()
        ->assertSee('data-scene="invitation"', false)
        ->assertSee('Join '.$team->name)
        ->assertSee('Marta Ruiz invited you to collaborate on '.product_name().'.')
        ->assertSee('Step 1 of 2')
        ->assertSee('Create your password and add your date of birth')
        ->assertSee('Admin')
        ->assertDontSee('Coolify.');
});

it('shows an emailed invitation to a signed-in person without the new-account steps', function () {
    [$team, $user, $password, $token, $invitation] = createInvitationLinkFixture();
    $user->forceFill(['force_password_reset' => false])->save();

    $this->actingAs($user)
        ->get(route('team.invitation.show', $invitation->uuid))
        ->assertSuccessful()
        ->assertSee('data-scene="invitation"', false)
        ->assertSee('Join '.$team->name)
        ->assertSee('Accept invitation')
        ->assertDontSee('Step 1 of 2');
});

it('makes the password screen the second step after accepting a generated link', function () {
    [$team, $user, $password, $token] = createInvitationLinkFixture();

    $this->post(route('auth.link.accept'), ['token' => $token]);

    Livewire::test(ForcePasswordReset::class)
        ->assertSet('joinedTeamName', $team->name)
        ->assertSee('Step 2 of 2')
        ->assertSee('Create your access')
        ->assertSee('data-scene="reset"', false);
});

it('does not add the invitee to the team until they accept', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create();
    $owner->teams()->attach($team->id, ['role' => 'owner']);
    $this->actingAs($owner);
    session(['currentTeam' => $team]);

    Livewire::test(InviteLink::class)
        ->set('email', 'pending-invitee@example.com')
        ->set('birthDate', '1990-05-10')
        ->set('role', 'member')
        ->call('viaLink')
        ->assertDispatched('success');

    $invitee = User::query()->where('email', 'pending-invitee@example.com')->first();
    $invitation = TeamInvitation::query()->where('email', 'pending-invitee@example.com')->first();

    expect($invitee)->not->toBeNull()
        ->and($invitation)->not->toBeNull()
        ->and($invitee->teams()->where('team_id', $team->id)->exists())->toBeFalse();

    parse_str((string) parse_url((string) $invitation->link, PHP_URL_QUERY), $query);
    $token = is_string($query['token'] ?? null) ? $query['token'] : '';

    $this->get(route('auth.link', ['token' => $token]))
        ->assertSuccessful()
        ->assertSee('Accept invitation')
        ->assertDontSee(__('You are already a member of this team. Dismiss the invitation to continue.'));
});

it('finds the matching invitation for a legacy token when the email has multiple invitations', function () {
    $team = Team::factory()->create();
    $user = User::factory()->create([
        'email' => 'legacy-invitee@example.com',
        'password' => Hash::make($password = 'temporary-password-123'),
    ]);
    $legacyToken = Crypt::encryptString("{$user->email}@@@{$password}");

    TeamInvitation::create([
        'team_id' => Team::factory()->create()->id,
        'uuid' => (string) new Cuid2(32),
        'email' => $user->email,
        'role' => 'member',
        'link' => route('auth.link', ['token' => Crypt::encryptString("{$user->email}@@@another-password")]),
        'via' => 'link',
    ]);

    TeamInvitation::create([
        'team_id' => $team->id,
        'uuid' => (string) new Cuid2(32),
        'email' => $user->email,
        'role' => 'member',
        'link' => route('auth.link', ['token' => $legacyToken]),
        'via' => 'link',
    ]);

    $this->get(route('auth.link', ['token' => $legacyToken]))
        ->assertSuccessful()
        ->assertViewHas('team', $team);
});

it('does not count confirmation requests against the acceptance throttle', function () {
    [, $user, , $token] = createInvitationLinkFixture();

    foreach (range(1, 5) as $attempt) {
        $this->get(route('auth.link', ['token' => $token]))
            ->assertSuccessful();
    }

    $this->post(route('auth.link.accept'), ['token' => $token])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);
});

it('throttles acceptance independently for different magic link tokens from the same IP', function () {
    [, $user, , $token] = createInvitationLinkFixture();

    foreach (range(1, 5) as $attempt) {
        $this->post(route('auth.link.accept'), ['token' => 'another-token'])
            ->assertRedirect(route('login'));
    }

    $this->post(route('auth.link.accept'), ['token' => $token])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);
});

it('accepts a valid magic link invitation on post only once and rotates the temporary password', function () {
    [$team, $user, $password, $token] = createInvitationLinkFixture();

    $this->post(route('auth.link.accept'), ['token' => $token])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);
    $this->assertDatabaseMissing('team_invitations', ['email' => $user->email]);
    expect($user->teams()->where('team_id', $team->id)->exists())->toBeTrue();

    $user->refresh();
    expect(Hash::check($password, $user->password))->toBeFalse();

    auth()->logout();
    session()->flush();

    $this->post(route('auth.link.accept'), ['token' => $token])
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

it('rolls back invitation redemption when password rotation fails', function () {
    [$team, $user, $password, $token, $invitation] = createInvitationLinkFixture();
    $this->withoutExceptionHandling();

    User::updating(function (User $updatingUser) use ($user) {
        if ($updatingUser->is($user)) {
            throw new RuntimeException('Password rotation failed.');
        }
    });

    expect(fn () => $this->post(route('auth.link.accept'), ['token' => $token]))
        ->toThrow(RuntimeException::class, 'Password rotation failed.');

    $this->assertDatabaseHas('team_invitations', ['id' => $invitation->id]);
    expect($user->teams()->where('team_id', $team->id)->exists())->toBeFalse();

    $user->refresh();
    expect(Hash::check($password, $user->password))->toBeTrue();
    $this->assertGuest();
});

it('accepts a magic link when opened from a different public origin', function () {
    [$team, $user, $password, $token] = createInvitationLinkFixture();

    $this->post('https://coolify.example.com/auth/link', ['token' => $token])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);
    $this->assertDatabaseMissing('team_invitations', ['email' => $user->email]);
    expect($user->teams()->where('team_id', $team->id)->exists())->toBeTrue();

    $user->refresh();
    expect(Hash::check($password, $user->password))->toBeFalse();
});

it('keeps the invited user authenticated after rotating the temporary password with database sessions', function () {
    $this->withMiddleware([CheckForcePasswordReset::class, DecideWhatToDoWithUser::class]);
    Config::set('session.driver', 'database');

    [$team, $user, $password, $token] = createInvitationLinkFixture();

    $this->post(route('auth.link.accept'), ['token' => $token])
        ->assertRedirect(route('dashboard'));

    expect(DB::table('sessions')->where('user_id', $user->id)->exists())->toBeTrue();

    $this->get(route('dashboard'))
        ->assertRedirect(route('auth.force-password-reset'));

    $this->assertAuthenticatedAs($user);
    expect($user->teams()->where('team_id', $team->id)->exists())->toBeTrue();

    $user->refresh();
    expect(Hash::check($password, $user->password))->toBeFalse();
});

it('keeps the invited user signed in after they set a password', function () {
    $this->withMiddleware([CheckForcePasswordReset::class, DecideWhatToDoWithUser::class]);
    Config::set('session.driver', 'database');

    [$team, $user, $password, $token] = createInvitationLinkFixture();
    $user->teams()->attach($team->id, ['role' => 'admin']);

    $this->post(route('auth.link.accept'), ['token' => $token])
        ->assertRedirect(route('dashboard'));

    Livewire::test(ForcePasswordReset::class)
        ->set('password', 'Newpassword1')
        ->set('password_confirmation', 'Newpassword1')
        ->call('submit')
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);
    $this->get(route('dashboard'))->assertSuccessful();
    expect($user->fresh()->force_password_reset)->toBeFalse()
        ->and($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('rejects a magic link when the stored invitation token differs', function () {
    [, $user, , $token, $invitation] = createInvitationLinkFixture();
    $differentToken = Crypt::encryptString("{$user->email}@@@{$invitation->uuid}@@@different-password");

    $invitation->forceFill([
        'link' => route('auth.link', ['token' => $differentToken]),
    ])->save();

    $this->get(route('auth.link', ['token' => $token]))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

it('rejects a magic link when the invitation was revoked', function () {
    [, $user, , $token, $invitation] = createInvitationLinkFixture();
    $invitation->delete();

    $this->get(route('auth.link', ['token' => $token]))
        ->assertRedirect(route('login'));

    $this->assertGuest();
    expect($user->teams()->where('personal_team', false)->exists())->toBeFalse();
});

it('rejects a magic link when another invitation exists for the same email', function () {
    [, $user, , $token, $invitation] = createInvitationLinkFixture();
    $invitation->delete();

    $otherTeam = Team::factory()->create();
    TeamInvitation::create([
        'team_id' => $otherTeam->id,
        'uuid' => (string) new Cuid2(32),
        'email' => $user->email,
        'role' => 'admin',
        'link' => url('/invitations/other-invitation'),
        'via' => 'link',
    ]);

    $this->get(route('auth.link', ['token' => $token]))
        ->assertRedirect(route('login'));

    $this->assertGuest();
    expect($user->teams()->where('team_id', $otherTeam->id)->exists())->toBeFalse();
});

it('rejects a magic link when the invitation expired', function () {
    [, $user, , $token, $invitation] = createInvitationLinkFixture();
    $invitation->forceFill([
        'created_at' => now()->subDays(config('constants.invitation.link.expiration_days') + 1),
        'updated_at' => now()->subDays(config('constants.invitation.link.expiration_days') + 1),
    ])->save();

    $this->get(route('auth.link', ['token' => $token]))
        ->assertRedirect(route('login'));

    $this->assertGuest();
    $this->assertDatabaseHas('team_invitations', ['id' => $invitation->id]);
});

it('rejects a malformed magic link token', function () {
    $this->get(route('auth.link', ['token' => 'not-a-valid-token']))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

it('declares the magic link method contracts', function () {
    $linkReturnType = (new ReflectionMethod(Controller::class, 'link'))->getReturnType();
    $acceptLinkReturnType = (new ReflectionMethod(Controller::class, 'acceptLink'))->getReturnType();
    $credentialsMethod = new ReflectionMethod(Controller::class, 'magicLinkCredentials');
    $isValidReturnType = (new ReflectionMethod(TeamInvitation::class, 'isValid'))->getReturnType();

    expect((string) $linkReturnType)->toContain('Illuminate\\Contracts\\View\\View')
        ->and((string) $linkReturnType)->toContain('Illuminate\\Http\\RedirectResponse')
        ->and((string) $acceptLinkReturnType)->toBe('Illuminate\\Http\\RedirectResponse')
        ->and($credentialsMethod->getDocComment())->toContain('@return array{0: User, 1: TeamInvitation}|null')
        ->and((string) $isValidReturnType)->toBe('bool');
});
