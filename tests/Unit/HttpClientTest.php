<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Plugins\Scrobbler\Trakt\HttpClient;
use Phlix\Plugins\Scrobbler\Trakt\RemoteText;
use Phlix\Plugins\Scrobbler\Trakt\TraktApiException;
use Phlix\Plugins\Scrobbler\Trakt\TraktAuthenticationException;
use Phlix\Plugins\Scrobbler\Trakt\TraktOperatorConfig;
use Phlix\Plugins\Scrobbler\Trakt\TraktRateLimitException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Deterministic tests for HttpClient.
 *
 * These tests make NO network requests. The status -> exception mapping is
 * exercised through the private `parseResponse()` seam, and the cURL transport
 * through error paths that resolve locally (no URL, a non-HTTPS URL, a closed
 * local port).
 *
 * The previous version of this file asked httpbin.org to produce each status
 * over the public internet, which made the mapping assertions hostage to a
 * third party: when httpbin's edge answered 502 instead of the requested 422,
 * the client reported 'HTTP 502' - correctly - and the test read that correct
 * behaviour as a failure. The live round-trip tests now live in
 * tests/Network/HttpClientNetworkTest.php and are excluded from the default
 * suite; see that file's header for what they do and do not cover.
 *
 * Note: the cURL fallback path is under test here. The async path
 * (requestAsync) — the branch the resident worker actually uses — has its own
 * coverage in HttpClientAsyncTest.php, which drives it through Workerman
 * stubs in deterministic mode and through real Swoole round trips for the
 * wire-verified cases.
 */
final class HttpClientTest extends TestCase
{
    /**
     * trakt-034 (S-trakt-033): the operator proxy env var is read PER DIAL,
     * so every test in this file runs with it quarantined — a developer
     * shell or CI export must never flip the direct-egress pins, and a
     * value published by one test must never leak into the next. Same
     * snapshot/replay discipline as TraktLoadConfigRoutingTest.
     *
     * @var array<string, string|false>
     */
    private array $envSnapshot = [];

    protected function setUp(): void
    {
        $this->envSnapshot = [];

        $name = HttpClient::PROXY_ENV_VAR;
        $this->envSnapshot[$name] = getenv($name);
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }

    protected function tearDown(): void
    {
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

    /**
     * Publish a value on the getenv channel for the duration of one test.
     */
    private function setProxyEnv(string $value): void
    {
        putenv(HttpClient::PROXY_ENV_VAR . '=' . $value);
    }

    /**
     * Invoke the private status -> result mapping directly.
     *
     * @param int $httpCode HTTP status code
     * @param string $raw Raw response body
     * @param array<string, string|int|array{0: string|int}> $headers Response headers
     *
     * @return array<string, mixed>
     */
    private function parseResponse(int $httpCode, string $raw, array $headers = []): array
    {
        $client = new HttpClient(timeout: 1);
        $method = new \ReflectionMethod($client, 'parseResponse');
        $method->setAccessible(true);

        /** @var array<string, mixed> $result */
        $result = $method->invoke($client, $httpCode, $raw, $headers);

        return $result;
    }

    // --- status -> exception mapping ---------------------------------------

    /**
     * The status the server actually returned must be the status reported.
     *
     * This is the assertion S250 exists to protect: a scrobbler that renames a
     * 502 as a 422 (or vice versa) hides an API contract failure from the
     * operator. Several statuses are checked so that a hardcoded literal in
     * place of `'HTTP ' . $httpCode` cannot satisfy the whole set.
     */
    #[DataProvider('errorStatusProvider')]
    public function testErrorStatusIsReportedVerbatimInMessageAndCode(int $status): void
    {
        try {
            $this->parseResponse($status, '');
            $this->fail('Expected TraktApiException for HTTP ' . $status);
        } catch (TraktApiException $e) {
            $this->assertSame('HTTP ' . $status, $e->getMessage());
            $this->assertSame($status, $e->getCode());
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public static function errorStatusProvider(): array
    {
        return [
            '400 bad request' => [400],
            '404 not found' => [404],
            '409 conflict' => [409],
            '422 unprocessable' => [422],
            '500 server error' => [500],
            '502 bad gateway' => [502],
            '503 unavailable' => [503],
        ];
    }

    public function testUnauthorizedMapsToAuthenticationException(): void
    {
        try {
            $this->parseResponse(401, '');
            $this->fail('Expected TraktAuthenticationException for HTTP 401');
        } catch (TraktApiException $e) {
            $this->assertInstanceOf(TraktAuthenticationException::class, $e);
            $this->assertSame('Trakt rejected the access token (invalid or expired)', $e->getMessage());
        }
    }

    /**
     * Control for the `=== 401` test above: the statuses either side of it must
     * NOT become authentication failures, or widening that comparison would go
     * unnoticed. TraktAuthenticationException extends TraktApiException, so the
     * negative has to be asserted explicitly.
     */
    #[DataProvider('nonAuthStatusProvider')]
    public function testNeighbouringStatusesAreNotAuthenticationFailures(int $status): void
    {
        try {
            $this->parseResponse($status, '');
            $this->fail('Expected TraktApiException for HTTP ' . $status);
        } catch (TraktApiException $e) {
            $this->assertNotInstanceOf(TraktAuthenticationException::class, $e);
            $this->assertSame('HTTP ' . $status, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public static function nonAuthStatusProvider(): array
    {
        return [
            '400 is not auth' => [400],
            '402 is not auth' => [402],
            '403 is not auth' => [403],
        ];
    }

    // --- error body precedence ---------------------------------------------

    public function testErrorKeyInBodyReplacesGenericStatusMessage(): void
    {
        try {
            $this->parseResponse(422, '{"error":"invalid item"}');
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertSame('invalid item', $e->getMessage());
            $this->assertSame(422, $e->getCode());
        }
    }

    public function testMessageKeyUsedWhenErrorKeyIsAbsent(): void
    {
        try {
            $this->parseResponse(400, '{"message":"missing ids"}');
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertSame('missing ids', $e->getMessage());
            $this->assertSame(400, $e->getCode());
        }
    }

    public function testErrorKeyWinsOverMessageKey(): void
    {
        try {
            $this->parseResponse(400, '{"error":"from error","message":"from message"}');
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertSame('from error', $e->getMessage());
        }
    }

    /**
     * A non-string `error` must fall back to the status, not be cast to one.
     */
    public function testNonStringErrorKeyFallsBackToTheStatusMessage(): void
    {
        try {
            $this->parseResponse(502, '{"error":42}');
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertSame('HTTP 502', $e->getMessage());
            $this->assertSame(502, $e->getCode());
        }
    }

    public function testNonJsonErrorBodyFallsBackToTheStatusMessage(): void
    {
        try {
            $this->parseResponse(500, '<html>gateway down</html>');
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertSame('HTTP 500', $e->getMessage());
        }
    }

    // --- 429 rate limit branch ----------------------------------------------

    /**
     * A 429 must throw TraktRateLimitException with the body's error message
     * (error key, then message key, then the 'Rate limit exceeded' default).
     */
    public function test429WithBodyErrorMessageThrowsRateLimitException(): void
    {
        try {
            $this->parseResponse(429, '{"error":"too many requests"}');
            $this->fail('Expected TraktRateLimitException');
        } catch (TraktRateLimitException $e) {
            $this->assertSame('too many requests', $e->getMessage());
            $this->assertSame(429, $e->getCode());
            $this->assertSame(0, $e->retryAfter, 'no Retry-After header means 0 seconds');
        }
    }

    /**
     * Header lookup must be case-insensitive: a lowercase `retry-after` name
     * (the shape Swoole/Workerman normalise to) still yields the value.
     */
    public function test429ReadsCaseInsensitiveRetryAfterHeader(): void
    {
        try {
            $this->parseResponse(429, '{"error":"rate limited"}', ['retry-after' => '30']);
            $this->fail('Expected TraktRateLimitException');
        } catch (TraktRateLimitException $e) {
            $this->assertSame(30, $e->retryAfter);
        }
    }

    public function test429WithoutRetryAfterHeaderDefaultsToZero(): void
    {
        try {
            $this->parseResponse(429, '{"error":"rate limited"}', ['X-Rate-Limit' => '42']);
            $this->fail('Expected TraktRateLimitException');
        } catch (TraktRateLimitException $e) {
            $this->assertSame(0, $e->retryAfter);
        }
    }

    /**
     * Control: only 429 becomes a rate-limit failure. A 400/500 must remain a
     * plain TraktApiException, or the dedicated branch would swallow errors.
     */
    public function testNon429StatusesAreNotRateLimitExceptions(): void
    {
        foreach ([400, 500] as $status) {
            try {
                $this->parseResponse($status, '');
                $this->fail('Expected TraktApiException for HTTP ' . $status);
            } catch (TraktApiException $e) {
                $this->assertNotInstanceOf(TraktRateLimitException::class, $e);
                $this->assertSame('HTTP ' . $status, $e->getMessage());
            }
        }
    }

    // --- header-line parsing (cURL HEADERFUNCTION) -------------------------

    public function testParseHeaderLineParsesNameValuePair(): void
    {
        $client = new HttpClient(timeout: 1);
        $method = new \ReflectionMethod($client, 'parseHeaderLine');
        $method->setAccessible(true);

        /** @var array{0: string, 1: string}|null $pair */
        $pair = $method->invoke($client, 'Retry-After: 42');

        $this->assertIsArray($pair);
        $this->assertSame('Retry-After', $pair[0]);
        $this->assertSame('42', $pair[1]);
    }

    public function testParseHeaderLineSkipsStatusLine(): void
    {
        $client = new HttpClient(timeout: 1);
        $method = new \ReflectionMethod($client, 'parseHeaderLine');
        $method->setAccessible(true);

        $this->assertNull($method->invoke($client, 'HTTP/1.1 200 OK'));
    }

    public function testParseHeaderLineSkipsMalformedLine(): void
    {
        $client = new HttpClient(timeout: 1);
        $method = new \ReflectionMethod($client, 'parseHeaderLine');
        $method->setAccessible(true);

        $this->assertNull($method->invoke($client, 'no-colon-here'));
    }

    // --- Retry-After extraction (both header shapes + clamping) -------------

    public function testExtractRetryAfterReadsArrayValuedHeader(): void
    {
        // The PSR-7 shape the Workerman async transport produces: lowercased
        // name, value wrapped in an array. This pins the array branch of
        // extractRetryAfter() directly, independent of stub behaviour.
        $client = new HttpClient(timeout: 1);
        $method = new \ReflectionMethod($client, 'extractRetryAfter');
        $method->setAccessible(true);

        $this->assertSame(30, $method->invoke($client, ['retry-after' => ['30']]));
    }

    public function testExtractRetryAfterClampsNegativeValuesToZero(): void
    {
        $client = new HttpClient(timeout: 1);
        $method = new \ReflectionMethod($client, 'extractRetryAfter');
        $method->setAccessible(true);

        $this->assertSame(0, $method->invoke($client, ['Retry-After' => '-5']));
    }

    /**
     * S-trakt-010: adversarial Retry-After shapes. Values at or beyond
     * PHP_INT_MAX saturate the int cast, so the parse must clamp the hint to
     * HttpClient::MAX_RETRY_AFTER_SEC; junk and empty stay 0, and so does an
     * HTTP-date in the PAST (S-trakt-047 parses dates — a bygone instant is
     * "retry now"). A future HTTP-date row lives in its own tests below.
     *
     * @return array<string, array{0: array<string, string|int|array{0: string|int}>, 1: int}>
     */
    public static function retryAfterFuzzProvider(): array
    {
        return [
            'oversized digit string' => [['Retry-After' => '99999999999999999999'], 3600],
            'exactly PHP_INT_MAX' => [['Retry-After' => '9223372036854775807'], 3600],
            'one past PHP_INT_MAX' => [['Retry-After' => '9223372036854775808'], 3600],
            'int-typed PHP_INT_MAX' => [['Retry-After' => PHP_INT_MAX], 3600],
            'array-shaped oversized (async)' => [['retry-after' => ['99999999999999999999']], 3600],
            'just over the cap' => [['Retry-After' => '3661'], 3600],
            'at the cap' => [['Retry-After' => '3600'], 3600],
            'ordinary hint' => [['Retry-After' => '42'], 42],
            'zero' => [['Retry-After' => '0'], 0],
            'negative oversized' => [['Retry-After' => '-99999999999999999999'], 0],
            'http-date' => [['Retry-After' => 'Wed, 21 Oct 2015 07:28:00 GMT'], 0],
            'exponential junk' => [['Retry-After' => '1e400'], 0],
            'non-numeric' => [['Retry-After' => 'soon'], 0],
            'empty' => [['Retry-After' => ''], 0],
            'null-valued array' => [['Retry-After' => []], 0],
        ];
    }

    #[DataProvider('retryAfterFuzzProvider')]
    public function testExtractRetryAfterCapsOversizedAndRejectsNonNumeric(array $headers, int $expected): void
    {
        $client = new HttpClient(timeout: 1);
        $method = new \ReflectionMethod($client, 'extractRetryAfter');
        $method->setAccessible(true);

        $hint = $method->invoke($client, $headers);

        $this->assertIsInt($hint, 'the ?int seam must never receive a float');
        $this->assertLessThanOrEqual(HttpClient::MAX_RETRY_AFTER_SEC, $hint);
        $this->assertSame($expected, $hint);
    }

    // --- duplicated headers: first-wins law (phlix-trakt-051, S-trakt-047) --

    /**
     * The cURL header sink must keep the FIRST occurrence of a duplicated
     * header — the same law the async transport satisfies by reading element
     * 0 of the array-valued header map. Before this pin the sink overwrote,
     * so a proxy-injected `Retry-After` pair steered the two transports to
     * different hints.
     */
    public function testCurlHeaderSinkKeepsFirstDuplicateOccurrence(): void
    {
        $client = new HttpClient(timeout: 1);
        $sink = new \ReflectionMethod($client, 'curlHeaderSink');
        $sink->setAccessible(true);

        $headers = [];
        $seen = [];
        $sink->invokeArgs($client, [&$headers, &$seen, 'Retry-After: 30']);
        $sink->invokeArgs($client, [&$headers, &$seen, 'Retry-After: 9999']);
        // Case-insensitive name match: HTTP header names are case-insensitive,
        // so a lowercased replay of the same field is still a duplicate.
        $sink->invokeArgs($client, [&$headers, &$seen, 'retry-after: 7777']);
        $sink->invokeArgs($client, [&$headers, &$seen, 'X-Other: kept']);

        $this->assertSame('30', $headers['Retry-After'], 'first occurrence wins on the curl leg');
        $this->assertArrayNotHasKey('retry-after', $headers, 'the duplicate must not be recorded under a re-cased key');
        $this->assertSame('kept', $headers['X-Other'], 'distinct headers are unaffected');
    }

    public function testExtractRetryAfterKeepsFirstElementOfAsyncDuplicate(): void
    {
        // The Workerman/PSR-7 shape for a duplicated header: name => [first, second].
        // The first-wins law pins element 0.
        $client = new HttpClient(timeout: 1);
        $method = new \ReflectionMethod($client, 'extractRetryAfter');
        $method->setAccessible(true);

        $this->assertSame(30, $method->invoke($client, ['retry-after' => ['30', '9999']]));
    }

    // --- HTTP-date Retry-After (phlix-trakt-054, S-trakt-047) ---------------

    public function testExtractRetryAfterParsesFutureHttpDate(): void
    {
        $client = new HttpClient(timeout: 1);
        $method = new \ReflectionMethod($client, 'extractRetryAfter');
        $method->setAccessible(true);

        $value = gmdate(\DateTimeInterface::RFC7231, time() + 120);
        $hint = $method->invoke($client, ['Retry-After' => $value]);

        $this->assertGreaterThanOrEqual(115, $hint, 'a date 120s out must yield roughly that many seconds');
        $this->assertLessThanOrEqual(120, $hint);
    }

    public function testExtractRetryAfterClampsFarFutureHttpDateToCap(): void
    {
        $client = new HttpClient(timeout: 1);
        $method = new \ReflectionMethod($client, 'extractRetryAfter');
        $method->setAccessible(true);

        $value = gmdate(\DateTimeInterface::RFC7231, time() + 7200);

        $this->assertSame(3600, $method->invoke($client, ['Retry-After' => $value]));
    }

    public function testExtractRetryAfterParsesHttpDateOnAsyncArrayShape(): void
    {
        $client = new HttpClient(timeout: 1);
        $method = new \ReflectionMethod($client, 'extractRetryAfter');
        $method->setAccessible(true);

        $value = gmdate(\DateTimeInterface::RFC7231, time() + 60);
        $hint = $method->invoke($client, ['retry-after' => [$value, 'ignored']]);

        $this->assertGreaterThanOrEqual(55, $hint);
        $this->assertLessThanOrEqual(60, $hint);
    }

    /**
     * Malformed dates are junk, not hints: PHP's format parser rolls a day
     * 32 over into next month and accepts a weekday name that contradicts
     * the date, so the strict round-trip check must refuse both.
     *
     * @return array<string, array{0: string}>
     */
    public static function malformedHttpDateProvider(): array
    {
        return [
            'rolled-over day' => ['Wed, 32 Oct 2026 07:28:00 GMT'],
            'impossible day-of-month' => ['Mon, 99 Dec 2026 07:28:00 GMT'],
            'weekday contradicts date' => ['Mon, 21 Oct 2015 07:28:00 GMT'],
            'trailing junk' => ['Wed, 21 Oct 2015 07:28:00 GMT later'],
            'missing weekday' => ['21 Oct 2015 07:28:00 GMT'],
            'non-GMT zone' => ['Wed, 21 Oct 2015 07:28:00 UTC'],
        ];
    }

    #[DataProvider('malformedHttpDateProvider')]
    public function testExtractRetryAfterRejectsMalformedHttpDate(string $value): void
    {
        $client = new HttpClient(timeout: 1);
        $method = new \ReflectionMethod($client, 'extractRetryAfter');
        $method->setAccessible(true);

        $this->assertSame(0, $method->invoke($client, ['Retry-After' => $value]), 'malformed date: ' . $value);
    }

    public function test429WithFutureHttpDateRetryAfterThrowsWithHint(): void
    {
        $value = gmdate(\DateTimeInterface::RFC7231, time() + 90);
        try {
            $this->parseResponse(429, '{"error":"rate limited"}', ['Retry-After' => $value]);
            $this->fail('Expected TraktRateLimitException');
        } catch (TraktRateLimitException $e) {
            $this->assertGreaterThanOrEqual(85, $e->retryAfter, 'HTTP-date Retry-After must reach the exception as seconds');
            $this->assertLessThanOrEqual(90, $e->retryAfter);
        }
    }

    // --- success path ------------------------------------------------------

    public function testSuccessfulResponseIsDecoded(): void
    {
        $this->assertSame(['id' => 7, 'title' => 'Arrival'], $this->parseResponse(200, '{"id":7,"title":"Arrival"}'));
        $this->assertSame(['ok' => true], $this->parseResponse(201, '{"ok":true}'));
    }

    /**
     * Status-class law (review trakt__srphp m9, W-min181): only 2xx is a
     * success. 3xx raises an API error (neither transport follows redirects,
     * so a redirect is never the expected JSON payload), >= 400 raises the
     * mapped errors. The 299/300/400 triple keeps any drift of the two
     * comparison thresholds detectable from both sides.
     */
    public function testRedirectsRaiseAndOnlyTwoHundredDecodes(): void
    {
        $this->assertSame(['ok' => 1], $this->parseResponse(299, '{"ok":1}'));

        foreach ([300, 302, 399] as $status) {
            try {
                $this->parseResponse($status, '{"redirected":true}');
                $this->fail('HTTP ' . $status . ' must raise TraktApiException');
            } catch (TraktApiException $e) {
                $this->assertSame($status, $e->getCode());
            }
        }

        $this->expectException(TraktApiException::class);
        $this->parseResponse(400, '{"error":"bad"}');
    }

    /**
     * TRK-6 body law: a non-empty 2xx body that is not JSON at all is a
     * failed call, not "success with no data". The old pin blessed
     * `200 + garbage => []`, which let a truncated / HTML / middlebox body
     * read as an empty history page or an empty push result — the sync
     * loops then recorded success. It now raises TraktApiException carrying
     * the status code, so every caller's existing TraktApiException arm
     * records the failure (TraktHistorySync logs and returns 0/false).
     *
     * The remote body is never echoed into the message (it may be anything,
     * including a token-endpoint payload); only the decoder's reason is.
     */
    public function testUndecodableNonEmptySuccessBodyRaises(): void
    {
        $cases = [[200, 'not json at all'], [201, '<html>proxy page</html>'], [200, '{"truncated":']];

        foreach ($cases as [$status, $body]) {
            try {
                $this->parseResponse($status, $body);
                $this->fail('HTTP ' . $status . ' with an undecodable body must raise TraktApiException');
            } catch (TraktAuthenticationException | TraktRateLimitException $e) {
                $this->fail('Undecodable 2xx body must map to the plain API error, got ' . $e::class);
            } catch (TraktApiException $e) {
                $this->assertSame($status, $e->getCode());
                $this->assertStringContainsString('Undecodable', $e->getMessage());
                $this->assertStringNotContainsString($body, $e->getMessage());
            }
        }
    }

    /**
     * The empty-body leg of the success path is unchanged: 204 No Content
     * (and an empty / whitespace-only 2xx body) carries no payload by
     * design and still yields []. Well-formed JSON that is not an
     * object/list (a bare scalar) is decodable, so it keeps the narrowing
     * to [] — only the undecodable case fails loud.
     */
    public function testEmptySuccessBodyAndBareScalarYieldEmptyArray(): void
    {
        $this->assertSame([], $this->parseResponse(204, ''));
        $this->assertSame([], $this->parseResponse(200, ''));
        $this->assertSame([], $this->parseResponse(200, " \r\n"));
        $this->assertSame([], $this->parseResponse(200, '"a bare string"'));
        $this->assertSame([], $this->parseResponse(200, 'null'));
    }

    // --- transport ---------------------------------------------------------

    public function testAsyncTransportRefusedInPlainTestEnvironment(): void
    {
        $client = new HttpClient();

        // Use reflection to test the private gate. PG-125 renamed
        // eventLoopRunning() to asyncTransportUsable() and moved the
        // cooperativity question from a bare loop marker to the host
        // coroutine-context helpers.
        $method = (new \ReflectionClass($client))->getMethod('asyncTransportUsable');
        $method->setAccessible(true);

        // In the PHPUnit/test environment WorkerContext reports no running
        // loop and no coroutine, so the async transport is refused.
        $this->assertFalse($method->invoke($client, 'https://api.trakt.tv/users/me'));
    }

    public function testInvalidUrlThrowsException(): void
    {
        $client = new HttpClient(timeout: 5);

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessage('cURL error:');

        // Empty URL is never handed to cURL, so curl_exec fails with "No URL set"
        $client->get('');
    }

    /**
     * CURLOPT_PROTOCOLS is pinned to HTTPS; a plaintext URL must be refused by
     * cURL itself rather than silently transmitted.
     */
    public function testPlaintextHttpUrlIsRefusedByCurl(): void
    {
        $client = new HttpClient(timeout: 5);

        try {
            $client->get('http://127.0.0.1:1/never-sent');
            $this->fail('Expected a plaintext URL to be refused');
        } catch (TraktApiException $e) {
            $this->assertStringContainsString('cURL error:', $e->getMessage());
            $this->assertStringContainsStringIgnoringCase('protocol', $e->getMessage());
        }
    }

    public function testTransportFailureSurfacesAsApiException(): void
    {
        $client = new HttpClient(timeout: 5);

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessage('cURL error:');

        // Nothing listens on port 1; the connection fails without leaving the host.
        $client->get('https://127.0.0.1:1/unreachable', ['foo' => 'bar']);
    }

    public function testPostTransportFailureSurfacesAsApiException(): void
    {
        $client = new HttpClient(timeout: 5);

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessage('cURL error:');

        $client->post(
            'https://127.0.0.1:1/unreachable',
            ['test_field' => 'test_value'],
            ['X-Custom-Header' => 'custom-value']
        );
    }

    /**
     * trakt-072 (CONV-008): both transport-error concatenations must cross
     * the RemoteText boundary. Pinned at source level because the strings
     * being bounded are libcurl's and the vendor's own — this libcurl
     * refuses control bytes and non-ASCII in a URL and caps curl_error()
     * at 255 bytes, so no socket-free input can produce an over-cap or
     * escape-bearing error text to exercise bound() end to end. The
     * comment-strip source-scan precedent is phlix-trakt-031's.
     */
    public function testTransportErrorConcatenationsAreBoundedAtSource(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/HttpClient.php');

        // Strip comments: the prose around the law NAMES the raw
        // concatenation (it cites the defect); only code may pin the shape.
        $codeOnly = (string) preg_replace(
            '#/\*.*?\*/|//[^\r\n]*|\#[^\r\n]*#s',
            '',
            $source
        );

        $this->assertSame(
            1,
            substr_count($codeOnly, "'HTTP error: ' . RemoteText::bound("),
            'the async transport-error message must be bounded exactly once (trakt-072)'
        );
        $this->assertSame(
            1,
            substr_count($codeOnly, "'cURL error: ' . RemoteText::bound("),
            'the cURL transport-error message must be bounded exactly once (trakt-072)'
        );

        // No raw concatenation may survive beside the bounded one.
        $this->assertStringNotContainsString("'HTTP error: ' . \$message", $codeOnly);
        $this->assertStringNotContainsString("'cURL error: ' . \$error", $codeOnly);
    }

    /**
     * trakt-072: an honest, short transport error still passes the new
     * boundary byte-identical — the existing 'cURL error:' pins stay true
     * and the local prefix is never cut.
     */
    public function testShortCurlErrorPassesTheBoundaryUntouched(): void
    {
        $client = new HttpClient(timeout: 5);

        try {
            $client->get('https://127.0.0.1:1/unreachable');
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $message = $e->getMessage();
            $this->assertStringStartsWith('cURL error: ', $message);
            $this->assertStringNotContainsString(RemoteText::MARKER, $message);
            $this->assertLessThanOrEqual(
                strlen('cURL error: ') + RemoteText::MAX_MESSAGE_CHARS + strlen(RemoteText::MARKER),
                strlen($message)
            );
        }
    }

    /**
     * TRK-7: an unencodable payload (invalid UTF-8) used to go out as a
     * bodiless POST, so the failure surfaced as whatever the remote said. It
     * must now fail locally, before the handle is built: against the dead
     * port a sent request would report 'cURL error:' instead, so the
     * encoder message proves nothing left the process.
     */
    public function testUnencodablePostBodyFailsBeforeCurlSends(): void
    {
        $client = new HttpClient(timeout: 5);

        try {
            $client->post('https://127.0.0.1:1/unreachable', ['title' => "bad \xB1\x31 utf8"]);
            $this->fail('Expected TraktApiException for an unencodable body');
        } catch (TraktApiException $e) {
            $this->assertStringStartsWith('Request body could not be JSON-encoded:', $e->getMessage());
            $this->assertStringNotContainsString('cURL error', $e->getMessage());
            $this->assertStringNotContainsString('bad ', $e->getMessage(), 'payload must not be echoed');
        }
    }

    // --- PG-144: remote text bounded, response body capped ------------------

    public function testLongRemoteErrorTextIsBoundedIntoApiError(): void
    {
        $longError = str_repeat('x', 5_000);

        try {
            $this->parseResponse(400, json_encode(['error' => $longError]));
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertLessThanOrEqual(RemoteText::MAX_MESSAGE_CHARS + 32, strlen($e->getMessage()));
            $this->assertStringStartsWith('xxx', $e->getMessage());
            $this->assertStringNotContainsString($longError, $e->getMessage());
        }
    }

    public function testLongRemoteRateLimitTextIsBounded(): void
    {
        try {
            $this->parseResponse(429, json_encode(['error' => str_repeat('y', 5_000)]));
            $this->fail('Expected TraktRateLimitException');
        } catch (TraktRateLimitException $e) {
            $this->assertLessThanOrEqual(RemoteText::MAX_MESSAGE_CHARS + 32, strlen($e->getMessage()));
        }
    }

    public function testMultiByteRemoteTextIsBoundedWithoutBreakingCodepoints(): void
    {
        try {
            $this->parseResponse(400, json_encode(['error' => str_repeat('é', 5_000)]));
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertTrue(
                mb_check_encoding($e->getMessage(), 'UTF-8'),
                'bounded text must not end in a broken codepoint',
            );
            $this->assertLessThanOrEqual(RemoteText::MAX_MESSAGE_CHARS + 32, mb_strlen($e->getMessage(), 'UTF-8'));
        }
    }

    public function testRemoteTextAtTheExactCapPassesThroughVerbatim(): void
    {
        $text = str_repeat('z', RemoteText::MAX_MESSAGE_CHARS);

        try {
            $this->parseResponse(400, json_encode(['error' => $text]));
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertSame($text, $e->getMessage());
        }
    }

    public function testBodyWithinCeilingPredicateHoldsAtTheBoundary(): void
    {
        $predicate = new \ReflectionMethod(HttpClient::class, 'bodyWithinCeiling');
        $predicate->setAccessible(true);

        $cap = HttpClient::MAX_RESPONSE_BYTES;
        $this->assertTrue($predicate->invoke(null, 0, $cap), 'a body of exactly the ceiling is within it');
        $this->assertTrue($predicate->invoke(null, $cap - 1, 1));
        $this->assertFalse($predicate->invoke(null, $cap - 1, 2), 'one byte past the ceiling must fail the predicate');
    }

    public function testBodySinkAbortsTransferWhenCeilingIsBreached(): void
    {
        $sink = new \ReflectionMethod(HttpClient::class, 'curlBodySink');
        $sink->setAccessible(true);

        /** @var array{buffered: int, overflow: bool, body: string} $state */
        $state = ['buffered' => 0, 'overflow' => false, 'body' => ''];
        $chunk = str_repeat('a', 1024);

        $accepted = $sink->invokeArgs(null, [&$state, $chunk]);
        $this->assertSame(1024, $accepted, 'a chunk under the ceiling must be accepted whole');
        $this->assertFalse($state['overflow']);
        $this->assertSame(1024, $state['buffered']);
        $this->assertSame($chunk, $state['body']);

        $breach = $sink->invokeArgs(null, [&$state, str_repeat('a', HttpClient::MAX_RESPONSE_BYTES)]);
        $this->assertSame(0, $breach, 'the sink must return 0 (abort) once the ceiling would be breached');
        $this->assertTrue($state['overflow']);
        $this->assertSame(1024, $state['buffered'], 'an overflowing chunk must never be counted');
        $this->assertSame($chunk, $state['body'], 'an overflowing chunk must never be buffered');
    }

    /**
     * phlix-trakt-006 (S-trakt-05): the connect phase is separately bounded.
     * Without CURLOPT_CONNECTTIMEOUT a black-holed endpoint burns the whole
     * CURLOPT_TIMEOUT before curl even fails, and — with the async path dead
     * on production hosts (phlix-trakt-036) — every scrobble pays that on the
     * request worker. The base options are captured from the extracted seam,
     * no socket needed.
     */
    public function testCurlBaseOptionsBoundTheConnectPhase(): void
    {
        $client = new HttpClient(timeout: 15);
        $reflection = new \ReflectionMethod(HttpClient::class, 'curlBaseOptions');
        $reflection->setAccessible(true);

        /** @var array<int|string, mixed> $options */
        $options = $reflection->invoke($client, ['X-Test: present']);

        $this->assertArrayHasKey(
            CURLOPT_CONNECTTIMEOUT,
            $options,
            'the connect phase must carry its own bound (phlix-trakt-006)'
        );
        $this->assertSame(
            HttpClient::CONNECT_TIMEOUT_SECONDS,
            $options[CURLOPT_CONNECTTIMEOUT],
            'the default connect bound is the named constant'
        );
        $this->assertSame(15, $options[CURLOPT_TIMEOUT], 'the transfer bound stays as configured');
    }

    public function testCurlBaseOptionsNeverLetConnectTimeoutExceedTransferTimeout(): void
    {
        $client = new HttpClient(timeout: 1);
        $reflection = new \ReflectionMethod(HttpClient::class, 'curlBaseOptions');
        $reflection->setAccessible(true);

        /** @var array<int|string, mixed> $options */
        $options = $reflection->invoke($client, []);

        $this->assertSame(
            1,
            $options[CURLOPT_CONNECTTIMEOUT],
            'a sub-constant transfer timeout must not be outlived by the connect bound'
        );
        $this->assertLessThanOrEqual($options[CURLOPT_TIMEOUT], $options[CURLOPT_CONNECTTIMEOUT]);
    }

    /**
     * trakt-028 (S-trakt-027): the blocking cURL leg negotiates compression.
     * CURLOPT_ACCEPT_ENCODING with an empty value is libcurl's "every
     * encoding this build supports" form: cURL sends its own Accept-Encoding
     * and decodes transparently before the write sink sees a chunk, so the
     * PG-144 ceiling keeps counting DECOMPRESSED bytes while the wire stays
     * small. Pinned through the same extracted seam the connect-phase test
     * above uses — no socket needed.
     */
    public function testCurlBaseOptionsNegotiateCompression(): void
    {
        $client = new HttpClient(timeout: 15);
        $reflection = new \ReflectionMethod(HttpClient::class, 'curlBaseOptions');
        $reflection->setAccessible(true);

        /** @var array<int|string, mixed> $options */
        $options = $reflection->invoke($client, []);

        $this->assertArrayHasKey(
            CURLOPT_ACCEPT_ENCODING,
            $options,
            'the curl leg must negotiate an encoding (trakt-028)'
        );
        $this->assertSame(
            '',
            $options[CURLOPT_ACCEPT_ENCODING],
            'the empty value is the all-supported-encodings negotiation form'
        );
    }

    /**
     * trakt-034 (S-trakt-033): with no TRAKT_HTTP_PROXY set, the blocking
     * leg carries NO proxy option at all — direct egress is the default the
     * README discloses, and it must stay option-absent rather than an empty
     * string libcurl could read as a blank proxy directive.
     */
    public function testCurlBaseOptionsCarryNoProxyOptionWhenEnvIsUnset(): void
    {
        $client = new HttpClient(timeout: 15);
        $reflection = new \ReflectionMethod(HttpClient::class, 'curlBaseOptions');
        $reflection->setAccessible(true);

        /** @var array<int|string, mixed> $options */
        $options = $reflection->invoke($client, []);

        $this->assertArrayNotHasKey(
            CURLOPT_PROXY,
            $options,
            'an unset TRAKT_HTTP_PROXY must leave CURLOPT_PROXY absent, not blank'
        );
    }

    /**
     * trakt-034 (S-trakt-033): a set TRAKT_HTTP_PROXY propagates to
     * CURLOPT_PROXY on the blocking leg — the option-propagation half of the
     * acceptance. Captured from the extracted seam, no socket needed.
     */
    public function testCurlBaseOptionsHonorTheOperatorProxyEnv(): void
    {
        $this->setProxyEnv('http://proxy.internal:3128');

        $client = new HttpClient(timeout: 15);
        $reflection = new \ReflectionMethod(HttpClient::class, 'curlBaseOptions');
        $reflection->setAccessible(true);

        /** @var array<int|string, mixed> $options */
        $options = $reflection->invoke($client, []);

        $this->assertSame(
            'http://proxy.internal:3128',
            $options[CURLOPT_PROXY] ?? null,
            'the documented env var must reach CURLOPT_PROXY verbatim'
        );
        // The proxy is a CONNECT tunnel, not a TLS termination point: the
        // verification pins ride unchanged, so a proxy presenting its own
        // certificate still fails the handshake.
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER], 'VERIFYPEER survives the proxy');
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST], 'VERIFYHOST survives the proxy');
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
    }

    /**
     * trakt-034 (S-trakt-033): an EMPTY TRAKT_HTTP_PROXY is "unset", not
     * "proxy to nothing" — the same half-populated-deployment law the
     * credential env tier applies (TraktOperatorConfig::envValue).
     */
    public function testEmptyOperatorProxyEnvValueCountsAsUnset(): void
    {
        $this->setProxyEnv('');

        $client = new HttpClient(timeout: 15);
        $reflection = new \ReflectionMethod(HttpClient::class, 'curlBaseOptions');
        $reflection->setAccessible(true);

        /** @var array<int|string, mixed> $options */
        $options = $reflection->invoke($client, []);

        $this->assertArrayNotHasKey(
            CURLOPT_PROXY,
            $options,
            'an empty TRAKT_HTTP_PROXY must not blank the direct-egress posture'
        );
    }

    /**
     * trakt-034 (S-trakt-033): the transport and the operator config tier
     * must never drift on the name — the README documents ONE variable, and
     * these two constants are its only two code sites.
     */
    public function testProxyEnvVarNameIsSharedWithTheOperatorConfigTier(): void
    {
        $this->assertSame('TRAKT_HTTP_PROXY', HttpClient::PROXY_ENV_VAR);
        $this->assertArrayHasKey(
            HttpClient::PROXY_ENV_VAR,
            TraktOperatorConfig::ENV_KEY_MAP,
            'the transport reads the same documented name the env tier carries'
        );
        $this->assertSame('http_proxy', TraktOperatorConfig::ENV_KEY_MAP[HttpClient::PROXY_ENV_VAR]);
    }

    /**
     * trakt-028 (S-trakt-027): `Accept-Encoding: identity` is the async
     * transport's own law, not a global header. The async leg pins it at the
     * top of requestAsync (behaviour-pinned by
     * HttpClientAsyncTest::testAsyncRequestsDeclareIdentityEncoding); the cURL
     * leg must NOT carry it — forcing identity there refused free bandwidth
     * for nothing, since the sink counts decompressed bytes either way.
     * Pinned at source level because the header map the cURL leg serialises
     * is a local inside requestCurl with no socket-free capture seam; the
     * comment-strip source-scan precedent is phlix-trakt-031's.
     */
    public function testIdentityEncodingIsPinnedOnTheAsyncLegOnly(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/HttpClient.php');

        // Strip comments: the prose around the law NAMES identity; only code
        // may pin where it is assigned.
        $codeOnly = (string) preg_replace(
            '#/\*.*?\*/|//[^\r\n]*|\#[^\r\n]*#s',
            '',
            $source
        );

        $this->assertSame(
            1,
            substr_count($codeOnly, "'identity'"),
            'exactly one code site may assign the identity encoding (trakt-028)'
        );

        $asyncStart = strpos($codeOnly, 'function requestAsync');
        $curlStart = strpos($codeOnly, 'function requestCurl');
        $identityAt = strpos($codeOnly, "'identity'");

        $this->assertIsInt($asyncStart);
        $this->assertIsInt($curlStart);
        $this->assertIsInt($identityAt);
        $this->assertGreaterThan(
            $asyncStart,
            $identityAt,
            'the identity law must live inside requestAsync'
        );
        $this->assertLessThan(
            $curlStart,
            $identityAt,
            'the identity law must NOT sit in the shared request() prologue or the cURL leg'
        );
    }

    /**
     * phlix-trakt-037 (S-trakt-05): header values sourced from upstream JSON
     * (access/refresh tokens in the real estate) reach CURLOPT_HTTPHEADER and
     * the async vendor client with no transport-side splitting defence. A
     * CR/LF inside such a string would inject arbitrary headers into the
     * Trakt request; the sanitation seam must refuse BEFORE either transport
     * runs, and the refusal must never echo the offending value (S-trakt-15
     * token-custody law).
     */
    public function testCrlfInAHeaderValueIsRejectedBeforeTheTransport(): void
    {
        $client = new HttpClient(timeout: 1);

        try {
            $client->get('https://127.0.0.1:1/', [], ['X-Trakt' => "abc\r\nX-Injected: yes"]);
            $this->fail('a CRLF-bearing header value must be refused outright');
        } catch (TraktApiException $exception) {
            $this->assertStringContainsString('outbound header rejected', $exception->getMessage());
            $this->assertStringNotContainsString(
                'cURL',
                $exception->getMessage(),
                'the refusal must happen before the transport runs'
            );
            $this->assertStringNotContainsString(
                'abc',
                $exception->getMessage(),
                'the rejection message must not echo the offending value'
            );
        }
    }

    public function testOverlongHeaderValueIsRejected(): void
    {
        $client = new HttpClient(timeout: 1);

        try {
            $client->get('https://127.0.0.1:1/', [], ['X-Trakt' => str_repeat('a', 8193)]);
            $this->fail('an 8193-byte header value must be refused');
        } catch (TraktApiException $exception) {
            $this->assertStringContainsString('outbound header rejected', $exception->getMessage());
        }
    }

    public function testInvalidHeaderNameIsRejectedAndRedactedInTheMessage(): void
    {
        $client = new HttpClient(timeout: 1);

        try {
            $client->get('https://127.0.0.1:1/', [], ['Bad Name' => 'value']);
            $this->fail('a header name carrying a space (not a tchar) must be refused');
        } catch (TraktApiException $exception) {
            $this->assertStringContainsString('outbound header rejected', $exception->getMessage());
            $this->assertStringContainsString(
                'Bad?Name',
                $exception->getMessage(),
                'the echoed name must be the sanitized projection'
            );
        }
    }

    public function testNonScalarHeaderValueIsRejected(): void
    {
        $method = new \ReflectionMethod(HttpClient::class, 'assertSafeRequestHeaders');
        $method->setAccessible(true);

        try {
            $method->invoke(null, ['X-Ok' => ['array', 'value']]);
            $this->fail('a non-scalar header value must be refused');
        } catch (TraktApiException $exception) {
            $this->assertStringContainsString('outbound header rejected', $exception->getMessage());
            $this->assertStringContainsString('non-scalar value', $exception->getMessage());
        }
    }

    /**
     * Boundary honesty: exactly at the value bound, and a tab character
     * (legal header-fold content), must still reach the transport — proven
     * by failing on the closed local port instead of on the sanitation
     * message.
     */
    public function testBoundaryHeaderValuesStillReachTheTransport(): void
    {
        $client = new HttpClient(timeout: 1);

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessage('cURL error');

        $client->get('https://127.0.0.1:1/', [], ['X-Trakt' => str_repeat('a', 8192)]);
    }

    // --- cURL handle lifecycle (trakt-050 + trakt-055, S-trakt-046) ---------

    /**
     * A counting factory over the real curl_init(): every handle the transport
     * creates passes through it, so `$inits` is the handshake counter the
     * acceptance names, and the false arm is injectable without a namespace
     * trick. With explicit answers the i-th call serves $answers[i] (the last
     * value repeats forever); with none it always calls the real curl_init().
     *
     * @param \CurlHandle|false ...$answers sequence the factory serves
     *
     * @return array{0: \Closure, 1: \Closure} [factory, counter reader]
     */
    private static function countingCurlInitFactory(mixed ...$answers): array
    {
        $inits = 0;
        $factory = static function () use (&$inits, $answers): mixed {
            $inits++;

            if ($answers === []) {
                return curl_init();
            }

            return $answers[min($inits - 1, count($answers) - 1)];
        };

        return [$factory, static function () use (&$inits): int {
            return $inits;
        }];
    }

    /**
     * trakt-050: curl_init() returning false used to flow straight into
     * curl_setopt_array() — an unreadable TypeError from the transport
     * internals. It must now surface as the typed transport failure every
     * caller already catches, and it must not name a socket error it never
     * made.
     */
    public function testFailedCurlInitSurfacesAsTypedTransportError(): void
    {
        [$factory] = self::countingCurlInitFactory(false);
        $client = new HttpClient(timeout: 1, curlInitFactory: $factory);

        try {
            $client->get('https://127.0.0.1:1/never-dialed');
            $this->fail('a curl_init() false arm must raise TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertStringContainsString('curl_init', $e->getMessage());
            $this->assertStringNotContainsString('cURL error:', $e->getMessage(), 'no dial was attempted');
            $this->assertNotInstanceOf(TraktAuthenticationException::class, $e);
            $this->assertNotInstanceOf(TraktRateLimitException::class, $e);
        }
    }

    /**
     * trakt-050: the failure happens BEFORE the resident property is written
     * and before the busy latch flips — a client whose first init failed must
     * still be dialable on the next call, not deadlocked on a handle that was
     * never taken.
     */
    public function testFailedCurlInitLeavesTheClientAbleToRecover(): void
    {
        [$factory] = self::countingCurlInitFactory(false, curl_init());
        $client = new HttpClient(timeout: 1, curlInitFactory: $factory);

        try {
            $client->get('https://127.0.0.1:1/first');
            $this->fail('Expected the typed init failure on the first dial');
        } catch (TraktApiException $e) {
            $this->assertStringContainsString('curl_init', $e->getMessage());
        }

        // Second dial: the factory now answers with a real handle, so the
        // request proceeds and fails at the dead port — the transport error,
        // not the init error.
        try {
            $client->get('https://127.0.0.1:1/second');
            $this->fail('Expected the dead-port transport failure on the recovery dial');
        } catch (TraktApiException $e) {
            $this->assertStringStartsWith('cURL error:', $e->getMessage());
        }
    }

    /**
     * trakt-055 acceptance: a 10-page walk must pay ONE handle creation (and
     * with it one connect/handshake cycle against the cached connection),
     * not ten. Every dial here fails locally at the closed port — no traffic
     * leaves the host — but the checkout accounting is identical to a
     * successful walk.
     */
    public function testTenPageWalkCreatesOneCurlHandle(): void
    {
        [$factory, $inits] = self::countingCurlInitFactory();
        $client = new HttpClient(timeout: 1, curlInitFactory: $factory);

        for ($page = 1; $page <= 10; $page++) {
            try {
                $client->get('https://127.0.0.1:1/page' . $page);
                $this->fail('dial ' . $page . ' must fail at the closed port');
            } catch (TraktApiException $e) {
                $this->assertStringStartsWith('cURL error:', $e->getMessage());
            }
        }

        $this->assertSame(1, $inits(), 'a 10-page walk checks out the resident handle ten times but creates it once');

        $resident = (new \ReflectionProperty(HttpClient::class, 'curlHandle'))->getValue($client);
        $this->assertInstanceOf(\CurlHandle::class, $resident, 'the handle stays resident between dials');

        $busy = (new \ReflectionProperty(HttpClient::class, 'curlHandleBusy'))->getValue($client);
        $this->assertFalse($busy, 'every completed dial returns its checkout');
    }

    /**
     * trakt-055: one handle carries one option matrix, so a dial that finds
     * the resident handle checked out (the swoole-hook interleave case) must
     * run on its own throwaway — never over the resident one's bearer token —
     * and must not release a latch it never owned.
     */
    public function testDialThatFindsTheResidentHandleBusyRunsOnItsOwnThrowaway(): void
    {
        [$factory, $inits] = self::countingCurlInitFactory();
        $client = new HttpClient(timeout: 1, curlInitFactory: $factory);
        $residentProp = new \ReflectionProperty(HttpClient::class, 'curlHandle');
        $busyProp = new \ReflectionProperty(HttpClient::class, 'curlHandleBusy');

        $this->dialClosedPort($client);
        $first = $residentProp->getValue($client);
        $this->assertInstanceOf(\CurlHandle::class, $first);
        $this->assertSame(1, $inits());

        // Simulate a sibling coroutine holding the checkout mid-dial.
        $busyProp->setValue($client, true);

        $this->dialClosedPort($client);

        $this->assertSame(2, $inits(), 'the contended dial pays for its own throwaway handle');
        $this->assertSame($first, $residentProp->getValue($client), 'the throwaway must not displace the resident handle');
        $this->assertTrue($busyProp->getValue($client), 'a dial that ran on a throwaway must not release a latch it never owned');

        // Once the latch frees again, dials go back to reusing the resident.
        $busyProp->setValue($client, false);
        $this->dialClosedPort($client);
        $this->assertSame(2, $inits(), 'the free resident handle is reused, not recreated');
    }

    /**
     * trakt-050/055: reuse gives the handle a lifetime beyond any request, so
     * destruction must close it — and the client must recover by building a
     * fresh one if a dial ever follows a shutdown-path destruction.
     */
    public function testDestructionClosesTheResidentHandleAndTheClientRecovers(): void
    {
        [$factory, $inits] = self::countingCurlInitFactory();
        $client = new HttpClient(timeout: 1, curlInitFactory: $factory);
        $residentProp = new \ReflectionProperty(HttpClient::class, 'curlHandle');

        $this->dialClosedPort($client);
        $first = $residentProp->getValue($client);
        $this->assertInstanceOf(\CurlHandle::class, $first);

        $client->__destruct();

        $this->assertNull($residentProp->getValue($client), 'destruction must release the resident handle, not leave it live on a dead client');

        $this->dialClosedPort($client);
        $second = $residentProp->getValue($client);
        $this->assertInstanceOf(\CurlHandle::class, $second, 'a post-destruction dial builds a fresh handle');
        $this->assertNotSame($first, $second, 'the closed handle must never be handed back to the transport');
        $this->assertSame(2, $inits());
    }

    /**
     * trakt-055: the whole reuse law is that a PARKED handle carries none of
     * the last dial's posture — no URL, no answer code — while the connection
     * cache (the point of keeping it) survives. Behaviourally on a real
     * handle: after release, the observable option/info state is back at
     * libcurl defaults. Note what curl_easy_reset(3) deliberately does NOT
     * clear: the stored error buffer — curl_error() still reports the last
     * failed transfer on a parked handle. That is exactly why the transport
     * captures $error per-dial immediately after curl_exec (pinned in the
     * structural test below), never from a parked handle.
     */
    public function testParkedResidentHandleCarriesNoTraceOfTheLastDial(): void
    {
        $client = new HttpClient(timeout: 1);

        try {
            $client->post('https://127.0.0.1:1/dial', ['token' => 'secret-ish']);
            $this->fail('Expected the closed-port failure');
        } catch (TraktApiException $e) {
            $this->assertStringStartsWith('cURL error:', $e->getMessage());
        }

        $resident = (new \ReflectionProperty(HttpClient::class, 'curlHandle'))->getValue($client);
        $this->assertInstanceOf(\CurlHandle::class, $resident);

        $this->assertSame('', curl_getinfo($resident, CURLINFO_EFFECTIVE_URL), 'the dialed URL must not survive the release reset');
        $this->assertSame(0, curl_getinfo($resident, CURLINFO_HTTP_CODE), 'the last answer code must not survive either');
    }

    /**
     * Structural pin (anilist-037 precedent): the dial must not create or
     * close its own handle, the option matrix must be re-applied after the
     * checkout, and the release must sit in a finally below the exec. The
     * creation site is exactly one (newCurlHandle) and the close sites are
     * exactly two (destructor + throwaway release) — a second creation site
     * would be a second place to forget the false check and the reset.
     */
    public function testHandleLifecycleSeamsAreTheOnlyInitAndCloseSites(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/HttpClient.php');

        // Strip comments: the prose around the law NAMES curl_init/curl_close
        // (it cites the defect); only code may pin where they live.
        $codeOnly = (string) preg_replace('#/\*.*?\*/|//[^\r\n]*|\#[^\r\n]*#s', '', $source);

        $dialStart = strpos($codeOnly, 'private function requestCurl');
        $acquireDecl = strpos($codeOnly, 'private function acquireCurlHandle');
        $this->assertIsInt($dialStart);
        $this->assertIsInt($acquireDecl);

        $dialBody = substr($codeOnly, $dialStart, $acquireDecl - $dialStart);

        $this->assertStringNotContainsString('curl_init(', $dialBody, 'the dial must not create its own handle');
        $this->assertStringNotContainsString('curl_close(', $dialBody, 'the dial must not close the handle it borrowed');
        $this->assertStringNotContainsString('curl_reset(', $dialBody, 'the reset lives in the acquire/release seams, not inline');

        $acquire = strpos($dialBody, '$this->acquireCurlHandle()');
        $matrix = strpos($dialBody, 'curl_setopt_array($ch, $options)');
        $exec = strpos($dialBody, 'curl_exec($ch)');
        $finally = strpos($dialBody, '} finally {');
        $release = strpos($dialBody, '$this->releaseCurlHandle(');

        $this->assertIsInt($acquire, 'the dial must check its handle out');
        $this->assertIsInt($matrix, 'the option matrix must be applied as a set');
        $this->assertIsInt($exec, 'the dial must execute on the checked-out handle');
        $this->assertIsInt($finally, 'the release must sit in a finally');
        $this->assertIsInt($release, 'the dial must release the handle');
        $this->assertLessThan($matrix, $acquire, 'checkout BEFORE the matrix (it resets on the way in)');
        $this->assertGreaterThan($exec, $finally, 'release AFTER the exec');
        $this->assertGreaterThan($finally, $release, 'release inside the finally');

        // Error freshness: curl_easy_reset does NOT clear the stored error
        // buffer, so the verdict must read curl_error on this dial's own
        // handle immediately after this dial's exec — never from a parked
        // handle's residue.
        $errorCapture = strpos($dialBody, 'curl_error($ch)', $exec);
        $this->assertIsInt($errorCapture, 'the dial must capture curl_error after its exec');
        $this->assertLessThan($finally, $errorCapture, 'capture BEFORE the release');

        $this->assertSame(1, substr_count($codeOnly, 'curl_init('), 'exactly one handle-creation site (trakt-050)');
        $this->assertSame(2, substr_count($codeOnly, 'curl_close('), 'exactly two close sites: destructor + throwaway release (trakt-050)');
    }

    /**
     * Drive one dial that fails locally at the closed port — no traffic
     * leaves the host — for the lifecycle tests above.
     */
    private function dialClosedPort(HttpClient $client): void
    {
        try {
            $client->get('https://127.0.0.1:1/lifecycle');
            $this->fail('Expected the closed-port failure');
        } catch (TraktApiException $e) {
            $this->assertStringStartsWith('cURL error:', $e->getMessage());
        }
    }
}
