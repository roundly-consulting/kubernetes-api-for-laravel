<?php

declare(strict_types=1);

namespace RoundlyConsulting\KubernetesApi\Http;

use GuzzleHttp\Psr7\Stream;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RoundlyConsulting\KubernetesApi\Cluster;
use RoundlyConsulting\KubernetesApi\Concerns\InteractsWithRateLimits;
use RoundlyConsulting\KubernetesApi\DataTransferObjects\ExecResult;
use RoundlyConsulting\KubernetesApi\Exceptions\ClusterConfigurationException;
use RoundlyConsulting\KubernetesApi\Support\ConfigValue;
use RoundlyConsulting\KubernetesApi\WebSocket\ExecConnection;
use RoundlyConsulting\PackageToolkit\Support\Config;

/**
 * The real transport: Laravel's HTTP client (so `Http::fake()` still works), the
 * cluster's credentials, the per-cluster rate limiter, and a WebSocket for exec.
 */
final class HttpTransport implements Transport
{
    use InteractsWithRateLimits;

    /** @param array<string, mixed> $query */
    public function send(
        Cluster $cluster,
        string $method,
        string $path,
        array $query = [],
        string $body = '',
        ?string $contentType = null,
        bool $stream = false,
    ): Response {
        if ($cluster->getUrl() === '') {
            throw ClusterConfigurationException::missingUrl($cluster->name());
        }

        $request = Http::baseUrl($cluster->getUrl());

        // Streams stay uncompressed: a decoder in front of a watch or a log follow
        // would buffer the events it should hand over as they arrive.
        if (! $stream) {
            $request->withHeaders(['Accept-Encoding' => 'gzip, deflate']);
        }

        $manager = $cluster->getManagerName();

        if ($manager !== null && $manager !== '') {
            $request->withUserAgent($manager);
        }

        $this->authenticate($request, $cluster);

        $options = self::clientOptions();
        $request->withOptions($options);
        $request->withOptions(['allow_redirects' => self::redirectPolicy($cluster, $options)]);

        if ($stream) {
            $request->withOptions($this->streamOptions());
        }

        if ($contentType !== null) {
            $request->withBody($body, $contentType);
        } else {
            $request->withBody($body);
        }

        $queryString = $this->queryString($query);
        $url = $queryString === '' ? $path : "{$path}?{$queryString}";

        // The limiter callback returns the raw Response (429 and all) so hcrl's
        // adaptive path can read the apiserver's `Retry-After` header before the
        // cluster converts a failed response into an exception.
        $response = $this->throttled($cluster, fn (): Response => $request->send($method, $url));

        return $stream ? $this->armIdleTimeout($response) : $response;
    }

    public function exec(Cluster $cluster, string $path): ExecResult
    {
        return (new ExecConnection($cluster, idleTimeout: self::streamTimeout(), socketTimeout: self::execConnectTimeout()))->send($path);
    }

    /**
     * A watch or a log follow is long-lived and may sit silent for minutes, so the
     * request-wide `timeout` must not cut it off: the stream gets no overall deadline.
     * Before Guzzle 8.3, connecting and the response headers stay bounded by that
     * timeout, as an idle read timeout, and {@see armIdleTimeout()} swaps it for the
     * stream's own once the headers are in.
     *
     * @return array<string, mixed>
     */
    private function streamOptions(): array
    {
        $options = ['stream' => true, 'timeout' => 0];

        // Guzzle 8.3+ decodes a streamed (chunked) body itself, so the socket can no longer be
        // detached and re-armed once the headers are in: its `read_timeout` is the body's idle
        // timeout from the start. 0 means none, and the header wait falls back to PHP's
        // default_socket_timeout.
        if (class_exists('GuzzleHttp\\Handler\\ChunkedBodyStream')) {
            $options['read_timeout'] = (float) self::streamTimeout();

            return $options;
        }

        $timeout = self::requestTimeout();

        if ($timeout !== null && $timeout > 0) {
            $options['read_timeout'] = (float) $timeout;
        }

        return $options;
    }

    /**
     * The `client.options` merged into every request: an array (absent = none)
     * whose `timeout` is normalised by {@see self::requestTimeout()}. A non-array
     * value throws instead of being cast into a list Guzzle silently ignores.
     *
     * @return array<array-key, mixed>
     */
    private static function clientOptions(): array
    {
        $options = config('kubernetes.client.options');

        if (! ConfigValue::isSet($options)) {
            return [];
        }

        if (! is_array($options)) {
            throw ClusterConfigurationException::invalidSetting('kubernetes.client.options', 'an array of HTTP client options', $options);
        }

        // Normalised in place: a blank `timeout` is not set, so it reaches Guzzle exactly
        // as a null one does.
        if (array_key_exists('timeout', $options)) {
            $options['timeout'] = self::requestTimeout();
        }

        return $options;
    }

