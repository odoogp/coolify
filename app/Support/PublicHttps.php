<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Whether a browser would accept the certificate of a public host right now.
 *
 * Right after a launch the proxy answers with its own temporary certificate until
 * Let's Encrypt issues the real one, and the browser shows a security warning.
 */
class PublicHttps
{
    public const READY = 'ready';

    /** The proxy answers, but still with a certificate the browser rejects. */
    public const PENDING = 'pending';

    /** GetCloud cannot reach the host, so it cannot tell. */
    public const UNKNOWN = 'unknown';

    public function status(string $host): string
    {
        $host = strtolower(trim($host));
        if (preg_match('/\A[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+\z/', $host) !== 1) {
            return self::UNKNOWN;
        }

        $key = 'public-https-ready:'.$host;
        if (Cache::has($key)) {
            return self::READY;
        }
        if ($this->connects($host, verify: true)) {
            Cache::put($key, true, 600);

            return self::READY;
        }

        return $this->connects($host, verify: false) ? self::PENDING : self::UNKNOWN;
    }

    protected function connects(string $host, bool $verify): bool
    {
        $context = stream_context_create(['ssl' => [
            'verify_peer' => $verify,
            'verify_peer_name' => $verify,
            'SNI_enabled' => true,
            'peer_name' => $host,
        ]]);
        $errno = 0;
        $error = '';
        $client = @stream_socket_client('ssl://'.$host.':443', $errno, $error, 3, STREAM_CLIENT_CONNECT, $context);
        if ($client === false) {
            return false;
        }
        fclose($client);

        return true;
    }
}
