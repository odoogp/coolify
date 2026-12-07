<?php

namespace App\Livewire;

use App\Jobs\SyncOdooRepositoryAccessJob;
use App\Rules\AdultBirthDate;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Livewire\Component;

class CompleteBirthDate extends Component
{
    use WithRateLimiting;

    public string $birth_date = '';

    public function mount(): mixed
    {
        if (! auth()->user()->needsBirthDate()) {
            return redirect()->route('dashboard');
        }

        return null;
    }

    public function render()
    {
        return view('livewire.complete-birth-date')->layout('layouts.simple');
    }

    public function submit(): mixed
    {
        $user = auth()->user();
        if (! $user->needsBirthDate()) {
            return redirect()->route('dashboard');
        }

        try {
            $this->rateLimit(10);
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
        // Outside the try: the reason (too young, invalid date) shows under the field.
        $this->validate(['birth_date' => ['required', new AdultBirthDate]]);

        try {
            $user->forceFill(['birth_date' => AdultBirthDate::parse($this->birth_date)?->toDateString()])->save();
            SyncOdooRepositoryAccessJob::forAllTeamsOf($user);

            return redirect()->intended(route('dashboard'));
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }
}
