<?php

namespace App\Livewire;

use App\Jobs\SyncOdooRepositoryAccessJob;
use App\Rules\AdultBirthDate;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Locked;
use Livewire\Component;

class ForcePasswordReset extends Component
{
    use WithRateLimiting;

    public string $email;

    public string $password;

    public string $password_confirmation;

    public string $birth_date = '';

    #[Locked]
    public bool $asksBirthDate = false;

    /** Team the person just joined through an invitation link; this screen is their second step. */
    #[Locked]
    public ?string $joinedTeamName = null;

    public function rules(): array
    {
        return [
            'email' => ['required', 'email'],
            'password' => ['required', Password::defaults(), 'confirmed'],
            'birth_date' => $this->asksBirthDate ? ['required', new AdultBirthDate] : ['nullable'],
        ];
    }

    public function mount()
    {
        if (auth()->user()->force_password_reset === false) {
            return redirect()->route('dashboard');
        }
        $this->email = auth()->user()->email;
        $this->asksBirthDate = auth()->user()->needsBirthDate();
        $joined = session('joinedTeamName');
        $this->joinedTeamName = is_string($joined) && $joined !== '' ? $joined : null;
    }

    public function render()
    {
        return view('livewire.force-password-reset')->layout('layouts.simple');
    }

    public function submit()
    {
        if (auth()->user()->force_password_reset === false) {
            return redirect()->route('dashboard');
        }

        try {
            $this->rateLimit(10);
            $this->validate();
            $user = auth()->user();
            $team = $user->currentTeam() ?? $user->teams()->first();
            $attributes = [
                'password' => Hash::make($this->password),
                'force_password_reset' => false,
                'email_verified_at' => $user->email_verified_at ?? now(),
            ];
            $recordsBirthDate = $user->needsBirthDate();
            if ($recordsBirthDate) {
                $attributes['birth_date'] = AdultBirthDate::parse($this->birth_date)?->toDateString();
            }
            $user->forceFill($attributes)->save();
            if ($recordsBirthDate) {
                SyncOdooRepositoryAccessJob::forAllTeamsOf($user);
            }
            Auth::login($user);
            session(['currentTeam' => $team]);
            session()->forget('joinedTeamName');

            return redirect()->route('dashboard');
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }
}
