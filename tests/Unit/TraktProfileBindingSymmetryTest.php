<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Auth\WatchHistory;
use Phlix\Plugins\Scrobbler\Trakt\TraktApi;
use Phlix\Plugins\Scrobbler\Trakt\TraktHistorySync;
use Phlix\Plugins\Scrobbler\Trakt\TraktPlugin;
use Phlix\Plugins\Scrobbler\Trakt\TraktPushJournal;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use Phlix\Tests\Unit\Plugins\Scrobbler\Trakt\Support\TraktTestCase;
use Psr\Log\NullLogger;
use Workerman\MySQL\TestableConnection;

/**
 * S-trakt-012 (findings trakt-012 + trakt-022): profile binding symmetry.
 *
 * A BOUND install (linked_user_id set) must read and write the linked
 * owner's own watch-history row on BOTH sides of the sync — the push's
 * completion bar ({@see TraktPlugin::syncToTrakt()}) and the pull's write
 * target ({@see TraktPlugin::syncHistoryFromTrakt()} and the scheduled
 * tick) — with the `default` sentinel row answering only a truly unbound
 * link. The two-user shape below is the discriminator: the sentinel row
 * sits BELOW the 90% bar while the owner's row sits on their own profile
 * above it, so a push that still read the sentinel would not push at all,
 * and a pull that still wrote it would land in the wrong space.
 *
 * The resolution is the inverse of TraktHistorySync::findUserIdForProfile():
 * user_profiles is queried by user_id with the host's deterministic
 * tiebreak (active, earliest-created, lowest id).
 */
final class TraktProfileBindingSymmetryTest extends TraktTestCase
{
    private const OWNER_ID = 'user-b';
    private const OWNER_PROFILE = 'profile-b';
    private const MEDIA_ITEM = 'mi-1';

    protected function setUp(): void
    {
        parent::setUp();

        TraktPlugin::resetRateLimit();
        TraktPushJournal::resetForTests();
    }

    protected function tearDown(): void
    {
        TraktPlugin::resetRateLimit();
        TraktPushJournal::resetForTests();

        parent::tearDown();
    }

    /**
     * Bound push: the completion bar is judged against the owner's row.
     * The sentinel row is deliberately sub-threshold — reading it would
     * silently drop the owner's completion (the trakt-012 defect).
     */
    public function testBoundPushReadsLinkedUsersProfileRow(): void
    {
        $db = new TestableConnection();
        $db->setResults([[['id' => self::OWNER_PROFILE]]]);

        $seam = new SymmetryRecordingSync();
        $plugin = $this->makePlugin($this->boundSettings(), $db, $this->twoUserHistory(), $seam);

        $plugin->pushFor(self::MEDIA_ITEM);

        $this->assertSame(
            1,
            $seam->pushCalls,
            'the owner row carries the completion; a sentinel read (sub-threshold) would have pushed nothing'
        );
        $this->assertSame(self::OWNER_PROFILE, $seam->lastPushProfileId);
        $this->assertSame(self::MEDIA_ITEM, $seam->lastPushMediaItemId);

        $calls = $db->getCalls();
        $this->assertCount(1, $calls, 'the binding lookup runs exactly once per push');
        $this->assertStringContainsString('FROM user_profiles', $calls[0]['sql']);
        $this->assertSame([self::OWNER_ID], $calls[0]['params']);
    }

    /**
     * Bound pull: the on-demand entry reconciles into the owner's row,
     * not the sentinel (the trakt-022 mirror half).
     */
    public function testBoundPullWritesLinkedUsersProfileRow(): void
    {
        $db = new TestableConnection();
        $db->setResults([[['id' => self::OWNER_PROFILE]]]);

        $seam = new SymmetryRecordingSync();
        $plugin = $this->makePlugin($this->boundSettings(), $db, $this->createStub(WatchHistory::class), $seam);

        $written = $plugin->syncHistoryFromTrakt(new SymmetryContainer());

        $this->assertSame(0, $written);
        $this->assertSame(1, $seam->pullCalls);
        $this->assertSame(self::OWNER_PROFILE, $seam->lastPullProfileId);
    }

