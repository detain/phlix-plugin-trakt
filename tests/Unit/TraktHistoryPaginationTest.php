<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Auth\WatchHistory;
use Phlix\Plugins\Scrobbler\Trakt\TraktApi;
use Phlix\Plugins\Scrobbler\Trakt\TraktHistorySync;
use Phlix\Plugins\Scrobbler\Trakt\TraktPlugin;
use Phlix\Plugins\Scrobbler\Trakt\TraktRateLimitException;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use Phlix\Tests\Unit\Plugins\Scrobbler\Trakt\Support\TraktTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Workerman\MySQL\Connection;

/**
 * Consequence tests for Trakt history pagination.
 *
 * ## The defect
 *
 * `syncTraktToPhlix()` called `getWatchedHistory($username, $token, 1, 100)` —
 * page 1 only. Any user with more than 100 watched items had the remainder
 * silently dropped, and the sync reported success having imported a truncated
 * history. Nothing surfaced it: a partial import looks exactly like a complete
 * one from the outside.
 *
 * These assertions check the OBSERVABLE EFFECT — how many pages are actually
 * requested and how many items come back — not that a pagination helper exists.
 */
#[AllowMockObjectsWithoutExpectations]
final class TraktHistoryPaginationTest extends TraktTestCase
{
    protected function setUp(): void
    {
        // S-trakt-062: the base hook clears the static history watermark
        // around every test (trakt-095), so a shuffled run cannot inherit a
        // frontier written by another suite.
        parent::setUp();

        // The pacing law (phlix-trakt-008) reads the process-wide defer
        // window, so every walk in this file must start with it closed.
        TraktPlugin::resetRateLimit();
    }

    protected function tearDown(): void
    {
        TraktPlugin::resetRateLimit();

        parent::tearDown();
    }

    /**
     * @param list<list<array<string, mixed>>> $pages Successive API responses.
     */
    private function syncWithPages(array $pages, ?TraktApi &$api = null): TraktHistorySync
    {
        $api = $this->createStub(TraktApi::class);

        $calls = 0;
        $api->method('getWatchedHistory')->willReturnCallback(
            static function (string $u, string $t, int $page, int $limit) use ($pages, &$calls): array {
                $calls++;

                return $pages[$page - 1] ?? [];
            }
        );

        return new TraktHistorySync(
            $api,
            $this->createMock(WatchHistory::class),
            new TraktSettings(
                accessToken: 'test-access',
                refreshToken: 'test-refresh',
                username: 'testuser',
                syncEnabled: true,
            ),
            $this->createMock(Connection::class),
            new NullLogger()
        );
    }

