<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Auth\WatchHistory;
use Phlix\Plugins\Scrobbler\Trakt\TraktApi;
use Phlix\Plugins\Scrobbler\Trakt\TraktHistorySync;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use Phlix\Tests\Unit\Plugins\Scrobbler\Trakt\Support\TraktTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Psr\Log\NullLogger;
use Workerman\MySQL\Connection;
use Workerman\MySQL\TestableConnection;

/**
 * Tests for TraktHistorySync public sync methods: syncTraktToPhlix and syncPhlixToTrakt.
 */
#[AllowMockObjectsWithoutExpectations]
final class TraktHistorySyncPublicMethodsTest extends TraktTestCase
{
    private function createSync(
        ?TraktApi $api = null,
        ?WatchHistory $watchHistory = null,
        ?TraktSettings $settings = null,
        ?TestableConnection $db = null,
    ): TraktHistorySync {
        return new TraktHistorySync(
            $api ?? $this->createMock(TraktApi::class),
            $watchHistory ?? $this->createMock(WatchHistory::class),
            $settings ?? new TraktSettings(
                accessToken: 'test-access',
                refreshToken: 'test-refresh',
                username: 'testuser',
                syncEnabled: true,
            ),
            $db ?? new TestableConnection(),
            new NullLogger(),
        );
    }

    // --- syncTraktToPhlix tests -----------------------------------------------

    public function testSyncTraktToPhlixReturnsZeroWhenNotConfigured(): void
    {
        $settings = new TraktSettings(
            accessToken: null,
            refreshToken: null,
            username: '', // not configured
            syncEnabled: true,
        );

        $sync = $this->createSync(settings: $settings);

        $result = $sync->syncTraktToPhlix('default');

        $this->assertSame(0, $result);
    }

    public function testSyncTraktToPhlixReturnsZeroWhenSyncDisabled(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            username: 'testuser',
            syncEnabled: false,
        );

        $sync = $this->createSync(settings: $settings);

        $result = $sync->syncTraktToPhlix('default');

