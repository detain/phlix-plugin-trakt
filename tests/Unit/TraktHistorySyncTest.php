<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Auth\WatchHistory;
use Phlix\Plugins\Scrobbler\Trakt\DurationSizing;
use Phlix\Plugins\Scrobbler\Trakt\TraktApi;
use Phlix\Plugins\Scrobbler\Trakt\TraktApiException;
use Phlix\Plugins\Scrobbler\Trakt\TraktAuthenticationException;
use Phlix\Plugins\Scrobbler\Trakt\TraktHistorySync;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use Phlix\Tests\Unit\Plugins\Scrobbler\Trakt\Support\TraktTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Workerman\MySQL\Connection;

/**
 * Tests for TraktHistorySync findMediaItemId behavior.
 *
 * Uses reflection to test the private findMediaItemId method with a custom DB double.
 */
#[AllowMockObjectsWithoutExpectations]
final class TraktHistorySyncTest extends TraktTestCase
{
    private function createSync(Connection $db, ?LoggerInterface $logger = null): TraktHistorySync
    {
        $api = $this->createStub(TraktApi::class);
        $watchHistory = $this->createStub(WatchHistory::class);
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            username: 'testuser'
        );

        return new TraktHistorySync(
            $api,
            $watchHistory,
            $settings,
            $db,
            $logger ?? new NullLogger()
        );
    }

    /**
     * Resolve one entry through the private batch resolver (TRK-10).
     */
    private function invokeFindMediaItemId(TraktHistorySync $sync, array $item): ?string
    {
        $reflection = new \ReflectionClass($sync);
        $method = $reflection->getMethod('resolveMediaItemIdsBatch');
        $method->setAccessible(true);

        /** @var array<array-key, string|null> $out */
        $out = $method->invoke($sync, [$item]);

        return $out[0];
    }

    public function testFindMediaItemIdReturnsIdWhenTmdbIdMatches(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([[['id' => 'media-item-uuid-123', 'ext_id' => '123']]]);
        $sync = $this->createSync($db);

        $item = [
            'movie' => [
                'ids' => [
                    'trakt' => 1,
                    'slug' => 'movie-slug',
                    'imdb' => 'tt1234567',
                    'tmdb' => 123,
                ],
            ],
        ];

        $result = $this->invokeFindMediaItemId($sync, $item);

        $this->assertSame('media-item-uuid-123', $result);

        $calls = $db->getCalls();
        $this->assertCount(1, $calls);
        // Now uses JSON_EXTRACT for robust JSON querying, fallback to LIKE if needed
        $this->assertStringContainsString('JSON_EXTRACT', $calls[0]['sql']);
        $this->assertSame(['$.tmdb_id', '$.tmdb_id', '123'], $calls[0]['params']);
    }

    public function testFindMediaItemIdReturnsNullWhenNoIdsMatch(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([[], [], []]);
        $sync = $this->createSync($db);

        $item = [
            'movie' => [
                'ids' => [
                    'trakt' => 1,
                    'slug' => 'movie-slug',
                    'imdb' => 'tt1234567',
                    'tmdb' => 123,
                ],
            ],
        ];

        $result = $this->invokeFindMediaItemId($sync, $item);

        $this->assertNull($result);
    }

    public function testFindMediaItemIdReturnsNullWhenItemHasNoMovieOrEpisode(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([]);
        $sync = $this->createSync($db);

        $item = [
            'watched_at' => '2024-01-01T00:00:00Z',
            'action' => 'watch',
        ];

        $result = $this->invokeFindMediaItemId($sync, $item);

        $this->assertNull($result);
        $this->assertCount(0, $db->getCalls());
    }

    public function testFindMediaItemIdTriesTvdbWhenTmdbNotFound(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([[], [], [['id' => 'tvdb-media-item', 'ext_id' => '456']]]);
        $sync = $this->createSync($db);

        $item = [
            'episode' => [
                'ids' => [
                    'trakt' => 2,
                    'tvdb' => 456,
                    'imdb' => 'tt7654321',
                    'tmdb' => 789,
                ],
            ],
        ];

        $result = $this->invokeFindMediaItemId($sync, $item);

        $this->assertSame('tvdb-media-item', $result);
    }

    public function testFindMediaItemIdTriesImdbWhenTmdbAndTvdbNotFound(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([[], [], [['id' => 'imdb-media-item', 'ext_id' => 'tt9999999']]]);
        $sync = $this->createSync($db);

        $item = [
            'movie' => [
                'ids' => [
                    'trakt' => 3,
                    'slug' => 'movie-slug-2',
                    'imdb' => 'tt9999999',
                    'tmdb' => 111,
                ],
            ],
        ];

        $result = $this->invokeFindMediaItemId($sync, $item);

        $this->assertSame('imdb-media-item', $result);
    }

    /**
     * Law pin (review trakt__srphp m14): the '_resolved_media_item_id' test
     * seam is gone — untrusted Trakt payload data can no longer steer local
     * item resolution. The injected key is ignored and the external-id
     * lookup runs, so the DB-resolved id wins over anything the payload
     * tries to pre-seed.
     */
    public function testInjectedResolvedIdKeyInPayloadIsIgnored(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([[['id' => 'db-resolved-item', 'ext_id' => '123']]]);
        $sync = $this->createSync($db);

        $item = [
            'movie' => [
                'ids' => [
                    'trakt' => 1,
                    'tmdb' => 123,
                ],
            ],
            '_resolved_media_item_id' => 'attacker-chosen-uuid',
        ];

        $result = $this->invokeFindMediaItemId($sync, $item);

        $this->assertSame('db-resolved-item', $result);
        $this->assertNotEmpty($db->getCalls(), 'resolution must go through the DB lookup, not the payload key');
    }

    public function testFindMediaItemIdHandlesEpisodeIds(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([[['id' => 'episode-media-item', 'ext_id' => '456']]]);
        $sync = $this->createSync($db);

        $item = [
            'episode' => [
                'ids' => [
                    'trakt' => 2,
                    'tvdb' => 345,
                    'imdb' => 'tt6543210',
                    'tmdb' => 456,
                ],
            ],
        ];

        $result = $this->invokeFindMediaItemId($sync, $item);

        $this->assertSame('episode-media-item', $result);
    }

    public function testFindMediaItemIdSkipsEmptyExternalId(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([[], [], [['id' => 'skip-empty', 'ext_id' => '456']]]);
        $sync = $this->createSync($db);

        $item = [
            'movie' => [
                'ids' => [
                    'trakt' => 1,
                    'slug' => 'movie-slug',
                    'imdb' => '',  // empty - should be skipped
                    'tmdb' => 123,
                    'tvdb' => 456,  // tvdb is tried when tmdb fails and imdb is empty
                ],
            ],
        ];

        $result = $this->invokeFindMediaItemId($sync, $item);

        $this->assertSame('skip-empty', $result);
    }

    // --- Rating sync tests ---------------------------------------------------

    public function testSyncRatingsTraktToPhlixReturnsZeroWhenNotConfigured(): void
    {
        $api = $this->createStub(TraktApi::class);
        $db = new TraktHistorySyncTestDbDouble();
        $watchHistory = $this->createStub(WatchHistory::class);
        $settings = new TraktSettings(
            accessToken: null,
            refreshToken: null,
            username: '', // not configured
        );

        $sync = new TraktHistorySync(
            $api,
            $watchHistory,
            $settings,
            $db,
            new NullLogger()
        );

        $this->assertSame(0, $sync->syncRatingsTraktToPhlix('default'));
    }

    public function testSyncRatingsTraktToPhlixReturnsZeroWhenSyncDisabled(): void
    {
        $api = $this->createStub(TraktApi::class);
        $db = new TraktHistorySyncTestDbDouble();
        $watchHistory = $this->createStub(WatchHistory::class);
        $settings = new TraktSettings(
            accessToken: 'a',
            refreshToken: 'r',
            username: 'testuser',
            syncEnabled: false,
        );

        $sync = new TraktHistorySync(
            $api,
            $watchHistory,
            $settings,
            $db,
            new NullLogger()
        );

        $this->assertSame(0, $sync->syncRatingsTraktToPhlix('default'));
    }

    /**
     * C06 law (review trakt__srphp row 42): pulled ratings persist through the
     * canonical user_item_data.rating seam and never touch watch_history.
     *
     * The pre-fix version of this test asserted exactly(2) updateProgress
     * calls — it encoded the defect: the rating was dropped on the floor
     * (non-existent 6th argument) while the 0/0/completed upsert zeroed the
     * user's resume position, duration and progress.
     *
     * S-trakt-025 (finding trakt-056): the loop is batch-first now — ONE
     * external-id query resolves the whole pull and the profile owner is
     * asked ONCE, not per entry (the old shape seeded two owners because
     * it re-resolved the same profile twice; the owner never varied by
     * entry, that was the N+1). Two resolved entries therefore cost four
     * statements: batch, owner, upsert, upsert.
     */
    public function testSyncRatingsTraktToPhlixFetchesAndPersistsRatings(): void
    {
        $ratings = [
            ['movie' => ['ids' => ['tmdb' => 123], 'title' => 'Movie 1', 'year' => 2024], 'rating' => 8, 'rated_at' => '2024-01-01T00:00:00Z'],
            ['movie' => ['ids' => ['tmdb' => 456], 'title' => 'Movie 2', 'year' => 2023], 'rating' => 9, 'rated_at' => '2024-01-02T00:00:00Z'],
        ];

        $api = $this->createStub(TraktApi::class);
        $api->method('getRatings')->willReturn($ratings);

        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([
            [                                 // ONE batched external-id query answers both entries
                ['id' => 'local-id-1', 'ext_id' => '123'],
                ['id' => 'local-id-2', 'ext_id' => '456'],
            ],
            [['user_id' => 'user-1']],       // profile owner, resolved once
            [],                               // rating upsert, entry 1
            [],                               // rating upsert, entry 2
        ]);

        $watchHistory = $this->getMockBuilder(WatchHistory::class)
            ->onlyMethods(['updateProgress', 'getForMediaItem'])
            ->getMock();

        $watchHistory->expects($this->never())->method('updateProgress');

        $settings = new TraktSettings(
            accessToken: 'a',
            refreshToken: 'r',
            username: 'testuser',
            syncEnabled: true,
        );

        $sync = new TraktHistorySync(
            $api,
            $watchHistory,
            $settings,
            $db,
            new NullLogger()
        );

        $result = $sync->syncRatingsTraktToPhlix('profile-1');

        $this->assertSame(2, $result);

        $calls = $db->getCalls();
        $this->assertCount(4, $calls);
        $this->assertStringContainsString('IN (?,?)', $calls[0]['sql']);
        $ownerQueries = array_filter(
            $calls,
            static fn (array $c): bool => str_contains($c['sql'], 'FROM user_profiles')
        );
        $this->assertCount(1, $ownerQueries, 'the profile owner must be resolved once per pull, not per entry');
        $this->assertStringContainsString('INSERT INTO user_item_data', $calls[2]['sql']);
        $this->assertSame(['user-1', 'profile-1', 'local-id-1', 8], $calls[2]['params']);
        $this->assertStringContainsString('INSERT INTO user_item_data', $calls[3]['sql']);
        $this->assertSame(['user-1', 'profile-1', 'local-id-2', 9], $calls[3]['params']);
    }

    public function testSyncRatingsPhlixToTraktReturnsFalseWhenNotConfigured(): void
    {
        $api = $this->createStub(TraktApi::class);
        $db = new TraktHistorySyncTestDbDouble();
        $watchHistory = $this->createStub(WatchHistory::class);
        $settings = new TraktSettings(
            accessToken: null,
            refreshToken: null,
            username: '', // not configured
        );

        $sync = new TraktHistorySync(
            $api,
            $watchHistory,
            $settings,
            $db,
            new NullLogger()
        );

        $this->assertFalse($sync->syncRatingsPhlixToTrakt('media-id', 8));
    }

    public function testSyncRatingsPhlixToTraktReturnsFalseWhenSyncDisabled(): void
    {
        $api = $this->createStub(TraktApi::class);
        $db = new TraktHistorySyncTestDbDouble();
        $watchHistory = $this->createStub(WatchHistory::class);
        $settings = new TraktSettings(
            accessToken: 'a',
            refreshToken: 'r',
            username: 'testuser',
            syncEnabled: false,
        );

        $sync = new TraktHistorySync(
            $api,
            $watchHistory,
            $settings,
            $db,
            new NullLogger()
        );

        $this->assertFalse($sync->syncRatingsPhlixToTrakt('media-id', 8));
    }

    public function testSyncRatingsPhlixToTraktReturnsFalseWhenNoLocalHistory(): void
    {
        $api = $this->createStub(TraktApi::class);
        $db = new TraktHistorySyncTestDbDouble();
        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')->willReturn(null);

        $settings = new TraktSettings(
            accessToken: 'a',
            refreshToken: 'r',
            username: 'testuser',
            syncEnabled: true,
        );

        $sync = new TraktHistorySync(
            $api,
            $watchHistory,
            $settings,
            $db,
            new NullLogger()
        );

        $this->assertFalse($sync->syncRatingsPhlixToTrakt('media-id', 8));
    }

    public function testSyncRatingsPhlixToTraktCallsAddRating(): void
    {
        $api = $this->createMock(TraktApi::class);
        $api->expects($this->once())->method('addRating')->willReturn(['added' => true]);

        $db = new TraktHistorySyncTestDbDouble();
        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')->willReturn([
            'media_name' => 'Test Movie',
            'media_type' => 'movie',
            'metadata' => ['trakt_id' => 1],
        ]);

        $settings = new TraktSettings(
            accessToken: 'a',
            refreshToken: 'r',
            username: 'testuser',
            syncEnabled: true,
        );

        $sync = new TraktHistorySync(
            $api,
            $watchHistory,
            $settings,
            $db,
            new NullLogger()
        );

        $result = $sync->syncRatingsPhlixToTrakt('media-id', 7);

        $this->assertTrue($result);
    }

    public function testSyncRatingsPhlixToTraktClampsRatingToOneThroughTen(): void
    {
        $api = $this->createMock(TraktApi::class);
        $api->expects($this->once())
            ->method('addRating')
            ->with(
                $this->anything(),
                10, // 15 should be clamped to 10
                $this->anything()
            )
            ->willReturn(['added' => true]);

        $db = new TraktHistorySyncTestDbDouble();
        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')->willReturn([
            'media_name' => 'Test Movie',
            'media_type' => 'movie',
            'metadata' => [],
        ]);

        $settings = new TraktSettings(
            accessToken: 'a',
            refreshToken: 'r',
            username: 'testuser',
            syncEnabled: true,
        );

        $sync = new TraktHistorySync(
            $api,
            $watchHistory,
            $settings,
            $db,
            new NullLogger()
        );

        $result = $sync->syncRatingsPhlixToTrakt('media-id', 15);

        $this->assertTrue($result);
    }

    // --- Private method tests via reflection --------------------------------

    public function testFindMediaItemIdByExactTitleYearReturnsNullWhenTitleEmpty(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('findMediaItemIdByExactTitleYear');
        $method->setAccessible(true);

        $result = $method->invoke($sync, '', 2024, 'movie');

        $this->assertNull($result);
        $this->assertCount(0, $db->getCalls(), 'an empty title must not even ask the DB');
    }

    public function testFindMediaItemIdByExactTitleYearQueriesDbWithEqualityNotLike(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([[['id' => 'found-by-title']]]);
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('findMediaItemIdByExactTitleYear');
        $method->setAccessible(true);

        $result = $method->invoke($sync, '  Test   MOVIE ', 2024, 'movie');

        $this->assertSame('found-by-title', $result);

        $calls = $db->getCalls();
        $this->assertCount(1, $calls);
        // S-trakt-025 (trakt-026): equality, never LIKE; the remote title
        // is normalised (collapse + trim + case-fold) before it is bound.
        $this->assertStringNotContainsStringIgnoringCase('name LIKE', $calls[0]['sql']);
        $this->assertStringContainsString('LOWER(name) = ?', $calls[0]['sql']);
        $this->assertStringContainsString("JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '$.year')) = ?", $calls[0]['sql']);
        $this->assertSame(['test movie', '2024', 'movie'], $calls[0]['params']);
    }

    public function testExactTitleYearResolverRefusesMultiCandidateBinds(): void
    {
        // Two distinct local items match the exact normalized title+year:
        // which one LIMIT 1 would have picked is storage order, and a
        // remote payload must never steer that choice. Refuse instead.
        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([[['id' => 'cand-a'], ['id' => 'cand-b']]]);
        $logs = [];
        $sync = $this->createSync($db, $this->recordingLogger($logs));

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('findMediaItemIdByExactTitleYear');
        $method->setAccessible(true);

        $result = $method->invoke($sync, 'Star Wars', 1977, 'movie');

        $this->assertNull($result, 'an ambiguous exact match must bind NOTHING');
        $context = self::contextOf(
            $logs,
            'warning',
            'Trakt history sync: exact title/year match ambiguous; refusing to bind'
        );
        $this->assertSame(2, $context['candidates'] ?? null);
    }

    public function testExactTitleYearResolverBindsASingleCandidate(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([[['id' => 'only-one'], ['id' => 'only-one']]]);
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('findMediaItemIdByExactTitleYear');
        $method->setAccessible(true);

        // The same id reported twice is one candidate, not an ambiguity.
        $this->assertSame('only-one', $method->invoke($sync, 'Sole Item', null, 'movie'));
    }

    /**
     * S-trakt-025 r1 finding 1: parseIdColumnFromQueryResult lawfully admits
     * an int id column and hands it back as a string, but PHP coerces a
     * numeric-string ARRAY KEY to an int, so the candidate set's sole key was
     * an int and array_key_first() returned an int into a ?string return —
     * a TypeError under strict_types, not the fail-closed null the docblock
     * promises. The shipped schema stores CHAR(36) UUIDs, so today it is
     * unreachable; the resolver's own contract admits int ids, and pre-wiring
     * day is exactly when that fires. It must return a string.
     */
    public function testExactTitleYearResolverStaysInTheStringDomainForIntIdColumns(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([
            [['id' => 42]],                 // single int id
            [['id' => 7], ['id' => 7]],     // same int id twice: one candidate
            [['id' => 8], ['id' => 9]],     // two int ids: refuse the bind
        ]);
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('findMediaItemIdByExactTitleYear');
        $method->setAccessible(true);

        $single = $method->invoke($sync, 'Integer Id Item', 2024, 'movie');
        $this->assertSame('42', $single, 'an int id column resolves as a string id');
        $this->assertIsString($single);

        $this->assertSame('7', $method->invoke($sync, 'Repeated Int Id', 2024, 'movie'));
        $this->assertNull($method->invoke($sync, 'Ambiguous Int Ids', 2024, 'movie'));
    }

    public function testNormalizeTitleForMatchFailsClosedOnInvalidUtf8(): void
    {
        $method = new \ReflectionMethod(TraktHistorySync::class, 'normalizeTitleForMatch');
        $method->setAccessible(true);

        $this->assertSame('a b', $method->invoke(null, " A\t\n b "));
        // \xA0 alone is invalid UTF-8: the /u collapse fails and the title
        // normalises to '' — an unnormalisable remote title binds nothing.
        $this->assertSame('', $method->invoke(null, "\xA0"));
    }

    /**
     * S-trakt-025 r1 finding 5: the 1800-9999 trust gate on remote rating
     * years is now pinned directly, not only through normal-year paths. The
     * boundaries belong to the range; every corrupt numeric shape (the
     * phlix-trakt-034 family) and every non-number reads as "no year".
     */
    public function testRatingYearTrustsOnlyThePlausibleReleaseRange(): void
    {
        $method = new \ReflectionMethod(TraktHistorySync::class, 'ratingYear');
        $method->setAccessible(true);

        $this->assertSame(2024, $method->invoke(null, '2024'));
        $this->assertSame(1999, $method->invoke(null, 1999));
        $this->assertSame(1800, $method->invoke(null, 1800));
        $this->assertSame(9999, $method->invoke(null, '9999'));

        $this->assertNull($method->invoke(null, 1799));
        $this->assertNull($method->invoke(null, 10000));
        $this->assertNull($method->invoke(null, '1e400'));
        $this->assertNull($method->invoke(null, INF));
        $this->assertNull($method->invoke(null, '99999999999999999999999999'));
        $this->assertNull($method->invoke(null, 'n/a'));
        $this->assertNull($method->invoke(null, null));
    }

    public function testParseWatchedAtWithValidDate(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('parseWatchedAt');
        $method->setAccessible(true);

        $result = $method->invoke($sync, ['watched_at' => '2024-06-15T10:30:00Z']);

        $this->assertSame('2024', $result->format('Y'));
        $this->assertSame('06', $result->format('m'));
        $this->assertSame('15', $result->format('d'));
    }

    public function testParseWatchedAtWithInvalidDateFallsBackToNow(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('parseWatchedAt');
        $method->setAccessible(true);

        $before = new \DateTimeImmutable();
        $result = $method->invoke($sync, ['watched_at' => 'not-a-date']);
        $after = new \DateTimeImmutable();

        // Should fall back to "now" which is within the same second
        $this->assertGreaterThanOrEqual($before->format('Y-m-d'), $result->format('Y-m-d'));
        $this->assertLessThanOrEqual($after->format('Y-m-d'), $result->format('Y-m-d'));
    }

    public function testParseWatchedAtWithMissingKeyFallsBackToNow(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('parseWatchedAt');
        $method->setAccessible(true);

        $result = $method->invoke($sync, []);

        $before = new \DateTimeImmutable();
        $this->assertGreaterThanOrEqual($before->modify('-1 second'), $result);
    }

    /**
     * Finding 032: the title/year fallback logs the matched title, which is
     * remote text (it lifted out of a Trakt payload upstream). A giant
     * remote title must reach the debug log bounded, while the locally
     * shaped year/type/id pass through untouched.
     */
    public function testFindMediaItemIdByTitleYearBoundsRemoteTitleInSuccessLog(): void
    {
        $giant = str_repeat('F', 5000);
        $logs = [];
        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([[['id' => 'found-by-title']]]);
        $sync = $this->createSync($db, $this->recordingLogger($logs));

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('findMediaItemIdByExactTitleYear');
        $method->setAccessible(true);

        $result = $method->invoke($sync, $giant, 2024, 'movie');

        $this->assertSame('found-by-title', $result);

        $context = self::contextOf(
            $logs,
            'debug',
            'Trakt history sync: resolved media item via exact title/year fallback'
        );
        $logged = $context['title'] ?? null;
        $this->assertIsString($logged);
        $this->assertStringNotContainsString($giant, $logged);
        $this->assertLessThanOrEqual(512 + 12, mb_strlen($logged));
        $this->assertStringEndsWith(' [truncated]', $logged);
        $this->assertSame(2024, $context['year'] ?? null);
        $this->assertSame('movie', $context['type'] ?? null);
        $this->assertSame('found-by-title', $context['id'] ?? null);
    }

    /**
     * Finding 032: the parseWatchedAt failure warning logged the raw remote
     * value and a DateTimeImmutable message that EMBEDS it — both remote
     * text, both unbounded. Now each crosses the RemoteText boundary:
     * control bytes stripped, length capped, giant payload never in full.
     */
    public function testParseWatchedAtBoundsRemoteValueAndErrorInFailureLog(): void
    {
        $giant = str_repeat('G', 5000) . "\n\x1b";
        $logs = [];
        $db = new TraktHistorySyncTestDbDouble();
        $sync = $this->createSync($db, $this->recordingLogger($logs));

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('parseWatchedAt');
        $method->setAccessible(true);

        $result = $method->invoke($sync, ['watched_at' => $giant]);

        // Fallback-to-now behavior is unchanged by the hygiene fix.
        $this->assertInstanceOf(\DateTimeImmutable::class, $result);

        $context = self::contextOf(
            $logs,
            'warning',
            'Trakt history sync: failed to parse watched_at timestamp'
        );
        foreach (['watched_at', 'error'] as $key) {
            $logged = $context[$key] ?? null;
            $this->assertIsString($logged);
            $this->assertLessThanOrEqual(512 + 12, mb_strlen($logged), $key . ' must be bounded');
            $this->assertStringNotContainsString(str_repeat('G', 5000), $logged, $key . ' must not carry the giant');
            $this->assertStringNotContainsString("\n", $logged, $key . ' must have control bytes stripped');
            $this->assertStringNotContainsString(chr(27), $logged, $key . ' must have control bytes stripped');
        }
    }

    /**
     * PSR-3 capture double shared by the bounded-log tests in this file.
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

    public function testExtractDurationTicksFromTopLevel(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('extractDurationTicks');
        $method->setAccessible(true);

        $result = $method->invoke($sync, ['runtime' => 120]);

        // Trakt `runtime` is WHOLE MINUTES (TRK-S9): 120 min = 7200 s on the
        // host's arithmetic tick scale — the SAME constant extractDurationTicks
        // multiplies by (review trakt__srphp M7: the old 1_200_000_000 literal
        // baked in the 100-ns scale the test stub fabricated and the host
        // never used). Reading it as seconds sized a 2-hour film at 2 minutes.
        $this->assertSame(120 * 60 * WatchHistory::TICKS_PER_SECOND, $result);
    }

    public function testExtractDurationTicksFromMovieObject(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('extractDurationTicks');
        $method->setAccessible(true);

        $result = $method->invoke($sync, [
            'movie' => ['runtime' => 90],
        ]);

        // 90 minutes on the host's arithmetic tick scale (M7 re-pin, TRK-S9).
        $this->assertSame(90 * 60 * WatchHistory::TICKS_PER_SECOND, $result);
    }

    public function testExtractDurationTicksFromEpisodeObject(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('extractDurationTicks');
        $method->setAccessible(true);

        $result = $method->invoke($sync, [
            'episode' => ['runtime' => 45],
        ]);

        // 45 minutes on the host's arithmetic tick scale (M7 re-pin, TRK-S9).
        $this->assertSame(45 * 60 * WatchHistory::TICKS_PER_SECOND, $result);
    }

    /**
     * TRK-S9: the remote arm and the local {@see DurationSizing} arm read the
     * SAME unit for `runtime` (whole minutes) — a Trakt runtime and a TMDB
     * metadata runtime of equal value must size to identical ticks, so a
     * completed row cannot change length depending on which arm sized it.
     */
    public function testExtractDurationTicksAgreesWithLocalDurationSizing(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('extractDurationTicks');
        $method->setAccessible(true);

        foreach ([1, 22, 45, 90, 137] as $minutes) {
            $local = (int) round(
                DurationSizing::secondsFromMetadata(['runtime' => $minutes]) * WatchHistory::TICKS_PER_SECOND
            );
            $this->assertSame($local, $method->invoke($sync, ['runtime' => $minutes]), "runtime={$minutes}");
            $this->assertSame($local, $method->invoke($sync, ['movie' => ['runtime' => $minutes]]));
            $this->assertSame($local, $method->invoke($sync, ['episode' => ['runtime' => (string) $minutes]]));
        }
    }

    /**
     * TRK-S9: a non-positive remote runtime is "unknown", never a negative
     * or zero duration — the caller then falls back to local sizing.
     */
    public function testExtractDurationTicksTreatsNonPositiveRuntimeAsUnknown(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('extractDurationTicks');
        $method->setAccessible(true);

        $this->assertSame(0, $method->invoke($sync, ['runtime' => 0]));
        $this->assertSame(0, $method->invoke($sync, ['runtime' => -5]));
        $this->assertSame(0, $method->invoke($sync, ['movie' => ['runtime' => '0']]));
    }

    public function testExtractDurationTicksReturnsZeroWhenUnknown(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('extractDurationTicks');
        $method->setAccessible(true);

        $result = $method->invoke($sync, ['action' => 'watch']);

        $this->assertSame(0, $result);
    }

    /**
     * phlix-trakt-034: numeric shapes `is_numeric()` admits but an int-tick
     * cast cannot survive — scientific notation saturating to INF, the INF
     * string and float, integer strings wider than PHP_INT_MAX, finite
     * floats whose minutes×60×TICKS product passes the int ceiling. None
     * is a duration; every one must read as UNKNOWN (0).
     *
     * @return array<string, array{0: mixed}>
     */
    public static function untrustedRuntimeShapeProvider(): array
    {
        return [
            'scientific-inf-string' => ['1e400'],
            'scientific-inf-upper' => ['1E400'],
            'inf-string' => ['INF'],
            'inf-float' => [INF],
            'huge-int-string' => ['99999999999999999999999999'],
            'huge-finite-float' => [1.0e18],
        ];
    }

    #[DataProvider('untrustedRuntimeShapeProvider')]
    public function testExtractDurationTicksRejectsUntrustedRuntimeShapes(mixed $runtime): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('extractDurationTicks');
        $method->setAccessible(true);

        $this->assertSame(0, $method->invoke($sync, ['runtime' => $runtime]), 'top-level arm');
        $this->assertSame(0, $method->invoke($sync, ['movie' => ['runtime' => $runtime]]), 'movie arm');
        $this->assertSame(0, $method->invoke($sync, ['episode' => ['runtime' => $runtime]]), 'episode arm');
    }

    /**
     * phlix-trakt-034: the local sizing arm answers the same call with the
     * same law — an out-of-int-range shape yields 0.0 (unknown) on either
     * arm. (The minutes×60 overflow of an in-range giant is pinned by
     * {@see self::testSecondsFromMetadataRejectsMinutesOverflow()}.)
     *
     * @return array<string, array{0: mixed}>
     */
    public static function untrustedSecondsShapeProvider(): array
    {
        return [
            'scientific-inf-string' => ['1e400'],
            'scientific-inf-upper' => ['1E400'],
            'inf-string' => ['INF'],
            'inf-float' => [INF],
            'huge-int-string' => ['99999999999999999999999999'],
        ];
    }

    #[DataProvider('untrustedSecondsShapeProvider')]
    public function testSecondsFromMetadataRejectsUntrustedShapes(mixed $value): void
    {
        $this->assertSame(0.0, DurationSizing::secondsFromMetadata(['duration_seconds' => $value]), 'seconds arm');
        $this->assertSame(0.0, DurationSizing::secondsFromMetadata(['runtime' => $value]), 'minutes arm');
        $this->assertSame(0.0, DurationSizing::secondsFromMetadata([
            'duration_seconds' => $value,
            'runtime' => $value,
        ]), 'both arms');
    }

    public function testSecondsFromMetadataRejectsMinutesOverflow(): void
    {
        // 1e18 minutes survives the candidate gate (an int can hold it as
        // seconds) but its minutes×60 product cannot — sizing it would
        // wrap on the int cast downstream, so it reads as unknown.
        $this->assertSame(0.0, DurationSizing::secondsFromMetadata(['runtime' => 1.0e18]));
    }

    public function testBuildMediaItemCreatesCorrectInstance(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('buildMediaItem');
        $method->setAccessible(true);

        $result = $method->invoke($sync, 'test-id', [
            'media_name' => 'Test Movie',
            'media_type' => 'movie',
            'metadata' => ['trakt_id' => 123],
        ]);

        $this->assertInstanceOf(\Phlix\Media\Library\MediaItem::class, $result);
        $this->assertSame('test-id', $result->id);
        $this->assertSame('Test Movie', $result->name);
        $this->assertSame('movie', $result->type);
        $this->assertSame(['trakt_id' => 123], $result->metadata);
    }

    public function testBuildMediaItemHandlesMissingFields(): void
    {
        $db = new TraktHistorySyncTestDbDouble();
        $sync = $this->createSync($db);

        $ref = new \ReflectionClass($sync);
        $method = $ref->getMethod('buildMediaItem');
        $method->setAccessible(true);

        $result = $method->invoke($sync, 'test-id', []);

        $this->assertSame('test-id', $result->id);
        $this->assertSame('Unknown', $result->name);
        $this->assertSame('movie', $result->type);
        $this->assertSame([], $result->metadata);
    }

    /**
     * Wire-provenance: entries below are verbatim `movie`/`episode`/`show`
     * history shapes from the Trakt API documentation for
     * `/users/{id}/history` (fetched 2026-10-30 from the official API
     * blueprint, e.g. the "Pawnee Zoo" / "The Dark Knight" samples). They are
     * the shape TraktHistorySync's parsers were written for — unlike the
     * `/watched` summary the pull historically called, whose show entries nest
     * `seasons[].episodes[]` and never carry a top-level `episode` key
     * (review trakt__srphp M5).
     */
    public function testFindMediaItemIdResolvesRealHistoryEntryShapes(): void
    {
        $movieEntry = [
            'id' => 1982346,
            'watched_at' => '2014-03-31T09:28:53.000Z',
            'action' => 'scrobble',
            'type' => 'movie',
            'movie' => [
                'title' => 'The Dark Knight',
                'year' => 2008,
                'ids' => [
                    'trakt' => 4,
                    'slug' => 'the-dark-knight-2008',
                    'imdb' => 'tt0468569',
                    'tmdb' => 155,
                ],
            ],
        ];

        $episodeEntry = [
            'id' => 1982347,
            'watched_at' => '2014-02-27T09:28:53.000Z',
            'action' => 'checkin',
            'type' => 'episode',
            'episode' => [
                'season' => 2,
                'number' => 1,
                'title' => 'Pawnee Zoo',
                'ids' => [
                    'trakt' => 251,
                    'tvdb' => 797571,
                    'imdb' => null,
                    'tmdb' => 397629,
                ],
            ],
            'show' => [
                'title' => 'Parks and Recreation',
                'year' => 2009,
                'ids' => [
                    'trakt' => 4,
                    'slug' => 'parks-and-recreation',
                    'tvdb' => 84912,
                    'imdb' => 'tt1266020',
                    'tmdb' => 8592,
                ],
            ],
        ];

        // A show-level history entry carries neither top-level movie/episode.
        $showEntry = [
            'id' => 1982349,
            'watched_at' => '2014-02-20T09:28:53.000Z',
            'action' => 'watch',
            'type' => 'show',
            'show' => [
                'title' => 'Breaking Bad',
                'year' => 2008,
                'ids' => [
                    'trakt' => 1388,
                    'slug' => 'breaking-bad',
                    'tvdb' => 81189,
                    'imdb' => 'tt0903747',
                    'tmdb' => 1396,
                ],
            ],
        ];

        $db = new TraktHistorySyncTestDbDouble();
        $db->setResults([[['id' => 'media-uuid-dark-knight', 'ext_id' => '155']]]);
        $sync = $this->createSync($db);

        $this->assertSame(
            'media-uuid-dark-knight',
            $this->invokeFindMediaItemId($sync, $movieEntry),
            'movie history entries resolve through their external ids',
        );

        $db2 = new TraktHistorySyncTestDbDouble();
        $db2->setResults([[['id' => 'media-uuid-pawnee-zoo', 'ext_id' => '397629']]]);
        $sync2 = $this->createSync($db2);

        $this->assertSame(
            'media-uuid-pawnee-zoo',
            $this->invokeFindMediaItemId($sync2, $episodeEntry),
            'episode history entries resolve through their external ids — the shape the /watched endpoint never produced',
        );

        $this->assertNull(
            $this->invokeFindMediaItemId($sync2, $showEntry),
            'show-level entries have no local analogue and are skipped by design',
        );
    }

    /**
     * A 401 surfacing from inside the pull is NOT a transient blip: the sync
     * method must rethrow it so the plugin's pull entries can run "one gated
     * refresh then one re-pull" (review trakt__secaudit Major-2 — the blanket
     * parent catch turned permanent auth death into one generic warning line).
     */
    public function testSyncTraktToPhlixRethrowsAuthenticationFailure(): void
    {
        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willThrowException(
            new TraktAuthenticationException('Unauthorized', 401),
        );

        $sync = new TraktHistorySync(
            $api,
            $this->createMock(WatchHistory::class),
            new TraktSettings(
                accessToken: 'test-access',
                refreshToken: 'test-refresh',
                username: 'testuser',
                syncEnabled: true,
            ),
            $this->createMock(Connection::class),
            new NullLogger(),
        );

        $this->expectException(TraktAuthenticationException::class);
        $sync->syncTraktToPhlix('profile-1');
    }

    /**
     * Transient (non-auth) API failures keep the shipped behavior: warn and
     * return 0 — no writes are attempted (the fetch aborts first).
     */
    public function testSyncTraktToPhlixSwallowsTransientApiFailureAndReturnsZero(): void
    {
        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willThrowException(
            new TraktApiException('boom', 500),
        );

        $watchHistory = $this->createMock(WatchHistory::class);
        $watchHistory->expects($this->never())->method('updateProgress');

        $sync = new TraktHistorySync(
            $api,
            $watchHistory,
            new TraktSettings(
                accessToken: 'test-access',
                refreshToken: 'test-refresh',
                username: 'testuser',
                syncEnabled: true,
            ),
            $this->createMock(Connection::class),
            new NullLogger(),
        );

        $this->assertSame(0, $sync->syncTraktToPhlix('profile-1'));
    }
}

/**
 * Custom DB double for TraktHistorySync tests.
 * Tracks query calls and returns configurable results.
 */
class TraktHistorySyncTestDbDouble extends Connection
{
    /** @var array<array> */
    private array $resultsToReturn = [];
    /** @var array<array{sql: string, params: array}> */
    private array $calls = [];

    public function __construct()
    {
        // Parent constructor requires params but they won't be used in tests
        parent::__construct('localhost', '3306', 'user', 'pass', 'test');
    }

    public function setResults(array $results): void
    {
        $this->resultsToReturn = $results;
        $this->calls = [];
    }

    /**
     * @return array<array{sql: string, params: array}>
     */
    public function getCalls(): array
    {
        return $this->calls;
    }

        public function query(string $sql, array $params = []): array
        {
            $this->calls[] = ['sql' => $sql, 'params' => $params];

            if (!empty($this->resultsToReturn)) {
                $result = array_shift($this->resultsToReturn);
                // Real Workerman returns [[row]] format for a single row
                // so $result[0]['id'] works. Fix the format here.
                if (isset($result[0]) && is_array($result[0])) {
                    return $result;
                }
                // Single row returned - wrap in outer array
                return [$result];
            }

            return [];
        }
}