    /**
     * The pager's configured page size, read from the class under test.
     *
     * S-trakt-06 raised it to the endpoint maximum; these tests pin the
     * OBSERVABLE pagination law (walk to the short page, bounded by the
     * cap), so they derive from the constant instead of hardcoding 100 —
     * the same discipline the cap test already applies.
     */
    private function pageSize(): int
    {
        $size = (new \ReflectionClass(TraktHistorySync::class))->getConstant('HISTORY_PAGE_SIZE');
        $this->assertIsInt($size);

        return $size;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fullPage(): array
    {
        return array_fill(0, $this->pageSize(), ['movie' => ['ids' => ['trakt' => 1]]]);
    }

    private function fetchAll(TraktHistorySync $sync): array
    {
        $ref = new \ReflectionClass(TraktHistorySync::class);
        $m = $ref->getMethod('fetchAllWatchedHistory');
        $m->setAccessible(true);

        /** @var array<mixed> $result */
        $result = $m->invoke($sync);

        return $result;
    }

    /**
     * CONSEQUENCE: a history spanning three pages must yield all three pages'
     * items, not just the first 100.
     *
     * Mutation-verified: restoring the single `getWatchedHistory(..., ..., 1, 100)`
     * call drops the count to 100 and fails this test.
     */
    public function test_history_spanning_multiple_pages_is_fetched_completely(): void
    {
        $size = $this->pageSize();
        $pages = [
            $this->fullPage(),                              // page 1: full -> continue
            $this->fullPage(),                              // page 2: full -> continue
            array_fill(0, 25, ['movie' => ['ids' => ['trakt' => 2]]]), // page 3: short -> stop
        ];

        $sync = $this->syncWithPages($pages);

        $this->assertCount(
            2 * $size + 25,
            $this->fetchAll($sync),
            'All three pages must be imported. Fetching only page 1 silently '
            . 'truncates the history of any user with more than one page of watched items.'
        );
    }

    /**
     * A single short page must not trigger a second request — the short page IS
     * the end-of-results signal.
     */
    public function test_a_single_short_page_stops_immediately(): void
    {
        $api = null;
        $sync = $this->syncWithPages([
            array_fill(0, 7, ['movie' => ['ids' => ['trakt' => 3]]]),
        ], $api);

        $this->assertCount(7, $this->fetchAll($sync));
    }

    /**
     * An empty first page yields nothing and does not loop.
     */
    public function test_empty_history_yields_no_items(): void
    {
        $sync = $this->syncWithPages([[]]);

        $this->assertSame([], $this->fetchAll($sync));
    }

    /**
     * CONSEQUENCE: the pager must be bounded.
     *
     * An API that never returns a short page must not spin forever inside a
     * resident Workerman worker. Feeding full pages indefinitely must terminate
     * at the page cap rather than hang.
     */
    public function test_pager_is_bounded_when_the_api_never_returns_a_short_page(): void
    {
        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturnCallback(
            fn (): array => $this->fullPage()   // always full: never signals the end
        );

        $sync = new TraktHistorySync(
            $api,
            $this->createMock(WatchHistory::class),
            new TraktSettings(
                accessToken: 'a',
                refreshToken: 'r',
                username: 'testuser',
                syncEnabled: true,
            ),
            $this->createMock(Connection::class),
            new NullLogger()
        );

        $ref = new \ReflectionClass(TraktHistorySync::class);
        $cap = $ref->getConstant('HISTORY_MAX_PAGES');
        $size = $ref->getConstant('HISTORY_PAGE_SIZE');
        $this->assertIsInt($cap);
        $this->assertIsInt($size);

        $this->assertCount(
            $cap * $size,
            $this->fetchAll($sync),
            'The pager must stop at HISTORY_MAX_PAGES rather than looping forever.'
        );
    }

    // --- ratings pager (PG-133) ----------------------------------------------

    /**
     * Build a sync whose getRatings feeds the given successive pages.
     *
     * @param list<list<array<string, mixed>>> $pages
     */
    private function syncWithRatingPages(array $pages, int &$calls = 0): TraktHistorySync
    {
        $api = $this->createStub(TraktApi::class);
        $api->method('getRatings')->willReturnCallback(
            /** @param mixed ...$args (username, token, type, page, limit) */
            function (mixed ...$args) use ($pages, &$calls): array {
                $calls++;
                $page = (int) ($args[3] ?? 1);

                return $pages[$page - 1] ?? [];
            }
        );

        return new TraktHistorySync(
            $api,
            $this->createMock(WatchHistory::class),
            new TraktSettings(
                accessToken: 'test-access',
                refreshToken: 'test-refresh',
                username: 'testuser',
                syncEnabled: true,
            ),
            $this->createMock(Connection::class),
            new NullLogger()
        );
    }

    /**
     * CONSEQUENCE: the ratings pull suffered the exact defect the history
     * pager was introduced to fix — only page 1 (100 items) was ever
     * fetched, so a user with 225 ratings silently imported 100. The
     * ratings feed must page to completion with the same stop laws.
     */
    public function test_ratings_spanning_multiple_pages_are_fetched_completely(): void
    {
        $size = $this->pageSize();
        $pages = [
            $this->fullPage(),                              // page 1: full -> continue
            $this->fullPage(),                              // page 2: full -> continue
            array_fill(0, 25, ['movie' => ['ids' => ['trakt' => 9]]]), // page 3: short -> stop
        ];

        $calls = 0;
        $sync = $this->syncWithRatingPages($pages, $calls);

        $ref = new \ReflectionClass(TraktHistorySync::class);
        $m = $ref->getMethod('fetchAllRatings');
        $m->setAccessible(true);

        /** @var array<mixed> $all */
        $all = $m->invoke($sync);

        $this->assertCount(
            2 * $size + 25,
            $all,
            'All three rating pages must be fetched; a page-1-only pull '
            . 'silently truncates every user with more than one page of ratings.'
        );
        $this->assertSame(3, $calls, 'the pager must stop at the short page');
    }

    /**
     * The ratings pager must be bounded by the same page cap — a resident
     * worker may never spin on an API that never returns a short page.
     */
    public function test_ratings_pager_is_bounded_by_the_page_cap(): void
    {
        $ref = new \ReflectionClass(TraktHistorySync::class);
        $m = $ref->getMethod('fetchAllRatings');
        $m->setAccessible(true);

        $cap = $ref->getConstant('HISTORY_MAX_PAGES');
        $size = $ref->getConstant('HISTORY_PAGE_SIZE');

        // An always-full stub never signals the end; only the cap may stop it.
        $api = $this->createStub(TraktApi::class);
        $api->method('getRatings')->willReturnCallback(fn (): array => $this->fullPage());
        $sync = new TraktHistorySync(
            $api,
            $this->createMock(WatchHistory::class),
            new TraktSettings(accessToken: 'a', refreshToken: 'r', username: 'testuser', syncEnabled: true),
            $this->createMock(Connection::class),
            new NullLogger()
        );

        /** @var array<mixed> $all */
        $all = $m->invoke($sync);

        $this->assertCount(
            $cap * $size,
            $all,
            'The ratings pager must stop at HISTORY_MAX_PAGES rather than looping forever.'
        );
    }

    // --- history watermark (S-trakt-06 / phlix-trakt-007) --------------------

    /**
     * Build a sync whose getWatchedHistory behaves like the real endpoint:
     * it honours the start_at it is given by filtering the supplied pool,
     * and records every start_at it sees, in order.
     *
     * @param list<array<string, mixed>> $pool
     * @param list<int|null> $startAts
     * @param list<array{level: string, message: string, context: array<array-key, mixed>}>|null $logs
     *        Captures warnings when given (S-trakt-018); NullLogger otherwise.
     */
    private function watermarkSync(string $username, array $pool, array &$startAts, ?array &$logs = null): TraktHistorySync
    {
        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturnCallback(
            static function (string $u, string $t, int $page, int $limit, ?int $startAt = null) use ($pool, &$startAts): array {
                $startAts[] = $startAt;
                if ($page > 1) {
                    return [];
                }
                if ($startAt === null) {
                    return $pool;
                }

                return array_values(array_filter(
                    $pool,
                    static fn (array $entry): bool => (new \DateTimeImmutable((string) $entry['watched_at']))->getTimestamp() >= $startAt
                ));
            }
        );

        $logger = new NullLogger();
        if ($logs !== null) {
            $recorder = $this->createStub(LoggerInterface::class);
            $recorder
                ->method('warning')
                ->willReturnCallback(
                    static function (string|\Stringable $message, array $context = []) use (&$logs): void {
                        $logs[] = ['level' => 'warning', 'message' => (string) $message, 'context' => $context];
                    }
                );
            $logger = $recorder;
        }

        return new TraktHistorySync(
            $api,
            $this->createMock(WatchHistory::class),
            new TraktSettings(
                accessToken: 'a',
                refreshToken: 'r',
                username: $username,
                syncEnabled: true,
            ),
            $this->createMock(Connection::class),
            $logger
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function watchedPool(): array
    {
        return [
            ['movie' => ['ids' => ['trakt' => 11]], 'watched_at' => '2024-01-01T10:00:00Z'],
            ['movie' => ['ids' => ['trakt' => 12]], 'watched_at' => '2024-01-02T10:00:00Z'],
        ];
    }

    /**
     * CONSEQUENCE (phlix-trakt-007): every tick used to re-pull the ENTIRE
     * history because no watermark was carried. The second consecutive tick
     * must dial with start_at at the freshest watched_at the first tick saw,
     * and the walk must then stop on the delta. The watermark must live on
     * the class, not the instance: TraktPlugin::makeHistorySync() builds a
     * fresh TraktHistorySync on every tick.
     */
    public function test_second_tick_sends_a_start_at_watermark_and_fetches_only_the_delta(): void
    {
        $startAts = [];
        $this->watermarkSync('wm-delta-user', $this->watchedPool(), $startAts)
            ->syncTraktToPhlix('default');
        $this->assertSame([null], $startAts, 'the first tick must walk the full history');

        $this->watermarkSync('wm-delta-user', $this->watchedPool(), $startAts)
            ->syncTraktToPhlix('default');

        $frontier = (new \DateTimeImmutable('2024-01-02T10:00:00Z'))->getTimestamp();
        $this->assertSame(
            $frontier,
            $startAts[1],
            'the second tick must send start_at at the freshest watched_at the first tick saw'
        );
        $this->assertCount(2, $startAts, 'the delta walk must stop on the first short page');
    }

    /**
     * LAW: the watermark may only ride REAL timestamps. parseWatchedAt()
     * falls back to "now" for unparseable values; if that fallback fed the
     * watermark, one malformed entry would lift the frontier past every
     * genuine history item still queued behind it — silently discarding
     * real, un-imported history forever.
     */
    public function test_watermark_never_rides_the_now_fallback(): void
    {
        $pool = [
            ['movie' => ['ids' => ['trakt' => 13]], 'watched_at' => 'not-a-timestamp'],
            ['movie' => ['ids' => ['trakt' => 14]], 'watched_at' => 1704067200],
        ];

        $startAts = [];
        $this->watermarkSync('wm-now-user', $pool, $startAts)->syncTraktToPhlix('default');
        $this->watermarkSync('wm-now-user', $pool, $startAts)->syncTraktToPhlix('default');

        $this->assertSame(
            [null, null],
            $startAts,
            "entries without a parseable string watched_at must not lift the watermark"
        );
    }

    /**
     * CONSEQUENCE (phlix-trakt-018 / S-trakt-018): one remote row dated
     * past "now" lifted the forward-only, process-lifetime watermark into
     * the future, so EVERY later delta request started after the whole
     * real history — the import silently did nothing until a restart.
     *
     * LAW: a far-future candidate never anchors the watermark; it is
     * dropped WITH a warning (not swallowed), and the newest genuine
     * timestamp still advances the frontier so imports keep flowing
     * without a restart.
     */
    public function test_far_future_row_is_dropped_and_the_watermark_stays_behind_now(): void
    {
        $pool = [
            ['movie' => ['ids' => ['trakt' => 16]], 'watched_at' => '2024-01-02T10:00:00Z'],
            ['movie' => ['ids' => ['trakt' => 17]], 'watched_at' => '2100-01-01T00:00:00Z'],
        ];

        $logs = [];
        $startAts = [];
        $this->watermarkSync('wm-future-user', $pool, $startAts, $logs)->syncTraktToPhlix('default');
        $this->watermarkSync('wm-future-user', $pool, $startAts, $logs)->syncTraktToPhlix('default');

        $genuine = (new \DateTimeImmutable('2024-01-02T10:00:00Z'))->getTimestamp();
        $this->assertSame(
            $genuine,
            $startAts[1],
            'the watermark must anchor on the newest REAL watched_at, not the future-dated row'
        );
        $this->assertLessThanOrEqual(
            time(),
            $startAts[1],
            'a candidate watermark must never sit in the future'
        );

        $dropped = array_values(array_filter(
            $logs,
            static fn (array $log): bool => $log['level'] === 'warning'
                && str_contains($log['message'], 'future-dated')
        ));
        $this->assertNotEmpty(
            $dropped,
            'a dropped far-future row must be logged, not silently ignored'
        );
    }

    /**
     * LAW: a walk truncated at the page cap has no known frontier — the
     * remainder was never seen. Advancing the watermark over a truncated
     * walk would discard everything past the cap on every later tick.
     */
    public function test_truncated_walk_does_not_advance_the_watermark(): void
    {
        $ref = new \ReflectionClass(TraktHistorySync::class);
        $cap = (int) $ref->getConstant('HISTORY_MAX_PAGES');
        $size = $this->pageSize();

        $entry = ['movie' => ['ids' => ['trakt' => 15]], 'watched_at' => '2024-05-05T05:05:05Z'];
        $pages = array_fill(0, $cap, array_fill(0, $size, $entry)); // never short: cap-truncated

        $startAts = [];
        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturnCallback(
            static function (string $u, string $t, int $page, int $limit, ?int $startAt = null) use ($pages, &$startAts): array {
                $startAts[] = $startAt;

                return $pages[$page - 1] ?? [];
            }
        );
        $make = fn (): TraktHistorySync => new TraktHistorySync(
            $api,
            $this->createMock(WatchHistory::class),
            new TraktSettings(accessToken: 'a', refreshToken: 'r', username: 'wm-cap-user', syncEnabled: true),
            $this->createMock(Connection::class),
            new NullLogger()
        );

        $make()->syncTraktToPhlix('default');
        $make()->syncTraktToPhlix('default');

        $this->assertNotEmpty($startAts);
        $lifted = array_filter($startAts, static fn (?int $v): bool => $v !== null);
        $this->assertSame(
            [],
            $lifted,
            'a cap-truncated walk has no known frontier; no tick may ride a watermark advanced over it'
        );
    }

    // --- page-walk pacing (phlix-trakt-008 / S-trakt-008) -------------------

    /**
     * CONSEQUENCE: the walk fires up to HISTORY_MAX_PAGES requests
     * back-to-back. With pacing, the limiter is consulted at every page
     * boundary BEFORE the request goes out — so a walk that starts inside
     * an open defer window must not fire a single page request.
     */
    public function test_walk_started_inside_an_open_window_fires_no_page_request(): void
    {
        $calls = 0;
        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturnCallback(
            function (string $u, string $t, int $page, int $limit) use (&$calls): array {
                $calls++;

                return $this->fullPage();
            }
        );
        $sync = new TraktHistorySync(
            $api,
            $this->createMock(WatchHistory::class),
            new TraktSettings(accessToken: 'a', refreshToken: 'r', username: 'pace-window-user', syncEnabled: true),
            $this->createMock(Connection::class),
            new NullLogger()
        );

        TraktPlugin::noteRateLimit(600);

        $this->assertSame([], $this->fetchAll($sync));
        $this->assertSame(
            0,
            $calls,
            'an open rate-limit window must stop the walk before page 1 instead of bursting the cap at a known-limited endpoint'
        );
    }

    /**
     * CONSEQUENCE: a mid-walk 429 stops the walk at once — the remaining
     * pages are NOT requested — and the Retry-After hint is honoured as the
     * process-wide window that paces every later page boundary.
     */
    public function test_mid_walk_429_stops_the_walk_without_bursting_the_remaining_pages(): void
    {
        $calls = 0;
        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturnCallback(
            function (string $u, string $t, int $page, int $limit) use (&$calls): array {
                $calls++;
                if ($page === 1) {
                    return $this->fullPage();
                }

                throw new TraktRateLimitException('limited', 42);
            }
        );
        $sync = new TraktHistorySync(
            $api,
            $this->createMock(WatchHistory::class),
            new TraktSettings(accessToken: 'a', refreshToken: 'r', username: 'pace-midwalk-user', syncEnabled: true),
            $this->createMock(Connection::class),
            new NullLogger()
        );

        $all = $this->fetchAll($sync);

        $this->assertSame(
            2,
            $calls,
            'the walk must stop at the 429 (page 1 + the page that hit it); firing pages 3..cap is the burst this law forbids'
        );
        $this->assertCount($this->pageSize(), $all, 'pages fetched before the 429 are kept');
        $this->assertTrue(TraktPlugin::rateLimitActive(), 'the hint opened the defer window');
        $this->assertGreaterThan(
            time() + 41,
            (int) TraktPlugin::rateLimitedUntil(),
            'Retry-After is honoured before any page N+1 request could fire'
        );
    }

    /**
     * CONSEQUENCE: the next tick must not repeat the burst. A walk cut
     * short by a 429 leaves its pages un-advanced in the watermark AND
     * leaves the window open, so the immediately following tick stops
     * before page 1 — zero further requests — instead of re-bursting
     * ~10 req/min of allowance in seconds.
     */
    public function test_next_tick_does_not_repeat_the_burst_and_the_watermark_is_kept(): void
    {
        $startAts = [];
        $calls = 0;
        $entry = ['movie' => ['ids' => ['tmdb' => 77]], 'watched_at' => '2024-06-01T00:00:00Z'];
        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturnCallback(
            function (string $u, string $t, int $page, int $limit, ?int $startAt = null) use (&$calls, &$startAts, $entry): array {
                $calls++;
                $startAts[] = $startAt;
                if ($page === 1) {
                    return array_fill(0, $this->pageSize(), $entry);
                }

                throw new TraktRateLimitException('limited', 42);
            }
        );
        $make = fn (): TraktHistorySync => new TraktHistorySync(
            $api,
            $this->createMock(WatchHistory::class),
            new TraktSettings(accessToken: 'a', refreshToken: 'r', username: 'pace-nexttick-user', syncEnabled: true),
            $this->createMock(Connection::class),
            new NullLogger()
        );

        $make()->syncTraktToPhlix('default');
        $this->assertSame(2, $calls, 'tick 1: page 1 lands, page 2 hits the limiter, walk stops');
        $this->assertTrue(TraktPlugin::rateLimitActive());

        // Watermark kept: the truncated walk must not have lifted it.
        $property = new \ReflectionProperty(TraktHistorySync::class, 'historyWatermarks');
        $property->setAccessible(true);
        $this->assertArrayNotHasKey(
            'pace-nexttick-user',
            $property->getValue(),
            'a 429-truncated walk must leave the watermark at its last trusted point'
        );

        // Next tick, still inside the window: no repeat burst.
        $make()->syncTraktToPhlix('default');
        $this->assertSame(
            2,
            $calls,
            'the next tick runs inside the window the 429 opened and must fire no page request'
        );
        $this->assertSame([null, null], $startAts);
    }
}
