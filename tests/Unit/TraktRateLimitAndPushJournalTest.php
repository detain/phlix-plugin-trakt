<?php

/**
 * S-trakt-08: 429 Retry-After becomes a real defer window (phlix-trakt-011),
 * a rate-limited history walk keeps its fetched pages and freezes the
 * watermark, failed/deferred completion pushes land in the replay journal
 * (phlix-trakt-014), and escaped engine errors inside scrobbles are logged
 * instead of reaching the event loop (phlix-trakt-024).
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Auth\WatchHistory;
use Phlix\Media\Library\MediaItem;
use Phlix\Plugins\Scrobbler\Trakt\RemoteText;
use Phlix\Plugins\Scrobbler\Trakt\TraktApi;
use Phlix\Plugins\Scrobbler\Trakt\TraktAuthenticationException;
use Phlix\Plugins\Scrobbler\Trakt\TraktHistorySync;
use Phlix\Plugins\Scrobbler\Trakt\TraktPlugin;
use Phlix\Plugins\Scrobbler\Trakt\TraktPushJournal;
use Phlix\Plugins\Scrobbler\Trakt\TraktRateLimitException;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettingsRepository;
use Phlix\Tests\Unit\Plugins\Scrobbler\Trakt\Support\TraktTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Psr\Log\NullLogger;
use Workerman\MySQL\Connection;
use Workerman\Timer;

#[AllowMockObjectsWithoutExpectations]
final class TraktRateLimitAndPushJournalTest extends TraktTestCase
{
    protected function setUp(): void
    {
        // S-trakt-062 (trakt-095): the static history-watermark reset that
        // used to live in this file alone is now the shared base hook, so
        // every watermark-touching suite clears it — a shuffled run cannot
        // inherit a frontier from another file.
        parent::setUp();

        Timer::reset();
        TraktPlugin::resetRateLimit();
        TraktPushJournal::resetForTests();
    }

    protected function tearDown(): void
    {
        TraktPlugin::resetRateLimit();
        TraktPushJournal::resetForTests();
        // S-trakt-009: a budget armed by hand must never survive the test
        // that armed it.
        TraktPlugin::endTickBudget();

        parent::tearDown();
    }

    /**
     * phlix-trakt-011: the hint is consumed as a process-wide window that
     * covers the full Retry-After period plus the floor, never shorter.
     */
    public function testNoteRateLimitOpensWindowCoveringHintPlusFloor(): void
    {
        TraktPlugin::noteRateLimit(42, 1000);

        $this->assertSame(1102, TraktPlugin::rateLimitedUntil());
        $this->assertTrue(TraktPlugin::rateLimitActive(1000));
        $this->assertTrue(TraktPlugin::rateLimitActive(1042));
        $this->assertTrue(TraktPlugin::rateLimitActive(1101));
        $this->assertFalse(TraktPlugin::rateLimitActive(1102));

        // A later hint cannot shorten an open window: one whose floor lands
        // before the current end must leave the window untouched.
        TraktPlugin::noteRateLimit(0, 1000);
        $this->assertSame(1102, TraktPlugin::rateLimitedUntil());

        // A later hint whose floor lands past the current end extends it —
        // the window is re-armed from the newest 429's own clock.
        TraktPlugin::noteRateLimit(0, 1050);
        $this->assertSame(1110, TraktPlugin::rateLimitedUntil());
    }

    /**
     * S-trakt-010: the consumed hint saturates. A Retry-After at or beyond
     * PHP_INT_MAX (what the int cast yields for an oversized header) must
     * open a window of cap + floor, and the deadline must stay an int — on
     * the parent `now + hint + floor` overflowed to float and assigning it
     * to the `?int` static raised TypeError under strict_types.
     */
    public function testNoteRateLimitCapsHintAndKeepsDeadlineInt(): void
    {
        TraktPlugin::noteRateLimit(PHP_INT_MAX, 1000);
        $until = TraktPlugin::rateLimitedUntil();

        $this->assertIsInt($until, 'the ?int static must never receive a float');
        $this->assertSame(1000 + TraktPlugin::RATE_LIMIT_MAX_DEFER_SEC + TraktPlugin::RATE_LIMIT_BACKOFF_FLOOR_SEC, $until);

        // A hint just over the cap lands on the same clamped window.
        TraktPlugin::resetRateLimit();
        TraktPlugin::noteRateLimit(TraktPlugin::RATE_LIMIT_MAX_DEFER_SEC + 61, 0);
        $this->assertSame(
            TraktPlugin::RATE_LIMIT_MAX_DEFER_SEC + TraktPlugin::RATE_LIMIT_BACKOFF_FLOOR_SEC,
            TraktPlugin::rateLimitedUntil()
        );

        // A deadline pushed against PHP_INT_MAX saturates instead of
        // promoting to float.
        TraktPlugin::resetRateLimit();
        TraktPlugin::noteRateLimit(3600, PHP_INT_MAX - 30);
        $this->assertSame(PHP_INT_MAX, TraktPlugin::rateLimitedUntil());
        $this->assertIsInt(TraktPlugin::rateLimitedUntil());
    }

    /**
     * phlix-trakt-024: an escaped \Error from the API layer is logged and
     * dropped, not rethrown, when the funnel runs inline.
     */
    public function testScrobbleEngineErrorIsLoggedNotFatalInline(): void
    {
        $logs = [];
        $logger = new RateLimitTestLogger($logs);
        $api = $this->createStub(TraktApi::class);
        $api->method('scrobbleStart')
            ->willThrowException(new \Error('host-side fault'));

        $plugin = $this->makePlugin($logger, $api);
        $item = new MediaItem('mi-1', 'Title', 'movie', '/tmp/x');

        $method = new \ReflectionMethod(TraktPlugin::class, 'executeScrobble');
        $method->setAccessible(true);

        $method->invoke($plugin, 'start', $item, 50.0, 'fresh-access', $api);

        $warning = $this->logContext($logs, 'warning', 'Trakt plugin: scrobble start failed unexpectedly');
        $this->assertNotNull($warning, 'escaped engine errors must be logged, not fatal');
        $this->assertSame(\Error::class, $warning['exception']);
        $this->assertStringContainsString('host-side fault', $warning['error']);
    }

    /**
     * phlix-trakt-024: same law in the timer regime — the one-shot callback
     * that the Workerman stub fires inline cannot throw into the loop.
     */
    public function testScrobbleEngineErrorIsLoggedNotFatalTimerRegime(): void
    {
        $logs = [];
        $logger = new RateLimitTestLogger($logs);
        $api = $this->createStub(TraktApi::class);
        $api->method('scrobbleStart')
            ->willThrowException(new \Error('host-side fault'));

        $plugin = $this->makePlugin($logger, $api);
        $item = new MediaItem('mi-1', 'Title', 'movie', '/tmp/x');

        $method = new \ReflectionMethod(TraktPlugin::class, 'scheduleScrobble');
        $method->setAccessible(true);

        // S-trakt-052: scheduleScrobble() gained the (user, item) queue key.
        $method->invoke($plugin, 'start', $item, 50.0, 'fresh-access', $api, 'user-1', 'mi-1');

        // S-trakt-051: scheduleScrobble() now only arms — the throwing leg
        // runs when the test drives the loop. The \Error must be swallowed
        // inside the ticked callback, not escape into the tick driver.
        $this->assertSame(1, Timer::tick(), 'the armed one-shot runs on the explicit tick');

        $this->assertNotNull(
            $this->logContext($logs, 'warning', 'Trakt plugin: scrobble start failed unexpectedly'),
            'the timer callback must swallow engine errors too'
        );
    }

    /**
     * phlix-trakt-011: the scrobble path consumes its 429 hint as a window.
     */
    public function testScrobbleRateLimitArmNotesWindow(): void
    {
        $logs = [];
        $logger = new RateLimitTestLogger($logs);
        $api = $this->createStub(TraktApi::class);
        $api->method('scrobbleStart')
            ->willThrowException(new TraktRateLimitException('limited', 42));

        $plugin = $this->makePlugin($logger, $api);
        $item = new MediaItem('mi-1', 'Title', 'movie', '/tmp/x');

        $method = new \ReflectionMethod(TraktPlugin::class, 'executeScrobble');
        $method->setAccessible(true);
        $method->invoke($plugin, 'start', $item, 50.0, 'fresh-access', $api);

        $context = $this->logContext($logs, 'warning', 'Trakt plugin: scrobble start rate limited; defer window noted');
        $this->assertNotNull($context);
        $this->assertSame(42, $context['retry_after']);
        $this->assertTrue(TraktPlugin::rateLimitActive());
    }

    /**
     * trakt-040 (SEC-005): the scrobble INFO lines carry the LOCAL media
     * item name in their structured context, and a pathologically long
     * title bloats every log line that ships it. Both 'submitted' sites
     * funnel it through RemoteText::bound — same cap, same marker, same
     * honest pass-through for an ordinary title.
     */
    public function testScrobbleSubmittedLogTitleIsBounded(): void
    {
        $logs = [];
        $logger = new RateLimitTestLogger($logs);
        $api = $this->createStub(TraktApi::class);
        $api->method('scrobbleStart')->willReturn([]);

        $plugin = $this->makePlugin($logger, $api);
        $item = new MediaItem('mi-1', str_repeat('x', RemoteText::MAX_MESSAGE_CHARS + 200), 'movie', '/tmp/x');

        $method = new \ReflectionMethod(TraktPlugin::class, 'executeScrobble');
        $method->setAccessible(true);
        $method->invoke($plugin, 'start', $item, 50.0, 'fresh-access', $api);

        $context = $this->logContext($logs, 'info', 'Trakt plugin: scrobble start submitted');
        $this->assertNotNull($context, 'the submitted line must still be logged');
        $this->assertSame(
            str_repeat('x', RemoteText::MAX_MESSAGE_CHARS) . RemoteText::MARKER,
            $context['title'],
            'the logged title must cross the RemoteText bound (trakt-040)'
        );
    }

    /**
     * trakt-040: the bound must not disturb the normal case — an honest
     * title is logged byte-identical.
     */
    public function testScrobbleSubmittedLogTitleShortEnoughStaysVerbatim(): void
    {
        $logs = [];
        $logger = new RateLimitTestLogger($logs);
        $api = $this->createStub(TraktApi::class);
        $api->method('scrobbleStart')->willReturn([]);

        $plugin = $this->makePlugin($logger, $api);
        $item = new MediaItem('mi-1', 'Pawnee Zoo', 'movie', '/tmp/x');

        $method = new \ReflectionMethod(TraktPlugin::class, 'executeScrobble');
        $method->setAccessible(true);
        $method->invoke($plugin, 'start', $item, 50.0, 'fresh-access', $api);

        $context = $this->logContext($logs, 'info', 'Trakt plugin: scrobble start submitted');
        $this->assertNotNull($context);
        $this->assertSame('Pawnee Zoo', $context['title']);
    }

    /**
     * trakt-040: the after-refresh retry line carries the same bounded
     * title. Pinned at source level because that regime needs a 401 whose
     * recovery adopts an advanced pair (see CrossProcessRefreshRaceTest's
     * harness) — a heavier fixture than this law deserves, while the
     * first-attempt line above already proves the bound is what reaches
     * the context. The comment-strip source-scan precedent is
     * phlix-trakt-031's.
     */
    public function testBothScrobbleSubmittedTitleSitesAreBounded(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/TraktPlugin.php');

        // Strip comments: the prose around the law NAMES the raw site it
        // retired; only code may pin where the bound is applied.
        $codeOnly = (string) preg_replace(
            '#/\*.*?\*/|//[^\r\n]*|\#[^\r\n]*#s',
            '',
            $source
        );

        $this->assertSame(
            2,
            substr_count($codeOnly, "'title' => RemoteText::bound(\$mediaItem->name)"),
            'both scrobble submitted log lines must bound the title (trakt-040)'
        );
        $this->assertStringNotContainsString(
            "'title' => \$mediaItem->name",
            $codeOnly,
            'no raw local title may reach log context (trakt-040)'
        );
    }

    // --- finding trakt-030: the scrobble reply is consumed, not discarded ---

    /**
     * The 'submitted' INFO line now carries the action Trakt ACTUALLY
     * answered with, so the log distinguishes a server-confirmed start from
     * a start we asked for and nobody acknowledged.
     */
    public function testScrobbleSubmittedLineCarriesTheObservedStatus(): void
    {
        $logs = [];
        $logger = new RateLimitTestLogger($logs);
        $api = $this->createStub(TraktApi::class);
        $api->method('scrobbleStart')->willReturn(['action' => 'start']);

        $plugin = $this->makePlugin($logger, $api);
        $item = new MediaItem('mi-1', 'Pawnee Zoo', 'movie', '/tmp/x');

        $method = new \ReflectionMethod(TraktPlugin::class, 'executeScrobble');
        $method->setAccessible(true);
        $method->invoke($plugin, 'start', $item, 50.0, 'fresh-access', $api);

        $context = $this->logContext($logs, 'info', 'Trakt plugin: scrobble start submitted');
        $this->assertNotNull($context);
        $this->assertSame('start', $context['status']);
        $this->assertNull(
            $this->logContext($logs, 'warning', 'Trakt plugin: scrobble start ignored by Trakt'),
            'an accepted scrobble must not raise the ignore warning'
        );
    }

    /**
     * The meaningful ignore answers (already_playing, too_high_percent, …)
     * reach the log as a warning carrying the reason, instead of riding the
     * unqualified 'submitted' line as a success — the second half of the
     * finding, and the half the historic code never observed at all.
     */
    public function testScrobbleIgnoreReachesCallerLogWithItsReason(): void
    {
        $logs = [];
        $logger = new RateLimitTestLogger($logs);
        $api = $this->createStub(TraktApi::class);
        $api->method('scrobbleStart')->willReturn([
            'action' => 'ignored',
            'ignore_type' => 'already_playing',
        ]);

        $plugin = $this->makePlugin($logger, $api);
        $item = new MediaItem('mi-1', 'Pawnee Zoo', 'movie', '/tmp/x');

        $method = new \ReflectionMethod(TraktPlugin::class, 'executeScrobble');
        $method->setAccessible(true);
        $method->invoke($plugin, 'start', $item, 50.0, 'fresh-access', $api);

        $context = $this->logContext($logs, 'warning', 'Trakt plugin: scrobble start ignored by Trakt');
        $this->assertNotNull($context, 'an ignored scrobble must surface as a warning');
        $this->assertSame('already_playing', $context['ignore_type']);
    }

    /**
     * A reply outside the enumerated shape is reported as drift rather than
     * absorbed as the success that was requested.
     */
    public function testScrobbleReplyShapeDriftIsSurfaced(): void
    {
        $logs = [];
        $logger = new RateLimitTestLogger($logs);
        $api = $this->createStub(TraktApi::class);
        $api->method('scrobbleStop')->willReturn(['action' => null, 'drift' => true]);

        $plugin = $this->makePlugin($logger, $api);
        $item = new MediaItem('mi-1', 'Pawnee Zoo', 'movie', '/tmp/x');

        $method = new \ReflectionMethod(TraktPlugin::class, 'executeScrobble');
        $method->setAccessible(true);
        $method->invoke($plugin, 'stop', $item, 99.0, 'fresh-access', $api);

        $this->assertNotNull(
            $this->logContext($logs, 'warning', 'Trakt plugin: scrobble stop reply shape unrecognized'),
            'shape drift must not pass silently'
        );
        $this->assertNull(
            $this->logContext($logs, 'warning', 'Trakt plugin: scrobble stop ignored by Trakt'),
            'drift is not an ignore'
        );
    }

    /**
     * The locally-skipped path (no external ID, zero network) is not a
     * server answer and must not raise either warning.
     */
    public function testScrobbleLocallySkippedReplyRaisesNoWarning(): void
    {
        $logs = [];
        $logger = new RateLimitTestLogger($logs);
        $api = $this->createStub(TraktApi::class);
        $api->method('scrobbleStart')->willReturn([
            'action' => 'start',
            'watched_at' => '2026-06-28T00:00:00Z',
            'skipped' => true,
        ]);

        $plugin = $this->makePlugin($logger, $api);
        $item = new MediaItem('mi-1', 'Pawnee Zoo', 'movie', '/tmp/x');

        $method = new \ReflectionMethod(TraktPlugin::class, 'executeScrobble');
        $method->setAccessible(true);
        $method->invoke($plugin, 'start', $item, 50.0, 'fresh-access', $api);

        $this->assertSame([], array_values(array_filter(
            $logs,
            static fn (array $entry): bool => $entry['level'] === 'warning'
        )), 'a locally-skipped scrobble logs no warning');
    }

    /**
     * Both reply-consuming sites (first attempt and after-refresh retry)
     * carry the observed status — pinned at source level for the retry leg,
     * whose regime needs a 401 whose recovery adopts an advanced pair (same
     * precedent as the trakt-040 pin above).
     */
    public function testBothScrobbleSubmittedSitesReportTheObservedStatus(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/TraktPlugin.php');

        $codeOnly = (string) preg_replace('#/\*.*?\*/|//[^\r\n]*|\#[^\r\n]*#s', '', $source);

        $this->assertSame(
            2,
            substr_count($codeOnly, "'status' => \$reply['action'] ?? null,"),
            'both scrobble submitted log lines must carry the observed action (trakt-030)'
        );
        $this->assertSame(
            2,
            substr_count($codeOnly, '$this->noteScrobbleReply($action, $reply);'),
            'both reply sites must route through the ignore/drift note (trakt-030)'
        );
    }

    /**
     * phlix-trakt-011: a 429 mid-walk keeps the fetched pages, notes the
     * window, and the frozen watermark forces a re-walk on the next tick.
     */
    public function testMidWalk429KeepsPagesAndFreezesWatermark(): void
    {
        $logs = [];
        $logger = new RateLimitTestLogger($logs);
        $startAts = [];
        $pool = [];
        for ($n = 0; $n < 1000; $n++) {
            $pool[] = ['movie' => ['ids' => ['tmdb' => 1000 + $n]], 'watched_at' => '2024-01-01T00:00:00Z'];
        }

        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')
            ->willReturnCallback(
                /** @return array<int, array<string, mixed>> */
                function (
                    string $username,
                    string $token,
                    int $page,
                    int $limit,
                    ?int $startAt = null
                ) use (
                    &$startAts,
                    $pool
                ): array {
                    $startAts[] = $startAt;
                    if ($page === 1) {
                        return $pool;
                    }
                    throw new TraktRateLimitException('limited', 42);
                }
            );

        $watchHistory = $this->createMock(WatchHistory::class);
        $db = $this->createMock(Connection::class);
        $settings = new TraktSettings(
            accessToken: 'a',
            refreshToken: 'r',
            expiresAt: time() + 3600,
            username: 'walker',
            syncEnabled: true
        );

        $first = new TraktHistorySync($api, $watchHistory, $settings, $db, $logger);
        $first->syncTraktToPhlix('default');

        $this->assertTrue(TraktPlugin::rateLimitActive(), 'the mid-walk 429 opened the defer window');
        $this->assertGreaterThan(time() + 41, (int) TraktPlugin::rateLimitedUntil());

        $context = $this->logContext(
            $logs,
            'warning',
            'Trakt history sync: rate limited mid-history walk; keeping the fetched pages'
        );
        $this->assertNotNull($context);
        $this->assertSame(42, $context['retry_after']);
        $this->assertSame(1, $context['pages_fetched']);
        $this->assertSame(1000, $context['items_kept']);

        $this->assertSame([null, null], $startAts);

        // Truncated walks must not advance the watermark. phlix-trakt-008
        // pacing: the next tick runs INSIDE the window the 429 opened, so
        // the walk stops before page 1 and fires no request at all — no
        // repeat burst. The watermark stays at its last trusted point, so
        // once the window ends a later tick re-walks from scratch instead
        // of skipping the unfetched tail.
        $second = new TraktHistorySync($api, $watchHistory, $settings, $db, $logger);
        $second->syncTraktToPhlix('default');

        $this->assertCount(2, $startAts, 'the next tick must not burst the walk again');
        $this->assertSame([null, null], $startAts);
    }

    /**
     * phlix-trakt-011/014: a 429 on the push is consumed (window noted) and
     * reported as false so the journal keeps the completion.
     */
    public function testPushRateLimitArmNotesWindowAndReturnsFalse(): void
    {
        $logs = [];
        $logger = new RateLimitTestLogger($logs);
        $api = $this->createStub(TraktApi::class);
        $api->method('addToHistory')
            ->willThrowException(new TraktRateLimitException('limited', 42));

        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')
            ->willReturn([
                'media_name' => 'M',
                'media_type' => 'movie',
                'metadata' => [],
                'progress_percent' => 100.0,
                'last_watched_at' => '2026-12-01T12:00:00',
                'duration_ticks' => 123,
            ]);
        $db = $this->createMock(Connection::class);
        $settings = new TraktSettings(
            accessToken: 'a',
            refreshToken: 'r',
            expiresAt: time() + 3600,
            username: 'pusher',
            syncEnabled: true
        );

        $sync = new TraktHistorySync($api, $watchHistory, $settings, $db, $logger);

        $this->assertFalse($sync->syncPhlixToTrakt('default', 'mi-push', '2026-12-01T12:00:00', 123));
        $this->assertTrue(TraktPlugin::rateLimitActive());

        $context = $this->logContext($logs, 'warning', 'Trakt history sync: push rate limited; window noted');
        $this->assertNotNull($context);
        $this->assertSame('mi-push', $context['media_item_id']);
        $this->assertSame(42, $context['retry_after']);
    }

    /**
     * phlix-trakt-014: the journal dedupes per (identity, media item) and
     * evicts the oldest entry at capacity. trakt-024 (S-trakt-023): the
     * same item queued under two identities is two independent entries.
     * trakt-046 (S-trakt-042): re-queueing with a FRESHER watched_at
     * resets the attempt counter — see
     * {@see self::testRequeueWithFresherWatchedAtResetsAttempts()}.
     */
    public function testJournalDedupesAndEvictsOldestAtCapacity(): void
    {
        $this->assertNull(TraktPushJournal::enqueue('acct', 'mi-a', 'now', null));
        $this->assertNull(TraktPushJournal::enqueue('acct', 'mi-b', 'now', 5));
        $this->assertSame(2, TraktPushJournal::count());

        $this->assertSame(1, TraktPushJournal::registerAttempt('acct', 'mi-a'));
        $this->assertNull(TraktPushJournal::enqueue('acct', 'mi-a', 'now', 7));
        $this->assertSame(2, TraktPushJournal::count());

        $byId = [];
        foreach (TraktPushJournal::entries() as $entry) {
            $byId[$entry['mediaItemId']] = $entry;
        }
        $this->assertSame(1, $byId['mi-a']['attempts'], 'the same watched_at re-queued keeps its failure count');
        $this->assertSame('now', $byId['mi-a']['watchedAt']);
        $this->assertSame(7, $byId['mi-a']['durationTicks']);

        // trakt-024: identity is part of the key — the same item under a
        // different account earns its own slot rather than refreshing the
        // old account's payload.
        $this->assertNull(TraktPushJournal::enqueue('acctB', 'mi-a', 'other', 9));
        $this->assertSame(3, TraktPushJournal::count());
        $this->assertNull(TraktPushJournal::enqueue('acctB', 'mi-a', 'other2', 10));
        $this->assertSame(3, TraktPushJournal::count());
        $this->assertSame(
            TraktPushJournal::MAX_ATTEMPTS,
            TraktPushJournal::registerAttempt('nope', 'mi-a'),
            'unknown identity is terminal'
        );

        TraktPushJournal::resetForTests();
        for ($n = 0; $n < TraktPushJournal::MAX_ENTRIES; $n++) {
            TraktPushJournal::enqueue('acct', 'k' . $n, 'now', null);
        }
        $this->assertSame(TraktPushJournal::MAX_ENTRIES, TraktPushJournal::count());

        $evicted = TraktPushJournal::enqueue('acct', 'overflow', 'now', null);
        $this->assertNotNull($evicted);
        $this->assertSame('k0', $evicted['mediaItemId']);
        $this->assertSame(TraktPushJournal::MAX_ENTRIES, TraktPushJournal::count());
    }

    /**
     * trakt-046 (S-trakt-042): a brand-new completion event for an
     * already-journaled item is fresh work and earns a fresh attempt budget.
     * Before the cure the re-queue refreshed the payload but kept the stale
     * attempts counter, so the first transient failure after re-remembering
     * could drop the newer completion outright. Re-queueing the SAME
     * watched_at is the same event and keeps its counter (pinned in
     * {@see self::testJournalDedupesAndEvictsOldestAtCapacity()}).
     */
    public function testFresherRequeueResetsAttemptCounter(): void
    {
        TraktPushJournal::enqueue('acct', 'mi-r', '2026-11-30T09:00:00', 10);
        for ($n = 0; $n < TraktPushJournal::MAX_ATTEMPTS - 1; $n++) {
            TraktPushJournal::registerAttempt('acct', 'mi-r');
        }
        $this->assertSame(
            TraktPushJournal::MAX_ATTEMPTS - 1,
            TraktPushJournal::entries()[0]['attempts'],
            'precondition: the stale entry sits one failure from the cap'
        );

        $this->assertNull(TraktPushJournal::enqueue('acct', 'mi-r', '2026-12-01T12:00:00', 11));

        $this->assertSame(1, TraktPushJournal::count(), 'a fresher re-queue is a payload refresh, not a second entry');
        $entry = TraktPushJournal::entries()[0];
        $this->assertSame(0, $entry['attempts'], 'a newer completion event earns a fresh attempt budget');
        $this->assertSame('2026-12-01T12:00:00', $entry['watchedAt']);
        $this->assertSame(11, $entry['durationTicks']);
    }

    /**
     * trakt-061 (S-trakt-042): forget() is guarded by the watched_at it
     * believes it is deleting. A send that started before a fresher
     * completion re-queued the same item must not delete the newer
     * payload; the matching watched_at still forgets normally.
     */
    public function testForgetComparesWatchedAtIdentity(): void
    {
        TraktPushJournal::enqueue('acct', 'mi-f', '2026-11-30T09:00:00', 10);

        $this->assertFalse(
            TraktPushJournal::forget('acct', 'mi-f', '2026-12-01T12:00:00'),
            'a stale watched_at must not delete the current entry'
        );
        $this->assertSame(1, TraktPushJournal::count());

        $this->assertTrue(TraktPushJournal::forget('acct', 'mi-f', '2026-11-30T09:00:00'));
        $this->assertSame(0, TraktPushJournal::count(), 'the matching watched_at forgets as before');
    }

    /**
     * trakt-061 (S-trakt-042), end to end: the drain snapshots entries,
     * then forgets after each send. If a fresher completion re-queued the
     * same item while the stale send was in flight, the success-forget
     * must spare the newer entry — and the re-queue's reset attempts
     * (trakt-046) must survive it, so the newer completion replays with a
     * full budget on the next tick.
     */
    public function testStaleReplaySendCannotDeleteNewerRequeuedEntry(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        $plugin = $this->makeJournalPlugin($logs, $pulls, $pushes, [
            static function (string $id, string $watchedAt, ?int $duration): bool {
                // The dev path the finding names: while this send is in
                // flight, a fresher completion re-queues the same item.
                TraktPushJournal::enqueue('testuser', $id, '2026-12-02T00:00:00', 99);

                return true;
            },
        ]);

        TraktPushJournal::enqueue('testuser', 'mi-race', '2026-11-30T09:00:00', 55);

        $this->invokeRunScheduledSync($plugin);

        $this->assertSame(1, $pushes);
        $this->assertSame(1, TraktPushJournal::count(), 'the stale send must not delete the newer re-queued entry');
        $entry = TraktPushJournal::entries()[0];
        $this->assertSame('2026-12-02T00:00:00', $entry['watchedAt']);
        $this->assertSame(99, $entry['durationTicks']);
        $this->assertSame(0, $entry['attempts']);
    }

    /**
     * trakt-045 (S-trakt-042): an auth-class failure on replay is a DEFER,
     * not an attempt. The drain's docblock promises dead credentials are
     * not a drop reason — the next tick's ensureFreshToken() recovery runs
     * before the drain — so a queued completion must survive an outage
     * window of any length with its budget intact. Before the cure every
     * 401 burned one MAX_ATTEMPTS charge and a linked-outage window
     * dropped queued completions outright.
     */
    public function testAuthFailureOnReplayDefersWithoutAttemptCharge(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        $authError = new TraktAuthenticationException('Expired token', 401);
        $plugin = $this->makeJournalPlugin(
            $logs,
            $pulls,
            $pushes,
            array_fill(0, TraktPushJournal::MAX_ATTEMPTS + 2, $authError)
        );

        TraktPushJournal::enqueue('testuser', 'mi-auth', '2026-11-30T09:00:00', 55);

        for ($tick = 0; $tick < TraktPushJournal::MAX_ATTEMPTS + 1; $tick++) {
            $this->invokeRunScheduledSync($plugin);
        }

        $this->assertSame(1, TraktPushJournal::count(), 'dead credentials defer; they never drop the entry');
        $this->assertSame(
            0,
            TraktPushJournal::entries()[0]['attempts'],
            'an auth-class failure must not consume replay attempts'
        );
        $this->assertNull($this->logContext(
            $logs,
            'error',
            'Trakt plugin: queued history completion dropped after repeated push failures'
        ), 'the attempt-cap drop arm must never fire on auth defers');
    }

    /**
     * phlix-trakt-014: a failed push is journaled, replayed exactly once on
     * the next scheduled tick, and forgotten after success.
     */
    public function testFailedPushIsJournaledAndReplayedExactlyOnce(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        $plugin = $this->makeJournalPlugin($logs, $pulls, $pushes, [false, true]);

        $this->invokeSyncToTrakt($plugin, 'mi-j');
        $this->assertSame(1, $pushes);
        $this->assertSame(1, TraktPushJournal::count());

        $this->invokeRunScheduledSync($plugin);
        $this->assertSame(2, $pushes);
        $this->assertSame(0, TraktPushJournal::count());
        $this->assertNotNull($this->logContext($logs, 'info', 'Trakt plugin: queued history completion replayed'));

        // The success forgets the entry; a later tick replays nothing.
        $this->invokeRunScheduledSync($plugin);
        $this->assertSame(2, $pushes, 'replay must be exactly-once after success');
        $this->assertSame(0, TraktPushJournal::count());
    }

    /**
     * phlix-trakt-014: repeated replay failures drop the entry at the cap
     * with an error log rather than retrying forever.
     */
    public function testAttemptCapDropsEntryAfterRepeatedFailures(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        $plugin = $this->makeJournalPlugin($logs, $pulls, $pushes, []);

        $this->invokeSyncToTrakt($plugin, 'mi-cap');
        $this->assertSame(1, TraktPushJournal::count());

        for ($tick = 0; $tick < TraktPushJournal::MAX_ATTEMPTS; $tick++) {
            $this->invokeRunScheduledSync($plugin);
        }

        $this->assertSame(0, TraktPushJournal::count());
        $this->assertSame(TraktPushJournal::MAX_ATTEMPTS + 1, $pushes);

        $dropped = $this->logContext(
            $logs,
            'error',
            'Trakt plugin: queued history completion dropped after repeated push failures'
        );
        $this->assertNotNull($dropped);
        $this->assertSame(TraktPushJournal::MAX_ATTEMPTS, $dropped['attempts']);

        $this->invokeRunScheduledSync($plugin);
        $this->assertSame(TraktPushJournal::MAX_ATTEMPTS + 1, $pushes);
    }

    /**
     * S-trakt-009 (finding trakt-009): the journal drain yields BETWEEN
     * entries once the tick's aggregate hrtime budget is exhausted. A full
     * journal used to be replayed entirely inside one callback — the second
     * blocking leg of the ~27-minute stall this finding names. Once the
     * budget is gone the drain returns with every un-attempted entry still
     * queued (nothing is burned: the endpoint is idempotent, the next tick
     * resumes the drain).
     */
    public function testJournalDrainYieldsBetweenEntriesOnceBudgetIsExhausted(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        // Push 1+2 fail (they journal); push 3+4 (the later drain) succeed.
        $plugin = $this->makeJournalPlugin($logs, $pulls, $pushes, [false, false, true, true]);

        $this->invokeSyncToTrakt($plugin, 'mi-yield-a');
        $this->invokeSyncToTrakt($plugin, 'mi-yield-b');
        $this->assertSame(2, TraktPushJournal::count(), 'two completions journaled for replay');
        $this->assertSame(2, $pushes, 'the two enqueue pushes ran before the drain');

        // Stand the budget down to exhausted without sleeping: a zero
        // budget is already past its deadline on the first boundary check.
        TraktPlugin::beginTickBudget(0);
        $this->invokeReplayPushJournal($plugin);

        $this->assertSame(
            2,
            $pushes,
            'an exhausted budget must stop the drain before the first entry is attempted'
        );
        $this->assertSame(
            2,
            TraktPushJournal::count(),
            'yielding burns nothing — both entries stay queued for the next tick'
        );
        $this->assertNotNull($this->logContext(
            $logs,
            'debug',
            'Trakt plugin: push journal drain yielded — the tick time budget is exhausted; the remaining entries replay on the next tick'
        ), 'the yield is surfaced, not silent');

        // The very next drain, budget released, does the work — the yield is
        // a pause, never a drop.
        TraktPlugin::endTickBudget();
        $this->invokeReplayPushJournal($plugin);
        $this->assertSame(4, $pushes, 'both entries replay once budget is back');
        $this->assertSame(0, TraktPushJournal::count());
    }

    /**
     * S-trakt-009: the scheduled tick arms its budget for the whole callback
     * and releases it on the way out, so a deadline never leaks into the
     * next callback or into the unbudgeted on-demand pull entry.
     */
    public function testScheduledTickArmsBudgetForTheCallbackAndReleasesItAfter(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        $budgetActiveDuringPull = null;

        $plugin = $this->makeBudgetProbePlugin($logs, $pulls, $pushes, $budgetActiveDuringPull);

        $this->assertFalse(TraktPlugin::tickBudgetActive(), 'no deadline before the tick');

        $this->invokeRunScheduledSync($plugin);

        $this->assertTrue(
            $budgetActiveDuringPull,
            'the pull leg must run inside the armed tick budget'
        );
        $this->assertFalse(
            TraktPlugin::tickBudgetActive(),
            'the tick releases its budget on exit — a leaked deadline would truncate the next callback'
        );
    }

    /**
     * S-trakt-009: the on-demand pull entry runs UNBUDGETED — it is
     * host-requested, not a timer callback, and must keep its full walk.
     */
    public function testOnDemandPullEntryRunsUnbudgeted(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        $budgetActiveDuringPull = null;

        $plugin = $this->makeBudgetProbePlugin($logs, $pulls, $pushes, $budgetActiveDuringPull);

        $plugin->syncHistoryFromTrakt(new RateLimitMapContainer([]));

        $this->assertSame(1, $pulls);
        $this->assertFalse(
            $budgetActiveDuringPull,
            'the on-demand entry must never arm the scheduled-tick budget'
        );
    }

    /**
     * A journal plugin whose pull leg reports whether a tick budget is armed
     * while it runs, so the arm/release law can be observed from inside the
     * callback rather than inferred from timing.
     *
     * @param bool|null $budgetActiveDuringPull out: TraktPlugin::tickBudgetActive()
     *        as read from inside syncTraktToPhlix().
     */
    private function makeBudgetProbePlugin(
        array &$logs,
        int &$pulls,
        int &$pushes,
        ?bool &$budgetActiveDuringPull
    ): TraktPlugin {
        $settings = new TraktSettings(
            accessToken: 'fresh-access',
            refreshToken: 'fresh-refresh',
            expiresAt: time() + 3600,
            username: 'budget-probe-user',
            syncEnabled: true
        );

        $plugin = new RateLimitSeamPlugin(
            $settings,
            new RateLimitTestLogger($logs),
            $this->createStub(TraktApi::class)
        );

        $seam = $this->createStub(TraktHistorySync::class);
        $seam->method('syncTraktToPhlix')
            ->willReturnCallback(function (string $profileId) use (&$pulls, &$budgetActiveDuringPull): int {
                $pulls++;
                $budgetActiveDuringPull = TraktPlugin::tickBudgetActive();

                return 0;
            });

        $plugin->syncSeam = $seam;

        $container = new RateLimitMapContainer([
            \Psr\Log\LoggerInterface::class => new NullLogger(),
            WatchHistory::class => $this->createStub(WatchHistory::class),
            Connection::class => $this->createStub(Connection::class),
        ]);

        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));
        $plugin->onEnable($container);

        return $plugin;
    }

    private function invokeReplayPushJournal(TraktPlugin $plugin): void
    {
        $method = new \ReflectionMethod(TraktPlugin::class, 'replayPushJournal');
        $method->setAccessible(true);
        $method->invoke($plugin);
    }

    /**
     * phlix-trakt-011/014: inside an open window a completion push is queued
     * without touching HTTP, instead of burning a request on the limiter.
     */
    public function testOpenWindowQueuesPushWithoutHttpAttempt(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        $plugin = $this->makeJournalPlugin($logs, $pulls, $pushes, []);

        TraktPlugin::noteRateLimit(600);

        $this->invokeSyncToTrakt($plugin, 'mi-x');
        $this->assertSame(0, $pushes, 'no push attempt while the window is open');
        $this->assertSame(1, TraktPushJournal::count());
        $this->assertNotNull($this->logContext(
            $logs,
            'debug',
            'Trakt plugin: history push queued for replay — Trakt rate-limit window is active'
        ));
    }

    /**
     * phlix-trakt-011: an open window defers the scheduled tick (unstamped,
     * so the next tick can still run) and drains journaled pushes once it ends.
     */
    public function testScheduledTickIsDeferredWhileWindowIsOpen(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        $plugin = $this->makeJournalPlugin($logs, $pulls, $pushes, [true]);

        TraktPlugin::noteRateLimit(600);

        $this->invokeRunScheduledSync($plugin);
        $this->assertSame(0, $pulls);
        $this->assertNotNull($this->logContext(
            $logs,
            'debug',
            'Trakt plugin: scheduled sync tick deferred — Trakt rate-limit window is active'
        ));

        TraktPlugin::resetRateLimit();

        $this->invokeRunScheduledSync($plugin);
        $this->assertSame(1, $pulls);
    }

    /**
     * phlix-trakt-011: the process-wide window also shields the on-demand
     * pull entry; it reports "nothing synced" rather than hitting the
     * limiter. S-trakt-015 (finding trakt-015): the pull body's skip signal
     * is now null — the on-demand entry folds it to 0 for its int contract,
     * and the scheduled tick refuses to stamp the ledger on it.
     */
    public function testHistoryPullReturnsZeroWhileWindowIsOpen(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        $plugin = $this->makeJournalPlugin($logs, $pulls, $pushes, []);

        TraktPlugin::noteRateLimit(600);

        $method = new \ReflectionMethod(TraktPlugin::class, 'pullHistoryWithAuthRecovery');
        $method->setAccessible(true);

        $this->assertNull($method->invoke($plugin, 'default'));
        $this->assertSame(0, $pulls);
        $this->assertNotNull($this->logContext(
            $logs,
            'debug',
            'Trakt plugin: history pull deferred — Trakt rate-limit window is active'
        ));
    }

    /**
     * S-trakt-050 (finding trakt-060): the proactive refresh consults the
     * window too — inside it the rotation defers one-shot with zero outbound
     * exchanges (a POST into a known-active limiter buys a second 429), and
     * the same call rotates normally once the window ends.
     */
    public function testTokenRefreshDefersWhileRateLimitWindowIsOpen(): void
    {
        $refreshes = 0;
        $api = $this->createStub(TraktApi::class);
        $api->method('refreshAccessToken')
            ->willReturnCallback(function (string $refreshToken) use (&$refreshes): array {
                $refreshes++;

                return [
                    'access_token' => 'rotated-access',
                    'refresh_token' => 'rotated-refresh',
                    'expires_in' => 3600,
                ];
            });

        $plugin = new TraktPlugin(
            new TraktSettings(
                accessToken: 'stale-access',
                refreshToken: 'stale-refresh',
                expiresAt: time() - 10,
                username: 'testuser'
            ),
            new NullLogger(),
            $api,
            new RefreshWindowRepository()
        );

        TraktPlugin::noteRateLimit(600);

        $this->assertFalse(
            $plugin->ensureFreshToken(),
            'S-trakt-050: a refresh needed inside an open 429 window defers one-shot'
        );
        $this->assertSame(0, $refreshes, 'S-trakt-050: no outbound exchange during the window');

        // Outside the window the same expired credential rotates as before.
        TraktPlugin::resetRateLimit();

        $this->assertTrue($plugin->ensureFreshToken());
        $this->assertSame(1, $refreshes);
    }

    /**
     * S-trakt-050 (finding trakt-060): the reactive 401-recovery half — a
     * refreshAfterAuthFailure() arriving inside an open window defers with
     * zero exchanges instead of firing the token POST into the limiter.
     */
    public function testAuthFailureRefreshDefersWhileRateLimitWindowIsOpen(): void
    {
        $logs = [];
        $logger = new RateLimitTestLogger($logs);
        $refreshes = 0;
        $api = $this->createStub(TraktApi::class);
        $api->method('refreshAccessToken')
            ->willReturnCallback(function (string $refreshToken) use (&$refreshes): array {
                $refreshes++;

                return [
                    'access_token' => 'rotated-access',
                    'refresh_token' => 'rotated-refresh',
                    'expires_in' => 3600,
                ];
            });

        $plugin = $this->makePlugin($logger, $api);

        $method = new \ReflectionMethod(TraktPlugin::class, 'refreshAfterAuthFailure');
        $method->setAccessible(true);

        TraktPlugin::noteRateLimit(600);

        $this->assertFalse(
            $method->invoke($plugin, new TraktAuthenticationException('Expired token', 401), 'unit test'),
            'S-trakt-050: 401 recovery inside an open 429 window defers'
        );
        $this->assertSame(0, $refreshes, 'S-trakt-050: no outbound exchange during the window');
        $this->assertNotNull($this->logContext(
            $logs,
            'warning',
            'Trakt plugin: token refresh deferred; Trakt rate-limit window is active'
        ));
    }

    /**
     * phlix-trakt-014: inside a window, syncToTrakt queues once and does not
     * forget — a journaled completion survives the success path only via the
     * replay actually landing on Trakt.
     */
    public function testWindowQueuePreservesExistingJournalEntry(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        $plugin = $this->makeJournalPlugin($logs, $pulls, $pushes, []);

        TraktPushJournal::enqueue('testuser', 'mi-q', 'earlier', 11);
        TraktPlugin::noteRateLimit(600);

        $this->invokeSyncToTrakt($plugin, 'mi-q');
        $this->assertSame(1, TraktPushJournal::count());

        $byId = [];
        foreach (TraktPushJournal::entries() as $entry) {
            $byId[$entry['mediaItemId']] = $entry;
        }
        $this->assertSame('2026-12-01T12:00:00', $byId['mi-q']['watchedAt']);
        $this->assertSame(123, $byId['mi-q']['durationTicks']);
    }

    /**
     * PLATE2-TRAKT (owner-funded cure of the S-trakt-08 r1 INFO-1 deferral):
     * a completion whose push was SKIPPED locally — zero network attempts,
     * the TraktApi::addToHistory hasAnyId arm for media without any external
     * ID — can never succeed on any replay, so it must never occupy a replay
     * journal slot. Before the cure the sync layer's `false` conflated that
     * doomed skip with transient failures, so doomed entries burned
     * MAX_ATTEMPTS and evicted recoverable completions under MAX_ENTRIES.
     * The skip is still counted (the sync layer's debug log stands); it is
     * simply no longer journaled.
     */
    public function testLocalDoomedSkipNeverEntersPushJournal(): void
    {
        $logs = [];
        $logger = new RateLimitTestLogger($logs);

        $api = $this->createStub(TraktApi::class);
        $api->method('addToHistory')->willReturn(['added' => false, 'skipped' => true]);

        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')
            ->willReturn([
                'media_name' => 'No Ids Movie',
                'media_type' => 'movie',
                'metadata' => [],
                'progress_percent' => 100.0,
                'last_watched_at' => '2026-12-01T12:00:00',
                'duration_ticks' => 123,
            ]);

        $settings = new TraktSettings(
            accessToken: 'fresh-access',
            refreshToken: 'fresh-refresh',
            expiresAt: time() + 3600,
            username: 'testuser',
            syncEnabled: true
        );

        // Real sync layer, fake transport: the push reaches the hasAnyId skip
        // exactly the production push path reaches it.
        $plugin = new RateLimitSeamPlugin($settings, $logger, $api);
        $plugin->syncSeam = new TraktHistorySync(
            $api,
            $watchHistory,
            $settings,
            $this->createStub(Connection::class),
            $logger
        );

        $container = new RateLimitMapContainer([
            \Psr\Log\LoggerInterface::class => $logger,
            WatchHistory::class => $watchHistory,
            Connection::class => $this->createStub(Connection::class),
        ]);

        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));
        $plugin->onEnable($container);

        $this->invokeSyncToTrakt($plugin, 'mi-doomed');

        $this->assertSame(
            0,
            TraktPushJournal::count(),
            'a locally-doomed (no-external-id) completion must never burn a replay slot'
        );

        // Counted where it is classified: the sync layer's skip log stands,
        // and the caller records that the journal was deliberately spared.
        $this->assertNotNull($this->logContext(
            $logs,
            'debug',
            'Trakt history sync: Phlix→Trakt push skipped (no external ID)'
        ));
        $note = $this->logContext(
            $logs,
            'debug',
            'Trakt plugin: history push not journaled — the item has no external ID,'
            . ' so a replay could never succeed'
        );
        $this->assertNotNull($note);
        $this->assertSame('mi-doomed', $note['media_item_id']);
    }

    /**
     * PLATE2-TRAKT (r1 INFO-1 cure, replay side): an entry that was
     * legitimately journaled while its failure was transient (false at
     * enqueue) and turns locally-doomed on a later replay (null — its
     * external IDs vanished) is dropped LOUD without burning an attempt
     * slot: the drain's terminal arms are the attempt cap AND the doomed
     * classification.
     */
    public function testEntryTurnedDoomedOnReplayIsDroppedWithoutAttemptBurn(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        $plugin = $this->makeJournalPlugin($logs, $pulls, $pushes, [false, null]);

        $this->invokeSyncToTrakt($plugin, 'mi-turn');
        $this->assertSame(1, TraktPushJournal::count(), 'the transient class still earns its replay slot');

        $this->invokeRunScheduledSync($plugin);
        $this->assertSame(2, $pushes);
        $this->assertSame(0, TraktPushJournal::count(), 'the doomed classification ends the entry, not the cap');

        $this->assertNotNull($this->logContext(
            $logs,
            'warning',
            'Trakt plugin: queued history completion dropped — the item no longer has an external ID;'
            . ' replay can never succeed'
        ));
        $this->assertNull($this->logContext(
            $logs,
            'error',
            'Trakt plugin: queued history completion dropped after repeated push failures'
        ), 'the attempt-cap drop is a different terminal arm and must not fire here');

        // And it stays gone: a further tick replays nothing.
        $this->invokeRunScheduledSync($plugin);
        $this->assertSame(2, $pushes);
    }

    /**
     * trakt-024 (S-trakt-023): the replay journal is identity-aware. An
     * entry queued while account A was linked must NEVER be pushed after
     * an unlink→relink to account B within the same worker lifetime — the
     * static store outlives the link, the authorization does not. The
     * drain checks each entry's stamped identity against the currently
     * linked account before attempting it, and drops a foreign entry LOUD
     * with zero push attempts.
     */
    public function testReplayDropsEntryQueuedUnderPreviousAccount(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        // The plugin now stands for account B ('testuser' in the fixture
        // settings); the queued entry carries account A's identity stamp,
        // exactly the residue a stop event left behind under the old link.
        $plugin = $this->makeJournalPlugin($logs, $pulls, $pushes, [true]);

        TraktPushJournal::enqueue('account-A', 'mi-old', '2026-11-30T09:00:00', 55);
        $this->assertSame(1, TraktPushJournal::count());

        $this->invokeRunScheduledSync($plugin);

        $this->assertSame(0, $pushes, 'A\'s entry must never be pushed to account B');
        $this->assertSame(0, TraktPushJournal::count(), 'the identity-drop is terminal');

        $drop = $this->logContext(
            $logs,
            'warning',
            'Trakt plugin: queued history completion dropped — the linked Trakt account changed'
            . ' since it was queued; it will never be pushed to a different account'
        );
        $this->assertNotNull($drop, 'the identity-drop must be LOUD');
        $this->assertSame('mi-old', $drop['media_item_id']);
        $this->assertNull($this->logContext($logs, 'info', 'Trakt plugin: queued history completion replayed'));
    }

    /**
     * trakt-024: the identity check is per entry, not per drain — a same-
     * identity entry on the same tick still replays normally while the
     * foreign entry is dropped.
     */
    public function testReplayKeepsSameIdentityEntryAlongsideForeignOne(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        $plugin = $this->makeJournalPlugin($logs, $pulls, $pushes, [true]);

        TraktPushJournal::enqueue('account-A', 'mi-old', '2026-11-30T09:00:00', 55);
        TraktPushJournal::enqueue('testuser', 'mi-mine', '2026-12-01T12:00:00', 123);
        $this->assertSame(2, TraktPushJournal::count());

        $this->invokeRunScheduledSync($plugin);

        $this->assertSame(1, $pushes, 'only the current-account entry is attempted');
        $this->assertSame(0, TraktPushJournal::count());
        $this->assertNotNull($this->logContext($logs, 'info', 'Trakt plugin: queued history completion replayed'));
        $this->assertNotNull($this->logContext(
            $logs,
            'warning',
            'Trakt plugin: queued history completion dropped — the linked Trakt account changed'
            . ' since it was queued; it will never be pushed to a different account'
        ));
    }

    /**
     * phlix-trakt-006: under a coordinated install the host sweep keeps the
     * shared ledger fresh, so every tick is due-gate suppressed. The
     * suppression may skip only the PULL — the journaled completions must
     * still drain on the same tick, or the README's "replayed once per
     * scheduled tick" promise is unreachable exactly where the ledger works.
     */
    public function testLedgerSuppressedTickStillDrainsPushJournal(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        $plugin = $this->makeJournalPlugin($logs, $pulls, $pushes, [false, true]);

        $this->invokeSyncToTrakt($plugin, 'mi-sup');
        $this->assertSame(1, $pushes);
        $this->assertSame(1, TraktPushJournal::count(), 'the transient failure took its replay slot');

        // Fresh shared ledger: another scheduler completed a pull inside
        // this interval, so the tick must not pull.
        $store = new JournalLedgerStore(time());
        $prop = new \ReflectionProperty(TraktPlugin::class, 'syncStateStore');
        $prop->setAccessible(true);
        $prop->setValue($plugin, $store);

        $this->invokeRunScheduledSync($plugin);

        $this->assertSame(0, $pulls, 'the fresh ledger must still suppress the pull');
        $this->assertSame([], $store->writes, 'a suppressed tick must not stamp completion');
        $this->assertSame(2, $pushes, 'a suppressed tick must still drain the journal');
        $this->assertSame(0, TraktPushJournal::count());
        $this->assertNotNull($this->logContext($logs, 'info', 'Trakt plugin: queued history completion replayed'));
    }

    /**
     * phlix-trakt-006: the on-demand pull entry drains the journal too. A
     * process whose enable found the ledger fresh arms no timer at all
     * (schedulePeriodicSync's suppression), so without this arm nothing ever
     * runs inside that process again until the next enable — and completions
     * journaled by its own stop events would strand for the process lifetime.
     */
    public function testOnDemandSyncDrainsPushJournal(): void
    {
        $logs = [];
        $pulls = 0;
        $pushes = 0;
        $plugin = $this->makeJournalPlugin($logs, $pulls, $pushes, [false, true]);

        $this->invokeSyncToTrakt($plugin, 'mi-ond');
        $this->assertSame(1, TraktPushJournal::count());

        $synced = $plugin->syncHistoryFromTrakt(new RateLimitMapContainer([]));

        $this->assertSame(0, $synced, 'the seam records zero written rows');
        $this->assertSame(1, $pulls, 'the on-demand entry performs the pull');
        $this->assertSame(2, $pushes, 'the on-demand entry drains the journal');
        $this->assertSame(0, TraktPushJournal::count());
        $this->assertNotNull($this->logContext($logs, 'info', 'Trakt plugin: queued history completion replayed'));
    }

    private function makePlugin(NullLogger $logger, TraktApi $api): TraktPlugin
    {
        $settings = new TraktSettings(
            accessToken: 'fresh-access',
            refreshToken: 'fresh-refresh',
            expiresAt: time() + 3600,
            username: 'testuser'
        );

        return new TraktPlugin($settings, $logger, $api);
    }

    /**
     * @param array<string, mixed> $logs
     * @param array<int, bool|null|\Closure|\Throwable> $pushResults per-push
     *                                          outcomes: three-state result
     *                                          (true pushed / false transient
     *                                          / null locally-doomed), a
     *                                          Closure invoked for its
     *                                          result (side effects allowed —
     *                                          S-trakt-042 race pins), or a
     *                                          Throwable thrown (S-trakt-042
     *                                          auth-defer pin).
     */
    private function makeJournalPlugin(array &$logs, int &$pulls, int &$pushes, array $pushResults): TraktPlugin
    {
        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')
            ->willReturn([
                'media_name' => 'M',
                'media_type' => 'movie',
                'metadata' => [],
                'progress_percent' => 100.0,
                'last_watched_at' => '2026-12-01T12:00:00',
                'duration_ticks' => 123,
            ]);

        $settings = new TraktSettings(
            accessToken: 'fresh-access',
            refreshToken: 'fresh-refresh',
            expiresAt: time() + 3600,
            username: 'testuser',
            syncEnabled: true
        );

        $logger = new RateLimitTestLogger($logs);

        $plugin = new RateLimitSeamPlugin(
            $settings,
            $logger,
            $this->createStub(TraktApi::class)
        );

        $seam = $this->createStub(TraktHistorySync::class);
        $seam->method('syncTraktToPhlix')
            ->willReturnCallback(function (string $profileId) use (&$pulls): int {
                $pulls++;
                return 0;
            });
        $seam->method('syncPhlixToTrakt')
            ->willReturnCallback(
                function (
                    string $profileId,
                    string $id,
                    string $watchedAt,
                    ?int $duration
                ) use (
                    &$pushes,
                    $pushResults
                ): ?bool {
                    $pushes++;
                    // PLATE2-TRAKT: array_key_exists, not ?? — the null
                    // (locally-doomed) class must survive the lookup
                    // instead of coalescing into a transient false.
                    $result = array_key_exists($pushes - 1, $pushResults)
                        ? $pushResults[$pushes - 1]
                        : false;
                    if ($result instanceof \Closure) {
                        // S-trakt-042: the race pins run side effects
                        // inside the send window (a fresher re-queue
                        // landing while this push is in flight).
                        $result = $result($id, $watchedAt, $duration);
                    }
                    if ($result instanceof \Throwable) {
                        // S-trakt-042: the auth-defer pin — the send dies
                        // with dead credentials, not with an outcome.
                        throw $result;
                    }

                    return $result;
                }
            );
        $plugin->syncSeam = $seam;

        $container = new RateLimitMapContainer([
            \Psr\Log\LoggerInterface::class => $logger,
            WatchHistory::class => $watchHistory,
            Connection::class => $this->createStub(Connection::class),
        ]);

        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));
        $plugin->onEnable($container);

        return $plugin;
    }

    private function invokeSyncToTrakt(TraktPlugin $plugin, string $mediaItemId): void
    {
        $method = new \ReflectionMethod(TraktPlugin::class, 'syncToTrakt');
        $method->setAccessible(true);
        $method->invoke($plugin, $mediaItemId);
    }

    private function invokeRunScheduledSync(TraktPlugin $plugin): void
    {
        $method = new \ReflectionMethod(TraktPlugin::class, 'runScheduledSync');
        $method->setAccessible(true);
        $method->invoke($plugin);
    }

    /**
     * @param array<int, array{level:string,message:string,context:array<string,mixed>}> $logs
     * @return array<string, mixed>|null
     */
    private function logContext(array $logs, string $level, string $message): ?array
    {
        foreach ($logs as $entry) {
            if ($entry['level'] === $level && $entry['message'] === $message) {
                return $entry['context'];
            }
        }

        return null;
    }
}

