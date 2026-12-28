<?php

namespace App\Models;

use App\Actions\User\RevokeUserTeamTokens;
use App\Jobs\UpdateStripeCustomerEmailJob;
use App\Notifications\Channels\SendsEmail;
use App\Notifications\TransactionalEmails\EmailChangeVerification;
use App\Notifications\TransactionalEmails\ResetPassword as TransactionalEmailsResetPassword;
use App\Services\ChangelogService;
use App\Support\TerminalGuard;
use App\Traits\DeletesUserSessions;
use DateTimeInterface;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\NewAccessToken;
use OpenApi\Attributes as OA;

#[OA\Schema(
    description: 'User model',
    type: 'object',
    properties: [
        'id' => ['type' => 'integer', 'description' => 'The user identifier in the database.'],
        'name' => ['type' => 'string', 'description' => 'The user name.'],
        'email' => ['type' => 'string', 'description' => 'The user email.'],
        'email_verified_at' => ['type' => 'string', 'description' => 'The date when the user email was verified.'],
        'created_at' => ['type' => 'string', 'description' => 'The date when the user was created.'],
        'updated_at' => ['type' => 'string', 'description' => 'The date when the user was updated.'],
        'two_factor_confirmed_at' => ['type' => 'string', 'description' => 'The date when the user two factor was confirmed.'],
        'force_password_reset' => ['type' => 'boolean', 'description' => 'The flag to force the user to reset the password.'],
        'marketing_emails' => ['type' => 'boolean', 'description' => 'The flag to receive marketing emails.'],
    ],
)]
class User extends Authenticatable implements HasLocalePreference, SendsEmail
{
    use DeletesUserSessions, HasApiTokens, HasFactory, Notifiable, TwoFactorAuthenticatable;

    /** Nobody younger than this may hold an account. */
    public const MINIMUM_AGE = 18;

    private static bool $skipPersonalTeam = false;

    protected $fillable = [
        'name',
        'email',
        'password',
        'force_password_reset',
        'marketing_emails',
        'pending_email',
        'email_change_code',
        'email_change_code_expires_at',
        'avatar_path',
        'avatar_storage_type',
        'avatar_s3_storage_id',
        'locale',
        'country_iso',
        'terms_accepted_at',
        'birth_date',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
        'birth_date',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'force_password_reset' => 'boolean',
        'show_boarding' => 'boolean',
        'email_change_code_expires_at' => 'datetime',
        'terms_accepted_at' => 'datetime',
        'birth_date' => 'date',
    ];

    /**
     * Set the email attribute to lowercase.
     */
    public function setEmailAttribute($value)
    {
        $this->attributes['email'] = strtolower($value);
    }

    /**
     * Set the pending_email attribute to lowercase.
     */
    public function setPendingEmailAttribute($value)
    {
        $this->attributes['pending_email'] = $value ? strtolower($value) : null;
    }

    public function preferredLocale(): string
    {
        $locale = $this->locale;

        if (is_string($locale) && in_array($locale, config('app.supported_locales'), true)) {
            return $locale;
        }

        return config('app.locale');
    }

    public static function withoutPersonalTeam(callable $callback): mixed
    {
        $previous = static::$skipPersonalTeam;
        static::$skipPersonalTeam = true;

        try {
            return $callback();
        } finally {
            static::$skipPersonalTeam = $previous;
        }
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function (User $user) {
            if (! is_string($user->locale) || $user->locale === '') {
                $user->locale = config('app.locale');
            }
        });

        static::created(function (User $user) {
            if (static::$skipPersonalTeam && $user->id !== 0) {
                return;
            }

            $team = [
                'name' => $user->name."'s Team",
                'personal_team' => true,
                'show_boarding' => true,
            ];
            if ($user->id === 0) {
                $team['id'] = 0;
                $team['name'] = 'Root Team';
            }
            $new_team = $user->id === 0 ? Team::find(0) : null;

            if ($new_team !== null) {
                $new_team->forceFill($team);
                $new_team->save();

                if (! $user->teams()->whereKey($new_team->id)->exists()) {
                    $user->teams()->attach($new_team, ['role' => 'owner']);
                } else {
                    $user->teams()->updateExistingPivot($new_team->id, ['role' => 'owner']);
                }

                return;
            }

            $new_team = (new Team)->forceFill($team);
            $new_team->save();

            $user->teams()->attach($new_team, ['role' => 'owner']);
        });

