<?php

namespace App\Jobs;

use App\Models\Server;
use App\Support\RemoteCommandRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The realtime container is a public image that upgrades never rebuild. This puts GetCloud's terminal
 * program (the one that checks signatures) inside it, and puts the previous one back if it does not start.
 */
class SecureRealtimeTerminalJob implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const FILES = ['terminal-server.js', 'terminal-utils.js'];

    private const FAILED_CACHE_KEY = 'realtime-terminal:failed-version';

    public int $tries = 1;

    public int $timeout = 180;

    public int $uniqueFor = 300;

    public function handle(RemoteCommandRunner $runner): void
    {
        if (isDev() || isCloud()) {
            return;
        }

        $checksums = self::checksums();
        $server = Server::query()->find(0);
        if ($checksums === null || $server === null) {
            return;
        }

        $version = md5(implode('', $checksums));
        if (Cache::get(self::FAILED_CACHE_KEY) === $version) {
            return;
        }

        $result = $runner->run([self::script($checksums)], $server);
        if (str_contains($result, 'terminal-rolled-back')) {
            // A restart drops every open connection: do not repeat it each hour for the same files.
            Cache::put(self::FAILED_CACHE_KEY, $version, now()->addDay());
            Log::error('The secured terminal did not start in coolify-realtime; the previous one was restored.');
        }
    }

    /**
     * @return array<string, string>|null
     */
    public static function checksums(): ?array
    {
        $checksums = [];
        foreach (self::FILES as $file) {
            $path = base_path("docker/coolify-realtime/{$file}");
            if (! is_file($path)) {
                return null;
            }
            $checksums[$file] = (string) hash_file('sha256', $path);
        }

        return $checksums;
    }

    /**
     * One bash script, base64 encoded so the non-root sudo parser leaves it whole.
     *
     * @param  array<string, string>  $checksums
     */
    public static function script(array $checksums): string
    {
        $expected = collect($checksums)
            ->map(fn (string $hash, string $file): string => "{$hash}  /terminal/{$file}")
            ->implode("\n");
        $files = implode(' ', self::FILES);

        $script = <<<BASH
        set -u
        matches() { printf '%s\\n' '{$expected}' | docker exec -i coolify-realtime sha256sum -c - >/dev/null 2>&1; }
        ready() {
            for attempt in \$(seq 1 30); do
                if docker exec coolify-realtime sh -c 'wget -qO- http://127.0.0.1:6002/ready || curl -fsS http://127.0.0.1:6002/ready' >/dev/null 2>&1; then return 0; fi
                sleep 1
            done
            return 1
        }
        docker inspect coolify-realtime >/dev/null 2>&1 || { echo terminal-missing; exit 0; }
        if matches; then echo terminal-current; exit 0; fi
        work=\$(mktemp -d)
        trap 'rm -rf "\$work"' EXIT
        mkdir "\$work/old" "\$work/new"
        for file in {$files}; do
            docker cp "coolify-realtime:/terminal/\$file" "\$work/old/\$file" >/dev/null || { echo terminal-unavailable; exit 0; }
            docker cp "coolify:/var/www/html/docker/coolify-realtime/\$file" "\$work/new/\$file" >/dev/null || { echo terminal-unavailable; exit 0; }
        done
        for file in {$files}; do docker cp "\$work/new/\$file" "coolify-realtime:/terminal/\$file" >/dev/null; done
        docker restart coolify-realtime >/dev/null
        if matches && ready; then echo terminal-secured; exit 0; fi
        for file in {$files}; do docker cp "\$work/old/\$file" "coolify-realtime:/terminal/\$file" >/dev/null; done
        docker restart coolify-realtime >/dev/null
        echo terminal-rolled-back
        BASH;

        return 'echo '.base64_encode($script).' | base64 -d | bash';
    }
}
