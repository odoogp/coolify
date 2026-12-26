<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Cloudflare Turnstile: tells people from programs on the public forms. Off until both keys are saved.
 */
class Turnstile
{
    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /** Name of the field the widget adds to a plain form. */
    public const FIELD = 'cf-turnstile-response';

    public function siteKey(): ?string
    {
        $settings = instanceSettings();

        return filled($settings->turnstile_site_key) && filled($settings->turnstile_secret_key)
            ? $settings->turnstile_site_key
            : null;
    }

    public function enabled(): bool
    {
        return $this->siteKey() !== null;
    }

    /**
     * Throws when the person did not pass. A token works once, and Fortify checks the credentials
     * twice in the same request, so the answer is kept for that request.
     */
    public function ensureHuman(?string $token, string $field = 'captcha'): void
    {
        if (! $this->enabled()) {
            return;
        }

        $attributes = request()->attributes;
        $key = 'turnstile.'.hash('sha256', (string) $token);
        if (! $attributes->has($key)) {
            $attributes->set($key, $this->passes($token));
        }

        if ($attributes->get($key) !== true) {
            throw ValidationException::withMessages([
                $field => __('Confirm that you are not a robot and try again.'),
            ]);
        }
    }

    /**
     * Only a clear "no" from Cloudflare stops a person. If Cloudflare is down or the saved key stopped
     * working, people still get in: the attempt limits of each form keep protecting it.
     */
    private function passes(?string $token): bool
    {
        if (blank($token)) {
            return false;
        }

        $errors = $this->errors((string) $token, (string) instanceSettings()->turnstile_secret_key);
        if ($errors === null || array_intersect($errors, ['missing-input-secret', 'invalid-input-secret', 'internal-error']) !== []) {
            Log::warning('The captcha could not be checked, so the attempt went on without it.', ['errors' => $errors]);

            return true;
        }

        return $errors === [];
    }

    /**
     * @return list<string>|null Empty when the token is valid; null when Cloudflare did not answer.
     */
    public function errors(string $token, string $secret): ?array
    {
        try {
            $response = Http::asForm()->connectTimeout(3)->timeout(6)->post(self::VERIFY_URL, [
                'secret' => $secret,
                'response' => $token,
            ]);
        } catch (Throwable) {
            return null;
        }

        $success = $response->json('success');
        if (! is_bool($success)) {
            return null;
        }

        if ($success) {
            return [];
        }

        return array_values(array_filter((array) $response->json('error-codes'), 'is_string')) ?: ['rejected'];
    }
}