    /**
     * The scheduled tick obeys the same resolution as the on-demand entry —
     * the push/pull mirror pin: all three entries share resolveSyncProfileId().
     */
    public function testScheduledTickPullsIntoLinkedOwnersRow(): void
    {
        $db = new TestableConnection();
        $db->setResults([[['id' => self::OWNER_PROFILE]]]);

        $seam = new SymmetryRecordingSync();
        $plugin = $this->makePlugin($this->boundSettings(), $db, $this->createStub(WatchHistory::class), $seam);

        $plugin->runScheduledTick();

        $this->assertSame(1, $seam->pullCalls);
        $this->assertSame(self::OWNER_PROFILE, $seam->lastPullProfileId);
    }

    /**
     * Unbound install: the disclosed single-account posture stands — the
     * sentinel row answers and no profile lookup runs at all.
     */
    public function testUnboundPushAndPullUseDefaultRowWithoutLookup(): void
    {
        $db = new TestableConnection();

        $seam = new SymmetryRecordingSync();
        $plugin = $this->makePlugin($this->unboundSettings(), $db, $this->sentinelHistory(), $seam);

        $plugin->pushFor(self::MEDIA_ITEM);
        $plugin->syncHistoryFromTrakt(new SymmetryContainer());

        $this->assertSame(1, $seam->pushCalls);
        $this->assertSame(TraktPlugin::DEFAULT_PROFILE_ID, $seam->lastPushProfileId);
        $this->assertSame(1, $seam->pullCalls);
        $this->assertSame(TraktPlugin::DEFAULT_PROFILE_ID, $seam->lastPullProfileId);
        $this->assertSame([], $db->getCalls(), 'an unbound link must not query user_profiles');
    }

    /**
     * An explicit caller-supplied profile still wins over the binding
     * resolution (public-contract stability of the on-demand entry).
     */
    public function testExplicitProfileArgWinsOverBinding(): void
    {
        $db = new TestableConnection();

        $seam = new SymmetryRecordingSync();
        $plugin = $this->makePlugin($this->boundSettings(), $db, $this->createStub(WatchHistory::class), $seam);

        $plugin->syncHistoryFromTrakt(new SymmetryContainer(), 'profile-x');

        $this->assertSame('profile-x', $seam->lastPullProfileId);
        $this->assertSame([], $db->getCalls(), 'an explicit profile skips the binding lookup');
    }

    /**
     * Bound but the owner owns no profile row: fall back to the sentinel
     * LOUD — silently writing owner history into the sentinel is the drift
     * this cure exists to stop, so the fallback must be diagnosable.
     */
    public function testBoundOwnerWithoutProfileRowFallsBackLoudly(): void
    {
        $db = new TestableConnection();
        $db->setResults([[]]);

        $logger = new SymmetryLogger();
        $seam = new SymmetryRecordingSync();
        $plugin = $this->makePlugin(
            $this->boundSettings(),
            $db,
            $this->sentinelHistory(),
            $seam,
            $logger,
        );

        $plugin->pushFor(self::MEDIA_ITEM);

        $this->assertSame(1, $seam->pushCalls, 'the disclosed sentinel row still carries the work');
        $this->assertSame(TraktPlugin::DEFAULT_PROFILE_ID, $seam->lastPushProfileId);
        $this->assertTrue(
            $logger->hasWarningContaining('no profile row'),
            'the bound-but-unresolvable fallback must be logged loudly'
        );
    }

