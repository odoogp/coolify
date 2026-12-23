<?php

namespace App\Support;

use App\Domain\Odoo\OdooVersion;
use App\Models\GithubApp;
use App\Models\OdooEnterpriseRelease;
use App\Models\OdooEnvironmentBranch;
use App\Models\Server;
use App\Models\Service;
use App\Support\GitSync\GitCheckout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Odoo Enterprise addons, shared by every environment of a server.
 *
 * Each release is one commit in its own folder, never modified once complete and mounted
 * read-only. An environment moves to another release only when the owner picks it.
 */
class OdooEnterprise
{
    public const HOST_ROOT = '/data/coolify/odoo-enterprise';

    /** Must not contain "addon": OdooJupyter shares any mount whose target does with the client Jupyter. */
    public const MOUNT = '/mnt/odoo-enterprise';

    public static function repository(): string
    {
        return trim((string) instanceSettings()->odoo_enterprise_repository);
    }

    /**
     * Register the newest commit of a version branch (20 → 20.0). No environment changes release.
     */
    public static function syncRelease(string $version): OdooEnterpriseRelease
    {
        if (! in_array($version, OdooVersion::SUPPORTED, true)) {
            throw new InvalidArgumentException('Choose a supported Odoo version.');
        }
        $repository = self::repository();
        if ($repository === '') {
            throw new InvalidArgumentException('Set the Enterprise repository first.');
        }

        [$owner, $name] = explode('/', $repository, 2);
        $response = githubApi(
            self::githubApp(),
            '/repos/'.rawurlencode($owner).'/'.rawurlencode($name).'/commits/'.$version.'.0',
            throwError: false,
        );
        $sha = (string) data_get($response, 'data.sha');
        if (preg_match('/\A[a-f0-9]{40}\z/', $sha) !== 1) {
            throw new RuntimeException('GitHub did not return that Enterprise branch. Check the repository and its version branches.');
        }
        $date = data_get($response, 'data.commit.committer.date');

        return OdooEnterpriseRelease::query()->firstOrCreate(
            ['repository' => $repository, 'version' => $version, 'commit_sha' => $sha],
            [
                'commit_message' => Str::limit(Str::before((string) data_get($response, 'data.commit.message'), "\n"), 200),
                'committed_at' => filled($date) ? Carbon::parse($date) : null,
            ],
        );
    }

    public static function serviceVersion(Service $service): string
    {
        return Str::before((string) OdooVersion::current((string) $service->docker_compose_raw), '.');
    }

    /**
     * Pin an environment to a release, or null to go back to Community. The caller restarts the service.
     */
    public static function pin(Service $service, ?OdooEnterpriseRelease $release): void
    {
        if (! $service->supportsOdooJupyter()) {
            throw new InvalidArgumentException('This service is not an Odoo stack.');
        }
        if ($release !== null) {
            self::assertSameVersion($service, $release);
        }

        $row = OdooEnvironmentBranch::query()->firstOrNew(['environment_id' => $service->environment_id]);
        if (! $row->exists) {
            $row->git_branch = '';
            $row->service_id = $service->id;
        }
        $row->odoo_enterprise_release_id = $release?->id;
        $row->save();
        $service->unsetRelation('environment');
    }

    public static function releaseFor(Service $service): ?OdooEnterpriseRelease
    {
        if (! $service->supportsOdooJupyter()) {
            return null;
        }

        return $service->environment?->odooBranch?->enterpriseRelease;
    }

    public static function hostPath(OdooEnterpriseRelease $release): string
    {
        if (preg_match('/\A[0-9]+\z/', $release->version) !== 1 || preg_match('/\A[a-f0-9]{40}\z/', $release->commit_sha) !== 1) {
            throw new RuntimeException('Invalid Odoo Enterprise release.');
        }

        return self::HOST_ROOT.'/'.$release->version.'.0/'.$release->commit_sha;
    }

    public static function mountFor(Service $service): ?string
    {
        $release = self::releaseFor($service);

        return $release === null ? null : self::hostPath($release).':'.self::MOUNT.':ro';
    }

