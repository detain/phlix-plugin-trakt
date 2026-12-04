<?php

/**
 * Phlix media server component: Trakt.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Trakt;

use Phlix\Common\Http\EventLoopTls;
use Phlix\Common\Runtime\WorkerContext;

/**
 * HTTP client implementation for Trakt API requests.
 *
 * @package Phlix\Plugins\Scrobbler\Trakt
 * @since 1.1.0
 */
class HttpClient implements HttpClientInterface
{
    /**
     * PG-144: ceiling on response bytes accepted from the API. Trakt's own
     * JSON stays far below this for every endpoint the plugin calls; a body
     * past the cap is a hostile or proxy-swollen answer, not a payload to
     * parse and echo.
     */
    public const MAX_RESPONSE_BYTES = 4 * 1024 * 1024;

    /**
     * Pooled async HTTP clients, keyed by TLS peer host.
     *
     * PG-125: the client used to be constructed per request (paying the pool
     * setup each time) while now being reused — one instance per distinct
     * peer host, because the strict TLS context pins `peer_name` at
     * construction, so an instance can only ever serve its own peer.
     * Production speaks to a single host (api.trakt.tv, OAuth exchanges
     * included); the suite exercises the per-peer keying with a second one.
     *
     * @var array<string, \Workerman\Http\Client>
     */
    private array $asyncClients = [];

    /**
     * @param int $timeout Request timeout in seconds
     */
    public function __construct(
        private readonly int $timeout = 15,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function get(string $url, array $params = [], array $headers = []): array
    {
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }

        return $this->request('GET', $url, [], $headers);
    }

    /**
     * @inheritDoc
     */
    public function post(string $url, array $data = [], array $headers = []): array
    {
        return $this->request('POST', $url, $data, $headers);
    }

