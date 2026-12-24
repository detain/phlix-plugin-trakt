<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Plugins\Scrobbler\Trakt\TraktPlugin;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use Phlix\Shared\Events\Playback\PlaybackPaused;
use Phlix\Shared\Events\Playback\PlaybackResumed;
use Phlix\Shared\Events\Playback\PlaybackStarted;
use Phlix\Shared\Events\Playback\PlaybackStopped;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Workerman\Timer;

/**
 * Regression pins for review trakt__srphp C3 (critical row 43).
 *
 * ## The defect
 *
 * The scrobble deferral was written as `Workerman\Timer::add(0, $cb)` intending
 * "run once next tick". Workerman timers are PERSISTENT unless the 4th argument
 * is `false` (upstream `src/Timer.php: add(float $timeInterval, callable $func,
 * ?array $args = [], bool $persistent = true)`), and an interval of 0 is legal —
 * on the event loop it routes to `Select::repeat(0, …)`, which re-arms at
 * `now + 0` every iteration. Each playback start/pause/resume/stop therefore
 * installed an IMMORTAL timer POSTing the same scrobble at loop rate: pinned
 * CPU, starved connections, and unbounded hammering of Trakt's `/scrobble/*`
 * endpoints (the rate-limit / app-BAN posture this plugin exists to avoid).
 *
 * ## How these tests see the registration
 *
 * `tests/stubs/Workerman/Timer.php` mirrors the real signature — including the
 * `persistent = true` default, which is the defect shape — records every arm,
 * QUEUES each callback without invoking it (S-trakt-051, finding trakt-062) and
 * never fires recurring arms. A test drives the loop with `Timer::tick()`, the
 * explicit stand-in for the event loop reaching the timer. Before the stub
 * existed, `class_exists()` was false in this plugin's own vendor tree, so every
 * test took the synchronous fallback and the arguments were never exercised at
 * all. While the stub fired one-shots inline the callback ran on the handler's
 * OWN stack, so the "no HTTP in the dispatch body" and "leg A before leg B"
 * laws were unfalsifiable; the queue is what turns them into real assertions,
 * and reintroducing sync-fire reddens them loudly.
 */
final class TraktScrobbleTimerOneShotTest extends TestCase
{
    protected function setUp(): void
    {
        Timer::reset();
    }

    /**
     * CONSEQUENCE: each playback event arms EXACTLY ONE timer and it must be a
     * one-shot (persistent === false) at interval 0.
     *
     * Mutation-verified: restoring `Timer::add(0, $cb)` without the trailing
     * `false` (i.e. the shipped defect) records persistent === true and reddens
     * every dataset below; the stub also then refuses to fire the arm, so the
     * scrobble-count assertion drops to 0 — the pre-fix shape cannot pass.
     */
    public function testPlaybackEventsArmOneShotTimers(): void
    {
        $cases = [
            [
                new PlaybackStarted('sess-1', 'user-1', 'mi-1', 'dev-1', 0),
                'onPlaybackStarted',
                'scrobbleStartCalls',
            ],
            [
                new PlaybackPaused('sess-1', 'user-1', 'mi-1', 'dev-1', 5_000_000),
                'onPlaybackPaused',
                'scrobblePauseCalls',
            ],
            [
                new PlaybackResumed('sess-1', 'user-1', 'mi-1', 'dev-1', 5_000_000),
                'onPlaybackResumed',
                'scrobbleStartCalls',
            ],
            [
                new PlaybackStopped('sess-1', 'user-1', 'mi-1', 'dev-1', 1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND, false),
                'onPlaybackStopped',
                'scrobbleStopCalls',
            ],
        ];

        foreach ($cases as [$event, $handler, $counter]) {
            $api = new FakeTraktApi();
            $plugin = $this->wiredPlugin($api);
            Timer::reset(); // Drop the recurring sync arm from onEnable(); see only this event's arm.

            $plugin->{$handler}($event);

            $this->assertCount(1, Timer::$arms, "{$handler} must arm exactly one timer");
            $this->assertSame(
                0.0,
                Timer::$arms[0]['interval'],
                "{$handler} must defer to the next tick (interval 0)"
            );
            $this->assertFalse(
                Timer::$arms[0]['persistent'],
                "{$handler} armed a PERSISTENT timer: an interval-0 repeat is the "
                . 'scrobble-spammer defect (review trakt__srphp C3).'
            );
            // S-trakt-051: the stub queues the arm; drive the loop to run it.
            $this->assertSame(0, $api->{$counter}, "{$handler} must defer, not fire inline");
            $this->assertSame(1, Timer::tick(), 'the one-shot runs on the explicit tick');
            $this->assertSame(
                1,
                $api->{$counter},
                "{$handler} must submit its scrobble exactly once"
            );
        }
    }

    /**
     * CONSEQUENCE (trakt-063, S-trakt-052): a burst of playback events for the
     * SAME (user, item) coalesces to ONE submission carrying the newest state.
     *
     * Before coalescing each event armed its own one-shot, so three starts
     * POSTed three scrobbles for one item in one tick. Now a fresh event for a
     * key with a pending entry REPLACES the payload and rides the already-armed
     * one-shot: three same-key starts arm exactly one one-shot (still a
     * ONE-SHOT — persistent === false, the C3 immortal-loop shape stays dead)
     * and submit exactly once.
     */
    public function testRepeatedSameKeyEventsCoalesceToOneArmAndOneSubmission(): void
    {
        $api = new FakeTraktApi();
        $plugin = $this->wiredPlugin($api);
        Timer::reset();

        $event = new PlaybackStarted('sess-1', 'user-1', 'mi-1', 'dev-1', 0);
        $plugin->onPlaybackStarted($event);
        $plugin->onPlaybackStarted($event);
        $plugin->onPlaybackStarted($event);

        $this->assertCount(1, Timer::$arms, 'three same-(user,item) starts must arm one one-shot');
        $this->assertFalse(Timer::$arms[0]['persistent'], 'the coalesced arm is still a one-shot (C3 shape)');
        $this->assertSame(0, $api->scrobbleStartCalls, 'nothing runs before the loop is driven');
        $this->assertSame(1, Timer::tick(), 'the single coalesced one-shot runs once');
        $this->assertSame(1, $api->scrobbleStartCalls, 'the burst submits exactly one scrobble');
    }