    /**
     * The release must be on the server before Compose mounts it: Docker would create an empty folder
     * and Odoo would start without its Enterprise modules.
     */
    public static function ensureInstalledFor(Service $service): void
    {
        $service->unsetRelation('environment');
        $release = self::releaseFor($service);
        if ($release === null) {
            return;
        }
        self::assertSameVersion($service, $release);

        $server = $service->destination?->server;
        if (! $server instanceof Server) {
            throw new RuntimeException('This service has no server for Odoo Enterprise.');
        }
        // An installed release needs no GitHub, so a GitHub outage cannot stop a restart.
        if (self::isInstalled($release, $server)) {
            return;
        }

        $githubApp = self::githubApp();
        $host = parse_url((string) $githubApp->html_url, PHP_URL_HOST) ?: 'github.com';
        $token = generateGithubInstallationToken($githubApp);
        $url = 'https://x-access-token:'.rawurlencode((string) $token).'@'.$host.'/'.$release->repository.'.git';
        instant_remote_process(self::installCommands($release, $url), $server, timeout: 1800);

        if (! self::isInstalled($release, $server)) {
            throw new RuntimeException('Odoo Enterprise could not be downloaded to the server.');
        }
    }

    /**
     * Only modules under the Odoo Enterprise licence are copied; anything else in the repository stays out.
     * The script avoids pipes, && and $(...) because non-root servers rewrite those with sudo.
     *
     * @return list<string>
     */
    public static function installCommands(OdooEnterpriseRelease $release, string $cloneUrl): array
    {
        [$plainUrl, $auth] = GitCheckout::splitCredentials($cloneUrl);
        $final = '/releases/'.$release->commit_sha;
        $partial = '/releases/.partial-'.Str::lower(Str::random(12));
        $script = implode("\n", [
            'set -e',
            "trap 'rm -rf {$partial}' EXIT",
            "if [ -f {$final}/.complete ]; then exit 0; fi",
            'git init -q /tmp/src',
            "git {$auth}-C /tmp/src fetch -q --depth 1 ".escapeshellarg($plainUrl).' '.$release->commit_sha,
            'git -C /tmp/src checkout -q FETCH_HEAD',
            "mkdir -p {$partial}",
            'for manifest in /tmp/src/*/__manifest__.py; do',
            '  if grep -q OEEL-1 "$manifest"; then cp -a "${manifest%/__manifest__.py}" '.$partial.'/; fi',
            'done',
            "if [ ! -d {$partial}/web_enterprise ]; then echo 'web_enterprise is missing in this repository' >&2; exit 1; fi",
            "chmod -R a+rX,go-w {$partial}",
            "echo {$release->commit_sha} > {$partial}/.complete",
            // Another start may have finished the same release meanwhile; a folder without .complete is a leftover.
            "if [ -f {$final}/.complete ]; then exit 0; fi",
            "rm -rf {$final}",
            "mv {$partial} {$final}",
        ]);
        $parent = dirname(self::hostPath($release));

        return [
            'mkdir -p '.$parent,
            'docker run --rm --entrypoint sh -v '.$parent.':/releases alpine/git -c '.escapeshellarg($script),
        ];
    }

    private static function isInstalled(OdooEnterpriseRelease $release, Server $server): bool
    {
        $found = instant_remote_process(['cat '.self::hostPath($release).'/.complete'], $server, false);

        return trim((string) $found) === $release->commit_sha;
    }

    private static function assertSameVersion(Service $service, OdooEnterpriseRelease $release): void
    {
        if (self::serviceVersion($service) !== $release->version) {
            throw new InvalidArgumentException('The Enterprise version must match the Odoo version of this environment.');
        }
    }

    private static function githubApp(): GithubApp
    {
        $githubApp = OdooGit::ownerGithubApp();
        if (! $githubApp instanceof GithubApp) {
            throw new RuntimeException('Connect a GitHub App for the owner modules first.');
        }

        return $githubApp;
    }
}
