<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Plugins\Scrobbler\Trakt\TraktPlugin;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Workerman\Timer;

/**
 * Consequence tests for `sync_interval_minutes`.
 *
 * ## The defects
 *
 * 1. The value was parsed into {@see TraktSettings::$syncIntervalMinutes} and
 *    then IGNORED: the timer armed the hardcoded 1800-second constant. The
 *    resolver is real now; the source-pin test below keeps it wired.
 * 2. (phlix-trakt-033) The resolver only floored. Zero/negative admin input
 *    fell back to the default SILENTLY — a persisted typo was invisible
 *    forever — and any huge positive value armed a timer of that length
 *    unconditionally, up to PHP_INT_MAX where the `* 60` seconds conversion
 *    overflows to float and TypeError-crashes the int-typed resolver under
 *    strict_types. Now: loud floor (default + logged notice), loud ceiling
 *    (clamp at 7 days + logged notice, product stays int), and a settings
 *    re-save to a resident plugin re-arms the timer in place instead of
 *    waiting for a restart.
 *
 * These assert resolved consequences and public lifecycle behavior, not that
 * the setting parses. Self-contained (own doubles): sibling test files'
 * doubles live inside their own files and cannot autoload, so a targeted
 * single-file run of this test must not reach for them.
 */
final class TraktSyncIntervalTest extends TestCase
{
    protected function setUp(): void
    {
        Timer::reset();
    }

    /**
     * Resolve the cadence for a given configured minutes, with a fresh
     * capture logger wired through the REAL constructor (the resolver logs
     * its out-of-range arms — a reflection-built instance without the logger
     * property initialized would crash there).
     */
    private function resolve(int $minutes, IntervalLogCapture $logger): int
    {
        $settings = new TraktSettings(
            accessToken: 'a',
            refreshToken: 'r',
            username: 'u',
            syncIntervalMinutes: $minutes,
        );

        $plugin = new TraktPlugin($settings, $logger, null);

        $method = new \ReflectionMethod(TraktPlugin::class, 'syncIntervalSeconds');

        return $method->invoke($plugin);
    }

    /**
     * A configure()-shaped settings array for a fully linked plugin.
     *
     * @return array<string, mixed>
     */
    private function settingsArray(int $minutes, bool $enabled = true, bool $syncEnabled = true): array
    {
        return [
            'enabled' => $enabled,
            'access_token' => 'a',
            'refresh_token' => 'r',
            'username' => 'u',
            'sync_enabled' => $syncEnabled,
            'sync_interval_minutes' => $minutes,
        ];
    }

    /**
     * Boot the full lifecycle: configure (PG-126 order), then onEnable with a
     * sparse container — no settings store resolves, so the shared-stamp due
     * gate stays inert and every gate-open arm is deterministic.
     */
    private function boot(IntervalLogCapture $logger, int $minutes): TraktPlugin
    {
        $plugin = new TraktPlugin(null, $logger, null);
        $plugin->configure($this->settingsArray($minutes));
        $plugin->onEnable(new IntervalProbeContainer($logger));

        return $plugin;
    }

    private function liveTimerId(TraktPlugin $plugin): ?int
    {
        $property = new \ReflectionProperty(TraktPlugin::class, 'periodicSyncTimerId');

        return $property->getValue($plugin);
    }

    /**
     * The arm record a boot at the given cadence must produce: the resolved
     * cadence plus this process' deterministic pid jitter (S-trakt-017),
     * computed through the same public helper the arm folds in — so the
     * assertion pins the STAGGERED shape (cadence + jitter) while the jitter
     * bounds themselves are pinned by their own tests below.
     *
     * @return array{interval: float, persistent: bool}
     */
    private function expectedArm(int $cadence): array
    {
        return [
            'interval' => (float) ($cadence + TraktPlugin::scheduledPullStartJitter($cadence)),
            'persistent' => true,
        ];
    }

    /**
     * CONSEQUENCE: the configured interval must determine the timer period,
     * in range, with no logging noise.
     *
     * Mutation-verified: restoring the hardcoded constant in
     * schedulePeriodicSync() leaves the resolver green, so the companion
     * source pin below closes that hole.
     */
    public function test_configured_interval_is_honoured(): void
    {
        $logger = new IntervalLogCapture();

        $this->assertSame(60, $this->resolve(1, $logger));
        $this->assertSame(15 * 60, $this->resolve(15, $logger));
        $this->assertSame(120 * 60, $this->resolve(120, $logger));
        $this->assertSame(10080 * 60, $this->resolve(10080, $logger));

        $this->assertSame([], $logger->warnings, 'In-range intervals must not log.');
    }