    /**
     * trakt-063 SCOPE GUARD: coalescing is keyed by (user, item) — distinct
     * pairs must NOT collapse into one submission. Three items (and a second
     * user on the same item) arm and submit independently.
     */
    public function testDistinctUserItemKeysNeverCoalesce(): void
    {
        $api = new FakeTraktApi();
        $plugin = $this->wiredPlugin($api);
        Timer::reset();

        $plugin->onPlaybackStarted(new PlaybackStarted('sess-1', 'user-1', 'mi-1', 'dev-1', 0));
        $plugin->onPlaybackStarted(new PlaybackStarted('sess-1', 'user-1', 'mi-2', 'dev-1', 0));
        $plugin->onPlaybackStarted(new PlaybackStarted('sess-1', 'user-2', 'mi-1', 'dev-1', 0));

        $this->assertCount(3, Timer::$arms, 'three distinct (user,item) keys arm three one-shots');
        $this->assertSame([false, false, false], array_column(Timer::$arms, 'persistent'));
        $this->assertSame(0, $api->scrobbleStartCalls, 'all three arms are queued, none fired inline');
        $this->assertSame(3, Timer::tick(), 'one tick runs all three queued one-shots');
        $this->assertSame(3, $api->scrobbleStartCalls, 'each key submits exactly once');
    }

    /**
     * SEAT ACCEPTANCE (trakt-063, S-trakt-052): last-write-wins within a tick.
     *
     * A pause queued, then a stop for the same (user, item), must send ONLY the
     * stop scrobble — the superseded pause never reaches the wire, so no
     * backwards position is ever POSTed after a newer state. The stop kind
     * takes over the pending arm and runs the full stop ceremony at fire time.
     */
    public function testPauseQueuedThenStopSendsOnlyTheStopScrobble(): void
    {
        $api = new FakeTraktApi();
        $plugin = $this->wiredPlugin($api);
        Timer::reset();

        // Pause at 50s into a 100s movie (50%), then stop at 90s (90%) — same
        // (user, item). The stop is the newer state and must win.
        $plugin->onPlaybackPaused(new PlaybackPaused('sess-1', 'user-1', 'mi-1', 'dev-1', 50 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND));
        $plugin->onPlaybackStopped(new PlaybackStopped(
            'sess-1',
            'user-1',
            'mi-1',
            'dev-1',
            90 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
            false,
        ));

        $this->assertCount(1, Timer::$arms, 'pause then stop on one key must arm a single one-shot');
        $this->assertSame(0, $api->scrobblePauseCalls + $api->scrobbleStopCalls, 'nothing runs before the loop is driven');

        $this->assertSame(1, Timer::tick(), 'the coalesced one-shot runs once');

        $this->assertSame(0, $api->scrobblePauseCalls, 'the superseded pause must never reach the wire');
        $this->assertSame(1, $api->scrobbleStopCalls, 'only the stop scrobble fires');
    }

    /**
     * trakt-063 companion: the newest payload wins, so the stop that replaced
     * a pending pause carries the stop's OWN progress, not the pause's.
     */
    public function testCoalescedStopCarriesTheNewestProgressNotTheSupersededPause(): void
    {
        $api = new FakeTraktApi();
        $plugin = $this->wiredPluginWithDuration($api, 100);
        Timer::reset();

        // Pause at 50% then stop at 90% for the same item.
        $plugin->onPlaybackPaused(new PlaybackPaused('sess-1', 'user-1', 'mi-1', 'dev-1', 50 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND));
        $plugin->onPlaybackStopped(new PlaybackStopped(
            'sess-1',
            'user-1',
            'mi-1',
            'dev-1',
            90 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
            false,
        ));

        $this->assertSame(1, Timer::tick());
        $this->assertSame(0, $api->scrobblePauseCalls);
        $this->assertSame(1, $api->scrobbleStopCalls);
        $this->assertSame(
            90.0,
            $api->lastProgress,
            'the coalesced submission reports the newest position (90%), never the superseded pause (50%)'
        );
    }

    /**
     * STUB CONTRACT (S-trakt-051, finding trakt-062): the Workerman Timer test
     * double must QUEUE, never fire inline. This is the sabotage probe the plan
     * names: reintroduce inline fire in `tests/stubs/Workerman/Timer.php::add()`
     * and the first assertion below reddens at once, because every ordering law
     * in this file (dispatch-time-zero, refresh→scrobble→push) silently held
     * while the callback ran on the handler's own stack.
     *
     * It also pins the two halves of the queue model the ordering laws lean on:
     * a one-shot runs exactly once on an explicit tick and is then consumed, and
     * a recurring arm is never fired by the test loop (its tick behaviour is
     * pinned by calling runScheduledSync() through reflection, not by ticking).
     */
    public function testStubQueuesArmsAndFiresOnlyOnAnExplicitTick(): void
    {
        Timer::reset();

        $oneShotRan = 0;
        $recurringRan = 0;

        $oneShotId = Timer::add(0, static function () use (&$oneShotRan): void {
            $oneShotRan++;
        }, [], false);
        Timer::add(1800, static function () use (&$recurringRan): void {
            $recurringRan++;
        }); // persistent default: the periodic pull shape

        // add() returns the 1-based arm id (the contract the age-sweep pins
        // rely on to name the just-armed pending id).
        $this->assertSame(1, $oneShotId, 'the first arm returns id 1');

        // add() must NOT invoke either callback inline.
        $this->assertSame(0, $oneShotRan, 'Timer::add() must queue a one-shot, never fire it inline');
        $this->assertSame(0, $recurringRan, 'Timer::add() must never fire a recurring arm inline');

        $this->assertSame(1, Timer::tick(), 'a tick runs the single pending one-shot');
        $this->assertSame(1, $oneShotRan, 'the one-shot ran on the tick');
        $this->assertSame(0, $recurringRan, 'the recurring arm is never fired by the test loop');

        // The one-shot is consumed by its tick — it cannot replay (the C3
        // immortal-loop shape the registration flag also pins).
        $this->assertSame(0, Timer::tick(), 'a consumed one-shot does not re-fire on a later tick');
        $this->assertSame(1, $oneShotRan, 'the one-shot body ran exactly once across the whole loop');

        // del() relinquishes a queued arm so it can never run after a cancel.
        Timer::reset();
        $cancelledRan = 0;
        $id = Timer::add(0, static function () use (&$cancelledRan): void {
            $cancelledRan++;
        }, [], false);
        $this->assertTrue(Timer::del($id), 'a live id cancels (return type mirrors upstream)');
        $this->assertSame(0, Timer::tick(), 'the cancelled arm is gone from the queue');
        $this->assertSame(0, $cancelledRan, 'work the plugin relinquished never runs after it');
    }

