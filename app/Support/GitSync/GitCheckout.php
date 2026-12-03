<?php

namespace App\Support\GitSync;

use App\Models\GithubApp;
use RuntimeException;

/**
 * Shallow-clones (or fast-forwards) one branch into a Docker volume on the server.
 * Shared by Odoo addons and every catalog service that tracks a GitHub repository.
 */
class GitCheckout
{
    /**
     * @param  list<string>  $preserve  Top-level entries in the volume that are not part of the repository and must survive.
     * @return list<string>
     */
    public static function commands(
        string $volume,
        string $cloneUrl,
        string $branch,
        string $mount = '/addons',
        array $preserve = ['.gpsh'],
        ?string $owner = '100:101',
    ): array {
        if (preg_match('#\A/[A-Za-z0-9_/-]+\z#', $mount) !== 1) {
            throw new RuntimeException('Invalid checkout mount path.');
        }
        $keep = array_values(array_filter($preserve, fn (string $name): bool => preg_match('/\A\.?[A-Za-z0-9_-]+\z/', $name) === 1));
        // Drop stale *.lock files — concurrent syncs / killed containers leave index.lock
        // and make a good volume look like a failed update.
        $clearLocks = "rm -f {$mount}/.git/index.lock {$mount}/.git/HEAD.lock "
            ."{$mount}/.git/refs/heads/*.lock {$mount}/.git/refs/remotes/*/HEAD.lock 2>/dev/null || true; ";
        $save = '';
        $restore = '';
        $exclude = '';
        foreach ($keep as $index => $name) {
            $tmp = $name === '.gpsh' ? '/tmp/gpsh-keep' : "/tmp/keep-{$index}";
            $save .= "if [ -d {$mount}/{$name} ]; then cp -a {$mount}/{$name} {$tmp}; fi; ";
            $restore .= "if [ -d {$tmp} ]; then mkdir -p {$mount}/{$name}; cp -a {$tmp}/. {$mount}/{$name}/; fi; ";
            $exclude .= "! -name {$name} ";
        }

        $script = 'set -e; '
            .self::safeDirectorySetup($mount)
            ."mkdir -p {$mount}; "
            .$clearLocks
            .$save
            ."if [ -d {$mount}/.git ] && git -C {$mount} remote get-url origin >/dev/null 2>&1 "
            ."&& git -C {$mount} rev-parse --verify HEAD >/dev/null 2>&1; then "
            ."git -C {$mount} remote set-url origin ".escapeshellarg($cloneUrl).'; '
            .$clearLocks
            ."git -C {$mount} fetch --depth 1 origin ".escapeshellarg($branch).'; '
            .$clearLocks
            ."git -C {$mount} checkout -B ".escapeshellarg($branch).' FETCH_HEAD; '
            .'else '
            ."find {$mount} -mindepth 1 -maxdepth 1 {$exclude}-exec rm -rf {} +; "
            .'git clone --depth 1 --branch '.escapeshellarg($branch).' '.escapeshellarg($cloneUrl).' /tmp/src; '
            ."cp -a /tmp/src/. {$mount}/; "
            .'fi; '
            .$restore
            ."test -d {$mount}/.git; "
            .($owner !== null && preg_match('/\A\d+:\d+\z/', $owner) === 1 ? "chown -R {$owner} {$mount} || true; " : '')
            ."chmod -R a+rX {$mount} || true";

        return [
            'docker volume create '.escapeshellarg($volume),
            'docker run --rm --entrypoint sh -v '.escapeshellarg($volume).':'.$mount.' alpine/git -c '.escapeshellarg($script),
        ];
    }

    /**
     * Prints "sha<TAB>author<TAB>subject" of the checked-out commit (parse with GitCommit::fromLogLine).
     */
    public static function headCommand(string $volume, string $mount = '/addons'): string
    {
        return 'docker run --rm -v '.escapeshellarg($volume).':'.$mount.':ro alpine/git -c '.escapeshellarg('safe.directory=*')
            .' -C '.$mount.' log -1 '.escapeshellarg('--format=%H%x09%an%x09%s');
    }

    /**
     * alpine/git runs as root against a volume often owned by the app user.
     * Without safe.directory, git aborts with "detected dubious ownership".
     */
    public static function safeDirectorySetup(string $mount = '/addons'): string
    {
        return "git config --global --add safe.directory {$mount}; "
            .'git config --global --add safe.directory "*"; ';
    }

    /**
     * Authenticated HTTPS URL for an installation of the GetCloud GitHub App.
     */
    public static function cloneUrl(GithubApp $githubApp, string $repository): string
    {
        if (preg_match('#\A[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+\z#', $repository) !== 1) {
            throw new RuntimeException('The repository must look like owner/name.');
        }
        $token = generateGithubInstallationToken($githubApp);
        if (blank($token)) {
            throw new RuntimeException('GitHub did not return an installation token. Reconnect GitHub and try again.');
        }
        $host = parse_url((string) $githubApp->html_url, PHP_URL_HOST) ?: 'github.com';

        return 'https://x-access-token:'.rawurlencode((string) $token).'@'.$host.'/'.$repository.'.git';
    }
}