    /**
     * A zero or negative interval must not arm a runaway timer in a resident
     * worker — it falls back to the shipped default — and the substitution
     * must be LOUD (phlix-trakt-033: it used to be silent).
     */
    public function test_non_positive_interval_falls_back_to_the_default_loudly(): void
    {
        $logger = new IntervalLogCapture();

        $this->assertSame(1800, $this->resolve(0, $logger));
        $this->assertSame(1800, $this->resolve(-5, $logger));

        $this->assertCount(2, $logger->warnings);
        foreach ($logger->warnings as $i => $message) {
            $this->assertStringStartsWith('Trakt plugin:', $message);
            $this->assertStringContainsString('sync_interval_minutes', $message);
            $this->assertStringContainsString('below 1', $message);
            $this->assertStringContainsString($i === 0 ? '=0' : '=-5', $message);
        }
    }

    /**
     * The ceiling half of phlix-trakt-033: values above 7 days clamp to it,
     * loudly, and the clamped product is a plain int — the PHP_INT_MAX arm is
     * the overflow case that would float-overflow `* 60` into a TypeError.
     */
    public function test_oversized_interval_clamps_to_the_ceiling_loudly(): void
    {
        $logger = new IntervalLogCapture();

        // assertSame (not assertEquals) pins the INT type: a float 604800.0
        // from an overflow path would fail it.
        $this->assertSame(604800, $this->resolve(10081, $logger));
        $this->assertSame(604800, $this->resolve(1000000000, $logger));
        $this->assertSame(604800, $this->resolve(PHP_INT_MAX, $logger));

        $this->assertCount(3, $logger->warnings);
        foreach ($logger->warnings as $i => $message) {
            $this->assertStringStartsWith('Trakt plugin:', $message);
            $this->assertStringContainsString('ceiling', $message);
            $this->assertStringContainsString('clamped', $message);
            $this->assertStringContainsString(
                [10081, 1000000000, PHP_INT_MAX][$i] . '',
                $message,
                'The offending value must be named in the log line.'
            );
        }
    }

    /**
     * CONSEQUENCE: the timer call site must use the resolved value, not the
     * constant. Without this, the resolver could be correct and unused — which
     * is exactly the shape of the original defect.
     */
    public function test_timer_uses_the_resolved_interval_not_the_constant(): void
    {
        $src = file_get_contents(__DIR__ . '/../../src/TraktPlugin.php');
        $this->assertIsString($src);

        // S-trakt-017: the cadence is resolved once into $intervalSeconds and
        // the arm feeds that value plus the per-process pid jitter. The
        // resolver must still be the source of the period — the defect this
        // test guards against is the arm using the raw constant instead.
        $this->assertStringContainsString(
            '$intervalSeconds = $this->syncIntervalSeconds();',
            $src,
            'schedulePeriodicSync() must resolve the cadence through syncIntervalSeconds().'
        );
        $this->assertStringContainsString(
            '$intervalSeconds + self::scheduledPullStartJitter($intervalSeconds)',
            $src,
            'the periodic arm must feed the resolved cadence plus the pid jitter (finding trakt-017).'
        );
        $this->assertStringNotContainsString(
            'Timer::add(self::SYNC_INTERVAL_SEC',
            $src,
            'The hardcoded constant must not be used as the timer period — that is '
            . 'the defect this fixes. It remains valid only as the fallback inside '
            . 'syncIntervalSeconds().'
        );
    }

    /**
     * Boot order (PG-126): the loader delivers configure() BEFORE onEnable(),
     * when there is no cached container — that first pass must stage settings
     * only and arm nothing.
     */
    public function test_configure_before_on_enable_arms_nothing(): void
    {
        $logger = new IntervalLogCapture();
        $plugin = new TraktPlugin(null, $logger, null);

        $plugin->configure($this->settingsArray(45));

        $this->assertSame([], Timer::$arms);
        $this->assertSame([], Timer::$cancels);
        $this->assertNull($this->liveTimerId($plugin));
    }