/**
 * Shared sync-state ledger double for the phlix-trakt-006 pins: carries a
 * configurable last-completed-pull stamp under the host's key and records
 * every write, so a test can prove a suppressed tick neither pulls nor
 * stamps. Mirrors FakeSyncStateStore from TraktPluginOnEnableCoverageTest
 * without the cross-file class dependency (direct-path runs of this file
 * must stand alone).
 */
final class JournalLedgerStore extends \Phlix\Admin\SettingsRepository
{
    /** @var list<array{0: string, 1: mixed, 2: string}> */
    public array $writes = [];

    public function __construct(private readonly mixed $lastRunAt)
    {
        parent::__construct([]);
    }

    public function getOverride(string $key): ?array
    {
        if ($key !== TraktPlugin::SYNC_STATE_KEY || $this->lastRunAt === null) {
            return null;
        }

        return ['value' => $this->lastRunAt, 'value_type' => 'int'];
    }

    public function set(string $key, mixed $value, string $valueType): void
    {
        $this->writes[] = [$key, $value, $valueType];
    }
}

final class RateLimitSeamPlugin extends TraktPlugin
{
    public ?TraktHistorySync $syncSeam = null;

    protected function makeHistorySync(): TraktHistorySync
    {
        return $this->syncSeam ?? parent::makeHistorySync();
    }
}

