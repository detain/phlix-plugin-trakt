<?php

/**
 * HttpClient.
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
     * phlix-trakt-006 (S-trakt-05): the connect phase gets its own bound.
     *
     * CURLOPT_TIMEOUT caps the WHOLE exchange; without a separate connect
     * timeout a black-holed TCP handshake (or a stalled TLS negotiation)
     * burned the entire per-request budget before the API call even began.
     * Ten seconds is generous for a healthy Trakt endpoint and shorter
     * than the 15 s total default, so a dead peer fails fast and the
     * caller's backoff can do its job.
     */
    public const CONNECT_TIMEOUT_SECONDS = 10;

    /**
     * phlix-trakt-037 (S-trakt-05): outbound header shape bounds. Token
     * strings sourced from upstream JSON become header bytes verbatim;
     * they must not smuggle CRLF/control sequences or unbounded length
     * into either transport's request line.
     */
    private const MAX_HEADER_NAME_LENGTH = 256;
    private const MAX_HEADER_VALUE_LENGTH = 8192;

    /**
     * S-trakt-010: ceiling on a parsed Retry-After hint (seconds). The header
     * is remote-sourced: a value at or beyond PHP_INT_MAX saturates the int
     * cast below, and an un-capped hint then overflows the defer-window
     * arithmetic in TraktPlugin::noteRateLimit(). One hour is the most any
     * advertised Retry-After may defer the process.
     */
    public const MAX_RETRY_AFTER_SEC = 3600;

    /**
     * trakt-013 (S-trakt-013): the per-request option workerman/http-client
     * actually reads to bound redirect following — its Request declares the
     * 'allow_redirects' default and getMaxRedirects() consumes the ['max']
     * sub-key. The retired 'max_redirect' key was never vendor-read, so it
     * silently left the vendor default (follow up to 5 redirects) in force
     * and let a 3xx carry the bearer token off-pinned. The name is pinned
     * against the vendored source by testRedirectKillOptionNameIsPinnedToVendorSource();
     * a vendor bump that renames the key reddens that guard before this
     * string can go dead again.
     */
    public const ASYNC_ALLOW_REDIRECTS_OPTION = 'allow_redirects';

    /**
     * trakt-053 (S-trakt-048): the client-level option workerman/http-client
     * reads to bound the CONNECT phase on the async leg.
     *
     * The name is the vendor's own, not an invention: ConnectionPool declares
     * 'connect_timeout' in its options default (30 s) and
     * closeTimeoutConnection() consumes it — a socket still CONNECTING past
     * it is closed with a connect-timeout error. It is a constant, and the
     * name plus its consumption are pinned against the vendored source by
     * HttpClientAsyncTest::testConnectTimeoutOptionNameIsPinnedToVendorSource,
     * the same guard shape that keeps the trakt-013 lesson from repeating: a
     * key the vendor never reads is decoration, not enforcement.
     */
    public const ASYNC_CONNECT_TIMEOUT_OPTION = 'connect_timeout';

    /**
     * trakt-034 (S-trakt-033): the per-request option workerman/http-client
     * reads to route the async connection through an operator egress proxy.
     *
     * The name is the vendor's own, not an invention: Request::connect()
     * feeds $this->options['proxy'] through ProxyHelper::applyProxyToContext()
     * before the socket is built, and Client hands the same per-request value
     * to ConnectionPool::fetch() as the pool-key salt, so a proxied
     * connection can never be recycled into a direct call's slot (or the
     * reverse). The name plus its consumption are pinned against the vendored
     * source by HttpClientAsyncTest::testProxyOptionNameIsPinnedToVendorSource
     * — the trakt-013 guard shape: a key the vendor never reads is
     * decoration, not enforcement.
     */
    public const ASYNC_PROXY_OPTION = 'proxy';

    /**
     * trakt-034 (S-trakt-033): the documented operator env var naming the
     * egress proxy. Read through {@see TraktOperatorConfig::envValue()} —
     * the same three-channel helper as every other operator value
     * (getenv(), then $_ENV, then $_SERVER; an empty value counts as unset)
     * — and mirrored in {@see TraktOperatorConfig::ENV_KEY_MAP} so the
     * config-array shape carries the resolved posture; the two names are
     * pinned equal by HttpClientTest.
     */
    public const PROXY_ENV_VAR = 'TRAKT_HTTP_PROXY';

    /**
     * Ghost callbacks refused after an abandoned async wait (trakt-052).
     *
     * A wait that times out leaves its continuation dead but the pooled
     * request alive: the vendor has no per-request cancel, so a late
     * success/error arrival still holds a reference to the abandoned call's
     * state. The latch in requestAsync() turns those arrivals into counted
     * no-ops — the counter is what makes the law observable from the suite
     * (HttpClientAsyncTest reflects into it) instead of merely asserted.
     *
     * @var int
     */
    private int $abandonedAsyncCallbacks = 0;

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
     * Blocking-curl handle retained for the client's whole life (trakt-055).
     *
     * libcurl keeps its live connection, TLS session IDs and DNS answers ON
     * THE HANDLE, so a handle created per dial pays a full handshake per dial:
     * a 10-page history walk cost 10 handshakes of pure overhead (finding
     * trakt-050 names the same churn as its leak — every discarded handle also
     * stayed alive until request shutdown, because nothing closed it). One
     * resident handle amortizes both to one: created on first dial, reused by
     * every later one, closed when this client is destroyed.
     *
     * The handle is checked out per dial through {@see self::$curlHandleBusy}
     * and put back to libcurl defaults by {@see self::resetCurlHandle()} on
     * both sides of a dial, so reuse never inherits the previous request's
     * option matrix while the connection cache — the whole point of keeping
     * the handle — does survive the reset (curl_easy_reset(3) leaves live
     * connections, the session ID cache and the DNS cache alone; the stored
     * error buffer is NOT cleared, which is why the transport captures
     * curl_error() per dial right after its own curl_exec()).
     *
     * @var \CurlHandle|null
     */
    private ?\CurlHandle $curlHandle = null;

    /**
     * Latch: the resident handle is checked out by an in-flight dial.
     *
     * swoole-hooked curl_exec can yield inside the call, so two coroutines can
     * be mid-dial on ONE HttpClient at the same instant — the same reason the
     * body sink in {@see self::requestCurl()} is per-call state and never a
     * property. One handle carries one option matrix, so two interleaved dials
     * on it would send one caller's bearer token and POST body on another
     * caller's request; a dial that finds the handle busy runs on its own
     * throwaway handle instead of sharing.
     *
     * @var bool
     */
    private bool $curlHandleBusy = false;

    /**
     * @param int $timeout Request timeout in seconds
     * @param \Closure|null $curlInitFactory Seam over the single handle-creation
     *        site: a `callable(): (\CurlHandle|false)` (S-trakt-046). Null —
     *        the production shape — calls the real curl_init(); a test injects
     *        the false arm to prove the typed transport failure, or a counting
     *        arm to prove a walk dials once.
     */
    public function __construct(
        private readonly int $timeout = 15,
        private readonly ?\Closure $curlInitFactory = null,
    ) {
    }

    /**
     * Close the resident cURL handle on the way out (trakt-050, trakt-055).
     *
     * Reuse means the handle outlives any single request, so its lifetime now
     * needs an owner: the client closes it once, at destruction, instead of
     * leaking a live handle (and with it its cached connection, session IDs and
     * DNS answers) for the rest of the resident worker's life. Nulling the
     * property in the same breath keeps a destructor that runs during shutdown
     * — or one driven twice by a test — from ever handing a closed handle back
     * to the transport; the next dial simply builds a fresh one.
     */
    public function __destruct()
    {
        if ($this->curlHandle instanceof \CurlHandle) {
            curl_close($this->curlHandle);
            $this->curlHandle = null;
        }

        $this->curlHandleBusy = false;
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

        // phlix-trakt-037 (S-trakt-05): validate every outbound header
        // BEFORE either transport serialises it. Token material arrives
        // here from upstream JSON; a name or value carrying CR/LF/control
        // bytes is an injection primitive, not a header.
        self::assertSafeRequestHeaders($requestHeaders);

        // phlix-trakt-036 (S-trakt-05), narrowed by trakt-028 (S-trakt-027):
        // the encoding law is per-transport, not global. The async branch
        // pins `Accept-Encoding: identity` itself — the vendor hands back a
        // fully-buffered, never-decompressed body, so only a compression-free
        // transfer keeps wire bytes equal to the bytes the post-buffer strlen
        // gate polices. The blocking cURL leg must NOT inherit that refusal:
        // cURL decodes before its write sink sees a chunk (curlBaseOptions()),
        // so identity bought nothing there except 3-5x the wire bytes on
        // every large history page inside the same request deadline.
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
     *
     * phlix-trakt-036 (S-trakt-05) truth note: on production hosts the
     * Swoole CURL hook is masked, so EventLoopTls::requiresBlockingCurl
     * answers true for every https URL and this gate closes the async
     * path outright — all real Trakt traffic takes blocking curl on the
     * request worker (the stall finding 006 addresses with its connect
     * timeout). The async branch's deadline and ceiling laws below still
     * bind wherever a genuine coroutine + loop host re-enables it; they
     * are not dead code, they are conditionally live code.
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
                // trakt-053 (S-trakt-048): the connect phase gets its own
                // bound on this leg too. ConnectionPool reads
                // 'connect_timeout' (vendor default 30 s) in
                // closeTimeoutConnection(): a socket still CONNECTING past
                // it is closed with a connect-timeout error. Without this,
                // one transfer deadline covered connect+read, so a
                // black-holed TCP endpoint burned the whole window
                // pre-first-byte — the same law curlBaseOptions() pins for
                // the blocking leg via CURLOPT_CONNECTTIMEOUT, and the same
                // min() shape so a short total timeout still shortens
                // connect. The key name and its consumption are pinned
                // against the vendored source by
                // testConnectTimeoutOptionNameIsPinnedToVendorSource
                // (trakt-013 lesson: a key the vendor never reads is
                // decoration, not enforcement).
                self::ASYNC_CONNECT_TIMEOUT_OPTION => min(self::CONNECT_TIMEOUT_SECONDS, $this->timeout),
                // trakt-013 (S-trakt-013): the retired client-level
                // 'max_redirect' key is removed — workerman/http-client never
                // read it, so it only LOOKED like a redirect kill. The real
                // kill is the per-request 'allow_redirects' option below;
                // redirects are refused at the request level, where the
                // vendor actually parses them.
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
     * yields) and socket callbacks can genuinely fire. The deadline is
     * monotonic nanosecond time (hrtime), never wall-clock and never a
     * count of sleep iterations: PG-125 killed the iteration tally (a
     * yield longer than the nominal 1 ms made the reported timeout lie)
     * and phlix-trakt-031 (S-trakt-05) kills the wall-clock successor —
     * an NTP step or DST correction during the wait could stretch or
     * truncate the effective deadline, which hrtime cannot.
     *
     * A timed-out wait does not simply return (trakt-052, S-trakt-048): the
     * continuation is poisoned so a late vendor callback can never fire into
     * it, and the peer's pooled client is dropped so the abandoned request's
     * connection can never be recycled into a later call's slot.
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
        // phlix-trakt-036 (S-trakt-05): identity is this transport's own law,
        // pinned here since trakt-028 (S-trakt-027) lifted it off the cURL
        // leg — an overridden caller value is deliberate.
        $headers['Accept-Encoding'] = 'identity';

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
        // explicit allow_redirects max-0 option (ASYNC_ALLOW_REDIRECTS_OPTION)
        // so a 3xx is never followed (the bearer token must not ride a
        // redirect). trakt-013 (S-trakt-013): this leg once shipped the
        // client-level and per-request key 'max_redirect' — a name the
        // vendor never reads (Request.php defaults 'allow_redirects' and
        // getMaxRedirects() consumes its ['max'] sub-key), so the option was
        // dead and the vendor default of following up to 5 redirects stayed
        // in force. The corrected key is pinned against the vendored source
        // by HttpClientAsyncTest::testRedirectKillOptionNameIsPinnedToVendorSource.
        // VENDOR-DELEGATED — the
        // host-provided workerman/http-client actually honouring that context
        // and allow_redirects max-0; the stub-based assertions pin what we
        // pass, and the phlix-server lane attests the pinned vendor behaviour.
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        if ($scheme !== 'https' || !is_string($host) || $host === '') {
            throw new TraktApiException('Refusing non-HTTPS async request to ' . $url);
        }

        // TRK-S7: encode BEFORE anything is built or sent — an unencodable
        // payload fails locally instead of going out as an empty body.
        $body = $method === 'POST' ? self::encodeRequestBody($data) : null;

        $client = $this->asyncClient($host);

        // trakt-052: 'abandoned' is the poison latch. The vendor has no
        // per-request cancel, so a wait that times out cannot recall the
        // pooled request — but it can make the dead continuation deaf: once
        // the latch is set the callbacks below refuse to deliver into it and
        // only count the ghost arrival. The declared shape is the law: the
        // latch flips OUTSIDE these closures (on the timeout leg below),
        // which the literal alone would let PHPStan narrow to never-true.
        /** @var array{done: bool, response: mixed, error: mixed, abandoned: bool} $state */
        $state = ['done' => false, 'response' => null, 'error' => null, 'abandoned' => false];

        $options = [
            'method' => $method,
            'headers' => $headers,
            // trakt-013 (S-trakt-013): the vendor-parsed redirect kill. max 0
            // means the FIRST 3xx answer is already over the budget:
            // getMaxRedirects() counts 1 > 0 and redirect() refuses to build
            // a follow-up request, so the bearer never rides a redirect.
            self::ASYNC_ALLOW_REDIRECTS_OPTION => ['max' => 0],
            'success' => function (mixed $response) use (&$state): void {
                if ($state['abandoned'] === true) {
                    $this->abandonedAsyncCallbacks++;

                    return;
                }
                $state['response'] = $response;
                $state['done'] = true;
            },
            'error' => function (mixed $error) use (&$state): void {
                if ($state['abandoned'] === true) {
                    $this->abandonedAsyncCallbacks++;

                    return;
                }
                $state['error'] = $error;
                $state['done'] = true;
            },
        ];

        if ($body !== null) {
            $options['data'] = $body;
        }

        // trakt-034 (S-trakt-033): honor the operator egress proxy on this
        // leg too. The key is the vendor's own per-request 'proxy' option
        // (ASYNC_PROXY_OPTION, pinned against the vendored source);
        // Request::connect() routes it through ProxyHelper before the socket
        // is built, and Client passes the same value as the pool-key salt,
        // so a proxied connection is never recycled into a direct call's
        // slot. The strict ssl context above rides unchanged — the proxy is
        // a CONNECT tunnel, not a TLS termination point, so peer
        // verification still names api.trakt.tv.
        $proxy = $this->operatorProxy();
        if ($proxy !== null) {
            $options[self::ASYNC_PROXY_OPTION] = $proxy;
        }

        $client->request($url, $options);

        // Cooperative wait against a monotonic deadline: yields to the event
        // loop so other tasks proceed, measures real elapsed time via hrtime
        // (PG-125 against iteration counting; phlix-trakt-031 against the
        // old wall-clock microtime deadline, which an NTP step could bend).
        $deadlineNs = (int) hrtime(true) + $this->timeout * 1000000000;
        while (!$state['done'] && (int) hrtime(true) < $deadlineNs) {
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
            // trakt-072 (CONV-008): the transport error text is chosen by
            // whatever answered on the wire (or by the vendor library
            // describing it), so it crosses the same RemoteText boundary
            // the response bodies do — the local prefix stays whole and
            // the remote part is stripped and cut.
            throw new TraktApiException('HTTP error: ' . RemoteText::bound($message));
        }

        $response = $state['response'];
        if ($response === null) {
            // trakt-052 (S-trakt-048): the deadline expired with the request
            // still in flight. Two poisons, because the vendor offers no
            // cancel: (1) latch the continuation dead, so a late
            // success/error arrival can only ever bump the ghost counter —
            // it cannot complete or deliver into a call whose caller has
            // already gone; (2) drop this peer's pooled client, so the
            // connection the abandoned request rides can never be recycled
            // into a LATER call's slot either — the next request to this
            // peer builds a fresh client and a fresh pool. The abandoned
            // one stays referenced only by the vendor's own pending closure
            // and dies with it. Setting the latch here is race-free in the
            // cooperative model: no other coroutine runs between the wait
            // loop's deadline exit and this assignment.
            $state['abandoned'] = true;
            unset($this->asyncClients[$host]);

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

        // phlix-trakt-036 (S-trakt-05): refuse a body the peer DECLARES as
        // over-ceiling before reading it at all. A true wire-level
        // pre-buffer cap is vendor-unreachable here (the async client
        // hands back a fully-buffered Response), but Content-Length is
        // checked first, and the identity Accept-Encoding law pinned at the
        // top of this method removes the gzip-amplification vector that let
        // the wire exceed the buffered figure. The cURL transport keeps its
        // real streaming cap (curlBodySink()) and counts decompressed bytes
        // there (trakt-028, S-trakt-027).
        $responseHeaders = [];
        if (method_exists($response, 'getHeaders')) {
            $responseHeaders = (array) $response->getHeaders();
        }

        $declaredLength = null;
        foreach ($responseHeaders as $headerName => $headerValues) {
            if (strtolower((string) $headerName) !== 'content-length') {
                continue;
            }

            $first = is_array($headerValues) ? ($headerValues[0] ?? null) : $headerValues;
            if (is_numeric($first)) {
                $declaredLength = (int) $first;
            }

            break;
        }

        if ($declaredLength !== null && $declaredLength > self::MAX_RESPONSE_BYTES) {
            throw new TraktApiException(self::oversizedBodyMessage());
        }

        $raw = (string) $response->getBody();

        // PG-144: ceiling-gate before parse. The vendored async client has
        // already buffered this body by the time we see it — the gate keeps
        // oversized payloads out of the decoder and the echo path; the cURL
        // transport enforces the same ceiling streaming (curlBodySink()).
        if (!self::bodyWithinCeiling(0, strlen($raw))) {
            throw new TraktApiException(self::oversizedBodyMessage());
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

        // trakt-050 + trakt-055 (S-trakt-046): the handle is checked out, not
        // created — the resident one is reset to libcurl defaults, given the
        // full option matrix again below, and released in the finally so no
        // exit path (overflow throw, transport throw, return) strands it
        // checked out or leaves its posture parked for the next caller. A walk
        // of N pages therefore pays one handshake and reuses the cached
        // connection instead of churning N.
        $checkout = $this->acquireCurlHandle();
        /** @var \CurlHandle $ch */
        $ch = $checkout['handle'];
        /** @var bool $resident */
        $resident = $checkout['resident'];

        $requestHeaders = [];
        foreach ($headers as $key => $value) {
            $requestHeaders[] = $key . ': ' . $value;
        }

        // Captured by the CURLOPT_HEADERFUNCTION callback below: one entry per
        // response header line, normalised to an associative name => value
        // map. Duplicates keep the FIRST occurrence — the curlHeaderSink()
        // law (phlix-trakt-051, S-trakt-047) matching the async transport's
        // array-first read in extractRetryAfter().
        $responseHeaders = [];
        /** @var array<string, true> $seenHeaderNames Lower-cased names already recorded. */
        $seenHeaderNames = [];

        // PG-144: the body arrives through a size-gated sink instead of
        // RETURNTRANSFER buffering — an overflowing answer is aborted at the
        // chunk that breaches the ceiling. The state is per-call and by-
        // reference, never an instance property: swoole-hooked curl_exec can
        // interleave coroutines inside one HttpClient.
        /** @var array{buffered: int, overflow: bool, body: string} $bodyState */
        $bodyState = ['buffered' => 0, 'overflow' => false, 'body' => ''];

        // phlix-trakt-006 (S-trakt-05): the security/timeout option set —
        // including the connect-phase bound — is extracted into
        // curlBaseOptions() so unit tests can capture transport options
        // without opening a socket. Per-call capture callbacks layer on top.
        $options = $this->curlBaseOptions($requestHeaders);

        $options[CURLOPT_WRITEFUNCTION] = static function (mixed $ch, string $chunk) use (&$bodyState): int {
            return self::curlBodySink($bodyState, $chunk);
        };
        $options[CURLOPT_HEADERFUNCTION] =
            static function (mixed $ch, string $line) use (&$responseHeaders, &$seenHeaderNames): int {
                self::curlHeaderSink($responseHeaders, $seenHeaderNames, $line);

                return strlen($line);
            };

        try {
            curl_setopt_array($ch, $options);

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
        } finally {
            // The verdicts above are already captured in locals (and in the
            // by-reference per-call sinks), so resetting the handle here cannot
            // disturb the answer this dial produced.
            $this->releaseCurlHandle($ch, $resident);
        }

        if ($bodyState['overflow']) {
            // Fail loud as a size law — not as the generic write-error the
            // cURL layer records when the sink aborts the transfer.
            throw new TraktApiException(self::oversizedBodyMessage());
        }

        if ($transferred === false || $error !== '') {
            // trakt-072 (CONV-008): curl_error() text is upstream-shaped
            // (proxy banners, DNS answers echoed by resolvers), so it
            // crosses the RemoteText boundary like every other remote
            // string before it rides into an exception message.
            throw new TraktApiException('cURL error: ' . RemoteText::bound($error));
        }

        return $this->parseResponse((int) $httpCode, $bodyState['body'], $responseHeaders);
    }

    /**
     * Check out a blocking-curl handle for exactly one dial (trakt-055).
     *
     * The resident handle is created on first use and kept for the client's
     * lifetime; every later dial takes it back after
     * {@see self::resetCurlHandle()} has put it at libcurl defaults. Reset,
     * not recreation, is what makes the reuse safe: curl_easy_reset(3) clears
     * the options, callbacks, error state and progress data while deliberately
     * KEEPING the connection cache, TLS session IDs and DNS answers — the
     * cached keep-alive connection a walk reuses, and the only reason to keep
     * the handle at all.
     *
     * A dial that finds the resident handle already checked out runs on its own
     * throwaway handle (see {@see self::$curlHandleBusy}): the honest cost under
     * coroutine interleaving is the old per-dial handle, never a shared one.
     *
     * @return array{handle: \CurlHandle, resident: bool} The handle to dial
     *         with, and whether it is the resident one (so the release knows
     *         whether to keep or close it).
     *
     * @throws TraktApiException When libcurl answers with no handle.
     */
    private function acquireCurlHandle(): array
    {
        if ($this->curlHandleBusy === true) {
            return ['handle' => $this->newCurlHandle(), 'resident' => false];
        }

        if ($this->curlHandle instanceof \CurlHandle) {
            // Belt and braces: the release leg resets too, but a dial that
            // died before reaching it must not hand this one its posture.
            $this->resetCurlHandle($this->curlHandle);
            $handle = $this->curlHandle;
        } else {
            // Built BEFORE the latch flips: a failed init leaves the client
            // free to try again on the next dial, never deadlocked on a
            // handle that was never taken.
            $handle = $this->newCurlHandle();
            $this->curlHandle = $handle;
        }

        $this->curlHandleBusy = true;

        return ['handle' => $handle, 'resident' => true];
    }

    /**
     * Return a handle after its dial (trakt-050, trakt-055).
     *
     * The resident handle goes back to libcurl defaults and stays alive for
     * the next dial — a parked handle must never hold the last caller's bearer
     * token, POST body or dial target — while a throwaway concurrent handle is
     * closed, because nothing else owns it. Before this release the dial path
     * closed nothing at all, so every handle a worker ever created stayed live
     * until request shutdown.
     *
     * @param \CurlHandle $handle The handle this dial checked out
     * @param bool $resident Whether it is the client's resident one
     */
    private function releaseCurlHandle(\CurlHandle $handle, bool $resident): void
    {
        $this->resetCurlHandle($handle);

        if ($resident === true) {
            $this->curlHandleBusy = false;

            return;
        }

        curl_close($handle);
    }

    /**
     * Clear a handle back to libcurl defaults between dials.
     *
     * Named as its own seam so the reuse law is legible at the call sites and
     * so the reset cannot be half-applied: options, callbacks and progress
     * data all go; the connection cache, TLS session IDs and DNS answers stay
     * (curl_easy_reset(3)) — and so does the stored error buffer, which
     * libcurl clears only when the next transfer starts. That last point is
     * why the dial path reads curl_error() immediately after its own
     * curl_exec() and never from a parked handle.
     */
    private function resetCurlHandle(\CurlHandle $handle): void
    {
        curl_reset($handle);
    }

    /**
     * Ask libcurl for one fresh handle — the transport's only creation site.
     *
     * trakt-050 (S-trakt-046): curl_init() returns false when libcurl cannot
     * hand one over, and the old code fed that false straight into
     * curl_setopt_array() — an unreadable TypeError from the transport
     * internals instead of the typed transport failure every caller already
     * catches. The false arm now raises TraktApiException, and it does so
     * before the resident property is written, so a failed init leaves the
     * client able to try again on the next dial.
     *
     * @return \CurlHandle
     *
     * @throws TraktApiException When libcurl answers with no handle.
     */
    private function newCurlHandle(): \CurlHandle
    {
        $factory = $this->curlInitFactory;
        /** @var \CurlHandle|false $handle */
        $handle = $factory !== null ? $factory() : curl_init();

        if (!$handle instanceof \CurlHandle) {
            throw new TraktApiException('cURL transport unavailable: no handle from curl_init');
        }

        return $handle;
    }

    /**
     * The operator's egress proxy, or null when this install dials direct.
     *
     * trakt-034 (S-trakt-033): a deployment behind a required egress proxy
     * could never reach api.trakt.tv — neither transport honored proxy
     * configuration. The value is read from {@see self::PROXY_ENV_VAR}
     * through the same operator-env helper as every other operator setting
     * (three channels, empty counts as unset), and is resolved PER DIAL so
     * the two transports stay honest under the same posture. The accepted
     * syntax is libcurl's: `[scheme://]host[:port]` — `http://`, `socks5://`
     * and `socks4://` schemes for the curl leg; the async vendor's
     * ProxyHelper parses `http://` and `socks5://` (with optional
     * `user:pass@`) and anything else it cannot parse falls back to a plain
     * HTTP proxy on the given host:port.
     */
    private function operatorProxy(): ?string
    {
        return TraktOperatorConfig::envValue(self::PROXY_ENV_VAR);
    }

    /**
     * The blocking-curl transport option set minus per-call callbacks.
     *
     * Extracted for S-trakt-05 (phlix-trakt-006): unit tests capture the
     * security/timeout posture — HTTPS-only protocols, verifier flags and
     * the connect-phase bound — without opening a socket. The option set
     * carried the inline literal's shape unchanged until trakt-028
     * (S-trakt-027) added the Accept-Encoding negotiation below.
     *
     * @param list<string> $requestHeaders Header lines for CURLOPT_HTTPHEADER
     *
     * @return array<int|string, mixed> curl option map
     */
    private function curlBaseOptions(array $requestHeaders): array
    {
        $options = [
            CURLOPT_TIMEOUT => $this->timeout,
            // phlix-trakt-006 (S-trakt-05): bound the connect phase on its
            // own so a black-holed peer fails in CONNECT_TIMEOUT_SECONDS
            // instead of burning the whole exchange budget pre-first-byte.
            CURLOPT_CONNECTTIMEOUT => min(self::CONNECT_TIMEOUT_SECONDS, $this->timeout),
            CURLOPT_HTTPHEADER => $requestHeaders,
            // trakt-028 (S-trakt-027): negotiate compression on this leg.
            // The empty value is cURL's "every encoding this build supports"
            // form: cURL adds its own Accept-Encoding header and decodes the
            // response transparently BEFORE chunks reach the PG-144 write
            // sink, so the ceiling keeps counting decompressed bytes — the
            // identity refusal the async leg needs would only have inflated
            // this transfer. A caller-supplied Accept-Encoding header
            // suppresses cURL's own header but not the decoding.
            CURLOPT_ACCEPT_ENCODING => '',
            // TLS verification - explicitly enabled for security
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // HTTPS-only redirects - prevent redirect to insecure protocols
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ];

        // trakt-034 (S-trakt-033): honor the operator egress proxy on the
        // blocking leg. The TLS pins above are NOT relaxed by this: cURL
        // issues CONNECT to the proxy and then completes a normal verified
        // TLS handshake with api.trakt.tv end-to-end, so a proxy that
        // presents its own certificate still dies at VERIFYPEER/VERIFYHOST.
        // When the env var is unset the option is simply absent — the
        // documented direct-egress posture (see README) stays the default.
        $proxy = $this->operatorProxy();
        if ($proxy !== null) {
            $options[CURLOPT_PROXY] = $proxy;
        }

        return $options;
    }

    /**
     * Reject outbound header names/values that are not HTTP field lines.
     *
     * phlix-trakt-037 (S-trakt-05): header maps carry remote token strings
     * (access tokens from upstream JSON land in Authorization) plus local
     * config. A CR/LF/NUL/control byte or a megabyte-long value is not a
     * header — it is request-splitting or memory pressure arriving from a
     * hostile or proxy-swollen answer. Names must be RFC 7230 tchar-only;
     * values must be printable (tabs allowed, obs-text passes). The thrown
     * message names the offending header after sanitising and bounding —
     * and never echoes a value, per the S-trakt-15 redaction law.
     *
     * @param array<array-key, mixed> $headers Header name => value map
     *
     * @throws TraktApiException When any entry cannot be a legal header.
     */
    private static function assertSafeRequestHeaders(array $headers): void
    {
        foreach ($headers as $name => $value) {
            $name = (string) $name;

            if (
                $name === ''
                || strlen($name) > self::MAX_HEADER_NAME_LENGTH
                || preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', $name) !== 1
            ) {
                throw new TraktApiException(
                    'Refusing Trakt request: outbound header rejected (name "'
                    . self::redactForMessage($name) . '")'
                );
            }

            if (!is_string($value) && !is_int($value) && !is_float($value)) {
                throw new TraktApiException(
                    'Refusing Trakt request: outbound header rejected (name "'
                    . self::redactForMessage($name) . '", non-scalar value)'
                );
            }

            $value = (string) $value;

            if (
                strlen($value) > self::MAX_HEADER_VALUE_LENGTH
                || preg_match('/[^\x20-\x7E\x09\x80-\xFF]/', $value) === 1
            ) {
                // Values are never echoed: the rejected material is often
                // exactly the secret the transport was about to send.
                throw new TraktApiException(
                    'Refusing Trakt request: outbound header rejected (name "'
                    . self::redactForMessage($name) . '", illegal or overlong value)'
                );
            }
        }
    }

    /**
     * Sanitise a header name for safe embedding in an exception message.
     */
    private static function redactForMessage(string $name): string
    {
        $clean = preg_replace('/[^!#$%&\'*+.^_`|~0-9A-Za-z-]/', '?', $name);

        return substr((string) $clean, 0, 64);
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
     *        normalises to this shape via CURLOPT_HEADERFUNCTION (curlHeaderSink
     *        keeps the FIRST occurrence of a duplicated header); the async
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
     * cURL header-callback sink (phlix-trakt-051, S-trakt-047): record one
     * entry per response header line, keeping the FIRST occurrence when a
     * peer or proxy duplicates a header. Names are matched case-
     * insensitively (HTTP header names are case-insensitive), so a second
     * `retry-after` after a `Retry-After` line is dropped, not overwritten.
     * This is the law the async transport already satisfies by taking
     * element 0 of the array-valued header map — before this sink, cURL
     * last-wins while async first-wins, and a proxy-injected duplicate
     * Retry-After pair steered the two transports to different hints.
     *
     * @param array<string, string> $responseHeaders Accumulated name => value
     *        map, by reference.
     * @param array<string, true> $seenNames Lower-cased names already
     *        recorded, by reference.
     * @param string $line A single header line as cURL delivers it
     */
    private static function curlHeaderSink(array &$responseHeaders, array &$seenNames, string $line): void
    {
        $header = self::parseHeaderLine($line);
        if ($header === null) {
            return;
        }

        $key = strtolower($header[0]);
        if (isset($seenNames[$key])) {
            return;
        }

        $seenNames[$key] = true;
        $responseHeaders[$header[0]] = $header[1];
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
     * Both RFC 9110 shapes are understood: the delay-seconds form, and the
     * HTTP-date form (phlix-trakt-054, S-trakt-047) parsed strictly via
     * {@see self::retryAfterFromHttpDate()} and turned into the seconds
     * between now and that instant. Before this, an HTTP-date value was
     * non-numeric and mapped to 0 (retry immediately) — the law silently
     * mis-honored. Trakt itself sends seconds. Negative deltas and negative
     * delays are clamped to 0 and values above {@see self::MAX_RETRY_AFTER_SEC}
     * to that cap (S-trakt-010): the int cast saturates at PHP_INT_MAX on an
     * oversized header, and the window arithmetic downstream must never see a
     * hint that overflows it.
     *
     * @param array<string, string|int|array{0: string|int}> $headers Header map
     *
     * @return int Seconds to wait before retrying; 0 when the header is
     *              missing, unparseable, or in the past, at most the cap.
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

            $value = trim((string) $value);

            if (is_numeric($value)) {
                return min(max(0, (int) $value), self::MAX_RETRY_AFTER_SEC);
            }

            return min(max(0, self::retryAfterFromHttpDate($value)), self::MAX_RETRY_AFTER_SEC);
        }

        return 0;
    }

    /**
     * HTTP-date Retry-After (RFC 9110 / IMF-fixdate) as seconds from now.
     *
     * Parses strictly against {@see \DateTimeInterface::RFC7231}
     * ('Wed, 21 Oct 2015 07:28:00 GMT') and accepts only a value that
     * round-trips back to the same bytes: PHP's format parser tolerates
     * rolled-over days (day 32 becomes next month) and weekday names that
     * contradict the date, and both are malformed headers, not hints —
     * they yield 0 like any other junk. A past date is "retry now": 0.
     *
     * @param string $value Trimmed, already-known-non-numeric header value
     *
     * @return int Seconds until the instant (>= 0; past instants and parse
     *             failures give 0). Clamping to the cap is the caller's.
     */
    private static function retryAfterFromHttpDate(string $value): int
    {
        $date = \DateTimeImmutable::createFromFormat(
            \DateTimeInterface::RFC7231,
            $value,
            new \DateTimeZone('GMT')
        );

        if ($date === false || $date->format(\DateTimeInterface::RFC7231) !== $value) {
            return 0;
        }

        return $date->getTimestamp() - time();
    }
}
