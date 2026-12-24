<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Plugins\Scrobbler\Trakt\HttpClient;
use Phlix\Plugins\Scrobbler\Trakt\HttpClientInterface;
use Phlix\Plugins\Scrobbler\Trakt\RemoteText;
use Phlix\Plugins\Scrobbler\Trakt\TraktApi;
use Phlix\Plugins\Scrobbler\Trakt\TraktApiException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class TraktApiTest extends TestCase
{
    private const CLIENT_ID = 'test-client-id';
    private const CLIENT_SECRET = 'test-client-secret';

    /**
     * A shaped, admitted OAuth callback.
     *
     * S-trakt-040 (finding trakt-042) removed the built-in localhost
     * default, so the authorize and code-exchange legs now require a
     * configured value; tests that exercise those legs pass this one
     * explicitly instead of relying on a fallback that no longer exists.
     */
    private const REDIRECT_URI = 'https://cfg.example/api/v1/oauth/trakt/callback';

    public function testGetAuthUrlContainsExpectedParams(): void
    {
        $http = new MockHttpClient();
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger(), self::REDIRECT_URI);

        $state = 'test-state-12345';
        $codeVerifier = 'test-code-verifier';

        $authUrl = $api->getAuthUrl($state, $codeVerifier);

        $this->assertStringContainsString('client_id=test-client-id', $authUrl);
        $this->assertStringContainsString('response_type=code', $authUrl);
        $this->assertStringContainsString('state=test-state-12345', $authUrl);
        $this->assertStringContainsString('code_challenge_method=S256', $authUrl);
        // Finding 030: the authorize page lives on the public site host,
        // not the API host. The historic URL rode api.trakt.tv and relied
        // on an undocumented 301; the law now pins the direct host and
        // forbids the old API-host form of the authorize route.
        $this->assertStringContainsString('https://trakt.tv/oauth/authorize?', $authUrl);
        $this->assertStringNotContainsString('api.trakt.tv/oauth/authorize', $authUrl);
    }

    public function testGetAuthUrlDerivesPkceChallengeFromVerifierWithKnownVector(): void
    {
        // Finding 008: the challenge VALUE was never pinned against the
        // verifier — a swapped or constant challenge would have passed the
        // old suite. RFC 7636 Appendix B.1 provides the canonical test
        // vector for the S256 method we claim on the wire.
        $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
        $expectedChallenge = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

        $http = new MockHttpClient();
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger(), self::REDIRECT_URI);

        $authUrl = $api->getAuthUrl('state-xyz', $verifier);

        $query = parse_url($authUrl, PHP_URL_QUERY);
        $this->assertIsString($query);
        parse_str($query, $params);

        $this->assertSame($expectedChallenge, $params['code_challenge']);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertNotSame($verifier, $params['code_challenge']);

        // Re-derive independently so the pin names the formula, not just a
        // literal: base64url(sha256(verifier)) with unpadded URL alphabet.
        $recomputed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $this->assertSame($expectedChallenge, $recomputed);
        $this->assertSame($recomputed, $params['code_challenge']);
    }

    public function testExchangeCodeReturnsTokens(): void
    {
        $http = new MockHttpClient([
            ['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 3600]
        ]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger(), self::REDIRECT_URI);

        $result = $api->exchangeCode('auth-code', 'code-verifier');

        $this->assertSame('new-access', $result['access_token']);
        $this->assertSame('new-refresh', $result['refresh_token']);
        $this->assertSame(3600, $result['expires_in']);
    }

    public function testRefreshAccessTokenReturnsNewTokens(): void
    {
        $http = new MockHttpClient([
            ['access_token' => 'refreshed-access', 'refresh_token' => 'refreshed-refresh', 'expires_in' => 7200]
        ]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $result = $api->refreshAccessToken('old-refresh-token');

        $this->assertSame('refreshed-access', $result['access_token']);
        $this->assertSame('refreshed-refresh', $result['refresh_token']);
        $this->assertSame(7200, $result['expires_in']);
    }

    public function testGetWatchedHistoryReturnsArray(): void
    {
        $history = [['id' => 1, 'title' => 'Test Movie']];
        $http = new MockHttpClient([$history]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $result = $api->getWatchedHistory('testuser', 'access-token', 1, 100);

        $this->assertSame($history, $result);
    }

    /**
     * PG-140 (review trakt__srphp m20 [Info]): getWatchedHistory was the
     * only credential-taking method on this surface with a DEFAULTED token —
     * omitting it dialed /users/{id}/history unauthenticated for a silent
     * 401-shaped surprise. The token is now REQUIRED and leads in sibling
     * dialect (exactly getRatings: username, token, then paging). On the
     * parent this pin is RED: accessToken sits last AND is optional.
     *
     * S-trakt-06 rotation: a fifth optional `startAt` parameter joined the
     * paging tail (phlix-trakt-007 delta pulls) — the required-token-in-
     * second-position law the pin guards is unchanged; the tail just grew
     * one more defaulted member, and `isOptional` keeps that honest.
     */
    public function testGetWatchedHistoryRequiresTheAccessTokenInSiblingPosition(): void
    {
        $params = (new \ReflectionMethod(TraktApi::class, 'getWatchedHistory'))->getParameters();

        $this->assertSame(
            ['username', 'accessToken', 'page', 'limit', 'startAt'],
            array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $params),
        );
        $this->assertFalse(
            $params[1]->isOptional(),
            'PG-140: the access token must be required, like every sibling endpoint',
        );
        $this->assertTrue($params[2]->isOptional(), 'paging keeps its defaults');
        $this->assertTrue($params[3]->isOptional(), 'paging keeps its defaults');
        $this->assertTrue($params[4]->isOptional(), 'the watermark is defaulted — a cold caller fetches all');
    }

    public function testExchangeCodeThrowsOnError(): void
    {
        $http = new MockHttpClient([['error' => 'invalid_grant', 'error_description' => 'Code expired']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger(), self::REDIRECT_URI);

        $this->expectException(TraktApiException::class);
        $api->exchangeCode('auth-code', 'code-verifier');
    }

    public function testRefreshTokenThrowsOnError(): void
    {
        $http = new MockHttpClient([['error' => 'invalid_grant']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $this->expectException(TraktApiException::class);
        $api->refreshAccessToken('old-refresh-token');
    }

    /**
     * PG-144: error_description rides in from the OAuth endpoint as remote
     * text — it must be bounded into the exception message, never copied
     * whole into logs or admin surfaces.
     */
    public function testExchangeCodeBoundsLongErrorDescription(): void
    {
        $http = new MockHttpClient([['error' => 'invalid_grant', 'error_description' => str_repeat('d', 5_000)]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger(), self::REDIRECT_URI);

        try {
            $api->exchangeCode('auth-code', 'code-verifier');
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertLessThanOrEqual(RemoteText::MAX_MESSAGE_CHARS + 32, strlen($e->getMessage()));
            $this->assertStringStartsWith('ddd', $e->getMessage());
        }
    }

    public function testRefreshTokenBoundsLongErrorText(): void
    {
        $http = new MockHttpClient([['error' => str_repeat('r', 5_000)]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        try {
            $api->refreshAccessToken('old-refresh-token');
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertLessThanOrEqual(RemoteText::MAX_MESSAGE_CHARS + 32, strlen($e->getMessage()));
        }
    }

    /**
     * M-TRAKT-16 (srphp m8): a 2xx token response without the token fields is
     * a failed exchange — the boundary must throw, never hand back '' tokens
     * that read as configured custody (that used to happen: ['access_token'
     * => '', ...] straight out of the coercion block).
     */
    public function testExchangeCodeThrowsOnFieldlessTwoHundred(): void
    {
        $http = new MockHttpClient([[]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger(), self::REDIRECT_URI);

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessageMatches('/without access_token/');
        $api->exchangeCode('auth-code', 'code-verifier');
    }

    public function testExchangeCodeThrowsWhenRefreshTokenMissing(): void
    {
        $http = new MockHttpClient([['access_token' => 'only-access']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger(), self::REDIRECT_URI);

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessageMatches('/without access_token\/refresh_token/');
        $api->exchangeCode('auth-code', 'code-verifier');
    }

    public function testRefreshAccessTokenThrowsOnFieldlessTwoHundred(): void
    {
        $http = new MockHttpClient([['unexpected' => 'shape']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessageMatches('/without access_token/');
        $api->refreshAccessToken('old-refresh-token');
    }

    public function testGetWatchedHistoryUsesCorrectEndpoint(): void
    {
        $http = new MockHttpClient([[]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->getWatchedHistory('testuser', 'access-token', 1, 100);

        $this->assertSame('GET', $http->lastMethod);
        // The pull consumes HISTORY entries (flat {watched_at, movie|episode}
        // shapes — the response shape every parser in TraktHistorySync reads).
        // It historically called /users/{id}/watched, the watched-MOVIES
        // endpoint whose show entries nest seasons/episodes no parser sees, so
        // the episode half of history sync silently never imported
        // (review trakt__srphp M5).
        $this->assertStringContainsString('/users/testuser/history', $http->lastUrl);
        $this->assertStringNotContainsString('/watched', $http->lastUrl);
    }

    public function testScrobbleSkippedWhenNoExternalId(): void
    {
        $http = new MockHttpClient([['action' => 'start', 'watched_at' => '2026-06-28T00:00:00Z']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'mi-no-id',
            name: 'No-ID Movie',
            type: 'movie',
            path: '/movies/no-id.mkv',
            metadata: [],
        );

        $result = $api->scrobbleStart($item, 0, 'scrobble-token');

        $this->assertSame('start', $result['action']);
        $this->assertArrayHasKey('watched_at', $result);
        $this->assertTrue($result['skipped']);
        // HTTP client must never have been called.
        $this->assertSame('', $http->lastMethod);
    }

    public function testScrobbleSkippedWhenNoExternalIdForEpisode(): void
    {
        $http = new MockHttpClient([['action' => 'pause', 'watched_at' => '2026-06-28T00:00:00Z']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'mi-ep-no-id',
            name: 'No-ID Episode',
            type: 'episode',
            path: '/tv/show/s01e01.mkv',
            metadata: [],
        );

        $result = $api->scrobblePause($item, 50, 'scrobble-token');

        $this->assertSame('pause', $result['action']);
        $this->assertArrayHasKey('watched_at', $result);
        $this->assertTrue($result['skipped']);
        $this->assertSame('', $http->lastMethod);
    }

    public function testScrobbleSendsMandatoryTraktHeaders(): void
    {
        $http = new MockHttpClient([['action' => 'start', 'watched_at' => '2026-06-28T00:00:00Z']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = $this->makeMovieItem();
        $api->scrobbleStart($item, 0, 'scrobble-token');

        $this->assertSame('2', $http->lastHeaders['trakt-api-version'] ?? null);
        $this->assertSame(self::CLIENT_ID, $http->lastHeaders['trakt-api-key'] ?? null);
        $this->assertSame('Bearer scrobble-token', $http->lastHeaders['Authorization'] ?? null);
    }

    public function testGetWatchedHistorySendsMandatoryTraktHeaders(): void
    {
        $http = new MockHttpClient([[]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->getWatchedHistory('testuser', 'history-token', 1, 100);

        $this->assertSame('2', $http->lastHeaders['trakt-api-version'] ?? null);
        $this->assertSame(self::CLIENT_ID, $http->lastHeaders['trakt-api-key'] ?? null);
        $this->assertSame('Bearer history-token', $http->lastHeaders['Authorization'] ?? null);
    }

    public function testRefreshAccessTokenSendsMandatoryTraktHeaders(): void
    {
        $http = new MockHttpClient([
            ['access_token' => 'a', 'refresh_token' => 'b', 'expires_in' => 3600]
        ]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->refreshAccessToken('old-refresh-token');

        $this->assertSame('2', $http->lastHeaders['trakt-api-version'] ?? null);
        $this->assertSame(self::CLIENT_ID, $http->lastHeaders['trakt-api-key'] ?? null);
        // No access token is available during a refresh — Authorization must be absent.
        $this->assertArrayNotHasKey('Authorization', $http->lastHeaders);
    }

    // --- /oauth/revoke (S-trakt-053, finding trakt-064) ----------------------

    public function testRevokeTokenPostsToRevokeRouteWithGrantFields(): void
    {
        $http = new MockHttpClient([[]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->revokeToken('dropped-refresh-token');

        $this->assertSame('POST', $http->lastMethod);
        $this->assertSame('https://api.trakt.tv/oauth/revoke', $http->lastUrl);
        $this->assertSame('dropped-refresh-token', $http->lastData['token'] ?? null);
        $this->assertSame(self::CLIENT_ID, $http->lastData['client_id'] ?? null);
        $this->assertSame(self::CLIENT_SECRET, $http->lastData['client_secret'] ?? null);
        // Unauthenticated call (same posture as the token exchanges): the
        // grant is identified by the body, and a dead access token must not
        // 401 the revoke of its own refresh token.
        $this->assertArrayNotHasKey('Authorization', $http->lastHeaders);
        $this->assertSame('2', $http->lastHeaders['trakt-api-version'] ?? null);
        $this->assertSame(self::CLIENT_ID, $http->lastHeaders['trakt-api-key'] ?? null);
    }

    public function testRevokeTokenFollowsTheBaseUrlSeam(): void
    {
        $http = new MockHttpClient([[]]);
        $api = new TraktApi(
            $http,
            self::CLIENT_ID,
            self::CLIENT_SECRET,
            new NullLogger(),
            null,
            'https://sandbox.trakt.tv',
        );

        $api->revokeToken('t');

        $this->assertSame('https://sandbox.trakt.tv/oauth/revoke', $http->lastUrl);
    }

    public function testRevokeTokenRidesTheDedicatedShortBudgetTransport(): void
    {
        $general = new MockHttpClient([['sentinel' => 'general-leg-should-not-be-used']]);
        $revoke = new MockHttpClient([[]]);
        $api = new TraktApi(
            $general,
            self::CLIENT_ID,
            self::CLIENT_SECRET,
            new NullLogger(),
            null,
            null,
            $revoke,
        );

        $api->revokeToken('dropped-token');

        $this->assertSame('https://api.trakt.tv/oauth/revoke', $revoke->lastUrl);
        $this->assertSame('dropped-token', $revoke->lastData['token'] ?? null);
        $this->assertSame('', $general->lastUrl, 'the general transport must never carry the revoke leg');
    }

    public function testRevokeTokenWithoutDedicatedTransportFallsBackToGeneral(): void
    {
        // The pre-existing construction shape (null revoke leg) keeps
        // working: the revoke simply rides $http.
        $http = new MockHttpClient([[]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->revokeToken('t');

        $this->assertSame('https://api.trakt.tv/oauth/revoke', $http->lastUrl);
    }

    public function testRevokeTokenPropagatesApiErrorsToTheCaller(): void
    {
        // The client does NOT swallow: the never-blocks-the-unlink policy is
        // the plugin's (TraktPlugin::revokeAfterUnlink), so a transport
        // failure must reach it as an exception rather than a silent void.
        $http = new ThrowingRevokeClient();
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $this->expectException(TraktApiException::class);
        $api->revokeToken('good-token');
    }

    public function testRevokeTokenTreatsEmptyTwoHundredAsSuccess(): void
    {
        // Trakt answers a successful revoke with an empty body; the
        // transport maps that to [] and the call must not raise.
        $http = new MockHttpClient([[]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->revokeToken('good-token');

        $this->assertSame('https://api.trakt.tv/oauth/revoke', $http->lastUrl);
    }

    public function testRevokeTokenFailsLoudOnErrorBearingTwoHundred(): void
    {
        // MINOR-1 cure (review d23oh r1): HttpClient::parseResponse throws
        // only on >=400, so a middlebox (or a Trakt posture change) that
        // answers 200 with {"error": ...} would otherwise return as success
        // and the unlink leg would log a still-live grant as revoked. Same
        // boundary law as refreshAccessToken(): an error key is a failure.
        $http = new MockHttpClient([['error' => 'invalid_token', 'error_description' => 'Unknown token']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessage('Unknown token');
        $api->revokeToken('dead-token');
    }

    public function testRevokeTokenFailsOnErrorBearingTwoHundredWithoutDescription(): void
    {
        $http = new MockHttpClient([['error' => 'server_error']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessage('server_error');
        $api->revokeToken('dead-token');
    }

    public function testExchangeCodeSendsMandatoryTraktHeaders(): void
    {
        $http = new MockHttpClient([
            ['access_token' => 'a', 'refresh_token' => 'b', 'expires_in' => 3600]
        ]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger(), self::REDIRECT_URI);

        $api->exchangeCode('auth-code', 'code-verifier');

        $this->assertSame('2', $http->lastHeaders['trakt-api-version'] ?? null);
        $this->assertSame(self::CLIENT_ID, $http->lastHeaders['trakt-api-key'] ?? null);
        // The token-exchange call has no token yet — Authorization must be absent.
        $this->assertArrayNotHasKey('Authorization', $http->lastHeaders);
    }

    public function testAddToHistorySendsMandatoryTraktHeaders(): void
    {
        $http = new MockHttpClient([['added' => ['movies' => 1]]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = $this->makeMovieItem();
        $api->addToHistory($item, new \DateTimeImmutable('2026-06-28T00:00:00Z'), 'history-token');

        $this->assertSame('2', $http->lastHeaders['trakt-api-version'] ?? null);
        $this->assertSame(self::CLIENT_ID, $http->lastHeaders['trakt-api-key'] ?? null);
        $this->assertSame('Bearer history-token', $http->lastHeaders['Authorization'] ?? null);
    }

    public function testScrobbleStartPostsToStartEndpointWithMoviePayload(): void
    {
        $http = new MockHttpClient([['action' => 'start', 'watched_at' => '2026-06-28T00:00:00Z']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->scrobbleStart($this->makeMovieItem(), 42.0, 'scrobble-token');

        // Action is in the URL path, NOT the body (Trakt scrobble contract).
        $this->assertSame('POST', $http->lastMethod);
        $this->assertSame('https://api.trakt.tv/scrobble/start', $http->lastUrl);
        // Body carries progress (a percentage float) + the movie object, and
        // MUST NOT carry `action` or a null `episode` sibling key.
        $this->assertSame(42.0, $http->lastData['progress'] ?? null);
        $this->assertArrayHasKey('movie', $http->lastData);
        $this->assertArrayNotHasKey('episode', $http->lastData);
        $this->assertArrayNotHasKey('action', $http->lastData);
        $this->assertSame(1, $http->lastData['movie']['ids']['trakt'] ?? null);
    }

    public function testScrobbleStopPostsToStopEndpoint(): void
    {
        $http = new MockHttpClient([['action' => 'stop', 'watched_at' => '2026-06-28T00:00:00Z']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->scrobbleStop($this->makeMovieItem(), 99.0, 'scrobble-token');

        $this->assertSame('https://api.trakt.tv/scrobble/stop', $http->lastUrl);
        $this->assertSame(99.0, $http->lastData['progress'] ?? null);
    }

    public function testScrobblePausePostsEpisodePayloadToPauseEndpoint(): void
    {
        $http = new MockHttpClient([['action' => 'pause', 'watched_at' => '2026-06-28T00:00:00Z']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'ep-1',
            name: 'Test Episode',
            type: 'episode',
            path: '/tv/show/s01e02.mkv',
            metadata: ['tvdb_id' => 555, 'season' => 1, 'episode' => 2],
        );

        $api->scrobblePause($item, 15, 'scrobble-token');

        $this->assertSame('https://api.trakt.tv/scrobble/pause', $http->lastUrl);
        // Episode item → episode key present, movie key absent.
        $this->assertArrayHasKey('episode', $http->lastData);
        $this->assertArrayNotHasKey('movie', $http->lastData);
        $this->assertArrayNotHasKey('action', $http->lastData);
        $this->assertSame(555, $http->lastData['episode']['ids']['tvdb'] ?? null);
        $this->assertSame(2, $http->lastData['episode']['number'] ?? null);
    }

    /**
     * A4: /sync/history for a MOVIE must post {"movies":[{...ids, watched_at}]}
     * — a plural array, each item carrying its OWN watched_at, with NO top-level
     * watched_at and NO null `episode` sibling.
     */
    public function testAddToHistoryPostsMoviesArrayWithPerItemWatchedAt(): void
    {
        $http = new MockHttpClient([['added' => ['movies' => 1]]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $watchedAt = new \DateTimeImmutable('2026-06-28T12:34:56+00:00');
        $api->addToHistory($this->makeMovieItem(), $watchedAt, 'history-token');

        $this->assertSame('POST', $http->lastMethod);
        $this->assertSame('https://api.trakt.tv/sync/history', $http->lastUrl);

        // Correct plural wrapper; no episodes, no legacy single-object keys.
        $this->assertArrayHasKey('movies', $http->lastData);
        $this->assertArrayNotHasKey('episodes', $http->lastData);
        $this->assertArrayNotHasKey('movie', $http->lastData);
        $this->assertArrayNotHasKey('episode', $http->lastData);
        // watched_at is per-item, never top-level.
        $this->assertArrayNotHasKey('watched_at', $http->lastData);

        $this->assertCount(1, $http->lastData['movies']);
        $movie = $http->lastData['movies'][0];
        $this->assertSame($watchedAt->format('Y-m-d\TH:i:s.vP'), $movie['watched_at'] ?? null);
        $this->assertSame(1, $movie['ids']['trakt'] ?? null);
    }

    /**
     * A4: /sync/history for an EPISODE must post {"episodes":[{...ids, season,
     * number, watched_at}]} with the same per-item watched_at contract.
     */
    public function testAddToHistoryPostsEpisodesArrayWithPerItemWatchedAt(): void
    {
        $http = new MockHttpClient([['added' => ['episodes' => 1]]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'ep-hist',
            name: 'History Episode',
            type: 'episode',
            path: '/tv/show/s01e02.mkv',
            metadata: ['tvdb_id' => 555, 'season' => 1, 'episode' => 2],
        );

        $watchedAt = new \DateTimeImmutable('2026-06-28T12:34:56+00:00');
        $api->addToHistory($item, $watchedAt, 'history-token');

        $this->assertArrayHasKey('episodes', $http->lastData);
        $this->assertArrayNotHasKey('movies', $http->lastData);
        $this->assertArrayNotHasKey('movie', $http->lastData);
        $this->assertArrayNotHasKey('episode', $http->lastData);
        $this->assertArrayNotHasKey('watched_at', $http->lastData);

        $this->assertCount(1, $http->lastData['episodes']);
        $episode = $http->lastData['episodes'][0];
        $this->assertSame($watchedAt->format('Y-m-d\TH:i:s.vP'), $episode['watched_at'] ?? null);
        $this->assertSame(555, $episode['ids']['tvdb'] ?? null);
        $this->assertSame(2, $episode['number'] ?? null);
    }

    // --- Rating API tests (getRatings, addRating, removeRating) ------------

    public function testGetRatingsCallsCorrectEndpoint(): void
    {
        $http = new MockHttpClient([[['movie' => ['ids' => ['trakt' => 1]], 'rating' => 8]]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->getRatings('testuser', 'access-token');

        $this->assertSame('GET', $http->lastMethod);
        $this->assertStringContainsString('/users/testuser/ratings', $http->lastUrl);
    }

    public function testGetRatingsSendsMandatoryTraktHeaders(): void
    {
        $http = new MockHttpClient([[]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->getRatings('testuser', 'history-token');

        $this->assertSame('2', $http->lastHeaders['trakt-api-version'] ?? null);
        $this->assertSame(self::CLIENT_ID, $http->lastHeaders['trakt-api-key'] ?? null);
        $this->assertSame('Bearer history-token', $http->lastHeaders['Authorization'] ?? null);
    }

    public function testGetRatingsWithTypeFilterAddsTypeParam(): void
    {
        $http = new MockHttpClient([[]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->getRatings('testuser', 'access-token', 'movies');

        $this->assertStringContainsString('type=movies', $http->lastUrl);
    }

    public function testGetRatingsWithAllTypeDoesNotAddTypeParam(): void
    {
        $http = new MockHttpClient([[]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->getRatings('testuser', 'access-token', 'all');

        $this->assertStringNotContainsString('type=', $http->lastUrl);
    }

    public function testGetRatingsReturnsParsedResponse(): void
    {
        $ratings = [
            ['movie' => ['ids' => ['trakt' => 1]], 'rating' => 8, 'rated_at' => '2024-01-01T00:00:00Z'],
            ['movie' => ['ids' => ['trakt' => 2]], 'rating' => 10, 'rated_at' => '2024-01-02T00:00:00Z'],
        ];
        $http = new MockHttpClient([$ratings]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $result = $api->getRatings('testuser', 'access-token');

        $this->assertCount(2, $result);
        $this->assertSame(8, $result[0]['rating']);
    }

    public function testAddRatingCallsCorrectEndpoint(): void
    {
        $http = new MockHttpClient([['added' => 1]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->addRating($this->makeMovieItem(), 7, 'access-token');

        $this->assertSame('POST', $http->lastMethod);
        $this->assertSame('https://api.trakt.tv/sync/ratings', $http->lastUrl);
    }

    public function testAddRatingSendsCorrectPayloadStructure(): void
    {
        $http = new MockHttpClient([['added' => 1]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->addRating($this->makeMovieItem(), 7, 'access-token');

        $this->assertArrayHasKey('ratings', $http->lastData);
        $this->assertCount(1, $http->lastData['ratings']);
        $this->assertSame(7, $http->lastData['ratings'][0]['rating']);
        $this->assertArrayHasKey('movie', $http->lastData['ratings'][0]);
        $this->assertArrayNotHasKey('episode', $http->lastData['ratings'][0]);
    }

    public function testAddRatingClampsRatingToOneThroughTen(): void
    {
        // trakt-096 (S-trakt-062): three dials, three planned responses —
        // the loud-exhaustion fake reddens this test when the queue is
        // shorter than the calls, which is exactly the vacuous-green class
        // the old silent [] fallback let through.
        $http = new MockHttpClient([['added' => 1], ['added' => 1], ['added' => 1]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        // Test upper bound (11 should become 10)
        $api->addRating($this->makeMovieItem(), 11, 'access-token');
        $this->assertSame(10, $http->lastData['ratings'][0]['rating']);

        // Test lower bound (0 should become 1)
        $api->addRating($this->makeMovieItem(), 0, 'access-token');
        $this->assertSame(1, $http->lastData['ratings'][0]['rating']);

        // Test negative (-5 should become 1)
        $api->addRating($this->makeMovieItem(), -5, 'access-token');
        $this->assertSame(1, $http->lastData['ratings'][0]['rating']);
    }

    public function testAddRatingSkipsWhenNoExternalId(): void
    {
        $http = new MockHttpClient([['added' => 1]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'mi-no-id',
            name: 'No-ID Movie',
            type: 'movie',
            path: '/movies/no-id.mkv',
            metadata: [],
        );

        $result = $api->addRating($item, 5, 'access-token');

        $this->assertTrue($result['skipped']);
        $this->assertFalse($result['added']);
        // HTTP client must never have been called.
        $this->assertSame('', $http->lastMethod);
    }

    public function testAddRatingForEpisodePostsEpisodePayload(): void
    {
        $http = new MockHttpClient([['added' => 1]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'ep-rate',
            name: 'Test Episode',
            type: 'episode',
            path: '/tv/show/s01e01.mkv',
            metadata: ['tvdb_id' => 555, 'season' => 1, 'episode' => 2],
        );

        $api->addRating($item, 8, 'access-token');

        $this->assertArrayHasKey('episode', $http->lastData['ratings'][0]);
        $this->assertArrayNotHasKey('movie', $http->lastData['ratings'][0]);
        $this->assertSame(555, $http->lastData['ratings'][0]['episode']['ids']['tvdb'] ?? null);
        $this->assertSame(1, $http->lastData['ratings'][0]['episode']['season'] ?? null);
        $this->assertSame(2, $http->lastData['ratings'][0]['episode']['number'] ?? null);
    }

    public function testRemoveRatingCallsCorrectEndpoint(): void
    {
        $http = new MockHttpClient([['deleted' => 1]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->removeRating($this->makeMovieItem(), 'access-token');

        $this->assertSame('POST', $http->lastMethod);
        $this->assertSame('https://api.trakt.tv/sync/ratings/remove', $http->lastUrl);
    }

    public function testRemoveRatingSendsCorrectPayloadStructure(): void
    {
        $http = new MockHttpClient([['deleted' => 1]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->removeRating($this->makeMovieItem(), 'access-token');

        $this->assertArrayHasKey('movies', $http->lastData);
        $this->assertArrayNotHasKey('episodes', $http->lastData);
        $this->assertCount(1, $http->lastData['movies']);
        $this->assertSame(1, $http->lastData['movies'][0]['ids']['trakt'] ?? null);
    }

    public function testRemoveRatingSkipsWhenNoExternalId(): void
    {
        $http = new MockHttpClient([['deleted' => 1]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'mi-no-id',
            name: 'No-ID Movie',
            type: 'movie',
            path: '/movies/no-id.mkv',
            metadata: [],
        );

        $result = $api->removeRating($item, 'access-token');

        $this->assertTrue($result['skipped']);
        $this->assertFalse($result['deleted']);
        $this->assertSame('', $http->lastMethod);
    }

    public function testRemoveRatingForEpisodeSendsEpisodesPayload(): void
    {
        $http = new MockHttpClient([['deleted' => 1]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'ep-unrate',
            name: 'Test Episode',
            type: 'episode',
            path: '/tv/show/s01e01.mkv',
            metadata: ['tvdb_id' => 555, 'season' => 3, 'episode' => 7],
        );

        $api->removeRating($item, 'access-token');

        $this->assertArrayHasKey('episodes', $http->lastData);
        $this->assertArrayNotHasKey('movies', $http->lastData);
        $this->assertSame(555, $http->lastData['episodes'][0]['ids']['tvdb'] ?? null);
        $this->assertSame(3, $http->lastData['episodes'][0]['season'] ?? null);
        $this->assertSame(7, $http->lastData['episodes'][0]['number'] ?? null);
    }

    public function testAddRatingSendsMandatoryTraktHeaders(): void
    {
        $http = new MockHttpClient([['added' => 1]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->addRating($this->makeMovieItem(), 7, 'rating-token');

        $this->assertSame('2', $http->lastHeaders['trakt-api-version'] ?? null);
        $this->assertSame(self::CLIENT_ID, $http->lastHeaders['trakt-api-key'] ?? null);
        $this->assertSame('Bearer rating-token', $http->lastHeaders['Authorization'] ?? null);
    }

    public function testRemoveRatingSendsMandatoryTraktHeaders(): void
    {
        $http = new MockHttpClient([['deleted' => 1]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->removeRating($this->makeMovieItem(), 'remove-token');

        $this->assertSame('2', $http->lastHeaders['trakt-api-version'] ?? null);
        $this->assertSame(self::CLIENT_ID, $http->lastHeaders['trakt-api-key'] ?? null);
        $this->assertSame('Bearer remove-token', $http->lastHeaders['Authorization'] ?? null);
    }

    /**
     * Build a minimal movie MediaItem fixture for scrobble/history calls.
     *
     * Phlix\Media\Library\MediaItem is supplied by the host server and is not
     * part of this plugin's dependency closure; a matching stub is registered
     * below when the real class is unavailable.
     */
    private function makeMovieItem(): \Phlix\Media\Library\MediaItem
    {
        return new \Phlix\Media\Library\MediaItem(
            id: 'mi-1',
            name: 'Test Movie',
            type: 'movie',
            path: '/movies/test.mkv',
            metadata: ['trakt_id' => 1, 'imdb_id' => 'tt0000001', 'tmdb_id' => 42],
        );
    }

    /**
     * PG-128: the OAuth redirect URI must arrive through the constructor
     * (one normalized source, owned by TraktPlugin::initApi) instead of a
     * second raw config read inside the API client.
     */
    public function testConfiguredRedirectUriIsCarriedIntoTheAuthRequest(): void
    {
        $http = new MockHttpClient();
        $custom = 'https://cfg.example/api/v1/oauth/trakt/callback';
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger(), $custom);

        $authUrl = $api->getAuthUrl('s', 'v');

        $this->assertStringContainsString(rawurlencode($custom), $authUrl);
        $this->assertStringNotContainsString(rawurlencode('https://localhost/api/v1/oauth/trakt/callback'), $authUrl);
    }

    /**
     * PG-128 structural law: TraktApi must not keep private shadow loaders
     * of the operator config — two readers of one credential file is how
     * drift and unnormalized values get into the OAuth handshake.
     */
    public function testTraktApiCarriesNoShadowOperatorConfigLoader(): void
    {
        $reflection = new \ReflectionClass(TraktApi::class);

        $this->assertFalse(
            $reflection->hasMethod('loadConfig'),
            'TraktApi must not read the operator config file itself (single normalized source)'
        );
        $this->assertFalse(
            $reflection->hasMethod('getRedirectUri'),
            'redirect URI resolution belongs to the composition root, not the API client'
        );
    }

    /**
     * PG-129: an item without a single external ID can never be resolved by
     * Trakt — /sync/history would 400. The sibling surfaces (scrobble,
     * ratings) gate on hasAnyId; addToHistory must carry the same law and
     * the same skip shape instead of a doomed HTTP round-trip.
     */
    public function testAddToHistorySkipsDoomedPushWithoutExternalIds(): void
    {
        $http = new MockHttpClient();
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'mi-no-ids',
            name: 'No Ids Movie',
            type: 'movie',
            path: '/movies/no-ids.mkv',
            metadata: [],
        );

        $result = $api->addToHistory($item, new \DateTimeImmutable('2024-01-01T00:00:00Z'), 'access-token');

        $this->assertSame(['added' => false, 'skipped' => true], $result);
        $this->assertSame('', $http->lastMethod, 'no HTTP may be attempted for an ID-less item');
    }

    // --- TRK-8: empty-string ids are not resolvable ----------------------------

    /**
     * TRK-8 (PG-129 law): the resolvability gate used a bare `??` chain, which
     * only skips null — an item whose ids are all `''` passed the gate and
     * shipped a doomed payload. Empty-string ids must count as absent on every
     * item-addressed write surface, for movies and episodes alike.
     */
    public function testEmptyStringIdsSkipEveryWriteSurfaceWithoutARequest(): void
    {
        $movie = new \Phlix\Media\Library\MediaItem(
            id: 'mi-empty-ids',
            name: 'Empty Ids Movie',
            type: 'movie',
            path: '/movies/empty-ids.mkv',
            metadata: ['trakt_id' => '', 'slug' => '', 'imdb_id' => '', 'tmdb_id' => ''],
        );
        $episode = new \Phlix\Media\Library\MediaItem(
            id: 'mi-ep-empty-ids',
            name: 'Empty Ids Episode',
            type: 'episode',
            path: '/tv/show/s01e01.mkv',
            metadata: [
                'trakt_id' => '',
                'tvdb_id' => '',
                'imdb_id' => '',
                'tmdb_id' => '',
                'season' => 1,
                'episode' => 1,
            ],
        );

        foreach (['movie' => $movie, 'episode' => $episode] as $label => $item) {
            $http = new MockHttpClient([['ok' => true]]);
            $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

            $scrobble = $api->scrobbleStart($item, 10.0, 'scrobble-token');
            $this->assertTrue($scrobble['skipped'], "$label scrobble must skip");

            $history = $api->addToHistory($item, new \DateTimeImmutable('2024-01-01T00:00:00Z'), 'access-token');
            $this->assertSame(['added' => false, 'skipped' => true], $history, "$label history must skip");

            $added = $api->addRating($item, 7, 'access-token');
            $this->assertTrue($added['skipped'], "$label addRating must skip");

            $removed = $api->removeRating($item, 'access-token');
            $this->assertTrue($removed['skipped'], "$label removeRating must skip");

            $this->assertSame('', $http->lastMethod, "no HTTP may be attempted for an all-'' $label");
        }
    }

    /**
     * A slug alone is still not resolvable (historic gate semantics), so a
     * non-empty slug beside empty-string ids must not reopen the gate.
     */
    public function testNonEmptySlugBesideEmptyStringIdsStillSkips(): void
    {
        $http = new MockHttpClient([['action' => 'start']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'mi-slug-only',
            name: 'Slug Only Movie',
            type: 'movie',
            path: '/movies/slug-only.mkv',
            metadata: ['trakt_id' => '', 'slug' => 'some-movie', 'imdb_id' => '', 'tmdb_id' => ''],
        );

        $result = $api->scrobbleStart($item, 0.0, 'scrobble-token');

        $this->assertTrue($result['skipped']);
        $this->assertSame('', $http->lastMethod);
    }

    /**
     * One real id behind empty-string siblings still resolves; the empty
     * siblings travel as null (absent), never as a literal `''` id.
     */
    public function testRealIdBehindEmptyStringSiblingsStillSendsWithEmptiesNulled(): void
    {
        $http = new MockHttpClient([['action' => 'start', 'watched_at' => '2026-06-28T00:00:00Z']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'mi-tmdb-only',
            name: 'Tmdb Only Movie',
            type: 'movie',
            path: '/movies/tmdb-only.mkv',
            metadata: ['trakt_id' => '', 'imdb_id' => '', 'tmdb_id' => 42],
        );

        $result = $api->scrobbleStart($item, 5.0, 'scrobble-token');

        $this->assertArrayNotHasKey('skipped', $result);
        $this->assertSame('POST', $http->lastMethod);
        $this->assertSame(
            ['trakt' => null, 'slug' => null, 'imdb' => null, 'tmdb' => 42],
            $http->lastData['movie']['ids'] ?? null
        );
    }

    // --- getRatings pagination wire (PG-133) ---------------------------------

    /**
     * Trakt paginates /users/{id}/ratings like /users/{id}/history; a puller
     * that cannot request page N can only ever import page 1. The endpoint
     * must send the canonical page/limit pair on every call, with the same
     * default (1/100) and the same server-side cap clamp the history
     * endpoint carries (limit is min($limit, 1000)).
     */
    public function testGetRatingsSendsDefaultPageAndLimit(): void
    {
        $http = new MockHttpClient([[]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->getRatings('testuser', 'access-token');

        $this->assertStringContainsString('page=1', $http->lastUrl);
        $this->assertStringContainsString('limit=100', $http->lastUrl);
    }

    public function testGetRatingsForwardsExplicitPageAndLimit(): void
    {
        $http = new MockHttpClient([[]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->getRatings('testuser', 'access-token', 'all', 3, 50);

        $this->assertStringContainsString('page=3', $http->lastUrl);
        $this->assertStringContainsString('limit=50', $http->lastUrl);
    }

    public function testGetRatingsClampsLimitToTraktMaximum(): void
    {
        $http = new MockHttpClient([[]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->getRatings('testuser', 'access-token', 'all', 1, 5000);

        $this->assertStringContainsString('limit=1000', $http->lastUrl);
    }

    public function testGetRatingsTypeFilterStillSurvivesPagination(): void
    {
        $http = new MockHttpClient([[]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->getRatings('testuser', 'access-token', 'movies', 2, 100);

        $this->assertStringContainsString('type=movies', $http->lastUrl);
        $this->assertStringContainsString('page=2', $http->lastUrl);
    }

    /**
     * Finding 039: an episode whose library row carries NEITHER season nor
     * episode number must ship only its ids. The historic `?? 1` defaults
     * fabricated a confidently wrong S01E01 on every unnumbered episode.
     */
    public function testScrobbleOmitsSeasonAndNumberWhenEpisodeCarriesNeither(): void
    {
        $http = new MockHttpClient([['action' => 'start', 'watched_at' => '2026-06-28T00:00:00Z']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'ep-unknown',
            name: 'Unnumbered Episode',
            type: 'episode',
            path: '/tv/show/episode.mkv',
            metadata: ['tvdb_id' => 99],
        );

        $api->scrobbleStart($item, 10.0, 'scrobble-token');

        // Gate still passes — tvdb alone is resolvable.
        $this->assertArrayHasKey('episode', $http->lastData);
        $this->assertSame(99, $http->lastData['episode']['ids']['tvdb'] ?? null);
        // ...but NO fabricated season/number keys leave the wire.
        $this->assertArrayNotHasKey('season', $http->lastData['episode']);
        $this->assertArrayNotHasKey('number', $http->lastData['episode']);
    }

    /**
     * Finding 039 in the TRK-8 dialect: '' is "unknown" just like a missing
     * key, so empty-string season/number must be omitted rather than sent.
     */
    public function testScrobbleOmitsSeasonAndNumberWhenCarriedValuesAreEmptyStrings(): void
    {
        $http = new MockHttpClient([['action' => 'start', 'watched_at' => '2026-06-28T00:00:00Z']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'ep-empty',
            name: 'Empty-Numbered Episode',
            type: 'episode',
            path: '/tv/show/episode.mkv',
            metadata: ['tvdb_id' => 99, 'season_number' => '', 'episode_number' => ''],
        );

        $api->scrobbleStart($item, 10.0, 'scrobble-token');

        $this->assertArrayHasKey('episode', $http->lastData);
        $this->assertArrayNotHasKey('season', $http->lastData['episode']);
        $this->assertArrayNotHasKey('number', $http->lastData['episode']);
    }

    /**
     * Honesty is per-key, not all-or-nothing: a known season with an
     * unknown episode number ships season alone.
     */
    public function testScrobbleEmitsSeasonWithoutNumberWhenOnlySeasonIsKnown(): void
    {
        $http = new MockHttpClient([['action' => 'start', 'watched_at' => '2026-06-28T00:00:00Z']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'ep-half',
            name: 'Half-Numbered Episode',
            type: 'episode',
            path: '/tv/show/episode.mkv',
            metadata: ['tvdb_id' => 99, 'season_number' => 3],
        );

        $api->scrobbleStart($item, 10.0, 'scrobble-token');

        $this->assertSame(3, $http->lastData['episode']['season'] ?? null);
        $this->assertArrayNotHasKey('number', $http->lastData['episode']);
    }

    /**
     * Finding trakt-001: the server scanner writes metadata_json with
     * `season`/`episode` keys, so those win; a row carrying only the legacy
     * `season_number`/`episode_number` names must still resolve through the
     * fallback rather than ship an unnumbered episode.
     */
    public function testScrobbleReadsServerSeasonEpisodeKeysWithLegacyFallback(): void
    {
        // Server shape (what metadata_json actually carries) — the historic
        // legacy-only read dropped these numbers entirely.
        $http = new MockHttpClient([['action' => 'start', 'watched_at' => '2026-06-28T00:00:00Z']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $serverItem = new \Phlix\Media\Library\MediaItem(
            id: 'ep-server-keys',
            name: 'Server-Keyed Episode',
            type: 'episode',
            path: '/tv/show/s02e05.mkv',
            metadata: ['tvdb_id' => 555, 'season' => 2, 'episode' => 5],
        );

        $api->scrobbleStart($serverItem, 10.0, 'scrobble-token');

        $this->assertSame(2, $http->lastData['episode']['season'] ?? null);
        $this->assertSame(5, $http->lastData['episode']['number'] ?? null);

        // Legacy-only row still resolves through the fallback.
        $http = new MockHttpClient([['action' => 'start', 'watched_at' => '2026-06-28T00:00:00Z']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $legacyItem = new \Phlix\Media\Library\MediaItem(
            id: 'ep-legacy-keys',
            name: 'Legacy-Keyed Episode',
            type: 'episode',
            path: '/tv/show/s04e06.mkv',
            metadata: ['tvdb_id' => 555, 'season_number' => 4, 'episode_number' => 6],
        );

        $api->scrobbleStart($legacyItem, 10.0, 'scrobble-token');

        $this->assertSame(4, $http->lastData['episode']['season'] ?? null);
        $this->assertSame(6, $http->lastData['episode']['number'] ?? null);
    }

    public function testAddToHistoryOmitsSeasonAndNumberWhenEpisodeCarriesNeither(): void
    {
        $http = new MockHttpClient([['added' => ['episodes' => 1]]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'ep-hist-unknown',
            name: 'Unnumbered History Episode',
            type: 'episode',
            path: '/tv/show/episode.mkv',
            metadata: ['tvdb_id' => 99],
        );

        $api->addToHistory($item, new \DateTimeImmutable('2026-06-28T12:34:56+00:00'), 'history-token');

        $this->assertArrayHasKey('episodes', $http->lastData);
        $episode = $http->lastData['episodes'][0];
        $this->assertSame(99, $episode['ids']['tvdb'] ?? null);
        $this->assertArrayHasKey('watched_at', $episode);
        $this->assertArrayNotHasKey('season', $episode);
        $this->assertArrayNotHasKey('number', $episode);
    }

    public function testAddRatingOmitsSeasonAndNumberWhenEpisodeCarriesNeither(): void
    {
        $http = new MockHttpClient([['added' => 1]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'ep-rate-unknown',
            name: 'Unnumbered Rated Episode',
            type: 'episode',
            path: '/tv/show/episode.mkv',
            metadata: ['tvdb_id' => 99],
        );

        $api->addRating($item, 7, 'rating-token');

        $this->assertArrayHasKey('ratings', $http->lastData);
        $episode = $http->lastData['ratings'][0]['episode'] ?? [];
        $this->assertSame(99, $episode['ids']['tvdb'] ?? null);
        $this->assertArrayNotHasKey('season', $episode);
        $this->assertArrayNotHasKey('number', $episode);
    }

    public function testRemoveRatingOmitsSeasonAndNumberWhenEpisodeCarriesNeither(): void
    {
        $http = new MockHttpClient([['deleted' => 1]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'ep-unrate-unknown',
            name: 'Unnumbered Unrated Episode',
            type: 'episode',
            path: '/tv/show/episode.mkv',
            metadata: ['tvdb_id' => 99],
        );

        $api->removeRating($item, 'rating-token');

        $this->assertArrayHasKey('episodes', $http->lastData);
        $episode = $http->lastData['episodes'][0];
        $this->assertSame(99, $episode['ids']['tvdb'] ?? null);
        $this->assertArrayNotHasKey('season', $episode);
        $this->assertArrayNotHasKey('number', $episode);
    }

    /**
     * Finding 038: the base-URL seam redirects the API surface (every token,
     * scrobble, history and ratings call) while the OAuth authorize PAGE
     * host stays public — a sandbox must never capture a browser redirect.
     *
     * S-trakt-040 (finding trakt-043) added the admission law this shape
     * needs: a base outside trakt.tv is only accepted with the explicit
     * override flag, so the seam cannot be pointed at an arbitrary origin by
     * a string that slipped into a constructor.
     */
    public function testBaseUrlSeamRedirectsApiSurfaceButNeverAuthorize(): void
    {
        $http = new MockHttpClient([
            ['action' => 'stop', 'watched_at' => '2026-06-28T00:00:00Z'],
            ['added' => ['movies' => 1]],
            [['id' => 1]],
            [['id' => 2]],
            ['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600],
        ]);
        $api = new TraktApi(
            $http,
            self::CLIENT_ID,
            self::CLIENT_SECRET,
            new NullLogger(),
            self::REDIRECT_URI,
            'https://sandbox.example',
            null,
            true,
        );

        $api->scrobbleStop($this->makeMovieItem(), 99.0, 'tok');
        $this->assertSame('https://sandbox.example/scrobble/stop', $http->lastUrl);

        $api->addToHistory($this->makeMovieItem(), new \DateTimeImmutable('2026-06-28T12:34:56+00:00'), 'tok');
        $this->assertSame('https://sandbox.example/sync/history', $http->lastUrl);

        $api->getWatchedHistory('testuser', 'tok');
        $this->assertStringStartsWith('https://sandbox.example/users/testuser/history', $http->lastUrl);

        $api->getRatings('testuser', 'tok');
        $this->assertStringStartsWith('https://sandbox.example/users/testuser/ratings', $http->lastUrl);

        $api->exchangeCode('code-123', 'verifier-abc');
        $this->assertSame('https://sandbox.example/oauth/token', $http->lastUrl);

        $authUrl = $api->getAuthUrl('state-1', 'verifier-1');
        $this->assertStringContainsString('https://trakt.tv/oauth/authorize?', $authUrl);
        $this->assertStringNotContainsString('sandbox.example', $authUrl);
    }

    /**
     * The seam is a default, not a global: omitting baseUrl keeps every
     * historic api.trakt.tv wire shape byte-identical (existing exact-URL
     * assertions stay green), and authorize was already host-independent.
     */
    public function testDefaultBaseUrlKeepsHistoricApiHost(): void
    {
        $http = new MockHttpClient([['action' => 'stop', 'watched_at' => '2026-06-28T00:00:00Z']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $api->scrobbleStop($this->makeMovieItem(), 99.0, 'tok');
        $this->assertSame('https://api.trakt.tv/scrobble/stop', $http->lastUrl);
    }

    // --- S-trakt-040: URL admission (findings trakt-042, trakt-043, trakt-066) ---

    /**
     * Finding trakt-042, acceptance clause 1: the authorize-URL build refuses
     * without a configured redirect_uri. On the parent this is RED — the
     * client silently substituted `https://localhost/api/v1/oauth/trakt/
     * callback`, a URL that matches no real Trakt app registration, so the
     * user authenticated and Trakt rejected the code afterwards.
     */
    public function testGetAuthUrlRefusesWithoutAConfiguredRedirectUri(): void
    {
        $http = new MockHttpClient();
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessageMatches('/without a configured redirect_uri/');

        $api->getAuthUrl('state-1', 'verifier-1');
    }

    /**
     * The refusal must not leak a placeholder into a partial URL: nothing is
     * built, and no localhost value exists anywhere to be found.
     */
    public function testUnconfiguredRedirectUriNeverReachesTheWireAsALocalhostValue(): void
    {
        $http = new MockHttpClient();
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        try {
            $api->getAuthUrl('state-1', 'verifier-1');
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertStringNotContainsString('localhost', $e->getMessage());
        }

        $this->assertSame('', $http->lastUrl, 'the refusal sends nothing');
    }

    /**
     * Finding trakt-042: the code exchange needs the same value Trakt matched
     * at authorize time, so it refuses too. The refresh leg deliberately does
     * NOT — it never needed a callback, and refusing it would break every
     * already-linked install that has no redirect_uri configured.
     */
    public function testExchangeCodeRefusesWithoutAConfiguredRedirectUri(): void
    {
        $http = new MockHttpClient([['access_token' => 'a', 'refresh_token' => 'b']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessageMatches('/authorization-code exchange/');

        $api->exchangeCode('auth-code', 'code-verifier');
    }

    public function testRefreshAccessTokenWorksWithoutAConfiguredRedirectUri(): void
    {
        $http = new MockHttpClient([['access_token' => 'a', 'refresh_token' => 'b', 'expires_in' => 3600]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $result = $api->refreshAccessToken('old-refresh-token');

        $this->assertSame('a', $result['access_token']);
        $this->assertArrayNotHasKey(
            'redirect_uri',
            $http->lastData,
            'an unconfigured callback is absent from the body, never the old placeholder'
        );
    }

    /**
     * ...and a configured one still rides the refresh body byte-ident, in the
     * historic key order, so linked installs see no wire change.
     */
    public function testRefreshAccessTokenStillSendsAConfiguredRedirectUri(): void
    {
        $http = new MockHttpClient([['access_token' => 'a', 'refresh_token' => 'b', 'expires_in' => 3600]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger(), self::REDIRECT_URI);

        $api->refreshAccessToken('old-refresh-token');

        $this->assertSame(self::REDIRECT_URI, $http->lastData['redirect_uri'] ?? null);
        $this->assertSame(
            ['refresh_token', 'client_id', 'client_secret', 'redirect_uri', 'grant_type'],
            array_keys($http->lastData),
            'the wire shape must not drift'
        );
    }

    /**
     * Finding trakt-043, acceptance clause 2: the base-URL seam is https plus
     * a trakt.tv allowlist. Any other origin has to be asked for by name.
     *
     * @param array{0: string, 1: string} $case [url, reason]
     */
    #[DataProvider('rejectedBaseUrlProvider')]
    public function testBaseUrlSeamRejectsHostsOutsideTheTraktAllowlist(string $url, string $reason): void
    {
        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessageMatches('/' . $reason . '/');

        new TraktApi(
            new MockHttpClient(),
            self::CLIENT_ID,
            self::CLIENT_SECRET,
            new NullLogger(),
            null,
            $url,
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function rejectedBaseUrlProvider(): array
    {
        return [
            'plain http' => ['http://api.trakt.tv', 'https'],
            // The bypass this finding is about: a suffix that only LOOKS like
            // the allowlisted domain.
            'lookalike suffix, no dot boundary' => ['https://evil-trakt.tv', 'not a trakt\.tv host'],
            'prefix of the real domain' => ['https://trakt.tv.example.com', 'not a trakt\.tv host'],
            'unrelated host' => ['https://attacker.invalid', 'not a trakt\.tv host'],
            'userinfo smuggling' => ['https://u:p@trakt.tv', 'userinfo'],
            'query on the base' => ['https://api.trakt.tv/?token=x', 'query'],
            'trailing slash' => ['https://api.trakt.tv/', 'trailing slash'],
            'relative value' => ['/oauth/token', 'https'],
            'embedded newline (log forgery)' => ["https://api.trakt.tv\nINJECTED", 'control character'],
        ];
    }

    /**
     * The allowlist is the apex domain and its subdomains, case-folded, and
     * an admitted value passes through untouched.
     */
    public function testTraktSubdomainsAreAdmittedWithoutTheOverrideFlag(): void
    {
        foreach (['https://api.trakt.tv', 'https://trakt.tv', 'https://API.Trakt.TV'] as $url) {
            $http = new MockHttpClient([['action' => 'stop']]);
            $api = new TraktApi(
                $http,
                self::CLIENT_ID,
                self::CLIENT_SECRET,
                new NullLogger(),
                null,
                $url,
            );

            $api->scrobbleStop($this->makeMovieItem(), 50.0, 'tok');

            $this->assertSame($url . '/scrobble/stop', $http->lastUrl);
        }
    }

    /**
     * The override flag is what makes a non-Trakt base legal, and it changes
     * nothing else: the authorize host stays public (finding 038's boundary
     * still holds) and the value is admitted verbatim.
     */
    public function testOverrideFlagAdmitsASandboxBaseAndStillNeverMovesAuthorize(): void
    {
        $http = new MockHttpClient([['action' => 'stop']]);
        $api = new TraktApi(
            $http,
            self::CLIENT_ID,
            self::CLIENT_SECRET,
            new NullLogger(),
            self::REDIRECT_URI,
            'https://sandbox.example',
            null,
            true,
        );

        $api->scrobbleStop($this->makeMovieItem(), 50.0, 'tok');
        $this->assertSame('https://sandbox.example/scrobble/stop', $http->lastUrl);
        $this->assertStringContainsString('https://trakt.tv/oauth/authorize?', $api->getAuthUrl('s', 'v'));
    }

    /**
     * A rejected base must not degrade to the default: silently ignoring an
     * override would send a test double's (or a proxy's) traffic to the real
     * API, which is the opposite of what the operator asked for.
     */
    public function testRejectedBaseUrlDoesNotFallBackToThePublicHost(): void
    {
        $http = new MockHttpClient();

        try {
            new TraktApi(
                $http,
                self::CLIENT_ID,
                self::CLIENT_SECRET,
                new NullLogger(),
                null,
                'https://attacker.invalid',
            );
            $this->fail('Expected TraktApiException');
        } catch (TraktApiException $e) {
            $this->assertStringContainsString('attacker.invalid', $e->getMessage());
        }

        $this->assertSame('', $http->lastUrl);
    }

    /**
     * Finding trakt-066, acceptance clause 3: redirect_uri admission validates
     * SHAPE. On the parent any non-empty string was accepted and a malformed
     * one failed only deep in the upstream ceremony.
     */
    #[DataProvider('rejectedRedirectUriProvider')]
    public function testRedirectUriAdmissionRejectsMalformedValues(string $url, string $reason): void
    {
        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessageMatches('/' . $reason . '/');

        new TraktApi(
            new MockHttpClient(),
            self::CLIENT_ID,
            self::CLIENT_SECRET,
            new NullLogger(),
            $url,
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function rejectedRedirectUriProvider(): array
    {
        return [
            'plain http' => ['http://phlix.invalid/callback', 'https'],
            'not a URL at all' => ['/api/v1/oauth/trakt/callback', 'https'],
            'no host' => ['https:///', 'parseable'],
            'userinfo' => ['https://admin:pw@phlix.invalid/cb', 'userinfo'],
            'fragment (RFC 6749 3.1.2.3)' => ['https://phlix.invalid/cb#state', 'fragment'],
            'embedded CR (header forgery)' => ["https://phlix.invalid/cb\rINJECTED", 'control character'],
            'surrounding whitespace' => [' https://phlix.invalid/cb ', 'control character'],
        ];
    }

    /**
     * A shaped callback on a non-Trakt host is ADMITTED: the redirect URI
     * names the operator's own server, so the Trakt allowlist law belongs to
     * the base URL only — applying it here would reject every real install.
     */
    public function testRedirectUriOnTheOperatorsOwnHostIsAdmitted(): void
    {
        $http = new MockHttpClient();
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger(), self::REDIRECT_URI);

        $authUrl = $api->getAuthUrl('state-1', 'verifier-1');

        $this->assertStringContainsString(rawurlencode(self::REDIRECT_URI), $authUrl);
    }

    /**
     * A query is legal on a callback (some hosts route by it), so the shape
     * law must not reject one — the two fields share the shape helper but not
     * the base-URL extras.
     */
    public function testRedirectUriMayCarryAQuery(): void
    {
        $api = new TraktApi(
            new MockHttpClient(),
            self::CLIENT_ID,
            self::CLIENT_SECRET,
            new NullLogger(),
            'https://phlix.invalid/cb?user=42',
        );

        $this->assertStringContainsString('user%3D42', $api->getAuthUrl('s', 'v'));
    }

    /**
     * Structural pin: the placeholder constant is gone, so no future edit can
     * reintroduce a default the ceremony would fall back to.
     */
    public function testThereIsNoBuiltInRedirectUriDefaultLeftToDrift(): void
    {
        $this->assertFalse(
            (new \ReflectionClass(TraktApi::class))->hasConstant('DEFAULT_REDIRECT_URI'),
            'finding trakt-042: the localhost placeholder default must stay deleted'
        );
    }

    /**
     * Finding 032: a scrobble debug echo used to hand the logger the whole
     * decoded response body. A remote-chosen 5000-byte body must now arrive
     * as ONE bounded string — serialized, control-stripped, capped.
     */
    public function testScrobbleResponseDebugLogIsBounded(): void
    {
        $giant = str_repeat('A', 5000);
        $logs = [];
        $http = new MockHttpClient([['notes' => $giant]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, $this->recordingLogger($logs));

        $api->scrobbleStop($this->makeMovieItem(), 99.0, 'tok');

        $context = self::contextOf($logs, 'debug', 'Trakt API: scrobble response');
        $logged = $context['response'] ?? null;
        $this->assertIsString($logged);
        $this->assertStringNotContainsString($giant, $logged);
        $this->assertLessThanOrEqual(512 + 12, mb_strlen($logged));
        $this->assertStringEndsWith(' [truncated]', $logged);
    }

    /**
     * The bound is remote-text hygiene, not information loss for honest
     * bodies: a small response still renders to its exact JSON, byte-
     * identical (pins the render contract as well as the passthrough).
     */
    public function testScrobbleResponseDebugLogKeepsHonestBodyByteIdentical(): void
    {
        $logs = [];
        $http = new MockHttpClient([['action' => 'stop']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, $this->recordingLogger($logs));

        $api->scrobbleStop($this->makeMovieItem(), 99.0, 'tok');

        $context = self::contextOf($logs, 'debug', 'Trakt API: scrobble response');
        $this->assertSame('{"action":"stop"}', $context['response'] ?? null);
    }

    /**
     * Finding 032 on the return path: scrobble's watched_at is remote text.
     * Control bytes are stripped from the normal ISO shape (byte-clean
     * value passes through untouched), and an oversized remote value is
     * capped instead of flooding whatever logs the result.
     */
    public function testScrobbleReturnsBoundedWatchedAtAndStripsControlChars(): void
    {
        $http = new MockHttpClient([['action' => 'stop', 'watched_at' => "2026\x1b-06-28T00:00:00Z\n"]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $result = $api->scrobbleStop($this->makeMovieItem(), 99.0, 'tok');
        $this->assertSame('2026-06-28T00:00:00Z', $result['watched_at']);

        $giant = str_repeat('B', 5000);
        $http2 = new MockHttpClient([['action' => 'stop', 'watched_at' => $giant]]);
        $api2 = new TraktApi($http2, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $result2 = $api2->scrobbleStop($this->makeMovieItem(), 99.0, 'tok');
        $this->assertNotSame($giant, $result2['watched_at']);
        $this->assertLessThanOrEqual(512 + 12, mb_strlen((string) $result2['watched_at']));
        $this->assertStringEndsWith(' [truncated]', (string) $result2['watched_at']);
    }

    // --- finding trakt-030: scrobble reply shape ----------------------------

    /**
     * Trakt documents the scrobble reply as a NESTED
     * {"status":{"action":…,"ignore_type":…}} object. The nested shape is
     * read first, and an `ignored` verdict keeps its reason — the historic
     * code read only top-level keys, so every real reply looked empty.
     */
    public function testScrobbleParsesTheDocumentedNestedStatusShape(): void
    {
        $http = new MockHttpClient([[
            'status' => [
                'action' => 'ignored',
                'ignore_type' => 'already_playing',
                'watched_at' => '2026-06-28T00:00:00Z',
            ],
        ]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $result = $api->scrobbleStart($this->makeMovieItem(), 10.0, 'tok');

        $this->assertSame('ignored', $result['action']);
        $this->assertSame('already_playing', $result['ignore_type']);
        $this->assertSame('2026-06-28T00:00:00Z', $result['watched_at']);
        $this->assertArrayNotHasKey('drift', $result);
        $this->assertArrayNotHasKey('skipped', $result);
    }

    /**
     * The legacy top-level shape still parses — a tolerant reader, not a
     * second contract: same action, same watched_at, no drift flag.
     */
    public function testScrobbleStillToleratesTheLegacyTopLevelShape(): void
    {
        $http = new MockHttpClient([[
            'action' => 'stop',
            'watched_at' => '2026-06-28T00:00:00Z',
            'ignore_type' => 'paused',
        ]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $result = $api->scrobbleStop($this->makeMovieItem(), 99.0, 'tok');

        $this->assertSame('stop', $result['action']);
        $this->assertSame('paused', $result['ignore_type']);
        $this->assertSame('2026-06-28T00:00:00Z', $result['watched_at']);
        $this->assertArrayNotHasKey('drift', $result);
    }

    /**
     * The nested shape wins where both are present, so a proxy that echoes a
     * top-level key cannot overrule the server's own status block.
     */
    public function testScrobblePrefersNestedStatusOverAConflictingTopLevelKey(): void
    {
        $http = new MockHttpClient([[
            'action' => 'start',
            'status' => ['action' => 'ignored', 'ignore_type' => 'too_high_percent'],
        ]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $result = $api->scrobbleStart($this->makeMovieItem(), 95.0, 'tok');

        $this->assertSame('ignored', $result['action']);
        $this->assertSame('too_high_percent', $result['ignore_type']);
    }

    /**
     * The fabricated fallbacks are gone. A reply that names no action used to
     * be answered with the action we ASKED for and a local date('c'), which
     * made total shape drift indistinguishable from a confirmed scrobble;
     * now the action is null, the reply is flagged, and a timestamp the
     * server never sent is not invented.
     */
    public function testScrobbleReportsDriftInsteadOfFabricatingActionAndTimestamp(): void
    {
        $http = new MockHttpClient([['note' => 'no status here']]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $result = $api->scrobblePause($this->makeMovieItem(), 50.0, 'tok');

        $this->assertNull($result['action']);
        $this->assertTrue($result['drift']);
        $this->assertArrayNotHasKey('watched_at', $result);
        $this->assertSame('POST', $http->lastMethod);
    }

    /**
     * An action outside the enumerated set is drift, not a success — a
     * non-string is the same. The allowed values are pinned as data so the
     * list itself is under test, not just its use.
     *
     * @return array<string, array{mixed}>
     */
    public static function unenumeratedActionProvider(): array
    {
        return [
            'invented verb' => ['refresh'],
            'empty string' => [''],
            'null' => [null],
            'int' => [7],
            'array' => [['start']],
        ];
    }

    #[DataProvider('unenumeratedActionProvider')]
    public function testScrobbleRejectsAnActionOutsideTheEnumeratedSet(mixed $rawAction): void
    {
        $http = new MockHttpClient([['status' => ['action' => $rawAction]]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $result = $api->scrobbleStart($this->makeMovieItem(), 10.0, 'tok');

        $this->assertNull($result['action']);
        $this->assertTrue($result['drift']);
    }

    public function testScrobbleActionSetIsExactlyTheDocumentedFive(): void
    {
        $this->assertSame(
            ['start', 'pause', 'stop', 'completed', 'ignored'],
            TraktApi::SCROBBLE_ACTIONS,
            'the accepted scrobble answers are enumerated, never widened by silence'
        );
    }

    /**
     * Every enumerated action parses honestly (and only `ignored` is expected
     * to carry an ignore_type — the reader does not filter the field by
     * action, so a reason beside any answer still reaches the caller).
     *
     * @return array<string, array{string}>
     */
    public static function enumeratedActionProvider(): array
    {
        return [
            'start' => ['start'],
            'pause' => ['pause'],
            'stop' => ['stop'],
            'completed' => ['completed'],
            'ignored' => ['ignored'],
        ];
    }

    #[DataProvider('enumeratedActionProvider')]
    public function testEveryEnumeratedActionParsesFromTheNestedShape(string $action): void
    {
        $http = new MockHttpClient([['status' => ['action' => $action]]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $result = $api->scrobbleStart($this->makeMovieItem(), 10.0, 'tok');

        $this->assertSame($action, $result['action']);
        $this->assertArrayNotHasKey('drift', $result);
    }

    /**
     * A remote ignore_type is remote text and crosses the same bound as
     * watched_at (finding 032 law applies to the new field too).
     */
    public function testScrobbleBoundsRemoteIgnoreTypeText(): void
    {
        $giant = str_repeat('E', 5000);
        $http = new MockHttpClient([['status' => ['action' => 'ignored', 'ignore_type' => $giant]]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $result = $api->scrobbleStart($this->makeMovieItem(), 10.0, 'tok');

        $this->assertNotSame($giant, $result['ignore_type']);
        $this->assertLessThanOrEqual(512 + 12, mb_strlen((string) $result['ignore_type']));
        $this->assertStringEndsWith(' [truncated]', (string) $result['ignore_type']);
    }

    /**
     * The no-external-ID path never touched the wire, so its local action and
     * timestamp stay honest — the removal above must not reach into it.
     */
    public function testScrobbleSkippedPathStillReportsLocallyKnownAction(): void
    {
        $http = new MockHttpClient([['status' => ['action' => 'ignored']]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, new NullLogger());

        $item = new \Phlix\Media\Library\MediaItem(
            id: 'mi-no-id-2',
            name: 'Still No-ID',
            type: 'movie',
            path: '/movies/no-id.mkv',
            metadata: [],
        );

        $result = $api->scrobbleStart($item, 10.0, 'tok');

        $this->assertSame('start', $result['action']);
        $this->assertTrue($result['skipped']);
        $this->assertArrayHasKey('watched_at', $result);
        $this->assertArrayNotHasKey('drift', $result);
        $this->assertSame('', $http->lastMethod);
    }

    public function testAddToHistoryResponseDebugLogIsBounded(): void
    {
        $giant = str_repeat('C', 5000);
        $logs = [];
        $http = new MockHttpClient([['notes' => $giant]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, $this->recordingLogger($logs));

        $api->addToHistory($this->makeMovieItem(), new \DateTimeImmutable('2026-06-28T12:34:56+00:00'), 'tok');

        $context = self::contextOf($logs, 'debug', 'Trakt API: add to history response');
        $logged = $context['response'] ?? null;
        $this->assertIsString($logged);
        $this->assertStringNotContainsString($giant, $logged);
        $this->assertLessThanOrEqual(512 + 12, mb_strlen($logged));
    }

    public function testAddRatingResponseDebugLogIsBounded(): void
    {
        $giant = str_repeat('D', 5000);
        $logs = [];
        $http = new MockHttpClient([['notes' => $giant]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, $this->recordingLogger($logs));

        $api->addRating($this->makeMovieItem(), 7, 'tok');

        $context = self::contextOf($logs, 'debug', 'Trakt API: add rating response');
        $logged = $context['response'] ?? null;
        $this->assertIsString($logged);
        $this->assertStringNotContainsString($giant, $logged);
        $this->assertLessThanOrEqual(512 + 12, mb_strlen($logged));
    }

    public function testRemoveRatingResponseDebugLogIsBounded(): void
    {
        $giant = str_repeat('E', 5000);
        $logs = [];
        $http = new MockHttpClient([['notes' => $giant]]);
        $api = new TraktApi($http, self::CLIENT_ID, self::CLIENT_SECRET, $this->recordingLogger($logs));

        $api->removeRating($this->makeMovieItem(), 'tok');

        $context = self::contextOf($logs, 'debug', 'Trakt API: remove rating response');
        $logged = $context['response'] ?? null;
        $this->assertIsString($logged);
        $this->assertStringNotContainsString($giant, $logged);
        $this->assertLessThanOrEqual(512 + 12, mb_strlen($logged));
    }

    /**
     * PSR-3 capture double: records debug/warning calls by reference so a
     * test can assert on exactly what reached the log pipeline.
     *
     * @param list<array{level: string, message: string, context: array<array-key, mixed>}> $logs
     */
    private function recordingLogger(array &$logs): LoggerInterface
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger
            ->method('debug')
            ->willReturnCallback(
                static function (string|\Stringable $message, array $context = []) use (&$logs): void {
                    $logs[] = ['level' => 'debug', 'message' => (string) $message, 'context' => $context];
                }
            );
        $logger
            ->method('warning')
            ->willReturnCallback(
                static function (string|\Stringable $message, array $context = []) use (&$logs): void {
                    $logs[] = ['level' => 'warning', 'message' => (string) $message, 'context' => $context];
                }
            );

        return $logger;
    }

    /**
     * @param list<array{level: string, message: string, context: array<array-key, mixed>}> $logs
     *
     * @return array<array-key, mixed>
     */
    private static function contextOf(array $logs, string $level, string $message): array
    {
        foreach ($logs as $log) {
            if ($log['level'] === $level && $log['message'] === $message) {
                return $log['context'];
            }
        }

        self::fail('no ' . $level . ' log captured for message: ' . $message);
    }
}

// The canonical MediaItem stub (with a host-faithful fromRow()) is defined
// once in tests/bootstrap.php; the duplicate MediaItemStub that used to
// live here carried a fabricated 'movie' type default and read the wrong
// row key (review trakt__srphp finding phlix-trakt-022) and is removed.

final class MockHttpClient implements HttpClientInterface
{
    public string $lastMethod = '';
    public string $lastUrl = '';
    public array $lastData = [];
    public array $lastHeaders = [];

    /** @var array<array> */
    private array $responses;
    private int $responseIndex = 0;

    /**
     * @param array<array> $responses Queue of responses to return
     */
    public function __construct(array $responses = [])
    {
        $this->responses = $responses;
    }

    public function get(string $url, array $params = [], array $headers = []): array
    {
        $this->lastMethod = 'GET';
        $this->lastUrl = $url;
        $this->lastHeaders = $headers;

        if (!empty($params)) {
            $this->lastUrl .= '?' . http_build_query($params);
        }

        return $this->getNextResponse();
    }

    public function post(string $url, array $data = [], array $headers = []): array
    {
        $this->lastMethod = 'POST';
        $this->lastUrl = $url;
        $this->lastData = $data;
        $this->lastHeaders = $headers;

        return $this->getNextResponse();
    }

    private function getNextResponse(): array
    {
        if ($this->responseIndex >= count($this->responses)) {
            // trakt-096 (S-trakt-062): an exhausted queue used to answer []
            // forever, so an over-asserting test passed vacuously on
            // responses the real transport would never give. Fail loudly —
            // every call must be one the test planned for.
            throw new \RuntimeException(
                'MockHttpClient queue exhausted after ' . $this->responseIndex
                . ' response(s); refusing to invent an empty answer for ' . $this->lastMethod . ' ' . $this->lastUrl
            );
        }

        return $this->responses[$this->responseIndex++];
    }
}

/**
 * Transport whose post() fails the way the real HttpClient fails on a
 * non-2xx: by throwing. Used to pin that revokeToken() propagates the
 * failure to its caller instead of swallowing a best-effort leg.
 */
final class ThrowingRevokeClient implements HttpClientInterface
{
    public function get(string $url, array $params = [], array $headers = []): array
    {
        return [];
    }

    public function post(string $url, array $data = [], array $headers = []): array
    {
        throw new TraktApiException('HTTP 503', 503);
    }
}