    /**
     * A gate-open boot arms exactly one persistent timer at the configured
     * cadence, and an out-of-range setting flows through to that arm as the
     * loud fallback (not a crash, not the raw value).
     */
    public function test_boot_arms_the_resolved_cadence(): void
    {
        $logger = new IntervalLogCapture();
        $plugin = $this->boot($logger, 30);

        $this->assertSame([$this->expectedArm(1800)], Timer::$arms);
        $this->assertSame(1, $this->liveTimerId($plugin));

        Timer::reset();
        $bad = new IntervalLogCapture();
        $this->boot($bad, 0);

        $this->assertSame([$this->expectedArm(1800)], Timer::$arms);
        $this->assertNotEmpty($bad->warnings, 'The boot fallback must be logged, not silent.');
        $this->assertNotEmpty(
            array_filter(
                $bad->warnings,
                static fn (string $w): bool => str_contains($w, 'sync_interval_minutes=0')
                    && str_contains($w, 'below 1')
            ),
            'The fallback notice must name the offending setting value.'
        );
    }

    /**
     * LIVE RE-ARM (phlix-trakt-033): a settings re-save that moves the
     * cadence cancels the old timer and arms the new one in place.
     */
    public function test_live_interval_change_cancels_and_rearms(): void
    {
        $logger = new IntervalLogCapture();
        $plugin = $this->boot($logger, 30);

        $plugin->configure($this->settingsArray(45));

        $this->assertSame([1], Timer::$cancels, 'The old timer id must be cancelled.');
        $this->assertCount(2, Timer::$arms);
        $this->assertSame(
            $this->expectedArm(2700),
            Timer::$arms[1],
            'The re-arm must use the NEW interval.'
        );
        $this->assertSame(2, $this->liveTimerId($plugin));
    }

    /**
     * An unrelated save (same cadence, same gates — e.g. flipping scrobbling)
     * must not churn a live timer: no cancel, no second arm.
     */
    public function test_unchanged_reconfigure_does_not_churn_the_timer(): void
    {
        $logger = new IntervalLogCapture();
        $plugin = $this->boot($logger, 30);

        $settings = $this->settingsArray(30);
        $settings['scrobble_enabled'] = false;
        $plugin->configure($settings);

        $this->assertSame([], Timer::$cancels);
        $this->assertCount(1, Timer::$arms);
        $this->assertSame(1, $this->liveTimerId($plugin));
    }

    /**
     * Gate-off honesty: a save that disables the master switch (with or
     * without a cadence change) tears the live timer down and arms nothing —
     * a disabled plugin must not keep a pull scheduled. Re-opening the gate
     * live brings the cadence back without a restart.
     */
    public function test_gate_changes_tear_down_and_restore_without_restart(): void
    {
        $logger = new IntervalLogCapture();
        $plugin = $this->boot($logger, 30);

        // Master off + changed cadence → cancel, no new arm.
        $plugin->configure($this->settingsArray(45, enabled: false));
        $this->assertSame([1], Timer::$cancels);
        $this->assertCount(1, Timer::$arms);
        $this->assertNull($this->liveTimerId($plugin));

        // sync off is equally a teardown...
        $plugin->configure($this->settingsArray(45, enabled: true, syncEnabled: false));
        $this->assertCount(1, Timer::$arms, 'Gate stays closed: still nothing new armed.');

        // ...and flipping the gate open re-arms the current cadence live.
        $plugin->configure($this->settingsArray(45));
        $this->assertCount(2, Timer::$arms);
        $this->assertSame($this->expectedArm(2700), Timer::$arms[1]);
        $this->assertSame(2, $this->liveTimerId($plugin));
    }

    /**
     * After onDisable() drops the cached container, configure() must not
     * re-arm against a stale lifecycle — only a fresh onEnable() legitimises
     * arming again.
     */
    public function test_reconfigure_after_disable_does_not_rearm(): void
    {
        $logger = new IntervalLogCapture();
        $plugin = $this->boot($logger, 30);

        $plugin->onDisable();
        $this->assertSame([1], Timer::$cancels);

        $plugin->configure($this->settingsArray(60));

        $this->assertCount(1, Timer::$arms, 'Disabled lifecycle: no re-arm from settings.');
        $this->assertSame([1], Timer::$cancels);
    }