    /**
     * Perform an HTTP request.
     *
     * Transport choice follows the host's law (phlix-server
     * src/Hub/HttpClient.php, src/Server/Integrations/Trakt/HttpClient.php).
     * The cooperative-wait async {@see \Workerman\Http\Client} path is valid
     * only when all three conditions hold: a Workerman event loop is
     * running, the caller executes inside a coroutine, and the URL is not
     * https under the Swoole loop (where async TLS reads stall). Everywhere
     * else — unit tests, CLI, and the plugin's own non-coroutine Timer
     * callbacks — a blocking cURL request is both safe and required: there
     * is nothing to yield to, so a spinning async wait could only ever
     * false-timeout (review trakt srphp #1, PG-125).
     *
     * @param string $method HTTP method
     * @param string $url Full URL
     * @param array<string, mixed> $data Request body
     * @param array<string, string> $headers Additional headers
     *
     * @return array<mixed> Decoded JSON body — object endpoints yield
     *             string keys, list endpoints integer keys; callers narrow per
     *             endpoint.
     *
     * @throws TraktApiException
     * @throws TraktAuthenticationException
     * @throws TraktRateLimitException
     */
    private function request(string $method, string $url, array $data, array $headers): array
    {
        $requestHeaders = [
            'User-Agent' => 'phlix/trakt (+https://github.com/detain/phlix-plugin-trakt)',
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        foreach ($headers as $key => $value) {
            $requestHeaders[$key] = $value;
        }

        if ($this->asyncTransportUsable($url)) {
            return $this->requestAsync($method, $url, $data, $requestHeaders);
        }

        return $this->requestCurl($method, $url, $data, $requestHeaders);
    }

    /**
     * Whether the cooperative-wait async transport can actually complete here.
     *
     * PG-125 (review trakt__srphp #1 [Critical]): the old gate asked only
     * whether {@see \Workerman\Worker}::$globalEvent existed — but that
     * marker is set on every live server worker and says nothing about
     * cooperativity. Every scrobble and pull this plugin makes runs from a
     * Workerman Timer callback that owns the worker thread; while such a
     * callback spins waiting for socket callbacks, no socket callback can
     * fire, so every production round trip died at its deadline with a false
     * timeout while a perfectly good cURL fallback sat unreachable.
     *
     * The gate now mirrors the host's: async only inside a coroutine with a
     * running loop (WorkerContext), and never for https while the Swoole
     * event loop drives the process (EventLoopTls — client-side TLS reads
     * stall there; cURL's own blocking transport is unaffected). The host
     * helpers are authoritative when the plugin runs inside the server
     * process; when they are absent (standalone CLI, older host) there is no
     * trustworthy coroutine context, so the safe default is the blocking
     * transport — a slow request beats a permanently false-timed-out one.
     */
    private function asyncTransportUsable(string $url): bool
    {
        if (!class_exists(\Workerman\Http\Client::class)) {
            return false;
        }

        if (!class_exists(WorkerContext::class) || !class_exists(EventLoopTls::class)) {
            return false;
        }

        if (EventLoopTls::requiresBlockingCurl($url)) {
            return false;
        }

        return WorkerContext::isEventLoopRunning() && WorkerContext::inCoroutine();
    }

    /**
     * Reuse one async client per TLS peer host (lazy, PG-125).
     *
     * The strict TLS context carries a pinned `peer_name`, so the pool key is
     * the host: every request to the same peer reuses the same client (and
     * its connection pool) instead of paying per-request construction, while
     * a request to a different peer gets its own client and still verifies
     * against its own name. Production serves the single api.trakt.tv peer;
     * the suite exercises the second-peer path.
     *
     * @param string $host TLS peer host taken from the request URL
     */
    private function asyncClient(string $host): \Workerman\Http\Client
    {
        if (!isset($this->asyncClients[$host])) {
            $this->asyncClients[$host] = new \Workerman\Http\Client([
                'timeout' => $this->timeout,
                // TRK-S2: redirects are refused at the client level too (the
                // per-request option below is the primary kill).
                'max_redirect' => 0,
                'context' => [
                    'ssl' => [
                        'verify_peer' => true,
                        'verify_peer_name' => true,
                        'allow_self_signed' => false,
                        'SNI_enabled' => true,
                        'peer_name' => $host,
                    ],
                ],
            ]);
        }

        return $this->asyncClients[$host];
    }

    /**
     * Non-blocking request via the cooperative-wait Workerman HTTP client.
     *
     * Only reachable through {@see self::asyncTransportUsable()} — i.e. from
     * a coroutine inside a running event loop, where the wait below yields
     * (1 ms sleeps, which the Swoole runtime hook turns into cooperative
     * yields) and socket callbacks can genuinely fire. The deadline is driven
     * by wall-clock time, never by counting sleep iterations (PG-125:
     * `waited += 0.001` under-counted once a yield took longer than the
     * nominal 1 ms, so the reported timeout lied).
     *
     * @param string $method HTTP method
     * @param string $url Full URL
     * @param array<string, mixed> $data Request body (JSON-encoded for POST)
     * @param array<string, string> $headers Header map
     *
     * @return array<mixed> Decoded JSON body — object endpoints yield
     *             string keys, list endpoints integer keys; callers narrow per
     *             endpoint.
     *
     * @throws TraktApiException
     * @throws TraktAuthenticationException
     * @throws TraktRateLimitException
     */
    private function requestAsync(string $method, string $url, array $data, array $headers): array
    {
        // M-TRAKT-11 (secaudit #4): mirror the cURL transport's TLS pinning on
        // the async path. The vendored workerman/http-client pool opens TLS
        // UNVERIFIED by default (ConnectionPool::create ships
        // verify_peer=false / verify_peer_name=false / allow_self_signed=true
        // and its shallow array_merge REPLACES the whole 'ssl' section), so an
        // explicit strict context must ride the client options — including
        // peer_name, which the pool only auto-derives on its own defaults path
        // that our replacement clobbers. The cURL pins (CURLOPT_SSL_VERIFYPEER,
        // CURLOPT_SSL_VERIFYHOST=2, HTTPS-only CURLOPT_PROTOCOLS) are the
        // reference; the scheme guard below mirrors its HTTPS-only law.
        //
        // Contract split (TRK-S2): CODE-ENFORCED here — the HTTPS-only scheme
        // guard, the strict ssl context (verify_peer, verify_peer_name,
        // allow_self_signed=false, peer_name) handed to the client, and the
        // explicit max_redirect=0 option so a 3xx is never followed (the
        // bearer token must not ride a redirect). VENDOR-DELEGATED — the
        // host-provided workerman/http-client actually honouring that context
        // and max_redirect; the stub-based assertions pin what we pass, and
        // the phlix-server lane attests the pinned vendor behaviour.
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        if ($scheme !== 'https' || !is_string($host) || $host === '') {
            throw new TraktApiException('Refusing non-HTTPS async request to ' . $url);
        }

        // TRK-S7: encode BEFORE anything is built or sent — an unencodable
        // payload fails locally instead of going out as an empty body.
        $body = $method === 'POST' ? self::encodeRequestBody($data) : null;

        $client = $this->asyncClient($host);

        $state = ['done' => false, 'response' => null, 'error' => null];

        $options = [
            'method' => $method,
            'headers' => $headers,
            'max_redirect' => 0,
            'success' => function (mixed $response) use (&$state): void {
                $state['response'] = $response;
                $state['done'] = true;
            },
            'error' => function (mixed $error) use (&$state): void {
                $state['error'] = $error;
                $state['done'] = true;
            },
        ];

        if ($body !== null) {
            $options['data'] = $body;
        }

        $client->request($url, $options);

        // Cooperative wait against a wall-clock deadline: yields to the event
        // loop so other tasks proceed, and measures real elapsed time rather
        // than tallying sleep iterations (PG-125).
        $deadline = microtime(true) + (float) $this->timeout;
        while (!$state['done'] && microtime(true) < $deadline) {
            usleep(1000);
        }

        if ($state['error'] !== null) {
            $error = $state['error'];
            if ($error instanceof \Throwable) {
                $message = $error->getMessage();
            } elseif (is_scalar($error)) {
                $message = (string) $error;
            } else {
                // Non-throwable, non-scalar error payloads (arrays, plain objects)
                // used to fatal on the string cast; report their type instead.
                $message = gettype($error);
            }
            throw new TraktApiException('HTTP error: ' . $message);
        }

        $response = $state['response'];
        if ($response === null) {
            throw new TraktApiException('HTTP request timed out after ' . $this->timeout . 's');
        }

        // PG-138 (review trakt__srphp m15): the `@var object` assertion was
        // the live site behind the phpstan object:: wildcard silencer — the
        // response contract was verified nowhere and every method on it was
        // silently legal. Narrow by structure and fail loud when the
        // transport hands back anything that cannot answer the two calls
        // this method depends on. getHeaders stays duck-typed on purpose:
        // it is optional to the parser (empty map is a valid answer).
        if (
            !is_object($response)
            || !method_exists($response, 'getStatusCode')
            || !method_exists($response, 'getBody')
        ) {
            throw new TraktApiException(
                'HTTP transport returned an unexpected response payload: ' . get_debug_type($response)
            );
        }

        $httpCode = (int) $response->getStatusCode();
        $raw = (string) $response->getBody();

        // PG-144: ceiling-gate before parse. The vendored async client has
        // already buffered this body by the time we see it — the gate keeps
        // oversized payloads out of the decoder and the echo path; the cURL
        // transport enforces the same ceiling streaming (curlBodySink()).
        if (!self::bodyWithinCeiling(0, strlen($raw))) {
            throw new TraktApiException(self::oversizedBodyMessage());
        }

        $responseHeaders = [];
        if (method_exists($response, 'getHeaders')) {
            $responseHeaders = (array) $response->getHeaders();
        }

        return $this->parseResponse($httpCode, $raw, $responseHeaders);
    }

    /**
     * Blocking cURL request — CLI/test/single-shot fallback only.
     *
     * Used when the async transport is unusable (see
     * {@see self::asyncTransportUsable()}): no coroutine inside a running
     * loop to yield to, or https under the Swoole loop where async TLS
     * reads stall. There a synchronous round-trip is the correct choice.
     *
     * @param string $method HTTP method
     * @param string $url Full URL
     * @param array<string, mixed> $data Request body
     * @param array<string, string> $headers Header map
     *
     * @return array<mixed> Decoded JSON body — object endpoints yield
     *             string keys, list endpoints integer keys; callers narrow per
     *             endpoint.
     *
     * @throws TraktApiException
     * @throws TraktAuthenticationException
     * @throws TraktRateLimitException
     */
    private function requestCurl(string $method, string $url, array $data, array $headers): array
    {
        // TRK-S7: encode BEFORE the handle exists — an unencodable payload
        // fails locally instead of being POSTed with no body at all.
        $body = $method === 'POST' ? self::encodeRequestBody($data) : null;

        $ch = curl_init();

        $requestHeaders = [];
        foreach ($headers as $key => $value) {
            $requestHeaders[] = $key . ': ' . $value;
        }

        // Captured by the CURLOPT_HEADERFUNCTION callback below: one entry per
        // response header line, normalised to an associative name => value map.
        $responseHeaders = [];

        // PG-144: the body arrives through a size-gated sink instead of
        // RETURNTRANSFER buffering — an overflowing answer is aborted at the
        // chunk that breaches the ceiling. The state is per-call and by-
        // reference, never an instance property: swoole-hooked curl_exec can
        // interleave coroutines inside one HttpClient.
        /** @var array{buffered: int, overflow: bool, body: string} $bodyState */
        $bodyState = ['buffered' => 0, 'overflow' => false, 'body' => ''];

        curl_setopt_array($ch, [
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_WRITEFUNCTION => static function (mixed $ch, string $chunk) use (&$bodyState): int {
                return self::curlBodySink($bodyState, $chunk);
            },
            CURLOPT_HEADERFUNCTION => static function (mixed $ch, string $line) use (&$responseHeaders): int {
                $header = self::parseHeaderLine($line);
                if ($header !== null) {
                    $responseHeaders[$header[0]] = $header[1];
                }

                return strlen($line);
            },
            // TLS verification - explicitly enabled for security
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // HTTPS-only redirects - prevent redirect to insecure protocols
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        if ($url !== '') {
            curl_setopt($ch, CURLOPT_URL, $url);
        }

        $transferred = curl_exec($ch);
        /** @var int $httpCode */
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        /** @var string $error */
        $error = curl_error($ch);

        if ($bodyState['overflow']) {
            // Fail loud as a size law — not as the generic write-error the
            // cURL layer records when the sink aborts the transfer.
            throw new TraktApiException(self::oversizedBodyMessage());
        }

        if ($transferred === false || $error !== '') {
            throw new TraktApiException('cURL error: ' . $error);
        }

        return $this->parseResponse((int) $httpCode, $bodyState['body'], $responseHeaders);
    }

    /**
     * JSON-encode a request body, failing loud before anything is sent.
     *
     * TRK-S7: both transports used to swallow a json_encode() failure (e.g. an
     * invalid UTF-8 title in a scrobble/history payload) — the async path
     * sent an empty string, the cURL path a bodiless POST — so Trakt answered
     * a malformed request and the caller saw a remote error for a local
     * defect. The encoder reason is surfaced; the payload is never echoed.
     *
     * @param array<string, mixed> $data Request body
     *
     * @throws TraktApiException When the payload cannot be JSON-encoded.
     */
    private static function encodeRequestBody(array $data): string
    {
        try {
            return json_encode($data, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new TraktApiException('Request body could not be JSON-encoded: ' . $e->getMessage());
        }
    }

    /**
     * Map an HTTP status + raw body to a decoded array or the right exception.
     *
     * Shared by the async and cURL transports so both paths raise identical
     * errors (401 → auth, 429 → rate limit with a real Retry-After read,
     * 3xx → API error, >= 400 → API error) and decode identically. Only
     * 2xx is a success.
     *
     * @param int $httpCode HTTP status code
     * @param string $raw Raw response body
     * @param array<string, string|int|array{0: string|int}> $headers Response
     *        headers as an associative name => value map. The cURL transport
     *        normalises to this shape via CURLOPT_HEADERFUNCTION; the async
     *        transport passes through what the client's getHeaders() returns
     *        (repeated headers may be arrays — the first element is used).
     *
     * @return array<mixed> Decoded JSON body — object endpoints yield
     *             string keys, list endpoints integer keys; callers narrow per
     *             endpoint.
     *
     * @throws TraktApiException
     * @throws TraktAuthenticationException
     * @throws TraktRateLimitException
     */
    private function parseResponse(int $httpCode, string $raw, array $headers = []): array
    {
        if ($httpCode === 401) {
            throw new TraktAuthenticationException('Trakt rejected the access token (invalid or expired)');
        }

        if ($httpCode === 429) {
            $decoded = json_decode($raw, true);
            $decoded = is_array($decoded) ? $decoded : [];
            $message = is_string($decoded['error'] ?? null) ? $decoded['error']
                : (is_string($decoded['message'] ?? null) ? $decoded['message'] : 'Rate limit exceeded');
            // The hint is surfaced for hosts; the plugin itself has no
            // auto-retry consumer — deliberate law, see README "Rate Limits
            // and Scheduling" (M-TRAKT-13 and M-TRAKT-19). PG-144: the remote text is
            // bounded — a 429 body chooses its own length, not our logs.
            throw new TraktRateLimitException(RemoteText::bound($message), self::extractRetryAfter($headers));
        }

        if ($httpCode >= 300 && $httpCode < 400) {
            // Neither transport follows redirects (no CURLOPT_FOLLOWLOCATION
            // on the cURL path), so a 3xx arriving here means the API — or a
            // middlebox posing as it — answered a JSON call with a redirect.
            // A redirect body is not the expected payload: decoding it as a
            // successful "empty result" let callers treat failures as
            // success-with-no-data. Fail loud instead. (Review trakt__srphp m9.)
            throw new TraktApiException('Unexpected HTTP redirect (' . $httpCode . ')', $httpCode);
        }

        if ($httpCode >= 400) {
            $decoded = json_decode($raw, true);
            $decoded = is_array($decoded) ? $decoded : [];
            $message = is_string($decoded['error'] ?? null) ? $decoded['error']
                : (is_string($decoded['message'] ?? null) ? $decoded['message'] : 'HTTP ' . $httpCode);
            // PG-144: bounded remote text — see the 429 arm above.
            throw new TraktApiException(RemoteText::bound($message), $httpCode);
        }

        // 2xx. An empty body (204 No Content, or an empty/whitespace 2xx) is
        // payload-free by design and yields [].
        if (trim($raw) === '') {
            return [];
        }

        // TRK-S6: a non-empty 2xx body that does not decode as JSON (truncated
        // transfer, HTML from a proxy/captive portal, middlebox garbage) is
        // NOT "success with no data" — mapping it to [] let callers record a
        // failed call as an empty success. Fail loud with the status code so
        // every caller's TraktApiException arm records the failure. The body
        // itself is never echoed (it is remote text of unknown content).
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new TraktApiException(
                'Undecodable JSON response body (HTTP ' . $httpCode . '): ' . $e->getMessage(),
                $httpCode
            );
        }

        // Well-formed JSON that is not an object/list (a bare scalar or null)
        // keeps the historic narrowing to [].
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * PG-144 ceiling predicate: does $incoming bytes, stacked on top of
     * $buffered ones, still fit inside {@see MAX_RESPONSE_BYTES}?
     */
    private static function bodyWithinCeiling(int $buffered, int $incoming): bool
    {
        return $buffered + $incoming <= self::MAX_RESPONSE_BYTES;
    }

    /**
     * cURL write-callback sink (PG-144): accept chunks into $state['body']
     * until the ceiling would be breached; then flag the overflow and
     * return 0, which aborts the transfer.
     *
     * @param array{buffered: int, overflow: bool, body: string} $state
     *        Per-call accumulation, by reference.
     *
     * @return int Bytes accepted from $chunk (strlen($chunk) or 0 = abort)
     */
    private static function curlBodySink(array &$state, string $chunk): int
    {
        if (!self::bodyWithinCeiling($state['buffered'], strlen($chunk))) {
            $state['overflow'] = true;

            return 0;
        }

        $state['body'] .= $chunk;
        $state['buffered'] += strlen($chunk);

        return strlen($chunk);
    }

    /**
     * The one refusal message for both transports' ceiling gates (PG-144).
     */
    private static function oversizedBodyMessage(): string
    {
        return 'Refusing Trakt response body larger than the '
            . (self::MAX_RESPONSE_BYTES / 1048576) . ' MiB ceiling ('
            . self::MAX_RESPONSE_BYTES . ' bytes)';
    }

    /**
     * Parse one raw response header line into a name => value pair.
     *
     * Status lines (HTTP/1.1 200 OK) carry no colon and are not headers, so
     * they yield null and the caller skips them.
     *
     * @param string $line A single header line without its trailing CRLF
     *
     * @return array{0: string, 1: string}|null The header name and value, or
     *              null when the line is not a "name: value" header.
     */
    private static function parseHeaderLine(string $line): ?array
    {
        $colonPos = strpos($line, ':');
        if ($colonPos === false) {
            return null;
        }

        return [trim(substr($line, 0, $colonPos)), trim(substr($line, $colonPos + 1))];
    }

    /**
     * Extract the Retry-After header value as an integer number of seconds.
     *
     * Accepts the two shapes headers arrive in: an associative name => value
     * map (the shape the cURL CURLOPT_HEADERFUNCTION callback normalises to),
     * or a map where repeated headers are arrays (the shape Workerman/swoole
     * may produce) — for those the first element is used. Lookup is
     * case-insensitive, per the HTTP header-name rules.
     *
     * Only the delay-seconds form (RFC 9110) is understood: Trakt sends
     * seconds, so an HTTP-date Retry-After value would be non-numeric and map
     * to 0 (retry immediately). Negative values are clamped to 0.
     *
     * @param array<string, string|int|array{0: string|int}> $headers Header map
     *
     * @return int Seconds to wait before retrying; 0 when the header is
     *              missing, non-numeric, or negative.
     */
    private static function extractRetryAfter(array $headers): int
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, 'Retry-After') !== 0) {
                continue;
            }

            if (is_array($value)) {
                $value = $value[0] ?? null;
            }

            if (!is_string($value) && !is_int($value)) {
                return 0;
            }

            return max(0, (int) trim((string) $value));
        }

        return 0;
    }
}