    /**
     * Replay symmetry: a journaled completion drains through the SAME
     * profile resolution as a live push (trakt-012's replay half).
     */
    public function testJournalReplayHonoursBinding(): void
    {
        $db = new TestableConnection();
        // One lookup for the pull resolution, one for the drain.
        $db->setResults([
            [['id' => self::OWNER_PROFILE]],
            [['id' => self::OWNER_PROFILE]],
        ]);

        TraktPushJournal::enqueue('testuser', 'mi-r', '2026-12-01T12:00:00', null);

        $seam = new SymmetryRecordingSync();
        $plugin = $this->makePlugin($this->boundSettings(), $db, $this->createStub(WatchHistory::class), $seam);

        $plugin->syncHistoryFromTrakt(new SymmetryContainer());

        $this->assertSame(1, $seam->pullCalls);
        $this->assertSame(self::OWNER_PROFILE, $seam->lastPullProfileId);
        $this->assertSame(1, $seam->pushCalls, 'the drain replays the journaled completion');
        $this->assertSame(self::OWNER_PROFILE, $seam->lastPushProfileId);
        $this->assertSame('mi-r', $seam->lastPushMediaItemId);
        $this->assertSame(0, TraktPushJournal::count());
    }

    // --- helpers ------------------------------------------------------------

    private function boundSettings(): TraktSettings
    {
        return new TraktSettings(
            accessToken: 'fresh-access',
            refreshToken: 'fresh-refresh',
            expiresAt: time() + 3600,
            syncEnabled: true,
            username: 'testuser',
            linkedUserId: self::OWNER_ID,
        );
    }

    private function unboundSettings(): TraktSettings
    {
        return new TraktSettings(
            accessToken: 'fresh-access',
            refreshToken: 'fresh-refresh',
            expiresAt: time() + 3600,
            syncEnabled: true,
            username: 'testuser',
        );
    }

    /**
     * Two-user history: owner B's row (their own profile) is complete;
     * the sentinel row carries sub-threshold progress — the shape that
     * makes a sentinel read observable as a dropped push.
     */
    private function twoUserHistory(): WatchHistory
    {
        $history = $this->createStub(WatchHistory::class);
        $history->method('getForMediaItem')->willReturnCallback(
            /** @return array<string, mixed>|null */
            static function (string $profileId, string $mediaItemId): ?array {
                if ($profileId === self::OWNER_PROFILE) {
                    return self::historyRow(100.0);
                }

                if ($profileId === TraktPlugin::DEFAULT_PROFILE_ID) {
                    return self::historyRow(50.0);
                }

                return null;
            }
        );

        return $history;
    }

    /**
     * Sentinel-only history: the completed row sits on the default profile
     * (the unbound posture, and the fallback target of the loud arm).
     */
    private function sentinelHistory(): WatchHistory
    {
        $history = $this->createStub(WatchHistory::class);
        $history->method('getForMediaItem')->willReturnCallback(
            /** @return array<string, mixed>|null */
            static function (string $profileId, string $mediaItemId): ?array {
                return $profileId === TraktPlugin::DEFAULT_PROFILE_ID ? self::historyRow(100.0) : null;
            }
        );

        return $history;
    }

    /**
     * @return array<string, mixed>
     */
    private static function historyRow(float $progressPercent): array
    {
        return [
            'media_name' => 'Test Movie',
            'media_type' => 'movie',
            'metadata' => ['tmdb_id' => 42],
            'progress_percent' => $progressPercent,
            'last_watched_at' => '2026-12-01T12:00:00',
            'duration_ticks' => 123,
        ];
    }

    private function makePlugin(
        TraktSettings $settings,
        TestableConnection $db,
        WatchHistory $history,
        SymmetryRecordingSync $seam,
        ?SymmetryLogger $logger = null,
    ): ProfileSymmetryPlugin {
        $plugin = new ProfileSymmetryPlugin(
            $settings,
            $logger ?? new NullLogger(),
            $this->createStub(TraktApi::class),
        );
        $plugin->historySyncSeam = $seam;
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        $ref = new \ReflectionClass(TraktPlugin::class);
        $watchProp = $ref->getProperty('watchHistory');
        $watchProp->setAccessible(true);
        $watchProp->setValue($plugin, $history);
        $dbProp = $ref->getProperty('db');
        $dbProp->setAccessible(true);
        $dbProp->setValue($plugin, $db);

        return $plugin;
    }
}