    /**
     * Guzzle's `allow_redirects` for one request, highest precedence first: the
     * cluster's opt-in ({@see Cluster::withRedirects()}, Guzzle's defaults), then an
     * explicit `client.options.allow_redirects` (an options array, or a boolean read
     * strictly — the global form), then `false`. The apiserver never redirects, and a
     * followed redirect replays the bearer token, the client certificate and a write's
     * body, so nothing is followed unless asked for. Streams included.
     *
     * @param  array<array-key, mixed>  $options  the normalised `client.options`
     * @return bool|array<array-key, mixed>
     */
    private static function redirectPolicy(Cluster $cluster, array $options): bool|array
    {
        if ($cluster->followsRedirects()) {
            return true;
        }

        $key = 'kubernetes.client.options.allow_redirects';
        $value = $options['allow_redirects'] ?? null;

        if (is_array($value)) {
            return $value;
        }

        return Config::for([$key => $value], ClusterConfigurationException::class)->boolean($key, false);
    }

    /**
     * `client.options.timeout` in seconds, or null when not set (absent, null or
     * blank): an int, a float or a plain decimal string (`'30'`, `'2.5'` — env
     * values are strings), 0 or more (Guzzle's 0 waits indefinitely). Anything
     * else — `'five'`, `'5s'`, a negative number, a bool — throws, rather than
     * being dropped from the stream read timeout or handed to Guzzle to reject
     * mid-request.
     */
    private static function requestTimeout(): int|float|null
    {
        $key = 'kubernetes.client.options.timeout';
        $value = config($key);

        if (! ConfigValue::isSet($value)) {
            return null;
        }

        if (is_string($value) && preg_match('/^\s*\d+(\.\d+)?\s*$/', $value) === 1) {
            $value = str_contains($value, '.') ? (float) $value : (int) $value;
        }

        if ((is_int($value) || (is_float($value) && is_finite($value))) && $value >= 0) {
            return $value;
        }

        throw ClusterConfigurationException::invalidSetting($key, 'a number of seconds (0 or more)', $value);
    }

    /**
     * `client.options.connect_timeout` for `exec()`'s socket, read like `timeout`: null when
     * not set or 0 (Guzzle's "wait indefinitely"), so exec keeps its own 30 second bound.
     */
    private static function execConnectTimeout(): int|float|null
    {
        $key = 'kubernetes.client.options.connect_timeout';
        $value = config($key);

        if (! ConfigValue::isSet($value)) {
            return null;
        }

        if (is_string($value) && preg_match('/^\s*\d+(\.\d+)?\s*$/', $value) === 1) {
            $value = str_contains($value, '.') ? (float) $value : (int) $value;
        }

        if ((is_int($value) || (is_float($value) && is_finite($value))) && $value >= 0) {
            return $value > 0 ? $value : null;
        }

        throw ClusterConfigurationException::invalidSetting($key, 'a number of seconds (0 or more)', $value);
    }

    /**
     * Give a streamed body's socket the stream idle timeout: `client.stream_timeout`
     * seconds, or none at all (PHP's -1) by default — when it passes the stream ends
     * cleanly. Set on the socket itself, because Guzzle 7 and 8 disagree on what a
     * `read_timeout` of 0 means. A body without a socket (a faked response) is left
     * as it is.
     */
    private function armIdleTimeout(Response $response): Response
    {
        $psr = $response->toPsrResponse();
        $body = $psr->getBody();

        if (! $body instanceof Stream || $body->isSeekable()) {
            return $response;
        }

        $socket = $body->detach();

        if (! is_resource($socket)) {
            return $response;
        }

        $idle = self::streamTimeout();
        stream_set_timeout($socket, $idle > 0 ? $idle : -1);

        return new Response($psr->withBody(new Stream($socket)));
    }

    /**
     * @internal The idle read timeout for streams (watch, log follow, exec) in
     *           seconds; 0 = none.
     */
    public static function streamTimeout(): int
    {
        return Config::using(ClusterConfigurationException::class)
            ->integer('kubernetes.client.stream_timeout', 0, min: 0, max: 86_400);
    }

    private function authenticate(PendingRequest $request, Cluster $cluster): void
    {
        if ($cluster->shouldVerify()) {
            $request->withOptions([
                'verify' => $cluster->hasPathToCaCertificate() ? $cluster->getPathToCaCertificate() : true,
            ]);
        } else {
            $request->withoutVerifying();
        }

        // Read once per request: a token file is re-read on every call.
        $token = $cluster->getToken();

        if ($token !== null) {
            $request->withToken($token);
        }

        if ($cluster->hasPathToCertificate()) {
            $request->withOptions(['cert' => $cluster->getPathToCertificate()]);
        }

        if ($cluster->hasPathToPrivateKey()) {
            $request->withOptions(['ssl_key' => $cluster->getPathToPrivateKey()]);
        }
    }

    /**
     * RFC 3986-encoded, so a selector value can never add a parameter (`&`), turn into
     * a space (`+`) or end the query (`#`). Repeated keys (`command=a&command=b`) are
     * sent unindexed, as the apiserver expects.
     *
     * @param  array<string, mixed>  $query
     */
    private function queryString(array $query): string
    {
        return (string) preg_replace(
            '/%5B(?:[0-9]|[1-9][0-9]+)%5D=/',
            '=',
            http_build_query($query, '', '&', PHP_QUERY_RFC3986),
        );
    }
}