    /**
     * phlix-trakt-011 (S-trakt-011): the stop dispatch must perform NO HTTP
     * in the handler body — credential leg, stop scrobble and reachedEnd
     * completion push all ride ONE one-shot arm.
     *
     * S-trakt-051 makes this law directly measurable. The stub now QUEUES the
     * arm and only runs it on an explicit `Timer::tick()`, so "dispatch-time
     * zero requests" is read straight off the call counts: immediately after
     * `onPlaybackStopped()` returns the probe must have seen NOTHING (no leg
     * ran on the handler's own stack — the shipped ~32s worker stall: a
     * synchronous refresh up front plus the inline push), and the one-shot sits
     * armed-but-pending. Driving one tick then runs all three legs in order.
     *
     * Sabotage probe (the seat's acceptance clause): reintroduce sync-fire in
     * the stub and the empty-at-dispatch assertion reddens at once — the legs
     * would have run before `onPlaybackStopped()` returned. That is exactly the
     * law that was unfalsifiable while the stub fired inline.
     *
     * The ordering pin (refresh → scrobble → push, one arm) is the shape
     * S-trakt-016 chains on.
     */
    public function testStopDispatchRunsEveryHttpLegInsideTheTimerArm(): void
    {
        Timer::reset();

        // The 429 defer window is a static shared across the suite; a stale
        // window would route the push leg into the replay journal instead of
        // the wire and the probe would never see it.
        TraktPlugin::resetRateLimit();

        $api = new StopLegOrderProbeApi();
        $settings = new TraktSettings(
            accessToken: 'old-access',
            refreshToken: 'old-refresh',
            expiresAt: time() - 3600,
            username: 'testuser',
        );

        $plugin = new TraktPlugin($settings, new NullLogger(), $api, new RecordingSettingsRepository());
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));
        $plugin->onEnable(new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => null,
        ]));

        // The reachedEnd push leg needs the history collaborators the stub
        // container leaves null (same reflection idiom as the push-recovery
        // harness in TraktPluginTest).
        $watchHistory = $this->createStub(\Phlix\Auth\WatchHistory::class);
        $watchHistory->method('getForMediaItem')->willReturn([
            'media_name' => 'Test Movie',
            'media_type' => 'movie',
            'metadata' => ['tmdb_id' => 42],
            'progress_percent' => 95.0,
            'last_watched_at' => '2024-06-15T12:00:00Z',
            'duration_ticks' => 1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
        ]);
        $watchProp = new \ReflectionProperty(TraktPlugin::class, 'watchHistory');
        $watchProp->setAccessible(true);
        $watchProp->setValue($plugin, $watchHistory);

        $dbProp = new \ReflectionProperty(TraktPlugin::class, 'db');
        $dbProp->setAccessible(true);
        $dbProp->setValue($plugin, new \Workerman\MySQL\TestableConnection());

        $plugin->onPlaybackStopped(new PlaybackStopped(
            'sess-1',
            'user-1',
            'mi-1',
            'dev-1',
            1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
            true,
        ));

        $oneShots = array_values(array_filter(Timer::$arms, static fn (array $arm): bool => !$arm['persistent']));
        $this->assertCount(1, $oneShots, 'a stop event must arm exactly one one-shot covering all three legs');

        // DISPATCH-TIME ZERO: the handler body performed no HTTP. The one-shot
        // is armed but the queue has not been driven, so no leg may have run.
        // This is the trakt-011 law, now falsifiable — under the old inline-firing
        // stub the legs completed during the dispatch and call counts could not
        // see the difference.
        $this->assertSame(
            [],
            $api->callOrder,
            'trakt-011: onPlaybackStopped() must defer every leg — no HTTP runs in the handler body'
        );

        // Drive the event loop: the single tick runs the whole deferred ceremony.
        $this->assertSame(1, Timer::tick(), 'exactly the one stop one-shot fires on the tick');

        $this->assertSame(
            ['refresh', 'scrobble', 'push'],
            $api->callOrder,
            'the deferred ceremony is refresh first, then the scrobble, then the completion push'
        );

        // A second tick fires nothing: the one-shot was consumed, so the stop
        // legs cannot replay (the C3 immortal-loop shape).
        $this->assertSame(0, Timer::tick(), 'a one-shot is consumed by its tick and never re-fires');
        $this->assertSame(['refresh', 'scrobble', 'push'], $api->callOrder, 'no leg replays on a later tick');
    }

    /**
     * SCOPE GUARD: the genuine recurring schedule must STAY recurring.
     *
     * `schedulePeriodicSync()` arms the Trakt→Phlix pull every
     * `sync_interval_minutes` (default 30 → 1800s); converting it to a one-shot
     * would silently kill history sync — the opposite failure of C3. Playback
     * traffic must never add to the persistent set.
     */
    public function testPeriodicSyncTimerStaysPersistentAndScrobblesAddNone(): void
    {
        $api = new FakeTraktApi();
        $plugin = $this->wiredPlugin($api);

        $recurring = array_values(array_filter(Timer::$arms, static fn(array $arm): bool => $arm['persistent']));
        $this->assertCount(1, $recurring, 'onEnable must arm exactly one recurring sync timer');
        // S-trakt-017: the cadence rides the arm plus this process' pid
        // jitter. Pin the resolved 1800s cadence IS the base (the jitter is
        // bounded by the interval test's own suite) — assert the arm sits in
        // [1800, 1800+cap] so a dropped resolver or a runaway offset reddens.
        $this->assertGreaterThanOrEqual(1800.0, $recurring[0]['interval']);
        $this->assertLessThanOrEqual(
            1800.0 + TraktPlugin::SYNC_START_JITTER_MAX_SEC,
            $recurring[0]['interval'],
            'the recurring pull arm must be the cadence plus at most the jitter cap'
        );
        $this->assertSame(0, $api->scrobbleStartCalls, 'arming the recurring timer must not scrobble');

        $plugin->onPlaybackStarted(new PlaybackStarted('sess-1', 'user-1', 'mi-1', 'dev-1', 0));
        $plugin->onPlaybackStopped(new PlaybackStopped('sess-1', 'user-1', 'mi-1', 'dev-1', 1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND, false));

        $recurringAfter = array_values(array_filter(Timer::$arms, static fn(array $arm): bool => $arm['persistent']));
        $this->assertCount(1, $recurringAfter, 'playback events must not install persistent timers');
        // trakt-063 (S-trakt-052): start then stop on the SAME (user, item)
        // coalesce onto one one-shot — the stop replaces the start's payload
        // in the queue instead of stacking a second arm.
        $this->assertCount(2, Timer::$arms, 'one recurring sync arm + one coalesced one-shot scrobble arm');
    }

    /**
     * CALL-SITE CENSUS: the only persistent-capable arm left in the plugin is
     * the periodic pull; every scrobble arm goes through the one-shot helper.
     *
     * Source-inspection companion to the behavioural pins above (the house
     * pattern in TraktSyncIntervalTest): it keeps a new call site that bypasses
     * scheduleScrobbleTask() from re-introducing the loop unnoticed.
     */
    public function testSourceCensusOfTimerArms(): void
    {
        $src = file_get_contents(__DIR__ . '/../../src/TraktPlugin.php');
        $this->assertIsString($src);

        $callSites = [];
        foreach (explode("\n", $src) as $line) {
            if (str_contains($line, '\Workerman\Timer::add(')) {
                $callSites[] = trim($line);
            }
        }

        $this->assertCount(2, $callSites, 'expected exactly the one-shot scrobble arm and the periodic pull arm');

        // phlix-trakt-036 (S-trakt-05) census update: the one-shot arm no
        // longer passes the bare `$task` — it wraps the task in a fired-marker
        // closure so the RETAINED id (also new) can be cancelled at disable
        // only when it has not fired. The census pins the new shapes.
        $this->assertContains(
            '$timerId = (int) \Workerman\Timer::add(0, function () use ($task, &$fired): void {',
            $callSites,
            'the one-shot arm must wrap $task in the fired-marker closure (phlix-trakt-036)'
        );
        $this->assertStringContainsString('}, [], false);', $src);
        $this->assertStringContainsString('$this->scrobbleTimerMarkers[$timerId] = &$fired;', $src);

        // The periodic arm is captured into $this->periodicSyncTimerId so
        // onDisable/re-arm can cancel it (review trakt__srphp m14) — match on
        // the call fragment, not the whole assignment line.
        $this->assertStringContainsString(
            '$this->periodicSyncTimerId = \Workerman\Timer::add(',
            implode("\n", $callSites),
            'the periodic pull arm must live in schedulePeriodicSync()'
        );
        // S-trakt-017 (finding trakt-017): the arm delay is the resolved
        // cadence PLUS the per-process pid jitter. Pin both legs feeding the
        // same Timer::add call, so the stagger can neither drop the resolver
        // (back to a constant) nor drop the jitter (back to a stampede).
        $this->assertStringContainsString(
            '$intervalSeconds = $this->syncIntervalSeconds();',
            $src,
            'the periodic arm must resolve the cadence through syncIntervalSeconds()'
        );
        $this->assertStringContainsString(
            '$intervalSeconds + self::scheduledPullStartJitter($intervalSeconds)',
            $src,
            'the periodic arm must fold the pid jitter into the resolved cadence'
        );
        $srcHasIdCapture = str_contains($src, '$this->periodicSyncTimerId = \Workerman\Timer::add(');
        $this->assertTrue($srcHasIdCapture, 'the periodic arm must store its timer id for cancellation');

        foreach ($callSites as $line) {
            if (preg_match('/Timer::add\(\s*0\s*,/', $line) !== 1) {
                continue; // Not an interval-0 arm (the periodic pull uses a real delay).
            }

            // The argument list now spans lines (closure body in between), so
            // the persistent=false proof lives in the window following the
            // opening line rather than on that line alone.
            $segment = explode("\n", $src);
            foreach ($segment as $index => $candidate) {
                if (trim($candidate) !== $line) {
                    continue;
                }

                $window = implode("\n", array_slice($segment, $index, 6));
                $this->assertStringContainsString(
                    '[], false)',
                    $window,
                    'an interval-0 arm without the trailing `false` is a PERSISTENT '
                    . '0ms loop — the scrobble-spammer defect (review trakt__srphp C3)'
                );
            }
        }

        // phlix-trakt-036: retained ids must have a cancel routine, and
        // onDisable must invoke it (the post-onDisable fire is the defect).
        $this->assertStringContainsString('cancelPendingScrobbleTimers', $src);
        $afterDisable = explode('function onDisable', $src);
        $this->assertIsArray($afterDisable);
        $disableBody = explode("\n    }", (string) $afterDisable[1])[0];
        $this->assertStringContainsString(
            '$this->cancelPendingScrobbleTimers();',
            (string) $disableBody,
            'onDisable must cancel retained-but-un-fired scrobble timers'
        );
    }

    /**
     * CONSEQUENCE (review trakt__srphp m14): onDisable() must cancel the
     * periodic pull timer it armed, and arm-on-top-of-live must relinquish
     * the old one first. Historically the id was discarded at arm time: a
     * disabled plugin kept pulling forever and each enable cycle stacked
     * another recurring timer (doubling pull load every time).
     */
    public function testDisableCancelsPeriodicTimerAndReEnableDoesNotStack(): void
    {
        $plugin = $this->wiredPlugin(new FakeTraktApi());

        $this->assertCount(1, Timer::$arms, 'fresh enable arms only the recurring pull');
        $this->assertTrue(Timer::$arms[0]['persistent']);

        $plugin->onDisable();
        $this->assertSame([1], Timer::$cancels, 'onDisable must cancel the periodic timer it armed');

        // Enable again after a real disable: fresh arm, nothing to cancel.
        $plugin->onEnable($this->stubContainer());
        $this->assertSame([1], Timer::$cancels, 'a post-disable enable adds its own timer without cancelling it');

        // Enable on top of a live timer: the re-arm law is cancel-then-arm,
        // never stack — exactly one recurring pull stays live.
        $plugin->onEnable($this->stubContainer());
        $this->assertSame([1, 2], Timer::$cancels, 're-arm on top of a live timer must cancel the superseded id');
        $this->assertCount(3, Timer::$arms);
        $livePersistent = 3 - count(Timer::$cancels);
        $this->assertSame(1, $livePersistent, 'exactly one live periodic timer across the whole cycle');
    }

    /**
     * Wire an enabled, configured plugin whose media items resolve, with no
     * network I/O (same harness shape as TraktPluginTest).
     *
     * Production order: the host's PluginLoader delivers settings via
     * `configure()` BEFORE `onEnable()` (PluginLoader.php applyPersistedSettings
     * → onEnable), and `schedulePeriodicSync()` reads the master `enabled`
     * switch at arm time — an earlier onEnable-first wiring would arm the pull
     * against a flag the host has not delivered yet.
     */
    private function wiredPlugin(FakeTraktApi $api, bool $masterOn = true): TraktPlugin
    {
        $settings = new TraktSettings(
            accessToken: 'fresh-access',
            refreshToken: 'fresh-refresh',
            expiresAt: time() + 3600,
            username: 'testuser',
        );

        $plugin = new TraktPlugin($settings, new NullLogger(), $api);
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => $masterOn]));

        $plugin->onEnable($this->stubContainer());

        return $plugin;
    }

    private function stubContainer(): StubContainer
    {
        return new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => null,
        ]);
    }

    /**
     * Same wiring as {@see self::wiredPlugin()} but the media row carries a
     * real duration, so progress percentages are meaningful (needed by the
     * trakt-063 last-write-wins pins, which compare superseded vs surviving
     * positions).
     */
    private function wiredPluginWithDuration(FakeTraktApi $api, int $durationSeconds): TraktPlugin
    {
        $settings = new TraktSettings(
            accessToken: 'fresh-access',
            refreshToken: 'fresh-refresh',
            expiresAt: time() + 3600,
            username: 'testuser',
        );

        $plugin = new TraktPlugin($settings, new NullLogger(), $api);
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        $plugin->onEnable(new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new DurationItemRepository($durationSeconds),
            \Phlix\Auth\WatchHistory::class => null,
        ]));

        return $plugin;
    }

    /**
     * MASTER SWITCH (review trakt__docmaint M1): with the plugin's `enabled`
     * master off at boot, `onEnable()` must NOT arm the recurring
     * Trakt→Phlix pull timer at all. The host boots a plugin from its own
     * enabled column and never consults the plugin's `enabled` SETTING, so
     * without this arm-time gate a "master off" install still kept a live
     * recurring timer inside the resident worker.
     *
     * Mutation-proven: dropping `!$this->enabled` from
     * schedulePeriodicSync()'s guard reddens this test.
     */
    public function testMasterSwitchOffAtBootArmsNoRecurringPullTimer(): void
    {
        $api = new FakeTraktApi();
        $plugin = $this->wiredPlugin($api, masterOn: false);

        $recurring = array_values(array_filter(Timer::$arms, static fn(array $arm): bool => $arm['persistent']));
        $this->assertCount(
            0,
            $recurring,
            'a master-off boot must arm no recurring pull timer (one-shots aside)'
        );
        $this->assertSame([], Timer::$arms, 'with the master off, onEnable must arm nothing');
        $this->assertSame(0, $api->scrobbleStartCalls);
    }

    /**
     * phlix-trakt-036 (S-trakt-05): the loop-back stub fires non-persistent
     * timers synchronously, so after a dispatched event the retained marker
     * says FIRED — onDisable must cancel only the periodic timer and never
     * phantom-del an already-consumed id (which under real Workerman would
     * clobber a later timer reusing the slot).
     */
    public function testDisableAfterAFiredOneShotCancelsOnlyThePeriodicTimer(): void
    {
        Timer::reset();

        $api = new FakeTraktApi();
        $plugin = $this->wiredPlugin($api);

        $plugin->onPlaybackStarted(new PlaybackStarted('sess-1', 'user-1', 'mi-1', 'dev-1', 0));
        $this->assertSame(0, $api->scrobbleStartCalls, 'the arm is queued, not fired inline (S-trakt-051)');
        $this->assertSame(1, Timer::tick(), 'the explicit tick runs the one-shot');
        $this->assertSame(1, $api->scrobbleStartCalls, 'the one-shot fired through the tick');

        $plugin->onDisable();

        $this->assertSame([1], Timer::$cancels, 'a fired one-shot must not be re-cancelled');

        $markers = new \ReflectionProperty(TraktPlugin::class, 'scrobbleTimerMarkers');
        $markers->setAccessible(true);
        $this->assertSame([], $markers->getValue($plugin), 'the retention map must be cleared by disable');
    }

    /**
     * phlix-trakt-036 (S-trakt-05): a retained-but-NOT-yet-fired one-shot id
     * is cancelled at disable — the post-onDisable fire is the defect. The
     * stub always fires, so the pending state is injected directly: the
     * behaviour pinned here is the plugin's cancel routine, not the stub's.
     */
    public function testDisableCancelsRetainedButUnfiredScrobbleTimers(): void
    {
        Timer::reset();

        $plugin = new TraktPlugin(
            new TraktSettings(
                accessToken: 'fresh-access',
                refreshToken: 'fresh-refresh',
                expiresAt: time() + 3600,
                username: 'testuser',
            ),
            new NullLogger(),
            new FakeTraktApi(),
        );

        $pending = false;
        $fired = true;
        $markers = new \ReflectionProperty(TraktPlugin::class, 'scrobbleTimerMarkers');
        $markers->setAccessible(true);
        $markers->setValue($plugin, [7 => &$pending, 9 => &$fired]);

        $plugin->onDisable();

        $this->assertSame([7], Timer::$cancels, 'only the un-fired one-shot id may be cancelled');
        $this->assertSame([], $markers->getValue($plugin), 'the retention map must be cleared');
    }

    /**
     * trakt-025 (S-trakt-024): the age-sweep phlix-trakt-036's docblock
     * promised now exists — abandoned/failed timer ids are pruned by age
     * and the retention map stays BOUNDED across a resident worker's life.
     *
     * Mutation-verified intent: with the sweep call removed from
     * scheduleScrobbleTask() (the shipped shape) the 100 aged pending ids
     * survive the fresh dispatch and the key assertion reddens. The YOUNG
     * pending id must SURVIVE the sweep — pruning it eagerly would delete
     * exactly the pending entries onDisable() exists to cancel.
     */
    public function testAgeSweepPrunesAbandonedMarkersAndBoundsTheArray(): void
    {
        Timer::reset();

        $api = new FakeTraktApi();
        $plugin = $this->wiredPlugin($api);

        $markers = new \ReflectionProperty(TraktPlugin::class, 'scrobbleTimerMarkers');
        $markers->setAccessible(true);
        $armed = new \ReflectionProperty(TraktPlugin::class, 'scrobbleTimerArmedAtMs');
        $armed->setAccessible(true);

        $nowMs = intdiv((int) hrtime(true), 1000000);
        $agedMs = $nowMs - 90_000; // past SCROBBLE_MARKER_MAX_AGE_MS (60s)

        // 100 failed scrobbles: ids retained whose callbacks never ran, all
        // aged past the sweep window — plus one young pending id that a
        // disable could still legitimately cancel.
        /** @var array<int, bool> $injected */
        $injected = [];
        /** @var array<int, int> $armedMap */
        $armedMap = [];
        for ($id = 100; $id < 200; $id++) {
            $pending = false;
            $injected[$id] = &$pending;
            $armedMap[$id] = $agedMs;
        }
        $young = false;
        $injected[999] = &$young;
        $armedMap[999] = $nowMs;

        $markers->setValue($plugin, $injected);
        $armed->setValue($plugin, $armedMap);

        // A fresh dispatch arms through scheduleScrobbleTask(), which runs
        // the sweep. S-trakt-051: the queue-until-tick stub does NOT fire
        // inline, so the new arm is still PENDING at this sweep — it survives
        // alongside the young injected id, while the 100 aged abandoned ids
        // are pruned. (Under the old inline-firing stub the new marker had
        // already fired and retired in the same sweep, leaving just [999].)
        $pendingId = count(Timer::$arms) + 1; // add() returns the next 1-based id
        $plugin->onPlaybackStarted(new PlaybackStarted('sess-1', 'user-1', 'mi-1', 'dev-1', 0));

        $keys = array_keys($markers->getValue($plugin));
        $this->assertContains(999, $keys, 'the young pending id survives the sweep');
        $this->assertContains($pendingId, $keys, 'the just-armed one-shot is still pending — the stub has not fired it');
        $this->assertSame([], array_intersect(range(100, 199), $keys), 'aged abandoned ids are pruned by the sweep');
        $this->assertSame(
            $keys,
            array_keys($armed->getValue($plugin)),
            'the arm-instant map is pruned in lockstep with the marker map'
        );

        // Drive the loop: the pending one-shot runs and its marker flips fired.
        $this->assertSame(1, Timer::tick(), 'the queued scrobble runs on the explicit tick');
        $this->assertSame(1, $api->scrobbleStartCalls);

        // Bounded under real traffic: every dispatched scrobble fires on its
        // tick, and a fired marker retires at the NEXT arm's sweep — so the
        // map never grows past {young id, current pending id}.
        $event = new PlaybackStarted('sess-1', 'user-1', 'mi-1', 'dev-1', 0);
        for ($i = 0; $i < 100; $i++) {
            $plugin->onPlaybackStarted($event);
            Timer::tick();
        }

        $this->assertSame(101, $api->scrobbleStartCalls);
        $afterTraffic = array_keys($markers->getValue($plugin));
        $lastArmedId = count(Timer::$arms); // the id the final dispatch armed
        $this->assertSame(
            [999, $lastArmedId],
            $afterTraffic,
            'fired markers never accumulate: only the young injected id and the '
            . 'current pending arm survive — the 100 aged ids and every fired id retired'
        );

        // The young pending id is still cancellable at disable: the sweep
        // prunes by age, not eagerly.
        $plugin->onDisable();
        $this->assertContains(999, Timer::$cancels, 'a not-yet-aged pending id must still be cancelled by onDisable');
        $this->assertSame([], $markers->getValue($plugin), 'disable clears the marker map');
        $this->assertSame([], $armed->getValue($plugin), 'disable clears the arm-instant map too');
    }

    /**
     * trakt-025 (S-trakt-024) companion census: the promised sweep must be
     * wired into the arm path, and the docblock must no longer promise a
     * sweep that does not exist.
     */
    public function testSourceCensusPinsTheAgeSweepWiring(): void
    {
        $src = file_get_contents(__DIR__ . '/../../src/TraktPlugin.php');
        $this->assertIsString($src);

        $this->assertStringContainsString('private function sweepScrobbleTimerMarkers(): void', $src);
        $this->assertStringContainsString('$this->sweepScrobbleTimerMarkers();', $src);
        $this->assertStringContainsString('$this->scrobbleTimerArmedAtMs[$timerId] = self::monotonicNowMs();', $src);
        $this->assertStringContainsString('SCROBBLE_MARKER_MAX_AGE_MS', $src);

        // The stale promise ("drop out of the map on their own next sweep")
        // must be gone now that the sweep is real and named.
        $this->assertStringNotContainsString('drop out of the map on their own next sweep', $src);
    }

    /**
     * phlix-trakt-012 (S-trakt-05): a FAILED refresh exchange arms a
     * cooldown; while armed, playback-event dispatch must not re-attempt the
     * synchronous exchange at all — an expired-token storm must not stall the
     * request worker once per event. First event attempts (fast path runs);
     * second event is measured: no exchange, no scrobble, sub-second.
     */
    public function testFailedRefreshArmsCooldownAndDispatchStopsAttempting(): void
    {
        Timer::reset();

        $api = new FakeTraktApi();
        $api->throwOnFirstRefresh = true;
        $plugin = $this->expiredPlugin($api);

        $plugin->onPlaybackStarted(new PlaybackStarted('sess-1', 'user-1', 'mi-1', 'dev-1', 0));
        $this->assertSame(1, $api->refreshCalls, 'the first event attempts the exchange once');
        $this->assertSame(0, $api->scrobbleStartCalls, 'a failed refresh suppresses the scrobble');

        $cooldown = new \ReflectionProperty(TraktPlugin::class, 'refreshCooldownUntilMs');
        $cooldown->setAccessible(true);
        $this->assertGreaterThan(0, (int) $cooldown->getValue($plugin), 'a failed exchange arms the cooldown');

        $start = hrtime(true);
        $plugin->onPlaybackPaused(new PlaybackPaused('sess-1', 'user-1', 'mi-1', 'dev-1', 500));
        $elapsedMs = intdiv((int) (hrtime(true) - $start), 1000000);

        $this->assertLessThan(250, $elapsedMs, 'dispatch during cooldown must not perform synchronous refresh work');
        $this->assertSame(1, $api->refreshCalls, 'the cooldown suppresses repeated exchanges');
        $this->assertSame(0, $api->scrobblePauseCalls, 'the leg is skipped along with the refresh');
    }

    /**
     * phlix-trakt-012 (S-trakt-05): once the window has passed the next
     * event retries the exchange, and a SUCCESS must clear the cooldown.
     */
    public function testExpiredCooldownAllowsRetryAndSuccessClearsIt(): void
    {
        Timer::reset();

        $api = new FakeTraktApi();
        $api->throwOnFirstRefresh = true;
        $plugin = $this->expiredPlugin($api);

        $plugin->onPlaybackStarted(new PlaybackStarted('sess-1', 'user-1', 'mi-1', 'dev-1', 0));
        $this->assertSame(1, $api->refreshCalls);

        $cooldown = new \ReflectionProperty(TraktPlugin::class, 'refreshCooldownUntilMs');
        $cooldown->setAccessible(true);
        $cooldown->setValue($plugin, 1); // window "in the past": gate re-opened

        $plugin->onPlaybackPaused(new PlaybackPaused('sess-1', 'user-1', 'mi-1', 'dev-1', 500));

        $this->assertSame(2, $api->refreshCalls, 'an expired window allows exactly one retry');
        // S-trakt-051: the pause scrobble rides the deferred one-shot; the
        // inline refresh above only clears the cooldown. Drive the tick to run
        // the leg.
        $this->assertSame(1, Timer::tick(), 'the successful retry arms a one-shot that the tick runs');
        $this->assertSame(1, $api->scrobblePauseCalls, 'the successful retry lets the leg proceed');
        $this->assertSame(0, (int) $cooldown->getValue($plugin), 'a successful exchange clears the cooldown');
    }

    /**
     * S-trakt-05b: THE BOUNDED AWAIT. A refresh owner that holds the gate
     * past the awaiter's budget must not park the awaiter forever — the pop
     * carries REFRESH_AWAIT_TIMEOUT_MS (seam-shortened here), and on expiry
     * the awaiter's double-check sees the gate still held and defers through
     * the EXISTING false arm: no second exchange, no wedge, one warning.
     *
     * Mutation-verified intent: restoring the unbounded `pop()` (the shipped
     * defect) hangs this test past its outer bound — the awaiter never
     * regains control until the owner's 150ms hold ends and, with the pre-fix
     * shape, B would then observe the rotation and return true; the deferred
     * false and the budget warning are what pin the new law.
     */
    public function testAwaitTimesOutWhenOwnerHoldsGatePastBudget(): void
    {
        if (!\extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole not available; coroutine await cannot run');
        }

        Timer::reset();

        $api = new GateHoldingRefreshApi();
        $logger = new CapturingLogger();
        $settings = new TraktSettings(
            accessToken: 'old-access',
            refreshToken: 'old-refresh',
            expiresAt: time() - 3600,
            username: 'testuser',
        );

        $plugin = new TraktPlugin(
            $settings,
            $logger,
            $api,
            new RecordingSettingsRepository(),
            refreshAwaitBudgetMs: 20,
        );
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));
        // The logger must ride the container: wireServices() swaps a
        // NullLogger-descendant for LoggerInterface::class when present,
        // so a container without it would silently discard the capture
        // (house pattern, cf. TraktPluginTest overlay wiring).
        $plugin->onEnable(new StubContainer([
            \Psr\Log\LoggerInterface::class => $logger,
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => null,
        ]));

        /** @var array<string, bool> $results */
        $results = [];

        $start = hrtime(true);

        \Swoole\Coroutine\run(static function () use ($plugin, &$results): void {
            \Swoole\Coroutine\go(static function () use ($plugin, &$results): void {
                $results['owner'] = $plugin->ensureFreshToken();
            });
            \Swoole\Coroutine\go(static function () use ($plugin, &$results): void {
                $results['awaiter'] = $plugin->ensureFreshToken();
            });
        });

        $elapsedMs = intdiv((int) (hrtime(true) - $start), 1000000);

        $this->assertTrue($results['owner'] ?? false, 'the owner completes its exchange');
        $this->assertFalse(
            $results['awaiter'] ?? true,
            'the awaiter defers when its await budget expires while the owner is still mid-exchange',
        );
        $this->assertSame(1, $api->refreshCalls, 'the bounded await never escalates into a second exchange');
        $this->assertLessThan(2000, $elapsedMs, 'the ceremony stays bounded — no parked worker');

        $timedOut = array_values(array_filter(
            $logger->warnings,
            static fn(string $message): bool => str_contains($message, 'await exceeded its budget'),
        ));
        $this->assertNotEmpty($timedOut, 'the timeout arm is observable: timing is the wake-vs-timeout discriminator');
    }

    /**
     * S-trakt-05b REGRESSION: the close-wake path still works with the
     * production default budget — a healthy owner (20ms yield) is woken by
     * the channel close, the awaiter observes the rotation via double-checked
     * locking and returns true WITHOUT a timeout warning. Guards against a
     * budget so small it preempts legitimate exchanges, and against the
     * warning firing on every wake.
     */
    public function testAwaitWakesOnCloseWithoutTimeoutWarningAtDefaultBudget(): void
    {
        if (!\extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole not available; coroutine await cannot run');
        }

        Timer::reset();

        $api = new YieldingRefreshApi();
        $api->refreshResult = [
            'access_token' => 'coro-access',
            'refresh_token' => 'coro-refresh',
            'expires_in' => 7200,
        ];

        $logger = new CapturingLogger();
        $settings = new TraktSettings(
            accessToken: 'old-access',
            refreshToken: 'old-refresh',
            expiresAt: time() - 3600,
            username: 'testuser',
        );

        // No seam: production REFRESH_AWAIT_TIMEOUT_MS (30s) must never
        // preempt this 20ms owner.
        $plugin = new TraktPlugin($settings, $logger, $api, new RecordingSettingsRepository());
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));
        $plugin->onEnable(new StubContainer([
            \Psr\Log\LoggerInterface::class => $logger,
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => null,
        ]));

        /** @var array<string, bool> $results */
        $results = [];

        \Swoole\Coroutine\run(static function () use ($plugin, &$results): void {
            \Swoole\Coroutine\go(static function () use ($plugin, &$results): void {
                $results['a'] = $plugin->ensureFreshToken();
            });
            \Swoole\Coroutine\go(static function () use ($plugin, &$results): void {
                $results['b'] = $plugin->ensureFreshToken();
            });
        });

        $this->assertTrue($results['a'] ?? false, 'coroutine A (owner) rotates its token');
        $this->assertTrue($results['b'] ?? false, 'coroutine B wakes on close and reuses the rotated token');
        $this->assertSame(1, $api->refreshCalls, 'exactly one exchange across both coroutines');

        foreach ($logger->warnings as $message) {
            $this->assertStringNotContainsString(
                'await exceeded its budget',
                $message,
                'a close-wake must never be logged as a timeout',
            );
        }
    }

    /**
     * S-trakt-05b: the DEFAULT budget must cover the owner's worst legitimate
     * exchange — HttpClient's connect ceiling plus its transfer default — so
     * a healthy refresh is woken by the close, never preempted by the budget.
     */
    public function testDefaultAwaitBudgetBoundsTheOwnerWorstCaseExchange(): void
    {
        $budgetMs = (int) (new \ReflectionClass(TraktPlugin::class))->getConstant('REFRESH_AWAIT_TIMEOUT_MS');
        $connectSeconds = (int) (new \ReflectionClass(\Phlix\Plugins\Scrobbler\Trakt\HttpClient::class))->getConstant('CONNECT_TIMEOUT_SECONDS');

        // S-trakt-05b r1: HttpClient::$timeout is a PROMOTED readonly property —
        // ReflectionProperty::getDefaultValue() returns NULL for that shape on
        // PHP 8.3, silently dropping this leg's lower bound from the connect +
        // transfer ceiling to the connect half alone. Read the default where it
        // actually lives: the constructor parameter.
        $transferSeconds = null;
        $constructor = new \ReflectionMethod(\Phlix\Plugins\Scrobbler\Trakt\HttpClient::class, '__construct');
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->getName() === 'timeout') {
                $transferSeconds = (int) $parameter->getDefaultValue();
                break;
            }
        }
        if ($transferSeconds === null || $transferSeconds < 1) {
            throw new \LogicException('HttpClient must keep a positive default on its constructor timeout parameter for this pin to bind');
        }

        $this->assertGreaterThanOrEqual(
            ($connectSeconds + $transferSeconds) * 1000,
            $budgetMs,
            'the await budget must cover the transport ceiling (connect + transfer default)',
        );
        $this->assertLessThan(
            120 * 1000,
            $budgetMs,
            'the await budget must stay short enough to bound a worker freeze',
        );
    }

    /**
     * S-trakt-05b: the non-coroutine degrade arm still holds — with a live
     * channel armed, calling the await outside a coroutine must return
     * immediately without touching pop (the inCoroutine guard precedes the
     * bounded wait; under PHPUnit/CLI a Channel pop would be a blocking-API
     * misuse).
     */
    public function testAwaitDegradesOutsideCoroutineEvenWithLiveChannel(): void
    {
        if (!\extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole not available; Channel class absent');
        }

        Timer::reset();

        $plugin = $this->expiredPlugin(new FakeTraktApi());

        $lock = new \ReflectionProperty(TraktPlugin::class, 'refreshLock');
        $lock->setAccessible(true);
        $lock->setValue($plugin, new \Swoole\Coroutine\Channel(1));

        $inFlight = new \ReflectionProperty(TraktPlugin::class, 'refreshInProgress');
        $inFlight->setAccessible(true);
        $inFlight->setValue($plugin, true);

        $await = new \ReflectionMethod(TraktPlugin::class, 'awaitInFlightRefresh');
        $await->setAccessible(true);

        $start = hrtime(true);
        $await->invoke($plugin);
        $elapsedMs = intdiv((int) (hrtime(true) - $start), 1000000);

        $this->assertLessThan(100, $elapsedMs, 'the guard must return instantly outside a coroutine');
        $this->assertNotNull($lock->getValue($plugin), 'the guard must not consume the armed channel');
    }

    /**
     * An enabled, wired plugin whose token is EXPIRED and whose settings have
     * a recorder as persist sink (performTokenRefresh needs one to run the
     * exchange at all). Same shape as TraktPluginTest's guard-test wiring.
     */
    private function expiredPlugin(FakeTraktApi $api): TraktPlugin
    {
        $settings = new TraktSettings(
            accessToken: 'old-access',
            refreshToken: 'old-refresh',
            expiresAt: time() - 3600,
            username: 'testuser',
        );

        $plugin = new TraktPlugin($settings, new NullLogger(), $api, new RecordingSettingsRepository());
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        $plugin->onEnable($this->stubContainer());

        return $plugin;
    }
}

