<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accounts without a birth date (created before it was asked, or through GitHub/Google)
 * must record one before using GetCloud. A minor cannot get past this screen.
 */
class RequireBirthDate
{
    /** Paths a user without a birth date may still reach. */
    private const ALLOWED_PATHS = [
        'birth-date',
        'force-password-reset',
        'two-factor-challenge',
        'livewire/update',
        'logout',
        'auth/link',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! $user->needsBirthDate() || $user->force_password_reset) {
            // A forced password reset asks for the birth date on the same screen.
            return $next($request);
        }
        if ($request->routeIs('auth.birth-date') || in_array($request->path(), self::ALLOWED_PATHS, true) || str_starts_with($request->path(), 'email/')) {
            return $next($request);
        }
        if ($request->expectsJson()) {
            abort(409, __('Add your date of birth to continue.'));
        }

        return redirect()->route('auth.birth-date');
    }
}
