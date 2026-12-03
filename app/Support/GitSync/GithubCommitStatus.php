<?php

namespace App\Support\GitSync;

use App\Models\GithubApp;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Shows the deploy result next to the commit on GitHub ("GetCloud deploy" ✅ / ❌).
 *
 * Needs the "Commit statuses: write" permission on the GitHub App. Installations that
 * have not accepted it answer 403; the deploy itself must never depend on this call.
 */
class GithubCommitStatus
{
    public const CONTEXT = 'GetCloud deploy';

    public const PENDING = 'pending';

    public const SUCCESS = 'success';

    public const FAILURE = 'failure';

    public static function report(
        ?GithubApp $githubApp,
        ?string $repository,
        ?GitCommit $commit,
        string $state,
        string $description,
        ?string $targetUrl = null,
    ): bool {
        if (! $githubApp instanceof GithubApp || $commit === null || blank($repository)) {
            return false;
        }
        if (! in_array($state, [self::PENDING, self::SUCCESS, self::FAILURE], true)) {
            return false;
        }
        if (preg_match('#\A[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+\z#', (string) $repository) !== 1) {
            return false;
        }

        try {
            $token = generateGithubInstallationToken($githubApp);
            if (blank($token)) {
                return false;
            }
            [$owner, $name] = explode('/', (string) $repository, 2);
            $payload = array_filter([
                'state' => $state,
                'context' => self::CONTEXT,
                'description' => mb_substr($description, 0, 140),
                'target_url' => is_string($targetUrl) && str_starts_with($targetUrl, 'https://') ? $targetUrl : null,
            ], fn (mixed $value): bool => $value !== null);

            $response = Http::GitHub((string) $githubApp->api_url, (string) $token)
                ->timeout(10)
                ->post('/repos/'.rawurlencode($owner).'/'.rawurlencode($name).'/statuses/'.$commit->sha, $payload);

            return $response->successful();
        } catch (Throwable) {
            return false;
        }
    }
}