/**
 * TraktPlugin subclass: swaps in a recording history-sync seam and exposes
 * the two private sync entries, so the binding resolution is observed at
 * the real call sites (the SeamTraktPlugin idiom in TraktPluginTest).
 */
final class ProfileSymmetryPlugin extends TraktPlugin
{
    public ?TraktHistorySync $historySyncSeam = null;

    protected function makeHistorySync(): TraktHistorySync
    {
        /** @var TraktHistorySync $seam */
        $seam = $this->historySyncSeam;

        return $seam;
    }

    /**
     * Fire the stop-event completion push for one item (private entry).
     */
    public function pushFor(string $mediaItemId): void
    {
        $method = new \ReflectionMethod(TraktPlugin::class, 'syncToTrakt');
        $method->setAccessible(true);
        $method->invoke($this, $mediaItemId);
    }

    /**
     * Fire one scheduled-sync tick (private entry).
     */
    public function runScheduledTick(): void
    {
        $method = new \ReflectionMethod(TraktPlugin::class, 'runScheduledSync');
        $method->setAccessible(true);
        $method->invoke($this);
    }
}

/**
 * TraktHistorySync seam recording the profile each entry was asked to
 * reconcile — the push/pull symmetry assertion target. Every leg that
 * would touch a collaborator is short-circuited here, so the parent's
 * constructor arguments are never exercised (built without constructors).
 */
final class SymmetryRecordingSync extends TraktHistorySync
{
    public string $lastPullProfileId = '';
    public string $lastPushProfileId = '';
    public string $lastPushMediaItemId = '';
    public int $pullCalls = 0;
    public int $pushCalls = 0;

    public function __construct()
    {
        parent::__construct(
            self::hollow(TraktApi::class),
            self::hollow(WatchHistory::class),
            new TraktSettings(
                accessToken: 'a',
                refreshToken: 'r',
                expiresAt: time() + 3600,
                username: 'testuser',
            ),
            self::hollow(\Workerman\MySQL\Connection::class),
            new NullLogger(),
        );
    }

    public function syncTraktToPhlix(string $profileId): int
    {
        $this->lastPullProfileId = $profileId;
        $this->pullCalls++;

        return 0;
    }

    public function syncPhlixToTrakt(
        string $profileId,
        string $mediaItemId,
        string $lastWatchedAt,
        ?int $durationTicks,
        ?array $existingRow = null
    ): ?bool {
        $this->lastPushProfileId = $profileId;
        $this->lastPushMediaItemId = $mediaItemId;
        $this->pushCalls++;

        return true;
    }

    /**
     * An uninitialized instance of a constructor-heavy collaborator: the
     * seam overrides every method that could reach it, so it only has to
     * satisfy the parent constructor's parameter types.
     *
     * @template T
     * @param class-string<T> $class
     * @return T
     */
    private static function hollow(string $class): object
    {
        /** @var T */
        $instance = (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        return $instance;
    }
}

/**
 * Container stub: the pull entry only lazy-wires when collaborators are
 * missing, and the tests pre-wire them, so nothing is ever resolved.
 */
final class SymmetryContainer implements \Psr\Container\ContainerInterface
{
    public function get(string $id): mixed
    {
        throw new \RuntimeException('SymmetryContainer: unexpected resolution of ' . $id);
    }

    public function has(string $id): bool
    {
        return false;
    }
}

/**
 * PSR-3 logger recording warnings for the loud-fallback pin (the
 * CapturingLogger idiom in TraktPluginTest).
 */
final class SymmetryLogger extends NullLogger
{
    /** @var list<string> */
    public array $warnings = [];

    public function warning($message, array $context = []): void
    {
        $this->warnings[] = (string) $message;
    }

    public function hasWarningContaining(string $needle): bool
    {
        foreach ($this->warnings as $message) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }
}
