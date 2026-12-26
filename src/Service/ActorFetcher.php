<?php

namespace ErnestDefoe\Federation\Service;

use ErnestDefoe\Federation\Federation;
use Flarum\User\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Outbound HTTP: fetches (and caches) remote actor documents and delivers signed
 * activities to remote inboxes. Every destination is screened by {@see UrlGuard},
 * and the connection is pinned to the validated IP (via curl's resolve override)
 * so a zero-TTL DNS record can't be flipped to an internal address between the
 * check and the connect (SSRF / DNS rebinding).
 */
class ActorFetcher
{
    /** Largest actor document accepted; real ones are a few KB. */
    private const MAX_DOCUMENT = 1048576; // 1 MB

    /** @var callable */
    private $handler;

    /**
     * cURL by name: Guzzle's own choice can be PHP's streams, which look the
     * host up again instead of using the address that was checked.
     */
    public function __construct(
        protected HttpSigner $signer,
        protected UrlGuard $guard,
        protected Cache $cache,
        protected LoggerInterface $log,
        ?callable $handler = null,
    ) {
        $this->handler = $handler ?? new CurlHandler();
    }

    /** Fetch (and cache) a remote actor document. Accepts an actor or key URL. */
    public function fetchActor(string $url): ?array
    {
        $url = strtok($url, '#') ?: $url; // strip #main-key fragment

        $pin = $this->guard->pinnedIp($url);
        if ($pin === null) {
            $this->log->debug('[federation] refused to fetch unsafe actor URL: '.$url);

            return null;
        }

        $key = 'federation:actor:'.sha1($url);
        $cached = $this->cache->get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $data = null;

        try {
            $headers = $this->signer->signHeaders(null, 'get', $url);
            $headers['Accept'] = Federation::CTYPE;
            $res = $this->request('GET', $url, $pin, ['timeout' => 8, 'headers' => $headers]);
            if ($res->getStatusCode() >= 200 && $res->getStatusCode() < 300) {
                $decoded = json_decode((string) $res->getBody(), true);
                $data = is_array($decoded) ? $decoded : null;
            }
        } catch (\Throwable $e) {
            $this->log->debug('[federation] fetchActor failed: '.$e->getMessage());
        }

        // Cache successes only — a transient failure (restart, rate-limit) must
        // not poison the key for an hour and make a live actor look "gone".
        if ($data !== null) {
            $this->cache->put($key, $data, 3600);
        }

        return $data;
    }

    /** POST a signed activity to a single inbox. Returns the HTTP status, or 0. */
    public function deliver(?User $signer, string $inbox, array $activity): int
    {
        $pin = $this->guard->pinnedIp($inbox);
        if ($pin === null) {
            $this->log->debug('[federation] refused to deliver to unsafe inbox: '.$inbox);

            return 0;
        }

        $status = 0;

        try {
            $body = json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers = $this->signer->signHeaders($signer, 'post', $inbox, $body);
            $this->request('POST', $inbox, $pin, [
                'timeout' => 12,
                'headers' => $headers,
                'body' => $body,
                // Only the status matters: it counts even when the reply goes on
                // for longer than is taken of it.
                'on_headers' => function (ResponseInterface $reply) use (&$status) {
                    $status = $reply->getStatusCode();
                },
            ]);
        } catch (\Throwable $e) {
            if ($status === 0) {
                $this->log->debug('[federation] delivery failed to '.$inbox.': '.$e->getMessage());
            }
        }

        return $status;
    }

    /**
     * One request to a host the guard has checked, over a connection to the
     * address it found ('' = the dev override: no address).
     *
     * @param array<string, mixed> $options
     */
    private function request(string $method, string $url, string $pin, array $options): ResponseInterface
    {
        if (! function_exists('curl_init')) {
            throw new \RuntimeException('Federation needs PHP\'s cURL extension');
        }

        $body = Utils::streamFor('');
        $size = 0;

        return (new Client(['handler' => $this->handler]))->request($method, $url, $options + [ // standards-ok: the client must use this handler, or the connection isn't tied to the checked address
            'http_errors' => false,
            // The guard checked THIS host only; a redirect could point anywhere
            // (loopback, metadata), so redirects are never followed.
            'allow_redirects' => false,
            // A proxy would look the host up again.
            'proxy' => '',
            'sink' => FnStream::decorate($body, [
                // Taking less than it was given makes cURL hang up, so a hostile
                // server cannot push hundreds of MB into a worker.
                'write' => function (string $part) use ($body, &$size): int {
                    $size += strlen($part);

                    return $size > self::MAX_DOCUMENT ? 0 : $body->write($part);
                },
            ]),
        ] + $this->pinOption($url, $pin));
    }

    /** cURL's option that ties the host to the address that was checked. */
    private function pinOption(string $url, string $pin): array
    {
        if ($pin === '') {
            return [];
        }
        $parts = parse_url($url);
        $host = trim((string) ($parts['host'] ?? ''), '[]');
        $port = $parts['port'] ?? 443;

        if (str_contains($pin, ':')) {
            $pin = '['.$pin.']'; // curl wants an IPv6 address bracketed
        }

        return ['curl' => [CURLOPT_RESOLVE => ["$host:$port:$pin"]]];
    }
}