        static::deleting(function (User $user) {
            \DB::transaction(function () use ($user) {
                RevokeUserTeamTokens::forUser($user);

                // Free the email for plan signup and invites after this user is gone.
                TeamInvitation::whereEmail($user->email)->delete();
                if (Schema::hasTable('get_odoo_plan_signups')) {
                    GetOdooPlanSignup::query()->where('email', strtolower((string) $user->email))->delete();
                }

                $teams = $user->teams;
                foreach ($teams as $team) {
                    $user_alone_in_team = $team->members->count() === 1;

                    // Prevent deletion if user is alone in root team
                    if ($team->id === 0 && $user_alone_in_team) {
                        throw new \Exception('User is alone in the root team, cannot delete');
                    }

                    if ($user_alone_in_team) {
                        static::finalizeTeamDeletion($user, $team);
                        // Delete any pending team invitations for this user
                        TeamInvitation::whereEmail($user->email)->delete();

                        continue;
                    }

                    // Load the user's role for this team
                    $userRole = $team->members->where('id', $user->id)->first()?->pivot?->role;

                    if ($userRole === 'owner') {
                        $found_other_owner_or_admin = $team->members->filter(function ($member) use ($user) {
                            return ($member->pivot->role === 'owner' || $member->pivot->role === 'admin') && $member->id !== $user->id;
                        })->first();

                        if ($found_other_owner_or_admin) {
                            $team->members()->detach($user->id);

                            continue;
                        } else {
                            $found_other_member_who_is_not_owner = $team->members->filter(function ($member) {
                                return $member->pivot->role === 'member';
                            })->first();

                            if ($found_other_member_who_is_not_owner) {
                                $found_other_member_who_is_not_owner->pivot->role = 'owner';
                                $found_other_member_who_is_not_owner->pivot->save();
                                RevokeUserTeamTokens::forUserTeam($found_other_member_who_is_not_owner, $team->id);
                                $team->members()->detach($user->id);
                            } else {
                                static::finalizeTeamDeletion($user, $team);
                            }

                            continue;
                        }
                    } else {
                        $team->members()->detach($user->id);
                    }
                }
            });
        });
    }

    /**
     * Finalize team deletion by cleaning up all associated resources
     */
    private static function finalizeTeamDeletion(User $user, Team $team)
    {
        $servers = $team->servers;
        foreach ($servers as $server) {
            $resources = $server->definedResources();
            foreach ($resources as $resource) {
                $resource->forceDelete();
            }
            $server->forceDelete();
        }

        $projects = $team->projects;
        foreach ($projects as $project) {
            $project->forceDelete();
        }

        $team->members()->detach($user->id);
        $team->delete();
    }

    /**
     * Delete the user if they are not verified and have a force password reset.
     * This is used to clean up users that have been invited, did not accept the invitation (and did not verify their email and have a force password reset).
     */
    public function deleteIfNotVerifiedAndForcePasswordReset(): void
    {
        if ($this->isUnclaimedInvitationAccount()) {
            $this->delete();
        }
    }

    /**
     * Invite flow creates a users row before the person joins any team.
     * Those stubs must not permanently reserve the email for plan signup / register.
     */
    public function isUnclaimedInvitationAccount(): bool
    {
        if ((int) $this->id === 0) {
            return false;
        }

        if ($this->force_password_reset !== true) {
            return false;
        }

        if ($this->hasVerifiedEmail()) {
            return false;
        }

        return ! $this->teams()->exists();
    }

    /**
     * Free an email for public registration: remove invite-only stubs and unpaid
     * plan-signup drafts. Real accounts (verified or on a team) are left alone.
     */
    public static function releaseEmailForRegistration(string $email): void
    {
        $email = strtolower(trim($email));
        if ($email === '' || ! str_contains($email, '@')) {
            return;
        }

        \DB::transaction(function () use ($email): void {
            $user = static::query()->where('email', $email)->first();

            if ($user instanceof self && $user->isUnclaimedInvitationAccount()) {
                $user->delete();

                return;
            }

            if ($user instanceof self) {
                return;
            }

            // Invite rows without a user left behind after a failed invite cleanup.
            TeamInvitation::whereEmail($email)->delete();
        });
    }

    public function recreate_personal_team()
    {
        $team = [
            'name' => $this->name."'s Team",
            'personal_team' => true,
            'show_boarding' => true,
        ];
        if ($this->id === 0) {
            $team['id'] = 0;
            $team['name'] = 'Root Team';
        }
        $new_team = (new Team)->forceFill($team);
        $new_team->save();
        $this->teams()->attach($new_team, ['role' => 'owner']);

        return $new_team;
    }

    public function createToken(string $name, array $abilities = ['*'], ?DateTimeInterface $expiresAt = null)
    {
        $plainTextToken = sprintf(
            '%s%s%s',
            config('sanctum.token_prefix', ''),
            $tokenEntropy = Str::random(40),
            hash('crc32b', $tokenEntropy)
        );

        $token = $this->tokens()->create([
            'name' => $name,
            'token' => hash('sha256', $plainTextToken),
            'abilities' => $abilities,
            'expires_at' => $expiresAt,
            'team_id' => session('currentTeam')->id,
        ]);

        return new NewAccessToken($token, $token->getKey().'|'.$plainTextToken);
    }

    public function teams()
    {
        return $this->belongsToMany(Team::class)->withPivot('role', 'max_projects', 'max_environments', 'max_members', 'max_production_branches', 'max_staging_branches', 'max_services', 'added_by', 'github_app_id', 'odoo_abilities', 'environment_ids', 'can_add_servers', 'can_launch_on_instance_server');
    }

    public function changelogReads()
    {
        return $this->hasMany(UserChangelogRead::class);
    }

    public function getUnreadChangelogCount(): int
    {
        return app(ChangelogService::class)->getUnreadCountForUser($this);
    }

    public function getRecipients(): array
    {
        return [$this->email];
    }

    public function sendVerificationEmail()
    {
        $mail = new MailMessage;
        $url = URL::temporarySignedRoute(
            'verify.verify',
            Carbon::now()->addMinutes(Config::get('auth.verification.expire', 60)),
            [
                'id' => $this->getKey(),
                'hash' => hash('sha256', $this->getEmailForVerification()),
            ]
        );
        $mail->view('emails.email-verification', [
            'url' => $url,
        ]);
        $mail->subject('Coolify: Verify your email.');
        send_user_an_email($mail, $this->email);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this?->notify(new TransactionalEmailsResetPassword($token));
    }

    public function isAdmin()
    {
        return $this->role() === 'admin' || $this->role() === 'owner';
    }

    public function isOwner()
    {
        return $this->role() === 'owner';
    }

    public function isMember()
    {
        return $this->role() === 'member';
    }

    public function isAdminFromSession()
    {
        if (Auth::id() === 0) {
            return true;
        }
        $teams = $this->teams()->get();

        $is_part_of_root_team = $teams->where('id', 0)->first();
        $is_admin_of_root_team = $is_part_of_root_team &&
            ($is_part_of_root_team->pivot->role === 'admin' || $is_part_of_root_team->pivot->role === 'owner');

        if ($is_part_of_root_team && $is_admin_of_root_team) {
            return true;
        }
        $team = $teams->where('id', session('currentTeam')->id)->first();
        $role = data_get($team, 'pivot.role');

        return $role === 'admin' || $role === 'owner';
    }

    public function isInstanceOwner(): bool
    {
        return $this->teams->contains(function ($team): bool {
            return (int) $team->id === 0 && $team->pivot->role === 'owner';
        });
    }

    /**
     * Every account but the instance root must record a birth date before using GetCloud.
     */
    public function needsBirthDate(): bool
    {
        return $this->id !== 0 && $this->birth_date === null;
    }

    public function age(): ?int
    {
        return $this->birth_date?->age;
    }

    public function hasAcceptedTerms(): bool
    {
        return $this->terms_accepted_at !== null;
    }

    public function acceptTerms(?Carbon $at = null): void
    {
        if ($this->hasAcceptedTerms()) {
            return;
        }

        $this->forceFill(['terms_accepted_at' => $at ?? now()])->save();
    }

    public function isInstanceAdmin()
    {
        $found_root_team = $this->teams->filter(function ($team) {
            if ($team->id == 0) {
                $role = $team->pivot->role;
                if ($role !== 'admin' && $role !== 'owner') {
                    return false;
                }

                return true;
            }

            return false;
        });

        return $found_root_team->count() > 0;
    }

    public function currentTeam(): ?Team
    {
        $sessionTeamId = data_get(session('currentTeam'), 'id');

        // Fallback for stateless API requests: resolve team from Sanctum token
        if (is_null($sessionTeamId) && $this->currentAccessToken()) {
            $sessionTeamId = data_get($this->currentAccessToken(), 'team_id');
        }

        if (is_null($sessionTeamId)) {
            return null;
        }

        // Check if user actually belongs to this team
        if (! $this->teams->contains('id', $sessionTeamId)) {
            session()->forget('currentTeam');
            Cache::forget('user:'.$this->id.':team:'.$sessionTeamId);

            return null;
        }

        return Cache::remember('user:'.$this->id.':team:'.$sessionTeamId, 3600, function () use ($sessionTeamId) {
            return Team::find($sessionTeamId);
        });
    }

    public function role(): ?string
    {
        if (data_get($this, 'pivot')) {
            return $this->pivot->role;
        }

        $current = $this->currentTeam();
        if (is_null($current)) {
            return null;
        }

        $team = $this->teams->where('id', $current->id)->first();

        return data_get($team, 'pivot.role');
    }

    /**
     * Get the user's role in a specific team
     */
    public function roleInTeam(int $teamId): ?string
    {
        $team = $this->teams->where('id', $teamId)->first();

        return data_get($team, 'pivot.role');
    }

    /**
     * Check if the user is an admin or owner of a specific team
     */
    public function isAdminOfTeam(int $teamId): bool
    {
        $team = $this->teams->where('id', $teamId)->first();

        if (! $team) {
            return false;
        }

        $role = $team->pivot->role ?? null;

        return $role === 'admin' || $role === 'owner';
    }

    public function isOwnerOfTeam(int $teamId): bool
    {
        return $this->roleInTeam($teamId) === 'owner';
    }

    public function canAddServers(): bool
    {
        if ($this->isInstanceOwner()) {
            return true;
        }

        // "Connect your own server" is open to every client team owner unless the
        // platform owner turned it off in settings. Admins still need the flag on
        // their membership. Any extra charge is decided by the platform owner.
        if ($this->isOwner() && self::clientsCanConnectServers()) {
            return true;
        }

        return ($this->isOwner() || $this->isAdmin()) && $this->teamFlag('can_add_servers');
    }

    public static function clientsCanConnectServers(): bool
    {
        $enabled = InstanceSettings::query()->whereKey(0)->value('clients_can_connect_servers');

        return $enabled === null ? true : (bool) $enabled;
    }

    /**
     * The server where this GPSH instance is installed is the localhost row, id 0.
     */
    public function canLaunchOnInstanceServer(): bool
    {
        // Only the platform owner launches on the GetCloud host. Clients rent a
        // VPS or connect their own server; the old per-membership flag is ignored.
        return $this->isInstanceOwner();
    }

    /**
     * Members never open a server terminal. Anyone on the team can open the Odoo shell of that team's service.
     * The instance owner can open any terminal; a team owner, the ones of the servers and services of that team.
     * Having a service on somebody else's server never opens that server.
     * An admin only opens another instance they created or whose project or environment they created.
     */
    public function canOpenTerminal(mixed $resource = null): bool
    {
        if ($resource instanceof Service && $resource->supportsOdooJupyter() && $this->sharesTeamWith($resource)) {
            return true;
        }

        if ($this->isMember()) {
            return false;
        }

        if ($this->isInstanceOwner()) {
            return true;
        }

        if ($resource === null) {
            return $this->isOwner();
        }

        $teamId = TerminalGuard::teamId($resource);
        if ($teamId === null) {
            return false;
        }

        if ($this->isOwnerOfTeam($teamId)) {
            return true;
        }

        if ($this->roleInTeam($teamId) !== 'admin') {
            return false;
        }

        return $this->createdThisInstance($resource);
    }

    private function createdThisInstance(mixed $resource): bool
    {
        $id = (int) $this->id;

        if ($resource instanceof Server) {
            return Service::query()
                ->where('server_id', $resource->id)
                ->where(function ($query) use ($id): void {
                    $query->where('created_by', $id)
                        ->orWhereHas('environment', function ($environment) use ($id): void {
                            $environment->where('created_by', $id)
                                ->orWhereHas('project', fn ($project) => $project->where('created_by', $id));
                        });
                })
                ->exists();
        }

        if ($resource instanceof Project) {
            return (int) $resource->created_by === $id;
        }

        if ((int) data_get($resource, 'created_by') === $id) {
            return true;
        }

        if ($resource instanceof Environment) {
            $resource->loadMissing('project');

            return (int) $resource->project?->created_by === $id;
        }

        $environment = is_object($resource) && method_exists($resource, 'environment')
            ? $resource->environment
            : null;
        if (! $environment instanceof Environment) {
            return false;
        }

        if ((int) $environment->created_by === $id) {
            return true;
        }

        $environment->loadMissing('project');

        return (int) $environment->project?->created_by === $id;
    }

    public function canUseOdooTerminal(): bool
    {
        $teamIds = $this->teams()->pluck('teams.id');
        if ($teamIds->isEmpty()) {
            return false;
        }

        return Service::query()
            ->whereHas('environment.project', fn ($query) => $query->whereIn('team_id', $teamIds))
            ->where('docker_compose_raw', 'like', '%odoo:%')
            ->exists();
    }

    private function sharesTeamWith(Service $service): bool
    {
        if ($this->isInstanceOwner()) {
            return true;
        }

        $service->loadMissing('environment.project');
        $teamId = $service->environment?->project?->team_id;
        if ($teamId === null) {
            return false;
        }

        return $this->teams()->where('teams.id', $teamId)->exists();
    }

    private function teamFlag(string $column): bool
    {
        $teamId = $this->currentTeam()?->id;
        if ($teamId === null) {
            return false;
        }

        $value = $this->teams()->where('teams.id', $teamId)->first()?->pivot?->{$column};

        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    /**
     * Check if the user can access system resources (team_id=0)
     * Must be admin/owner of root team
     */
    public function canAccessSystemResources(): bool
    {
        // Check if user is member of root team
        $rootTeam = $this->teams->where('id', 0)->first();

        if (! $rootTeam) {
            return false;
        }

        // Check if user is admin or owner of root team
        return $this->isAdminOfTeam(0);
    }

    public function requestEmailChange(string $newEmail): void
    {
        // Generate 6-digit code
        $code = sprintf('%06d', random_int(0, 999999));

        // Set expiration using config value
        $expiryMinutes = config('constants.email_change.verification_code_expiry_minutes', 10);
        $expiresAt = Carbon::now()->addMinutes($expiryMinutes);

        $this->fill([
            'pending_email' => $newEmail,
            'email_change_code' => $code,
            'email_change_code_expires_at' => $expiresAt,
        ])->save();

        // Send verification email to new address
        $this->notify(new EmailChangeVerification($this, $code, $newEmail, $expiresAt));
    }

    public function isEmailChangeCodeValid(string $code): bool
    {
        return $this->email_change_code === $code
            && $this->email_change_code_expires_at
            && Carbon::now()->lessThan($this->email_change_code_expires_at);
    }

    public function confirmEmailChange(string $code): bool
    {
        if (! $this->isEmailChangeCodeValid($code)) {
            return false;
        }

        $oldEmail = $this->email;
        $newEmail = $this->pending_email;

        // Update email and clear change request fields
        $this->update([
            'email' => $newEmail,
            'pending_email' => null,
            'email_change_code' => null,
            'email_change_code_expires_at' => null,
        ]);

        // For cloud users, dispatch job to update Stripe customer email asynchronously
        $currentTeam = $this->currentTeam();
        if (isCloud() && $currentTeam?->subscription) {
            dispatch(new UpdateStripeCustomerEmailJob(
                $currentTeam,
                $this->id,
                $newEmail,
                $oldEmail
            ));
        }

        return true;
    }

    public function clearEmailChangeRequest(): void
    {
        $this->update([
            'pending_email' => null,
            'email_change_code' => null,
            'email_change_code_expires_at' => null,
        ]);
    }

    public function hasEmailChangeRequest(): bool
    {
        return ! is_null($this->pending_email)
            && ! is_null($this->email_change_code)
            && $this->email_change_code_expires_at
            && Carbon::now()->lessThan($this->email_change_code_expires_at);
    }

    /**
     * Check if the user has a password set.
     * OAuth users are created without passwords.
     */
    public function hasPassword(): bool
    {
        return ! empty($this->password);
    }
}