/**
 * S-trakt-05b: fake whose refreshAccessToken() HOLDS the single-flight gate
 * for a configurable coroutine sleep (default 150ms) — long enough that a
 * sibling awaiter on a tiny budget MUST hit its pop timeout while the owner
 * is still mid-exchange. Cooperative yields only, mirroring YieldingRefreshApi.
 */
final class GateHoldingRefreshApi extends \Phlix\Plugins\Scrobbler\Trakt\TraktApi
{
    public int $refreshCalls = 0;

    public float $holdSeconds = 0.15;

    /** @var array<string, mixed> */
    public array $refreshResult = [
        'access_token' => 'late-rotate-access',
        'refresh_token' => 'late-rotate-refresh',
        'expires_in' => 7200,
    ];

    public function __construct()
    {
        parent::__construct(new NullHttpClient(), 'client-id', 'client-secret', new NullLogger());
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        $this->refreshCalls++;

        if (\class_exists(\Swoole\Coroutine::class) && \Swoole\Coroutine::getCid() > 0) {
            \Swoole\Coroutine::sleep($this->holdSeconds);
        }

        return $this->refreshResult;
    }
}

/**
 * phlix-trakt-011 (S-trakt-011) probe: records every stop-path HTTP leg in
 * execution order. S-trakt-051 makes the discriminator the tick boundary
 * rather than the call stack: because the stub now queues, the handler body
 * running a leg is observable directly — `callOrder` is non-empty BEFORE any
 * `Timer::tick()`. The old backtrace-into-`Timer::add()` probe existed only
 * because the inline-firing stub completed the legs during dispatch, so call
 * counts could not tell the deferred world from the shipped defect.
 */
final class StopLegOrderProbeApi extends \Phlix\Plugins\Scrobbler\Trakt\TraktApi
{
    /** @var list<string> legs in execution order */
    public array $callOrder = [];

    public function __construct()
    {
        parent::__construct(new NullHttpClient(), 'client-id', 'client-secret', new NullLogger());
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        $this->callOrder[] = 'refresh';

        return [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 3600,
        ];
    }

    public function scrobbleStop(\Phlix\Media\Library\MediaItem $item, float $progress, string $accessToken): array
    {
        $this->callOrder[] = 'scrobble';

        return ['action' => 'stop', 'watched_at' => '2026-06-28T00:00:00Z'];
    }

    public function addToHistory(
        \Phlix\Media\Library\MediaItem $item,
        \DateTimeImmutable $watchedAt,
        string $accessToken
    ): array {
        $this->callOrder[] = 'push';

        return ['added' => ['movies' => 1]];
    }
}