        $this->assertSame(0, $result);
    }

    public function testSyncTraktToPhlixReturnsZeroWhenApiThrowsException(): void
    {
        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')
            ->willThrowException(new \Phlix\Plugins\Scrobbler\Trakt\TraktApiException('API error'));

        $sync = $this->createSync($api);

        $result = $sync->syncTraktToPhlix('default');

        $this->assertSame(0, $result);
    }

    public function testSyncTraktToPhlixWritesEntriesForNewItems(): void
    {
        // Trakt history items (returned directly, not wrapped in array)
        $traktHistory = [
            [
                'movie' => [
                    'ids' => ['tmdb' => 123],
                ],
                'watched_at' => '2024-01-15T10:30:00Z',
                'runtime' => 120,
            ],
            [
                'movie' => [
                    'ids' => ['tmdb' => 456],
                ],
                'watched_at' => '2024-01-16T14:00:00Z',
                'runtime' => 90,
            ],
        ];

        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')
            ->willReturn($traktHistory);

        $db = new TestableConnection();
        // First item found, second item found (both by tmdb_id)
        $db->setResults([
            // one batched JSON pass resolves both tmdb ids
            [['id' => 'local-id-123', 'ext_id' => '123'], ['id' => 'local-id-456', 'ext_id' => '456']],
        ]);

        $watchHistory = $this->getMockBuilder(WatchHistory::class)
            ->onlyMethods(['getForMediaItem', 'updateProgress'])
            ->getMock();

        // Both items return null (no existing history)
        $watchHistory->method('getForMediaItem')->willReturn(null);

        // Expect updateProgress to be called twice (once per item)
        $watchHistory->expects($this->exactly(2))->method('updateProgress');

        $sync = $this->createSync($api, $watchHistory, null, $db);

        $result = $sync->syncTraktToPhlix('default');

        $this->assertSame(2, $result);
    }

    public function testSyncTraktToPhlixSkipsItemsAlreadyAt90Percent(): void
    {
        $traktHistory = [
            [
                'movie' => [
                    'ids' => ['tmdb' => 123],
                ],
                'watched_at' => '2024-01-15T10:30:00Z',
                'runtime' => 120,
            ],
        ];

        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturn($traktHistory);

        $db = new TestableConnection();
        // S-trakt-07 (phlix-trakt-007): pass A's existing-row read is
        // batched — the row rides the watch_history IN() prefetch, not a
        // per-entry getForMediaItem() call.
        $db->setResults([
            [['id' => 'local-id-123', 'ext_id' => '123']], // external-id lookup
            [['media_item_id' => 'local-id-123', 'progress_percent' => 95.0]], // batched row read
        ]);

        $watchHistory = $this->getMockBuilder(WatchHistory::class)
            ->onlyMethods(['getForMediaItem', 'updateProgress'])
            ->getMock();

        // updateProgress should NOT be called since item is already complete
        $watchHistory->expects($this->never())->method('updateProgress');

        $sync = $this->createSync($api, $watchHistory, null, $db);

        $result = $sync->syncTraktToPhlix('default');

        $this->assertSame(0, $result);
    }

    /**
     * trakt-048 (S-trakt-044): "below 90%" used to include the resume
     * position of a session being watched RIGHT NOW — the pull overwrote
     * it with a completed row and stamped the import instant, promoting a
     * still-playing item into Recently Watched. A local row in
     * playing/paused status with a fresh last_watched_at heartbeat is a
     * live session and the item is skipped outright.
     */
    public function testSyncTraktToPhlixSkipsItemWithFreshWatchHeartbeat(): void
    {
        foreach ([WatchHistory::STATUS_PLAYING, WatchHistory::STATUS_PAUSED] as $status) {
            $traktHistory = [
                [
                    'movie' => ['ids' => ['tmdb' => 123]],
                    'watched_at' => '2024-01-15T10:30:00Z',
                    'runtime' => 120,
                ],
            ];

            $api = $this->createStub(TraktApi::class);
            $api->method('getWatchedHistory')->willReturn($traktHistory);

            $db = new TestableConnection();
            // S-trakt-07: the existing-row read is batched — the live
            // session row rides the watch_history IN() prefetch.
            $db->setResults([
                [['id' => 'local-id-123', 'ext_id' => '123']], // external-id lookup
                [[
                    'media_item_id' => 'local-id-123',
                    'progress_percent' => 40.0,
                    'duration_ticks' => 45000000,
                    'playback_status' => $status,
                    'last_watched_at' => (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'),
                ]],
            ]);

            $watchHistory = $this->getMockBuilder(WatchHistory::class)
                ->onlyMethods(['getForMediaItem', 'updateProgress'])
                ->getMock();

            $watchHistory->expects($this->never())->method('updateProgress');

            $sync = $this->createSync($api, $watchHistory, null, $db);

            $this->assertSame(0, $sync->syncTraktToPhlix('default'), "live $status session must not be clobbered");
        }
    }

    /**
     * trakt-048: the guard fires only on a FRESH heartbeat. A paused row
     * last touched two hours ago is a finished session, not a live one,
     * and the import proceeds exactly as before — the cure must not turn
     * every abandoned resume position into a permanent pull skip.
     */
    public function testSyncTraktToPhlixImportsStaleInProgressRow(): void
    {
        $traktHistory = [
            [
                'movie' => ['ids' => ['tmdb' => 123]],
                'watched_at' => '2024-01-15T10:30:00Z',
                'runtime' => 120,
            ],
        ];

        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturn($traktHistory);

        $db = new TestableConnection();
        // S-trakt-07: stale in-progress row rides the batched prefetch.
        $db->setResults([
            [['id' => 'local-id-123', 'ext_id' => '123']], // external-id lookup
            [[
                'media_item_id' => 'local-id-123',
                'progress_percent' => 40.0,
                'duration_ticks' => 45000000,
                'playback_status' => WatchHistory::STATUS_PAUSED,
                // Outside the 15-minute live window.
                'last_watched_at' => (new \DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:s'),
            ]],
        ]);

        $watchHistory = $this->getMockBuilder(WatchHistory::class)
            ->onlyMethods(['getForMediaItem', 'updateProgress'])
            ->getMock();

        $watchHistory->expects($this->once())->method('updateProgress');

        $sync = $this->createSync($api, $watchHistory, null, $db);

        $this->assertSame(1, $sync->syncTraktToPhlix('default'));
    }

    /**
     * trakt-048 conservative-read law (mirrors the PG-136 typed-boundary
     * shape): only a row that POSITIVELY shows a live session is skipped.
     * A stopped row with a fresh stamp, and a row whose status or stamp is
     * absent/unparseable, keep the pre-existing import behavior.
     */
    public function testSyncTraktToPhlixLiveGuardFiresOnlyOnPositiveLiveEvidence(): void
    {
        $fresh = (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s');

        $cases = [
            'stopped row, fresh stamp' => [
                'progress_percent' => 40.0,
                'duration_ticks' => 45000000,
                'playback_status' => WatchHistory::STATUS_STOPPED,
                'last_watched_at' => $fresh,
            ],
            'no status key at all' => [
                'progress_percent' => 40.0,
                'duration_ticks' => 45000000,
                'last_watched_at' => $fresh,
            ],
            'unparseable heartbeat' => [
                'progress_percent' => 40.0,
                'duration_ticks' => 45000000,
                'playback_status' => WatchHistory::STATUS_PLAYING,
                'last_watched_at' => 'n/a',
            ],
            'no heartbeat key' => [
                'progress_percent' => 40.0,
                'duration_ticks' => 45000000,
                'playback_status' => WatchHistory::STATUS_PLAYING,
            ],
        ];

        foreach ($cases as $label => $row) {
            $traktHistory = [
                [
                    'movie' => ['ids' => ['tmdb' => 123]],
                    'watched_at' => '2024-01-15T10:30:00Z',
                    'runtime' => 120,
                ],
            ];

            $api = $this->createStub(TraktApi::class);
            $api->method('getWatchedHistory')->willReturn($traktHistory);

            $db = new TestableConnection();
            // S-trakt-07: the candidate row rides the batched watch_history
            // prefetch — the live-guard arms must be steered through the
            // read the pull actually performs now.
            $db->setResults([
                [['id' => 'local-id-123', 'ext_id' => '123']], // external-id lookup
                [array_merge(['media_item_id' => 'local-id-123'], $row)],
            ]);

            $watchHistory = $this->getMockBuilder(WatchHistory::class)
                ->onlyMethods(['getForMediaItem', 'updateProgress'])
                ->getMock();

            $watchHistory->expects($this->once())->method('updateProgress');

            $sync = $this->createSync($api, $watchHistory, null, $db);

            $this->assertSame(1, $sync->syncTraktToPhlix('default'), $label . ' must still import');
        }
    }

    /**
     * PG-136: the guard compared the host row's
     * `progress_percent` RAW. Under PHP 8's both-to-string rule a corrupt
     * non-numeric value like 'n/a' compares GREATER than 90.0, so the row
     * silently protected itself from repair and real Trakt history was
     * discarded. With the typed read boundary a non-numeric value parses
     * to null — "not known complete" — and the pull overwrites it.
     */
    public function testSyncTraktToPhlixRepairsCorruptProgressRowInsteadOfStringComparingIt(): void
    {
        $traktHistory = [
            [
                'movie' => [
                    'ids' => ['tmdb' => 123],
                ],
                'watched_at' => '2024-01-15T10:30:00Z',
                'runtime' => 120,
            ],
        ];

        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturn($traktHistory);

        $db = new TestableConnection();
        // S-trakt-07: the corrupt row rides the batched watch_history prefetch.
        $db->setResults([
            [['id' => 'local-id-123', 'ext_id' => '123']], // external-id lookup
            [['media_item_id' => 'local-id-123', 'progress_percent' => 'n/a', 'duration_ticks' => 0]],
        ]);

        $watchHistory = $this->getMockBuilder(WatchHistory::class)
            ->onlyMethods(['getForMediaItem', 'updateProgress'])
            ->getMock();

        // The corrupt row must be repaired, not string-compared into immunity.
        $watchHistory->expects($this->once())->method('updateProgress');

        $sync = $this->createSync($api, $watchHistory, null, $db);

        $this->assertSame(1, $sync->syncTraktToPhlix('default'));
    }

    /**
     * PG-136: the push arm had the same unguarded read — 'n/a' < 90.0 is
     * FALSE lexicographically, so a corrupt row was CREDITED as complete
     * and pushed. The typed boundary parses it to null ("unknown"), and
     * the conservative arm declines the push.
     */
    public function testSyncPhlixToTraktSkipsPushWhenLocalProgressIsNotNumeric(): void
    {
        $api = $this->createMock(TraktApi::class);
        $api->expects($this->never())->method('addToHistory');

        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')->willReturn([
            'media_name' => 'Corrupt Row Movie',
            'media_type' => 'movie',
            'metadata' => [],
            'progress_percent' => 'n/a',
        ]);

        $sync = $this->createSync($api, $watchHistory);

        $this->assertFalse($sync->syncPhlixToTrakt('default', 'media-id', 'now', null));
    }

    /**
     * PG-136 law pin (green on both sides): numeric-string progress — the
     * shape PDO's emulated prepares actually deliver — keeps its numeric
     * comparison semantics. The boundary parser must not regress '95'
     * into a non-complete row.
     */
    public function testSyncPhlixToTraktTreatsNumericStringProgressAsComplete(): void
    {
        $api = $this->createMock(TraktApi::class);
        $api->expects($this->once())
            ->method('addToHistory')
            ->willReturn(['added' => ['movies' => 1]]);

        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')->willReturn([
            'media_name' => 'String Percent Movie',
            'media_type' => 'movie',
            'metadata' => [],
            'progress_percent' => '95',
        ]);

        $sync = $this->createSync($api, $watchHistory);

        $this->assertTrue($sync->syncPhlixToTrakt('default', 'media-id', '2024-01-15T10:30:00Z', null));
    }

    public function testSyncTraktToPhlixSkipsItemsNotFoundLocally(): void
    {
        $traktHistory = [
            [
                'movie' => [
                    'ids' => ['tmdb' => 999],
                ],
                'watched_at' => '2024-01-15T10:30:00Z',
                'runtime' => 120,
            ],
        ];

        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturn($traktHistory);

        $db = new TestableConnection();
        $db->setResults([[]]); // not found

        $watchHistory = $this->getMockBuilder(WatchHistory::class)
            ->onlyMethods(['getForMediaItem', 'updateProgress'])
            ->getMock();

        $watchHistory->expects($this->never())->method('updateProgress');

        $sync = $this->createSync($api, $watchHistory, null, $db);

        $result = $sync->syncTraktToPhlix('default');

        $this->assertSame(0, $result);
    }

    public function testSyncTraktToPhlixHandlesEpisodeItems(): void
    {
        $traktHistory = [
            [
                'episode' => [
                    'ids' => ['tvdb' => 123],
                    'runtime' => 45,
                ],
                'watched_at' => '2024-01-15T10:30:00Z',
            ],
        ];

        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturn($traktHistory);

        $db = new TestableConnection();
        $db->setResults([[['id' => 'episode-local-id', 'ext_id' => '123']]]);

        $watchHistory = $this->getMockBuilder(WatchHistory::class)
            ->onlyMethods(['getForMediaItem', 'updateProgress'])
            ->getMock();

        $watchHistory->method('getForMediaItem')->willReturn(null);
        $watchHistory->expects($this->once())->method('updateProgress');

        $sync = $this->createSync($api, $watchHistory, null, $db);

        $result = $sync->syncTraktToPhlix('default');

        $this->assertSame(1, $result);
    }

    // --- syncPhlixToTrakt tests ----------------------------------------------

    public function testSyncPhlixToTraktReturnsFalseWhenNotConfigured(): void
    {
        $settings = new TraktSettings(
            accessToken: null,
            refreshToken: null,
            username: '',
            syncEnabled: true,
        );

        $sync = $this->createSync(settings: $settings);

        $result = $sync->syncPhlixToTrakt('default', 'media-id', 'now', null);

        $this->assertFalse($result);
    }

    public function testSyncPhlixToTraktReturnsFalseWhenSyncDisabled(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            username: 'testuser',
            syncEnabled: false,
        );

        $sync = $this->createSync(settings: $settings);

        $result = $sync->syncPhlixToTrakt('default', 'media-id', 'now', null);

        $this->assertFalse($result);
    }

    public function testSyncPhlixToTraktReturnsFalseWhenNoLocalHistory(): void
    {
        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')->willReturn(null);

        $sync = $this->createSync(watchHistory: $watchHistory);

        $result = $sync->syncPhlixToTrakt('default', 'media-id', 'now', null);

        $this->assertFalse($result);
    }

    public function testSyncPhlixToTraktReturnsFalseWhenBelow90Percent(): void
    {
        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')
            ->willReturn(['progress_percent' => 50.0]);

        $sync = $this->createSync(watchHistory: $watchHistory);

        $result = $sync->syncPhlixToTrakt('default', 'media-id', 'now', null);

        $this->assertFalse($result);
    }

    public function testSyncPhlixToTraktReturnsTrueOnSuccess(): void
    {
        $api = $this->createMock(TraktApi::class);
        $api->expects($this->once())
            ->method('addToHistory')
            ->willReturn(['added' => ['movies' => 1]]);

        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')
            ->willReturn([
                'media_name' => 'Test Movie',
                'media_type' => 'movie',
                'metadata' => [],
                'progress_percent' => 95.0,
            ]);

        $sync = $this->createSync($api, $watchHistory);

        $result = $sync->syncPhlixToTrakt('default', 'media-id', '2024-01-15T10:30:00Z', null);

        $this->assertTrue($result);
    }

    public function testSyncPhlixToTraktReturnsFalseWhenApiThrows(): void
    {
        $api = $this->createStub(TraktApi::class);
        $api->method('addToHistory')
            ->willThrowException(new \Phlix\Plugins\Scrobbler\Trakt\TraktApiException('API error'));

        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')
            ->willReturn([
                'media_name' => 'Test Movie',
                'media_type' => 'movie',
                'metadata' => [],
                'progress_percent' => 95.0,
            ]);

        $sync = $this->createSync($api, $watchHistory);

        $result = $sync->syncPhlixToTrakt('default', 'media-id', 'now', null);

        $this->assertFalse($result);
    }

    public function testSyncPhlixToTraktBuildsMediaItemFromHistoryEntry(): void
    {
        $api = $this->createMock(TraktApi::class);
        $api->expects($this->once())
            ->method('addToHistory')
            ->willReturn(['added' => ['movies' => 1]]);

        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')
            ->willReturn([
                'media_name' => 'My Custom Movie',
                'media_type' => 'movie',
                'metadata' => ['tmdb_id' => 42],
                'progress_percent' => 95.0,
            ]);

        $sync = $this->createSync($api, $watchHistory);

        $result = $sync->syncPhlixToTrakt('default', 'my-media-id', '2024-06-15T12:00:00Z', null);

        $this->assertTrue($result);
    }

    /**
     * PG-129: when addToHistory reports the hasAnyId skip, the push did NOT
     * happen — the observable truth that a skipped push is never a
     * successful one is preserved. PLATE2-TRAKT (S-trakt-08 r1 INFO-1 cure,
     * owner-funded): the arm now additionally reports null — three-state, so
     * the caller can tell a LOCAL-VALIDATION DOOM (zero network attempts,
     * no external ID, replay can never land) from a transient false worth
     * a replay journal slot. On the parent the doomed POST 400'd into the
     * exception arm (also false), and the cheap skip kept that conflation:
     * unjournalable work was burning journal capacity.
     */
    public function testSyncPhlixToTraktReturnsNullWhenHistoryPushIsSkipped(): void
    {
        $api = $this->createStub(TraktApi::class);
        $api->method('addToHistory')->willReturn(['added' => false, 'skipped' => true]);

        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')->willReturn([
            'media_name' => 'No Ids Movie',
            'media_type' => 'movie',
            'metadata' => [],
            'progress_percent' => 95.0,
        ]);

        $sync = $this->createSync($api, $watchHistory);

        $this->assertNull($sync->syncPhlixToTrakt('default', 'my-media-id', '2024-06-15T12:00:00Z', null));
    }

    /**
     * PG-127: the /users/{id}/history shape carries no `runtime` on its
     * embedded objects, so every completion pulled used to hit the
     * preserve-skip and silently import nothing. The sync must size the
     * completed row from local metadata when Trakt supplies no runtime.
     */
    public function testSyncTraktToPhlixSizesCompletedRowFromLocalMetadataWhenTraktCarriesNoRuntime(): void
    {
        $traktHistory = [
            [
                'movie' => [
                    'ids' => ['tmdb' => 123],
                ],
                'watched_at' => '2024-03-01T10:00:00Z',
            ],
        ];

        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturn($traktHistory);

        $db = new TestableConnection();
        $db->setResults([
            [['id' => 'local-id-x', 'ext_id' => '123']], // external-id lookup
            [], // S-trakt-07 batched existing-row read: no local rows
            // S-trakt-06: the PG-127 sizing read is a batched prefetch — one
            // `WHERE id IN (...)` query keyed by media item, not a per-entry
            // re-read (finding phlix-trakt-007's local-resolution leg).
            [['id' => 'local-id-x', 'metadata_json' => '{"duration_seconds":5400}']],
        ]);

        $watchHistory = $this->getMockBuilder(WatchHistory::class)
            ->onlyMethods(['getForMediaItem', 'updateProgress'])
            ->getMock();
        $watchHistory->method('getForMediaItem')->willReturn(null);

        $watchHistory->expects($this->once())->method('updateProgress')->with(
            'default',
            'local-id-x',
            5400 * WatchHistory::TICKS_PER_SECOND,
            5400 * WatchHistory::TICKS_PER_SECOND,
            WatchHistory::STATUS_COMPLETED,
        );

        $sync = $this->createSync($api, $watchHistory, null, $db);

        $this->assertSame(1, $sync->syncTraktToPhlix('default'));

        $calls = $db->getCalls();
        $this->assertCount(3, $calls);
        $this->assertStringContainsString(
            'FROM watch_history WHERE profile_id = ? AND media_item_id IN (?)',
            $calls[1]['sql'],
            'S-trakt-07: the existing-row read must ride ONE batched IN() prefetch, not a per-entry SELECT'
        );
        $this->assertSame(['default', 'local-id-x'], $calls[1]['params']);
        $this->assertStringContainsString(
            'WHERE id IN (?)',
            $calls[2]['sql'],
            'the metadata sizing read must ride the batched IN() prefetch, not a per-entry query'
        );
        $this->assertSame(['local-id-x'], $calls[2]['params']);
    }

    /**
     * PG-127: a sub-threshold local row that already carries duration_ticks
     * is the cheapest trusted sizing source — no metadata query needed.
     */
    public function testSyncTraktToPhlixReusesExistingRowDurationTicksWhenTraktCarriesNoRuntime(): void
    {
        $traktHistory = [
            [
                'movie' => [
                    'ids' => ['tmdb' => 123],
                ],
                'watched_at' => '2024-03-02T10:00:00Z',
            ],
        ];

        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturn($traktHistory);

        $db = new TestableConnection();
        // S-trakt-07: the trusted local row arrives through the batched
        // watch_history prefetch — one IN() query, no per-entry SELECT.
        $db->setResults([
            [['id' => 'local-id-123', 'ext_id' => '123']], // external-id lookup
            [['media_item_id' => 'local-id-123', 'progress_percent' => 50.0, 'duration_ticks' => 45000000]],
        ]);

        $watchHistory = $this->getMockBuilder(WatchHistory::class)
            ->onlyMethods(['getForMediaItem', 'updateProgress'])
            ->getMock();

        $watchHistory->expects($this->once())->method('updateProgress')->with(
            'default',
            'local-id-123',
            45000000,
            45000000,
            WatchHistory::STATUS_COMPLETED,
        );

        $sync = $this->createSync($api, $watchHistory, null, $db);

        $this->assertSame(1, $sync->syncTraktToPhlix('default'));
        $this->assertCount(2, $db->getCalls(), 'existing row duration must not trigger a metadata query');
    }

    /**
     * PG-127 non-destructive law pin: when NEITHER Trakt nor local metadata
     * carries a positive duration, the preserve-skip stays — a 0/0 write
     * would zero an existing row while marking it completed.
     */
    public function testSyncTraktToPhlixPreservesLocalStateWhenNeitherSideHasDuration(): void
    {
        $traktHistory = [
            [
                'movie' => [
                    'ids' => ['tmdb' => 123],
                ],
                'watched_at' => '2024-03-03T10:00:00Z',
            ],
        ];

        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturn($traktHistory);

        $db = new TestableConnection();
        $db->setResults([
            [['id' => 'local-id-123', 'ext_id' => '123']],
            [], // S-trakt-07 batched existing-row read: no local rows
            [['id' => 'local-id-123', 'metadata_json' => null]], // batched prefetch row
        ]);

        $watchHistory = $this->getMockBuilder(WatchHistory::class)
            ->onlyMethods(['getForMediaItem', 'updateProgress'])
            ->getMock();
        $watchHistory->method('getForMediaItem')->willReturn(null);
        $watchHistory->expects($this->never())->method('updateProgress');

        $sync = $this->createSync($api, $watchHistory, null, $db);

        $this->assertSame(0, $sync->syncTraktToPhlix('default'));
    }

    // --- credential law on the push surfaces (PG-135) ------------------------

    /**
     * History PULL rethrows a 401 so TraktPlugin's recovery (one gated
     * refresh, one re-pull) can run. The PUSH surfaces carry the same
     * credential truth: on the parent every push catch was a blanket
     * TraktApiException arm that swallowed the auth subclass into a silent
     * false — a dead token then died unattended and every later push of
     * every user failed identically with no recovery path attempted.
     */
    public function testSyncPhlixToTraktRethrowsAuthenticationFailure(): void
    {
        $api = $this->createStub(TraktApi::class);
        $api->method('addToHistory')->willThrowException(
            new \Phlix\Plugins\Scrobbler\Trakt\TraktAuthenticationException('Expired token', 401)
        );

        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')->willReturn([
            'media_name' => 'Test Movie',
            'media_type' => 'movie',
            'metadata' => ['tmdb_id' => 42],
            'progress_percent' => 95.0,
        ]);

        $sync = $this->createSync($api, $watchHistory);

        $this->expectException(\Phlix\Plugins\Scrobbler\Trakt\TraktAuthenticationException::class);
        $sync->syncPhlixToTrakt('default', 'media-id', '2024-01-15T10:30:00Z', null);
    }

    public function testSyncRatingsPhlixToTraktRethrowsAuthenticationFailure(): void
    {
        $api = $this->createStub(TraktApi::class);
        $api->method('addRating')->willThrowException(
            new \Phlix\Plugins\Scrobbler\Trakt\TraktAuthenticationException('Expired token', 401)
        );

        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')->willReturn([
            'media_name' => 'Test Movie',
            'media_type' => 'movie',
            'metadata' => ['tmdb_id' => 42],
            'progress_percent' => 95.0,
        ]);

        $sync = $this->createSync($api, $watchHistory);

        $this->expectException(\Phlix\Plugins\Scrobbler\Trakt\TraktAuthenticationException::class);
        $this->assertFalse($sync->syncRatingsPhlixToTrakt('media-id', 8));
    }

    /**
     * RATINGS PULL is a pull: it must carry the history pull's law verbatim —
     * auth errors rethrow to the caller's recovery, only transient API
     * failures degrade to 0. The parent caught (and swallowed) auth inside a
     * blanket TraktApiException arm.
     */
    public function testSyncRatingsTraktToPhlixRethrowsAuthenticationFailure(): void
    {
        $api = $this->createStub(TraktApi::class);
        $api->method('getRatings')->willThrowException(
            new \Phlix\Plugins\Scrobbler\Trakt\TraktAuthenticationException('Expired token', 401)
        );

        $sync = $this->createSync($api);

        $this->expectException(\Phlix\Plugins\Scrobbler\Trakt\TraktAuthenticationException::class);
        $sync->syncRatingsTraktToPhlix('default');
    }

    /**
     * PG-135 (secaudit#9): the last_watched_at string flows from stored
     * history into `new DateTimeImmutable(...)` unguarded — any malformed
     * value THROWS, and on the parent the throw escaped the intended catch
     * arm (which only covers TraktApiException) to fail the whole push.
     * The parse must degrade like the pull side's parseWatchedAt(): warn and
     * fall back to now, still pushing the completion.
     */
    public function testSyncPhlixToTraktFallsBackToNowOnMalformedLastWatchedAt(): void
    {
        $api = $this->createMock(TraktApi::class);
        $api->expects($this->once())
            ->method('addToHistory')
            ->willReturn(['added' => ['movies' => 1]]);

        $watchHistory = $this->createStub(WatchHistory::class);
        $watchHistory->method('getForMediaItem')->willReturn([
            'media_name' => 'Test Movie',
            'media_type' => 'movie',
            'metadata' => ['tmdb_id' => 42],
            'progress_percent' => 95.0,
        ]);

        $sync = $this->createSync($api, $watchHistory);

        $this->assertTrue($sync->syncPhlixToTrakt('default', 'media-id', 'not-a-date', null));
    }

    // --- S-trakt-06: loud drops + unified id comparison ----------------------

    /**
     * @param list<mixed> $args
     */
    private function invokePrivate(TraktHistorySync $sync, string $method, array $args): mixed
    {
        $ref = new \ReflectionMethod(TraktHistorySync::class, $method);
        $ref->setAccessible(true);

        return $ref->invoke($sync, ...$args);
    }

    /**
     * CONSEQUENCE (phlix-trakt-013): unresolved entries used to vanish behind
     * a bare `continue` — items_written:0 from silent drops was
     * indistinguishable from items_written:0 because there was genuinely
     * nothing new. Drops are now counted, warned with the count, and
     * surfaced in the tick summary alongside items_written.
     */
    public function testUnresolvedHistoryEntriesAreSurfacedInTheTickSummary(): void
    {
        // One non-array entry + one entry whose external id resolves to nothing.
        $traktHistory = [
            'not-an-entry',
            ['movie' => ['ids' => ['tmdb' => 999]], 'watched_at' => '2024-04-01T00:00:00Z'],
        ];

        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturn($traktHistory);

        $db = new TestableConnection();
        $db->setResults([[], []]); // pass 1: no rows; LIKE fallback: no rows

        $warnings = [];
        $infos = [];
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(
            /** @param array<string, mixed> $context */
            static function (string $message, array $context = []) use (&$warnings): void {
                $warnings[] = ['message' => $message, 'context' => $context];
            }
        );
        $logger->method('info')->willReturnCallback(
            /** @param array<string, mixed> $context */
            static function (string $message, array $context = []) use (&$infos): void {
                $infos[] = ['message' => $message, 'context' => $context];
            }
        );

        $watchHistory = $this->createMock(WatchHistory::class);
        $watchHistory->expects($this->never())->method('updateProgress');

        $sync = new TraktHistorySync(
            $api,
            $watchHistory,
            new TraktSettings(
                accessToken: 'a',
                refreshToken: 'r',
                username: 'wm-summary-user',
                syncEnabled: true,
            ),
            $db,
            $logger
        );

        $this->assertSame(0, $sync->syncTraktToPhlix('default'));

        $dropWarnings = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => ($w['context']['items_unresolved'] ?? null) === 2
        ));
        $this->assertNotEmpty($dropWarnings, 'a tick that dropped entries must warn with the drop count');

        $summary = null;
        foreach ($infos as $entry) {
            if (str_contains($entry['message'], 'completed Trakt')) {
                $summary = $entry['context'];
            }
        }
        $this->assertNotNull($summary, 'the tick must still publish its summary line');
        $this->assertArrayHasKey(
            'items_unresolved',
            $summary,
            'items_written:0 must be distinguishable from a silent-drop tick'
        );
        $this->assertSame(2, $summary['items_unresolved']);
    }

    /**
     * CONSEQUENCE (phlix-trakt-007 / phlix-trakt-013): the batch resolver and
     * the single lookup compared external ids under DIFFERENT rules — the
     * raw JSON_EXTRACT vs string-parameter comparison is not symmetric for
     * numeric-typed stored or payload ids, so which shape of metadata
     * matched depended on which code path ran first. Both paths had to
     * compare in the JSON_UNQUOTE string domain and resolve identically.
     *
     * S-trakt-025 retired the second path entirely (the ratings pull moved
     * onto the batch resolver and the single-row lookup lost its last
     * caller), so the law is now stronger than parity: there is ONE external-id
     * comparison domain in src/ and no path left to disagree with. The
     * retired name is banned by source scan.
     */
    public function testBatchResolverIsTheOnlyExternalIdComparisonDomain(): void
    {
        $db = new TestableConnection();
        $db->setResults([[['id' => 'm1', 'ext_id' => '123']]]);
        $sync = $this->createSync(db: $db);

        /** @var array<array-key, string|null> $batch */
        $batch = $this->invokePrivate($sync, 'resolveMediaItemIdsBatch', [
            ['k0' => ['movie' => ['ids' => ['tmdb' => 123]]]], // numeric-typed payload id
        ]);
        $this->assertSame(['k0' => 'm1'], $batch);
        $this->assertStringContainsString(
            'WHERE JSON_UNQUOTE(JSON_EXTRACT(metadata_json, ?)) IN (?)',
            $db->getCalls()[0]['sql'],
            'the batch IN list must compare in the unquoted string domain'
        );

        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/TraktHistorySync.php');
        $this->assertStringNotContainsString(
            'findMediaItemIdByExternalId(',
            $src,
            'the retired single-row lookup must not come back — a second comparison domain '
            . 'is exactly the phlix-trakt-013 divergence this pin exists to prevent'
        );
    }

    /**
     * CONSEQUENCE (S-trakt-06 r1, sole [Minor]): Trakt genuinely returns
     * multiple history rows for the same media item (rewatches). The old
     * single pass re-read the row for the second entry AFTER the first
     * entry's write, so it hit the 90%+ skip arm — one write per item per
     * tick. The two-phase pass staged both entries before anything wrote,
     * inflating items_written and doubling the 'wrote entry' debug. Pass A
     * must dedup already-staged media item ids so counts and skip behaviour
     * match the old pass: exactly one updateProgress, one counted write, and
     * a logged skip for the duplicate.
     */
    public function testDuplicateHistoryEntriesForOneItemWithinATickProduceExactlyOneWrite(): void
    {
        // One movie, two history rows (a rewatch), payload without runtime.
        $traktHistory = [
            ['movie' => ['ids' => ['tmdb' => 555]], 'watched_at' => '2024-04-01T10:00:00Z'],
            ['movie' => ['ids' => ['tmdb' => 555]], 'watched_at' => '2024-04-05T10:00:00Z'],
        ];

        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturn($traktHistory);

        $db = new TestableConnection();
        $db->setResults([
            [['id' => 'dup-item', 'ext_id' => '555']], // batch pass 1 resolves both keys to one item
            [], // S-trakt-07 batched existing-row read: no local rows
            [['id' => 'dup-item', 'metadata_json' => '{"duration_seconds":5400}']], // one prefetch
        ]);

        $watchHistory = $this->getMockBuilder(WatchHistory::class)
            ->onlyMethods(['getForMediaItem', 'updateProgress'])
            ->getMock();
        $watchHistory->method('getForMediaItem')->willReturn(null);

        $watchHistory->expects($this->once())->method('updateProgress')->with(
            'default',
            'dup-item',
            5400 * WatchHistory::TICKS_PER_SECOND,
            5400 * WatchHistory::TICKS_PER_SECOND,
            WatchHistory::STATUS_COMPLETED,
        );

        $debugs = [];
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(
            /** @param array<string, mixed> $context */
            static function (string $message, array $context = []) use (&$debugs): void {
                $debugs[] = ['message' => $message, 'context' => $context];
            }
        );

        $sync = new TraktHistorySync(
            $api,
            $watchHistory,
            new TraktSettings(
                accessToken: 'a',
                refreshToken: 'r',
                username: 'dedup-tick-user',
                syncEnabled: true,
            ),
            $db,
            $logger
        );

        $this->assertSame(
            1,
            $sync->syncTraktToPhlix('default'),
            'a same-tick rewatch duplicate must be counted once'
        );

        $dedupSkips = array_values(array_filter(
            $debugs,
            static fn (array $d): bool => str_contains($d['message'], 'duplicate')
                && ($d['context']['media_item_id'] ?? null) === 'dup-item'
        ));
        $this->assertCount(
            1,
            $dedupSkips,
            'the second entry must take a logged intra-tick dedup skip arm'
        );
    }

    /**
     * CONSEQUENCE (phlix-trakt-007, pass-A N+1): pass A used to call
     * `getForMediaItem()` once per remote entry — up to 10,000 serial
     * single-row SELECTs before the first write, re-paid on every cold
     * walk. Every id is resolved before the read-side decisions run, so
     * the existing-row read now rides ONE batched `IN (...)` query per
     * page-sized chunk and the per-entry repository call is gone.
     *
     * Bound asserted on the DB double: for a full page of resolvable
     * entries the pull issues exactly TWO media reads — the external-id
     * batch and the watch_history batch — NOT one row-read per entry, and
     * `getForMediaItem()` is never called at all.
     */
    public function testPassABatchestheExistingRowReadInsteadOfPerEntrySelects(): void
    {
        $size = (new \ReflectionClass(TraktHistorySync::class))->getConstant('HISTORY_PAGE_SIZE');
        $this->assertIsInt($size);

        // A SHORT page (below the page size) so the walker stops after
        // page 1 — the read batching, not pagination, is what this pins.
        $count = min(50, $size - 1);

        // One history row per distinct entry, each resolving to its own id.
        // `runtime` is present so no metadata prefetch is triggered — the
        // only two media reads are id resolution and the row batch.
        $traktHistory = [];
        $idRows = [];
        for ($i = 0; $i < $count; $i++) {
            $traktHistory[] = [
                'movie' => ['ids' => ['tmdb' => $i]],
                'watched_at' => '2024-05-01T00:00:00Z',
                'runtime' => 100,
            ];
            $idRows[] = ['id' => 'item-' . $i, 'ext_id' => (string) $i];
        }

        $api = $this->createStub(TraktApi::class);
        $api->method('getWatchedHistory')->willReturn($traktHistory);

        $db = new TestableConnection();
        $db->setResults([
            $idRows, // external-id batch: one IN() query for the whole page
            [],     // watch_history batch: no existing rows
        ]);

        $watchHistory = $this->getMockBuilder(WatchHistory::class)
            ->onlyMethods(['getForMediaItem', 'updateProgress'])
            ->getMock();
        // The per-entry read is RETIRED on the pull path — it must not fire
        // once, let alone $count times.
        $watchHistory->expects($this->never())->method('getForMediaItem');
        // Every entry has a runtime and no local row, so all get written.
        $watchHistory->expects($this->exactly($count))->method('updateProgress');

        $sync = $this->createSync($api, $watchHistory, null, $db);

        $this->assertSame($count, $sync->syncTraktToPhlix('default'));

        $calls = $db->getCalls();
        $this->assertCount(
            2,
            $calls,
            'a page of entries must cost TWO media reads (id batch + row batch), not one SELECT per entry'
        );
        $this->assertStringContainsString('FROM watch_history', $calls[1]['sql']);
        $this->assertStringContainsString('media_item_id IN', $calls[1]['sql']);
        // profile + every resolved id bound into the single IN() list.
        $this->assertCount($count + 1, $calls[1]['params']);
    }
}
