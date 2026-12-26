<?php

namespace App\Livewire\Settings;

use App\Models\InstanceSettings;
use App\Services\Turnstile;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;

class Captcha extends Component
{
    use AuthorizesRequests;

    public string $siteKey = '';

    public string $secretKey = '';

    public bool $testing = false;

    public function mount(): void
    {
        if (! isInstanceOwner()) {
            $this->redirectRoute('dashboard');

            return;
        }

        $this->siteKey = (string) instanceSettings()->turnstile_site_key;
    }

    /**
     * Shows the check with the new keys. They are saved only once the owner passes it on this
     * same address, so a wrong key can never lock anybody out of the login.
     */
    public function test(): void
    {
        $this->authorizeOwner();
        $this->siteKey = trim($this->siteKey);
        $this->secretKey = trim($this->secretKey);
        $this->validate([
            'siteKey' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'secretKey' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_\-]+$/', 'different:siteKey'],
        ]);
        $this->testing = true;
    }

    public function activate(string $token, Turnstile $turnstile): void
    {
        $settings = $this->authorizeOwner();
        $this->validate([
            'siteKey' => ['required', 'string', 'max:255'],
            'secretKey' => ['required', 'string', 'max:255'],
        ]);

        $errors = $turnstile->errors($token, $this->secretKey);
        if ($errors !== []) {
            $this->testing = false;
            $this->addError('secretKey', $errors === null
                ? __('Cloudflare did not answer. Try again in a minute.')
                : __('Cloudflare did not accept the secret key. Copy both keys again from the same widget.'));

            return;
        }

        $settings->update([
            'turnstile_site_key' => $this->siteKey,
            'turnstile_secret_key' => $this->secretKey,
        ]);
        $this->reset('secretKey', 'testing');
        $this->dispatch('success', __('The robot check is on.'));
    }

    public function disable(): void
    {
        $this->authorizeOwner()->update([
            'turnstile_site_key' => null,
            'turnstile_secret_key' => null,
        ]);
        $this->reset('siteKey', 'secretKey', 'testing');
        $this->dispatch('success', __('The robot check is off.'));
    }

    public function render(Turnstile $turnstile): View
    {
        return view('livewire.settings.captcha', ['active' => $turnstile->enabled()]);
    }

    private function authorizeOwner(): InstanceSettings
    {
        abort_unless(isInstanceOwner(), 403);
        $settings = instanceSettings();
        $this->authorize('update', $settings);

        return $settings;
    }
}