    /**
     * S-trakt-017: the jitter is bounded by BOTH the absolute cap and a
     * quarter of the cadence, so a short interval is never stretched out of
     * proportion while a long one still staggers.
     */
    public function test_jitter_is_capped_absolutely_and_proportionally(): void
    {
        // Quarter-cadence binds below 1200s (4 * 300): a 60s interval can
        // never be jittered by more than 15s.
        for ($pid = 1; $pid <= 500; $pid++) {
            $this->assertLessThanOrEqual(15, TraktPlugin::scheduledPullStartJitter(60, $pid));
            $this->assertGreaterThanOrEqual(0, TraktPlugin::scheduledPullStartJitter(60, $pid));

            // Absolute cap binds above 1200s: the default 1800s cadence and
            // the 7-day ceiling never take an offset larger than the cap.
            $this->assertLessThanOrEqual(300, TraktPlugin::scheduledPullStartJitter(1800, $pid));
            $this->assertLessThanOrEqual(300, TraktPlugin::scheduledPullStartJitter(604800, $pid));
        }
    }

    /**
     * S-trakt-017: the whole point is that distinct worker pids do NOT all
     * arm the same delay. Across a realistic pid spread the offsets must
     * actually vary (a hash that collapsed to one value would keep the
     * stampede).
     */
    public function test_jitter_varies_across_pids(): void
    {
        $offsets = [];
        for ($pid = 1; $pid <= 200; $pid++) {
            $offsets[TraktPlugin::scheduledPullStartJitter(1800, $pid)] = true;
        }

        $this->assertGreaterThan(
            1,
            count($offsets),
            'Distinct pids must produce more than one offset — a constant jitter is no stagger.'
        );
    }

    /**
     * S-trakt-017: the offset is a pure function of (cadence, pid) — a
     * process re-arming the same cadence gets the same delay, and the
     * current-process default resolves deterministically within a call.
     */
    public function test_jitter_is_deterministic_per_pid(): void
    {
        $this->assertSame(
            TraktPlugin::scheduledPullStartJitter(1800, 4321),
            TraktPlugin::scheduledPullStartJitter(1800, 4321),
            'The same (cadence, pid) must yield the same offset.'
        );

        $resolved = TraktPlugin::scheduledPullStartJitter(1800);
        $this->assertSame(
            $resolved,
            TraktPlugin::scheduledPullStartJitter(1800),
            'The no-pid default must be stable within a process.'
        );
        $this->assertIsInt($resolved);
    }

    /**
     * S-trakt-017: jitter is an optimisation, never a way to arm differently
     * than before. A non-positive cadence and an unresolvable pid (false, or
     * a non-positive value) both collapse to a zero offset.
     */
    public function test_jitter_degrades_to_zero_on_degenerate_input(): void
    {
        $this->assertSame(0, TraktPlugin::scheduledPullStartJitter(0, 1234));
        $this->assertSame(0, TraktPlugin::scheduledPullStartJitter(-100, 1234));
        $this->assertSame(0, TraktPlugin::scheduledPullStartJitter(1800, false));
        $this->assertSame(0, TraktPlugin::scheduledPullStartJitter(1800, 0));
        $this->assertSame(0, TraktPlugin::scheduledPullStartJitter(1800, -5));
    }
}

/**
 * Capture logger for the resolver's loud floor/ceiling arms.
 *
 * Signature mirrors NullLogger's loose parameter typing so it stays
 * compatible across psr/log majors (same shape as the suite's other doubles).
 *
 * @internal test double
 */
final class IntervalLogCapture extends NullLogger
{
    /** @var list<string> */
    public array $warnings = [];

    public function warning($message, array $context = []): void
    {
        $this->warnings[] = (string) $message;
    }
}

/**
 * Sparse PSR-11 container: resolves ONLY the logger, so wireServices()
 * degrades every data service to null and resolveSyncStateStore() yields no
 * store — the periodic arm then runs ungated and deterministic for the
 * lifecycle tests above.
 *
 * The logger leg is load-bearing: the capture double extends NullLogger, so
 * wireServices()' `instanceof NullLogger` refresh-guard re-resolves it from
 * the container; without this binding the boot-path warnings would land on a
 * throwaway NullLogger and the loud-floor assertions would go blind.
 *
 * @internal test seam
 */
final class IntervalProbeContainer implements ContainerInterface
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function get(string $id): mixed
    {
        if ($id === LoggerInterface::class) {
            return $this->logger;
        }

        throw new \RuntimeException('IntervalProbeContainer resolves nothing: ' . $id);
    }

    public function has(string $id): bool
    {
        return false;
    }
}
