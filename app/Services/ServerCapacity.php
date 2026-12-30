<?php

namespace App\Services;

use App\Models\Server;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * How much storage, CPU and memory a server uses and how much is left.
 *
 * CPU comes from Sentinel when its metrics are on. Memory and storage are read from the host because
 * Sentinel only reports percentages, and so is CPU whenever Sentinel is off or does not answer.
 */
class ServerCapacity
{
    private const CACHE_SECONDS = 45;

    private const COMMAND_TIMEOUT = 15;

    /**
     * @return array{storage: array{used: int, free: int, total: int, percent: float}, memory: array{used: int, free: int, total: int, percent: float}, cpu: array{percent: float, cores: int|null}|null}|null
     */
    public function read(Server $server): ?array
    {
        $cached = $this->cached($server);
        if ($cached !== null) {
            return $cached;
        }

        $sentinelCpu = $this->cpuFromSentinel($server);
        $output = instant_remote_process(
            $this->commands(sampleCpu: $sentinelCpu === null),
            $server,
            false,
            timeout: self::COMMAND_TIMEOUT,
        );
        $capacity = $this->parse((string) $output, $sentinelCpu);

        if ($capacity !== null) {
            Cache::put($this->cacheKey($server), $capacity, self::CACHE_SECONDS);
        }

        return $capacity;
    }

    /**
     * The last reading, without touching the server.
     */
    public function cached(Server $server): ?array
    {
        return Cache::get($this->cacheKey($server));
    }

    /**
     * One plain command per line, so the non-root sudo parser only has to prefix each of them.
     *
     * @return list<string>
     */
    public function commands(bool $sampleCpu): array
    {
        return [
            ...($sampleCpu ? ['cat /proc/stat', 'sleep 1'] : []),
            'cat /proc/stat',
            'cat /proc/meminfo',
            'df -Pk /',
        ];
    }

    public function parse(string $output, ?float $sentinelCpu = null): ?array
    {
        $hasMemory = preg_match('/^MemTotal:\s+(\d+)/m', $output, $memoryTotal)
            && preg_match('/^MemAvailable:\s+(\d+)/m', $output, $memoryAvailable);
        $hasStorage = preg_match('/^\S+\s+(\d+)\s+(\d+)\s+(\d+)\s+\d+%\s+\/\s*$/m', $output, $storage);
        if (! $hasMemory || ! $hasStorage) {
            return null;
        }

        $cpu = $sentinelCpu ?? $this->cpuFromSamples($output);
        $cores = count(array_unique(preg_match_all('/^cpu(\d+)\s/m', $output, $coreLines) ? $coreLines[1] : []));

        return [
            // Same base as df and the disk alerts: blocks reserved for root count as neither used nor free.
            'storage' => $this->amounts((int) $storage[2], (int) $storage[3], (int) $storage[1]),
            'memory' => $this->amounts(
                (int) $memoryTotal[1] - (int) $memoryAvailable[1],
                (int) $memoryAvailable[1],
                (int) $memoryTotal[1],
            ),
            'cpu' => $cpu === null ? null : [
                'percent' => $this->clampPercent($cpu),
                'cores' => $cores ?: null,
            ],
        ];
    }

    private function cpuFromSentinel(Server $server): ?float
    {
        if (! $server->isMetricsEnabled()) {
            return null;
        }

        try {
            $latest = collect($server->getCpuMetrics())->last();
        } catch (Throwable) {
            return null;
        }

        return is_array($latest) ? (float) $latest[1] : null;
    }

    /**
     * Share of time the CPU was busy between two /proc/stat samples.
     */
    private function cpuFromSamples(string $output): ?float
    {
        preg_match_all('/^cpu\s+(.+)$/m', $output, $matches);
        if (count($matches[1]) < 2) {
            return null;
        }

        // user nice system idle iowait irq softirq steal; guest time is already part of user.
        [$first, $second] = array_map(
            fn (string $line): array => array_slice(array_map('intval', preg_split('/\s+/', trim($line))), 0, 8),
            $matches[1],
        );
        $elapsed = array_sum($second) - array_sum($first);
        if ($elapsed <= 0) {
            return null;
        }
        $idle = ($second[3] + ($second[4] ?? 0)) - ($first[3] + ($first[4] ?? 0));

        return ($elapsed - $idle) / $elapsed * 100;
    }

    /**
     * @return array{used: int, free: int, total: int, percent: float}
     */
    private function amounts(int $usedKilobytes, int $freeKilobytes, int $totalKilobytes): array
    {
        return [
            'used' => $usedKilobytes * 1024,
            'free' => $freeKilobytes * 1024,
            'total' => $totalKilobytes * 1024,
            'percent' => $this->clampPercent($usedKilobytes / max($usedKilobytes + $freeKilobytes, 1) * 100),
        ];
    }

    private function clampPercent(float $percent): float
    {
        return round(min(max($percent, 0), 100), 1);
    }

    private function cacheKey(Server $server): string
    {
        return "server-capacity:{$server->uuid}";
    }
}
