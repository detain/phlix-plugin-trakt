<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Common\Http\EventLoopTls;
use Phlix\Common\Runtime\WorkerContext;
use Phlix\Plugins\Scrobbler\Trakt\HttpClient;
use Phlix\Plugins\Scrobbler\Trakt\RemoteText;
use Phlix\Plugins\Scrobbler\Trakt\TraktApiException;
use Phlix\Plugins\Scrobbler\Trakt\TraktAuthenticationException;
use Phlix\Plugins\Scrobbler\Trakt\TraktRateLimitException;
use PHPUnit\Framework\TestCase;
use Workerman\Http\Client;
use Workerman\Http\Response;

/**
 * Coverage for HttpClient::requestAsync() — the cooperative-wait async branch.
 *
 * The Workerman classes are host-supplied by phlix-server, so the stubs under
 * tests/stubs/Workerman/ drive the branch deterministically (no network, no
 * swoole needed).
 *
 * phlix-trakt-001 retired the former "real-wire" pair (a local swoole socket
 * server + Client::$realIo round trip) from this file: both transports in
 * src/HttpClient.php enforce HTTPS-only (requestAsync refuses http:// URLs;
 * the cURL path pins CURLOPT_PROTOCOLS=CURLPROTO_HTTPS), so a plain-HTTP
 * local round trip was structurally unpassable, and enabling swoole
 * coroutines inside the default Unit scan killed the php process outright on
 * swoole hosts ('Premature end of PHP process'). Genuine over-the-wire
 * coverage lives in tests/Network (live HTTPS against httpbin.org).
 *
 * PG-125 reworked the branch gate: the async transport is chosen only when
 * the host helpers report a running event loop INSIDE a coroutine and the URL
 * is not https-under-the-Swoole-loop. Those helpers (WorkerContext,
 * EventLoopTls) are flag-driven stubs registered by tests/bootstrap.php, so
 * setUp turns the cooperative context on for this file and tearDown resets
 * every flag — later cURL-path tests in other files stay unaffected.
 */
final class HttpClientAsyncTest extends TestCase
{
    /**
     * trakt-034 (S-trakt-033): the async leg reads the operator proxy env
     * per dial, so quarantine it file-wide — a host export must never flip
     * the no-proxy pins and one test's value must never leak into the next.
     *
     * @var array<string, string|false>
     */
    private array $envSnapshot = [];

    protected function setUp(): void
    {
        // Force the async branch: the gate (asyncTransportUsable) requires a
        // live loop + coroutine context and no Swoole-TLS stall.
        WorkerContext::$eventLoopRunning = true;
        WorkerContext::$inCoroutine = true;
        EventLoopTls::$swooleLoopActive = false;
        Client::reset();

        $this->envSnapshot = [];
        $name = HttpClient::PROXY_ENV_VAR;
        $this->envSnapshot[$name] = getenv($name);
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }

    protected function tearDown(): void
    {
        // Critical: reset the gate flags and the stub statics, otherwise
        // later tests in other files would take the async path and break.
        WorkerContext::$eventLoopRunning = false;
        WorkerContext::$inCoroutine = false;
        EventLoopTls::$swooleLoopActive = false;
        Client::reset();

        foreach ($this->envSnapshot as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }

            unset($_ENV[$name], $_SERVER[$name]);
        }

