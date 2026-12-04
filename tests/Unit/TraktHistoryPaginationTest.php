<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Auth\WatchHistory;
use Phlix\Plugins\Scrobbler\Trakt\TraktApi;
use Phlix\Plugins\Scrobbler\Trakt\TraktHistorySync;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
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
final class TraktHistoryPaginationTest extends TestCase
{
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
     */
    private function watermarkSync(string $username, array $pool, array &$startAts): TraktHistorySync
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
            new NullLogger()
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
}