/**
 * Writer seam for the S-trakt-050 pins: satisfies the PG-139 hard
 * precondition (a linked plugin must have a settings writer before it
 * rotates) so the only gate standing between the expired pair and the
 * exchange is the 429 window under test.
 */
final class RefreshWindowRepository implements TraktSettingsRepository
{
    /** @var list<array<string, mixed>> */
    public array $saved = [];

    public function save(array $settings): void
    {
        $this->saved[] = $settings;
    }
}

/**
 * Minimal PSR-3 recorder covering the levels this feature logs at.
 */
final class RateLimitTestLogger extends NullLogger
{
    /** @var array<int, array{level:string,message:string,context:array<string,mixed>}> */
    private array $events = [];

    /** @var array<int, array{level:string,message:string,context:array<string,mixed>}> */
    private array $sinkRef = [];

    /** @param array<int, array{level:string,message:string,context:array<string,mixed>}> $sink */
    public function __construct(array &$sink)
    {
        $this->sinkRef = &$sink;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function debug($message, array $context = []): void
    {
        $this->events[] = ['level' => 'debug', 'message' => (string) $message, 'context' => $context];
        $this->sinkRef[] = $this->events[count($this->events) - 1];
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info($message, array $context = []): void
    {
        $this->events[] = ['level' => 'info', 'message' => (string) $message, 'context' => $context];
        $this->sinkRef[] = $this->events[count($this->events) - 1];
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning($message, array $context = []): void
    {
        $this->events[] = ['level' => 'warning', 'message' => (string) $message, 'context' => $context];
        $this->sinkRef[] = $this->events[count($this->events) - 1];
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error($message, array $context = []): void
    {
        $this->events[] = ['level' => 'error', 'message' => (string) $message, 'context' => $context];
        $this->sinkRef[] = $this->events[count($this->events) - 1];
    }
}

/**
 * @implements \Psr\Container\ContainerInterface
 */
final class RateLimitMapContainer implements \Psr\Container\ContainerInterface
{
    /** @param array<class-string, mixed> $services */
    public function __construct(private array $services)
    {
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->services);
    }

    /** @return mixed */
    public function get(string $id)
    {
        // PSR-11: unknown ids throw — wireServices relies on the throw to
        // keep the constructor-injected logger when none is bound.
        if (!array_key_exists($id, $this->services)) {
            throw new \RuntimeException('no binding for ' . $id);
        }

        return $this->services[$id];
    }
}