        $this->envSnapshot = [];
    }

    // --- PG-125: the gate itself -----------------------------------------------

    /**
     * The production defect shape: a live worker event loop with the call
     * arriving from a non-coroutine Timer callback. The old gate took the
     * async path here and busy-pumped to a false timeout while no socket
     * callback could run; the fixed gate must hand the request to the
     * blocking cURL transport instead (which against this dead local port
     * fails fast and loudly, proving which transport answered).
     */
    public function testLoopMarkerAloneOutsideCoroutineFallsBackToBlockingCurl(): void
    {
        WorkerContext::$inCoroutine = false;

        try {
            (new HttpClient(timeout: 1))->get('https://127.0.0.1:1/pg125');
            $this->fail('Expected the blocking transport to fail fast on the dead port');
        } catch (TraktApiException $e) {
            $this->assertStringContainsString('cURL error:', $e->getMessage());
        }

        $this->assertNull(Client::$lastRequest, 'the async transport must NOT have been used');
    }

    public function testNoEventLoopFallsBackToBlockingCurlEvenInsideCoroutine(): void
    {
        WorkerContext::$eventLoopRunning = false;

        try {
            (new HttpClient(timeout: 1))->get('https://127.0.0.1:1/pg125');
            $this->fail('Expected the blocking transport to fail fast on the dead port');
        } catch (TraktApiException $e) {
            $this->assertStringContainsString('cURL error:', $e->getMessage());
        }

        $this->assertNull(Client::$lastRequest, 'the async transport must NOT have been used');
    }

    /**
     * https while the Swoole loop drives the process stalls async TLS reads
     * (host EventLoopTls) — even in a coroutine such a URL takes blocking
     * cURL; the plain-http sibling URL still reaches the async transport
     * (visible via the HTTPS-only refusal raised from inside requestAsync).
     */
    public function testHttpsUnderSwooleLoopFallsBackWhilePlainHttpStaysAsync(): void
    {
        EventLoopTls::$swooleLoopActive = true;

        try {
            (new HttpClient(timeout: 1))->get('https://127.0.0.1:1/pg125');
            $this->fail('Expected the blocking transport to fail fast on the dead port');
        } catch (TraktApiException $e) {
            $this->assertStringContainsString('cURL error:', $e->getMessage());
        }

        $this->assertNull(Client::$lastRequest);

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessageMatches('/Refusing non-HTTPS async request/');

        (new HttpClient(timeout: 1))->get('http://api.trakt.tv/users/me');
    }

    /**
     * PG-125 pooling: one client per TLS peer host, reused across requests —
     * never a fresh construction per round trip.
     */
    public function testAsyncClientsArePooledPerHostNotPerRequest(): void
    {
        $client = new HttpClient(timeout: 1);
        foreach (['https://api.trakt.tv/users/me', 'https://api.trakt.tv/users/watched'] as $url) {
            Client::$responses[$url] = ['status' => 200, 'headers' => [], 'body' => '[]'];
            $client->get($url);
        }
        $this->assertSame(1, Client::$constructs, 'same host must reuse the pooled client');

        Client::$responses['https://login.trakt.tv/oauth/token'] = [
            'status' => 200,
            'headers' => [],
            'body' => '{}',
        ];
        $client->get('https://login.trakt.tv/oauth/token');
        $this->assertSame(2, Client::$constructs, 'a distinct TLS peer gets its own pooled client');
    }

    /**
     * The pooled client is built exactly once per instance and must carry the
     * strict TLS context on every peer host it serves.
     */
    public function testPooledClientCarriesStrictTlsContextForItsPeerHost(): void
    {
        Client::$responses['https://login.trakt.tv/oauth/token'] = [
            'status' => 200,
            'headers' => [],
            'body' => '{}',
        ];

        (new HttpClient(timeout: 1))->get('https://login.trakt.tv/oauth/token');

        $ssl = Client::$lastConfig['context']['ssl'] ?? null;
        $this->assertIsArray($ssl);
        $this->assertSame('login.trakt.tv', $ssl['peer_name'], 'peer_name must follow the request host');
    }

    /**
     * TRK-2: the effective async TLS context is strict and redirects are
     * killed explicitly. trakt-013 (S-trakt-013): the kill is the
     * vendor-parsed per-request 'allow_redirects' => ['max' => 0] option —
     * the client-level 'max_redirect' key it replaces was never read by
     * workerman/http-client, so its presence here would be a dead second
     * pin pretending to guard the bearer law.
     */
    public function testAsyncTransportPinsStrictTlsContextAndKillsRedirects(): void
    {
        Client::$responses['https://api.trakt.tv/users/me'] = [
            'status' => 200,
            'headers' => [],
            'body' => '{}',
        ];

        (new HttpClient(timeout: 1))->get('https://api.trakt.tv/users/me');

        $ssl = Client::$lastConfig['context']['ssl'] ?? null;
        $this->assertIsArray($ssl);
        $this->assertTrue($ssl['verify_peer']);
        $this->assertTrue($ssl['verify_peer_name']);
        $this->assertFalse($ssl['allow_self_signed']);
        $this->assertSame('api.trakt.tv', $ssl['peer_name']);
        $this->assertArrayNotHasKey(
            'max_redirect',
            Client::$lastConfig,
            'the dead client-level key must not come back (trakt-013)'
        );
        $this->assertArrayNotHasKey(
            'max_redirect',
            Client::$lastRequest['options'],
            'the dead per-request key must not come back (trakt-013)'
        );
        $this->assertSame(
            ['max' => 0],
            Client::$lastRequest['options'][HttpClient::ASYNC_ALLOW_REDIRECTS_OPTION] ?? null,
            'every async request must carry the vendor-parsed redirect kill'
        );
    }

    /**
     * trakt-013 (S-trakt-013): vendor-constant bump guard. The bearer law
     * ("the access token must never ride a redirect") is enforced by ONE
     * option name, and the original enforcement died exactly that way: the
     * key we passed ('max_redirect') existed nowhere in the vendored
     * workerman/http-client, so the option was silently dead and the vendor
     * default (follow up to 5 redirects) stayed in force. This test extracts
     * the redirect-budget key from the vendored Request.php and pins our
     * constant to it — a vendor rename or a key that stops being consumed in
     * getMaxRedirects() reddens this guard BEFORE the option can become dead
     * code a second time. Located like WorkermanStubSignatureGuardTest:
     * PHLIX_UPSTREAM_VENDOR or the sibling phlix-server checkout; the CI
     * coroutine leg runs it with --fail-on-skipped.
     */
    public function testRedirectKillOptionNameIsPinnedToVendorSource(): void
    {
        $requestPhp = $this->upstreamHttpVendorRequestFile();

        $vendorSource = (string) file_get_contents($requestPhp);

        // Shape 1: the vendor's own default option array declares the
        // redirect budget as topKey => [ subKey => <int> ].
        $this->assertSame(
            1,
            preg_match(
                '/protected\s+array\s+\$options\s*=\s*\[\s*\'([a-zA-Z_]+)\'\s*=>\s*\[\s*\'([a-zA-Z_]+)\'\s*=>\s*[0-9]+/s',
                $vendorSource,
                $declared
            ),
            'workerman/http-client Request.php no longer declares a parseable redirect-budget default —'
            . ' the option name our bearer law rides on has drifted; re-read the vendor before trusting it'
        );

        // Shape 2: that key is actually CONSUMED by the redirect budget check.
        $this->assertMatchesRegularExpression(
            '/function\s+getMaxRedirects\b.*?\$options\[\'' . preg_quote($declared[1], '/') . '\'\]\[\'' . preg_quote($declared[2], '/') . '\'\]/s',
            $vendorSource,
            "the vendor declares '{$declared[1]}' but getMaxRedirects() no longer reads it — the key is"
            . ' decoration, not enforcement, and passing it would repeat the trakt-013 dead-option defect'
        );

        // Our constant IS the vendor key, and our sub-key IS the vendor sub-key.
        $this->assertSame($declared[1], HttpClient::ASYNC_ALLOW_REDIRECTS_OPTION);
        $this->assertSame('max', $declared[2]);

        // And the dead name must not reappear in production code: strip the
        // comments (the docblocks legitimately cite the retired key as the
        // lesson) and scan the code itself, same technique as
        // testAsyncDeadlineIsMonotonic() uses against 'microtime'.
        $srcCode = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/HttpClient.php');
        $srcCodeOnly = (string) preg_replace('#/\*.*?\*/|//[^\r\n]*|\#[^\r\n]*#s', '', $srcCode);
        $this->assertStringNotContainsString(
            'max_redirect',
            $srcCodeOnly,
            "'max_redirect' is a key the vendor never reads — it must live only in the docblock lesson,"
            . ' never in code (trakt-013)'
        );
    }

    private function upstreamHttpVendorRequestFile(): string
    {
        $candidates = [];

        $env = getenv('PHLIX_UPSTREAM_VENDOR');
        if (is_string($env) && $env !== '') {
            $candidates[] = $env;
        }
        // Sibling checkout of the host, as it sits in the estate workspace.
        $candidates[] = \dirname(__DIR__, 3) . '/phlix-server/vendor';

        foreach ($candidates as $dir) {
            $file = realpath($dir . '/workerman/http-client/src/Request.php');
            if ($file !== false && is_file($file)) {
                return $file;
            }
        }

        $this->markTestSkipped(
            'no upstream workerman/http-client vendor tree reachable (set PHLIX_UPSTREAM_VENDOR or check'
            . ' out phlix-server beside this plugin); the CI coroutine leg of S-trakt-028 provides one.'
        );
    }

    /**
     * PG-144: a response body past the ceiling is refused LOUDLY before it
     * reaches the parser — a hostile or proxy-swollen answer must not be
     * handed to json_decode and echoed onward.
     */
    public function testOversizedAsyncBodyIsRefusedLoudly(): void
    {
        Client::$responses['https://api.trakt.tv/users/me'] = [
            'status' => 200,
            'headers' => [],
            'body' => str_repeat('a', HttpClient::MAX_RESPONSE_BYTES + 1),
        ];

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessageMatches('/larger than the 4 MiB ceiling \(4194304 bytes\)/');

        (new HttpClient(timeout: 1))->get('https://api.trakt.tv/users/me');
    }

    // --- deterministic: async branch, no network, no swoole required ---------

    public function testRequestTakesAsyncBranchWhenEventLoopIsRunning(): void
    {
        Client::$responses['https://api.trakt.tv/users/me'] = [
            'status' => 200,
            'headers' => [],
            'body' => '{"ok":true}',
        ];

        $result = (new HttpClient(timeout: 1))->get('https://api.trakt.tv/users/me');

        $this->assertSame(['ok' => true], $result);
        $this->assertNotNull(Client::$lastRequest, 'the async transport must have been used');
        $this->assertSame('https://api.trakt.tv/users/me', Client::$lastRequest['url']);
        $this->assertSame('GET', Client::$lastRequest['options']['method']);
    }

    /**
     * M-TRAKT-11 (secaudit #4): the async transport carried Bearer +
     * client_secret over a TLS context that the vendored workerman/http-client
     * pool defaults to verify_peer=false / allow_self_signed=true, while the
     * cURL fallback pinned CURLOPT_SSL_VERIFYPEER + VERIFYHOST=2 + HTTPS-only
     * protocols. Both transports must now enforce verification: requestAsync()
     * passes an explicit strict ssl context (hub 519c0c0 idiom) plus the SNI
     * peer_name taken from the request URL.
     */
    public function testAsyncClientIsConstructedWithStrictTlsContext(): void
    {
        Client::$responses['https://api.trakt.tv/users/me'] = [
            'status' => 200,
            'headers' => [],
            'body' => '{"ok":true}',
        ];

        (new HttpClient(timeout: 1))->get('https://api.trakt.tv/users/me');

        $this->assertNotNull(Client::$lastConfig, 'the async transport must have been used');
        $ssl = Client::$lastConfig['context']['ssl'] ?? null;
        $this->assertIsArray($ssl, 'requestAsync must pass an explicit stream context');
        $this->assertTrue($ssl['verify_peer'], 'peer certificates must be verified (no trust-on-first-use)');
        $this->assertTrue($ssl['verify_peer_name'], 'the certificate hostname must be verified');
        $this->assertFalse($ssl['allow_self_signed'], 'self-signed CAs must be rejected (cURL path rejects them too)');
        $this->assertTrue($ssl['SNI_enabled'], 'SNI must be sent');
        $this->assertSame('api.trakt.tv', $ssl['peer_name'], 'peer_name must pin the SNI/verification hostname');
    }

    /**
     * M-TRAKT-11: the async path must mirror the cURL HTTPS-only protocol pin
     * (CURLOPT_PROTOCOLS) — a non-https URL is a hard error, never cleartext
     * transit of the bearer token.
     */
    public function testAsyncTransportRefusesNonHttpsUrls(): void
    {
        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessageMatches('/HTTPS/');

        (new HttpClient(timeout: 1))->get('http://api.trakt.tv/users/me');
    }

    public function testAsyncGetSuccessDecodesJsonBody(): void
    {
        Client::$responses['https://api.trakt.tv/movies/1'] = [
            'status' => 200,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => '{"id":1,"title":"Arrival"}',
        ];

        $result = (new HttpClient(timeout: 1))->get('https://api.trakt.tv/movies/1');

        $this->assertSame(['id' => 1, 'title' => 'Arrival'], $result);
    }

    public function testAsyncPostSendsJsonEncodedBody(): void
    {
        Client::$responses['https://api.trakt.tv/sync/history'] = [
            'status' => 200,
            'headers' => [],
            'body' => '{"added":1}',
        ];

        $result = (new HttpClient(timeout: 1))->post(
            'https://api.trakt.tv/sync/history',
            ['movies' => [['ids' => ['trakt' => 1]]]]
        );

        $this->assertSame(['added' => 1], $result);
        $this->assertNotNull(Client::$lastRequest);
        $this->assertSame('POST', Client::$lastRequest['options']['method']);
        $this->assertSame('{"movies":[{"ids":{"trakt":1}}]}', Client::$lastRequest['options']['data']);
    }

    /**
     * TRK-7: the async path used to substitute '' for an unencodable body
     * and send it anyway. It must now throw before any client is built or
     * any request dispatched.
     */
    public function testAsyncUnencodablePostBodyFailsBeforeSend(): void
    {
        Client::$responses['https://api.trakt.tv/sync/history'] = [
            'status' => 200,
            'headers' => [],
            'body' => '{"added":1}',
        ];

        try {
            (new HttpClient(timeout: 1))->post(
                'https://api.trakt.tv/sync/history',
                ['movies' => [['title' => "bad \xB1\x31 utf8"]]]
            );
            $this->fail('Expected TraktApiException for an unencodable body');
        } catch (TraktApiException $e) {
            $this->assertStringStartsWith('Request body could not be JSON-encoded:', $e->getMessage());
        }

        $this->assertNull(Client::$lastRequest, 'nothing may be dispatched');
        $this->assertSame(0, Client::$constructs, 'no client built for a doomed request');
    }

    public function testAsyncUnauthorizedThrowsAuthenticationException(): void
    {
        Client::$responses['https://api.trakt.tv/users/me'] = [
            'status' => 401,
            'headers' => [],
            'body' => '',
        ];

        $client = new HttpClient(timeout: 1);

        $this->expectException(TraktAuthenticationException::class);
        $client->get('https://api.trakt.tv/users/me');
    }

    public function testAsyncRateLimitedReadsRetryAfterHeader(): void
    {
        Client::$responses['https://api.trakt.tv/movies/popular'] = [
            'status' => 429,
            'headers' => ['Retry-After' => '30'],
            'body' => '{"error":"slow down"}',
        ];

        $client = new HttpClient(timeout: 1);

        try {
            $client->get('https://api.trakt.tv/movies/popular');
            $this->fail('Expected TraktRateLimitException');
        } catch (TraktRateLimitException $e) {
            $this->assertSame('slow down', $e->getMessage());
            $this->assertSame(429, $e->getCode());
            $this->assertSame(30, $e->retryAfter);
        }
    }

    public function testAsyncGenericServerErrorThrowsApiException(): void
    {
        Client::$responses['https://api.trakt.tv/movies/popular'] = [
            'status' => 500,
            'headers' => [],
            'body' => '',
        ];

        $client = new HttpClient(timeout: 1);

        try {
            $client->get('https://api.trakt.tv/movies/popular');
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertSame('HTTP 500', $e->getMessage());
            $this->assertSame(500, $e->getCode());
            $this->assertNotInstanceOf(TraktRateLimitException::class, $e);
        }
    }

    public function testAsyncTransportErrorSurfacesAsApiException(): void
    {
        Client::$error = new \RuntimeException('Connection refused');

        $client = new HttpClient(timeout: 1);

        try {
            $client->get('https://api.trakt.tv/unreachable');
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertStringStartsWith('HTTP error:', $e->getMessage());
        }
    }

    /**
     * trakt-072 (CONV-008): the transport error text is chosen by whatever
     * answered on the wire (or by the vendor library describing it), so it
     * crosses the RemoteText boundary before riding into the exception
     * message — control bytes and invisibles stripped, length cut with the
     * honest marker, and the local 'HTTP error: ' prefix kept whole.
     */
    public function testAsyncTransportErrorIsBoundedNotEchoedRaw(): void
    {
        Client::$error = new \RuntimeException("remote\x1b[31m " . str_repeat('x', 900) . "\u{202E}tail");

        $client = new HttpClient(timeout: 1);

        try {
            $client->get('https://api.trakt.tv/unreachable');
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $message = $e->getMessage();
            $this->assertStringStartsWith('HTTP error: remote[31m ', $message);
            $this->assertStringEndsWith(RemoteText::MARKER, $message);
            $this->assertStringNotContainsString("\x1b", $message, 'ESC must not survive the transport boundary');
            $this->assertStringNotContainsString("\u{202E}", $message, 'RLO must not survive the transport boundary');
            // The prefix is LOCAL and never counts against the remote budget:
            // the remote part alone is cut to MAX_MESSAGE_CHARS.
            $remotePart = substr($message, strlen('HTTP error: '));
            $this->assertSame(
                RemoteText::MAX_MESSAGE_CHARS + mb_strlen(RemoteText::MARKER, 'UTF-8'),
                mb_strlen($remotePart, 'UTF-8')
            );
        }
    }

    /**
     * trakt-072: a short, honest transport error passes through the new
     * boundary byte-identical — the existing verbatim-message pins (e.g.
     * testAsyncTransportErrorSurfacesAsApiException) stay true.
     */
    public function testAsyncTransportErrorShortMessageIsUntouched(): void
    {
        Client::$error = new \RuntimeException('Connection refused');

        $client = new HttpClient(timeout: 1);

        try {
            $client->get('https://api.trakt.tv/unreachable');
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertSame('HTTP error: Connection refused', $e->getMessage());
        }
    }

    public function testAsyncTimeoutSurfacesAsApiException(): void
    {
        Client::$neverRespond = true;

        $client = new HttpClient(timeout: 1);

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessage('HTTP request timed out after 1s');

        $client->get('https://api.trakt.tv/slow');
    }

    /**
     * trakt-052 (S-trakt-048): a timed-out wait poisons its own continuation.
     * The vendor has no per-request cancel, so the pooled request is still
     * live when the deadline expires — what the waiter CAN do is refuse to
     * let a late callback fire into the dead call. Drive the exact defect
     * shape: timeout, then deliver a success and an error through the
     * callbacks the stub recorded. Both must be counted ghost arrivals and
     * neither may mutate the (already-returned) call's state; the observable
     * is the latch counter, reached by reflection per the repo's test law.
     */
    public function testPostTimeoutCallbacksCannotFireIntoDeadContinuation(): void
    {
        Client::$neverRespond = true;

        $client = new HttpClient(timeout: 1);

        try {
            $client->get('https://api.trakt.tv/slow');
            $this->fail('Expected the async wait to time out');
        } catch (TraktApiException $e) {
            $this->assertStringContainsString('timed out after 1s', $e->getMessage());
        }

        $options = Client::$lastRequest['options'] ?? null;
        $this->assertIsArray($options, 'the stub must have recorded the abandoned request');

        // The ghost arrivals: late success, then late error. Neither may
        // resurrect the call — the latch must swallow both and count them.
        ($options['success'])(new Response(200, [], '{"ghost":true}'));
        ($options['error'])(new \RuntimeException('late ghost'));

        $counter = (new \ReflectionProperty(HttpClient::class, 'abandonedAsyncCallbacks'));
        $counter->setAccessible(true);
        $this->assertSame(
            2,
            $counter->getValue($client),
            'every post-timeout callback must be counted as a refused ghost arrival'
        );
    }

    /**
     * trakt-052 (S-trakt-048), second poison: the timed-out call's pooled
     * client is dropped, so the connection the abandoned request rides can
     * never be recycled into a LATER call's slot. Proof shape: one host, one
     * client built, timeout, then a successful request to the SAME host must
     * construct a fresh client (constructs 1 -> 2) instead of reusing the
     * poisoned one.
     */
    public function testTimedOutWaiterEvictsThePooledClientForItsPeer(): void
    {
        Client::$neverRespond = true;

        $client = new HttpClient(timeout: 1);

        try {
            $client->get('https://api.trakt.tv/slow');
            $this->fail('Expected the async wait to time out');
        } catch (TraktApiException $e) {
            $this->assertStringContainsString('timed out after 1s', $e->getMessage());
        }

        $this->assertSame(1, Client::$constructs, 'one client built for the timed-out request');

        // Same peer, now with a live stub answer: the eviction means this
        // request must NOT reuse the abandoned client.
        Client::$neverRespond = false;
        Client::$responses['https://api.trakt.tv/users/me'] = [
            'status' => 200,
            'headers' => [],
            'body' => '{"ok":true}',
        ];

        $this->assertSame(['ok' => true], $client->get('https://api.trakt.tv/users/me'));
        $this->assertSame(
            2,
            Client::$constructs,
            'a timed-out request must poison its peer slot — the next call builds a fresh client'
        );
    }

    /**
     * trakt-053 (S-trakt-048): the async client-level config carries an
     * explicit connect-phase bound alongside the transfer timeout, mirroring
     * the cURL leg's CURLOPT_CONNECTTIMEOUT law — the same min() shape, so a
     * short total timeout still shortens connect and a long one is capped at
     * CONNECT_TIMEOUT_SECONDS.
     */
    public function testAsyncClientCarriesConnectTimeoutAlongsideTransfer(): void
    {
        Client::$responses['https://api.trakt.tv/users/me'] = [
            'status' => 200,
            'headers' => [],
            'body' => '{}',
        ];

        (new HttpClient(timeout: 1))->get('https://api.trakt.tv/users/me');

        $this->assertArrayHasKey(
            HttpClient::ASYNC_CONNECT_TIMEOUT_OPTION,
            Client::$lastConfig,
            'the async leg must bound the connect phase explicitly (trakt-053)'
        );
        $this->assertSame(1, Client::$lastConfig[HttpClient::ASYNC_CONNECT_TIMEOUT_OPTION]);
        $this->assertLessThanOrEqual(
            Client::$lastConfig['timeout'],
            Client::$lastConfig[HttpClient::ASYNC_CONNECT_TIMEOUT_OPTION],
            'connect must never exceed the total request budget (same law as curlBaseOptions)'
        );

        // The default 15 s client gets the capped 10 s connect bound.
        Client::reset();
        Client::$responses['https://api.trakt.tv/users/me'] = [
            'status' => 200,
            'headers' => [],
            'body' => '{}',
        ];
        (new HttpClient())->get('https://api.trakt.tv/users/me');
        $this->assertSame(
            HttpClient::CONNECT_TIMEOUT_SECONDS,
            Client::$lastConfig[HttpClient::ASYNC_CONNECT_TIMEOUT_OPTION]
        );
    }

    /**
     * trakt-053 (S-trakt-048): vendor-constant bump guard, same shape as
     * testRedirectKillOptionNameIsPinnedToVendorSource and for the same
     * reason — the trakt-013 lesson is that a key the vendor never reads is
     * decoration, not enforcement. Extract 'connect_timeout' from the
     * vendored ConnectionPool.php and pin BOTH its declaration in the
     * options default and its consumption in closeTimeoutConnection()
     * against our constant.
     */
    public function testConnectTimeoutOptionNameIsPinnedToVendorSource(): void
    {
        $poolPhp = $this->upstreamHttpVendorConnectionPoolFile();

        $vendorSource = (string) file_get_contents($poolPhp);

        // Shape 1: the pool's own option defaults declare the connect bound.
        $this->assertMatchesRegularExpression(
            '/\'connect_timeout\'\s*=>/',
            $vendorSource,
            'workerman/http-client ConnectionPool no longer declares a connect_timeout default —'
            . ' the option name our connect bound rides on has drifted; re-read the vendor'
        );

        // Shape 2: closeTimeoutConnection() actually CONSUMES it.
        $this->assertMatchesRegularExpression(
            '/function\s+closeTimeoutConnection\b.*?\$this->options\[\'connect_timeout\'\]/s',
            $vendorSource,
            "the vendor declares 'connect_timeout' but closeTimeoutConnection() no longer reads"
            . ' it — the key is decoration, not enforcement (trakt-013)'
        );

        // Our constant IS the vendor key.
        $this->assertSame('connect_timeout', HttpClient::ASYNC_CONNECT_TIMEOUT_OPTION);
    }

    /**
     * trakt-034 (S-trakt-033): with no TRAKT_HTTP_PROXY set, the async
     * request carries NO 'proxy' option — the vendor reads
     * $options['proxy'] ?? '', and the option-absent shape is the documented
     * direct-egress default.
     */
    public function testAsyncRequestCarriesNoProxyOptionWhenEnvIsUnset(): void
    {
        Client::$responses['https://api.trakt.tv/users/me'] = [
            'status' => 200,
            'headers' => [],
            'body' => '{}',
        ];

        (new HttpClient(timeout: 1))->get('https://api.trakt.tv/users/me');

        $this->assertArrayNotHasKey(
            HttpClient::ASYNC_PROXY_OPTION,
            Client::$lastRequest['options'],
            'an unset TRAKT_HTTP_PROXY must leave the proxy option absent (trakt-034)'
        );
    }

    /**
     * trakt-034 (S-trakt-033): a set TRAKT_HTTP_PROXY propagates as the
     * vendor's per-request 'proxy' option on every async dial — the
     * option-propagation half of the acceptance. The strict TLS context
     * still rides the client config unchanged: the proxy is a CONNECT
     * tunnel, so peer verification keeps naming api.trakt.tv.
     */
    public function testAsyncRequestHonorsTheOperatorProxyEnv(): void
    {
        putenv(HttpClient::PROXY_ENV_VAR . '=socks5://proxy.internal:1080');

        Client::$responses['https://api.trakt.tv/users/me'] = [
            'status' => 200,
            'headers' => [],
            'body' => '{}',
        ];

        (new HttpClient(timeout: 1))->get('https://api.trakt.tv/users/me');

        $this->assertSame(
            'socks5://proxy.internal:1080',
            Client::$lastRequest['options'][HttpClient::ASYNC_PROXY_OPTION] ?? null,
            'the documented env var must reach the vendor proxy option verbatim'
        );
        $ssl = Client::$lastConfig['context']['ssl'] ?? null;
        $this->assertIsArray($ssl);
        $this->assertTrue($ssl['verify_peer'], 'proxying must not relax peer verification');
        $this->assertSame('api.trakt.tv', $ssl['peer_name']);
    }

    /**
     * trakt-034 (S-trakt-033): vendor-constant bump guard, the trakt-013
     * shape — passing a key the vendor never reads is decoration, not
     * enforcement. Pin that the vendored Request.php actually consumes
     * $this->options['proxy'] (connect() feeds it to ProxyHelper) and that
     * Client.php salts the pool key with the same per-request value, then
     * pin our constant to that name.
     */
    public function testProxyOptionNameIsPinnedToVendorSource(): void
    {
        $requestPhp = $this->upstreamHttpVendorRequestFile();
        $requestSource = (string) file_get_contents($requestPhp);

        // Shape 1: connect() consumes the per-request proxy option through
        // ProxyHelper before the AsyncTcpConnection is built.
        $this->assertMatchesRegularExpression(
            '/function\s+connect\b.*?applyProxyToContext\([^;]*\$this->options\[\'proxy\'\]/s',
            $requestSource,
            "workerman/http-client Request.php no longer feeds options['proxy'] into the connect"
            . ' context — the key our proxy law rides on has drifted; re-read the vendor'
        );

        // Shape 2: the pooled path salts the connection key with the same
        // option, so a proxied connection cannot be recycled into a direct
        // call's slot.
        $clientPhp = $this->upstreamHttpVendorClientFile();
        $clientSource = (string) file_get_contents($clientPhp);
        $this->assertMatchesRegularExpression(
            '/->fetch\([^;]*\$task\[\'options\'\]\[\'proxy\'\]/s',
            $clientSource,
            "workerman/http-client Client.php no longer passes options['proxy'] to"
            . ' ConnectionPool::fetch — proxied and direct connections could share a pool slot'
        );

        // Our constant IS the vendor key.
        $this->assertSame('proxy', HttpClient::ASYNC_PROXY_OPTION);
    }

    private function upstreamHttpVendorClientFile(): string
    {
        $candidates = [];

        $env = getenv('PHLIX_UPSTREAM_VENDOR');
        if (is_string($env) && $env !== '') {
            $candidates[] = $env;
        }
        // Sibling checkout of the host, as it sits in the estate workspace.
        $candidates[] = \dirname(__DIR__, 3) . '/phlix-server/vendor';

        foreach ($candidates as $dir) {
            $file = realpath($dir . '/workerman/http-client/src/Client.php');
            if ($file !== false && is_file($file)) {
                return $file;
            }
        }

        $this->markTestSkipped(
            'no upstream workerman/http-client vendor tree reachable (set PHLIX_UPSTREAM_VENDOR or check'
            . ' out phlix-server beside this plugin); the CI coroutine leg of S-trakt-028 provides one.'
        );
    }

    private function upstreamHttpVendorConnectionPoolFile(): string
    {
        $candidates = [];

        $env = getenv('PHLIX_UPSTREAM_VENDOR');
        if (is_string($env) && $env !== '') {
            $candidates[] = $env;
        }
        // Sibling checkout of the host, as it sits in the estate workspace.
        $candidates[] = \dirname(__DIR__, 3) . '/phlix-server/vendor';

        foreach ($candidates as $dir) {
            $file = realpath($dir . '/workerman/http-client/src/ConnectionPool.php');
            if ($file !== false && is_file($file)) {
                return $file;
            }
        }

        $this->markTestSkipped(
            'no upstream workerman/http-client vendor tree reachable (set PHLIX_UPSTREAM_VENDOR or check'
            . ' out phlix-server beside this plugin); the CI coroutine leg of S-trakt-028 provides one.'
        );
    }

    public function testRequestAsyncPrivateMethodExists(): void
    {
        $reflection = new \ReflectionClass(HttpClient::class);

        $this->assertTrue($reflection->hasMethod('requestAsync'), 'requestAsync must exist');
        $this->assertTrue($reflection->getMethod('requestAsync')->isPrivate());
    }

    /**
     * phlix-trakt-036 (S-trakt-05): the async transport must advertise
     * `Accept-Encoding: identity` so the bytes on the wire equal the bytes
     * that get buffered. Without it a gzip bomb answers small on the wire and
     * explodes past the ceiling after decompression — the ceiling would then
     * police the wrong quantity. The stub client records the built options;
     * the pin is against that record.
     */
    public function testAsyncRequestsDeclareIdentityEncoding(): void
    {
        Client::$responses['https://example.test/api'] = [
            'status' => 200,
            'headers' => ['Content-Type' => ['application/json']],
            'body' => '{"ok":true}',
        ];

        $client = new HttpClient(timeout: 1);

        $decoded = $client->get('https://example.test/api');

        $this->assertSame(['ok' => true], $decoded);

        $this->assertSame(
            'identity',
            Client::$lastRequest['options']['headers']['Accept-Encoding'] ?? null,
            'the async path must pin Accept-Encoding: identity (phlix-trakt-036)'
        );
    }

    /**
     * phlix-trakt-036 (S-trakt-05): a declared Content-Length beyond the
     * ceiling is refused BEFORE the body is touched. True wire-level
     * pre-buffer capping is vendor-unreachable on this path (the client hands
     * back a fully buffered Response — disclosed honestly in the transport
     * docblock); this is the declared-length tripwire.
     */
    public function testAsyncDeclaredOversizeBodyIsRefusedBeforeTheBodyIsRead(): void
    {
        Client::$responses['https://example.test/api'] = [
            'status' => 200,
            'headers' => [
                'Content-Type' => ['text/plain'],
                'Content-Length' => [(string) (HttpClient::MAX_RESPONSE_BYTES + 1)],
            ],
            'body' => 'small',
        ];

        $client = new HttpClient(timeout: 1);

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessage('4 MiB ceiling');

        $client->get('https://example.test/api');
    }

    /**
     * phlix-trakt-031 (S-trakt-05): the async wait deadline must be
     * monotonic. A wall-clock deadline is stretched or truncated by an NTP
     * step; hrtime is immune. Pinned at source level because time is the one
     * input no in-process stub can control honestly.
     */
    public function testAsyncDeadlineIsMonotonic(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/HttpClient.php');

        // Strip comments first: prose may legitimately NAME the retired
        // wall-clock deadline (the docblock cites the lesson); code may not
        // use it.
        $codeOnly = (string) preg_replace(
            '#/\*.*?\*/|//[^\r\n]*|\#[^\r\n]*#s',
            '',
            $source
        );

        $this->assertStringContainsString('hrtime(true)', $source, 'the async wait must run on the monotonic clock');
        $this->assertStringNotContainsString(
            'microtime',
            $codeOnly,
            'no wall-clock deadline may survive in HTTP client code (phlix-trakt-031)'
        );
    }
}
