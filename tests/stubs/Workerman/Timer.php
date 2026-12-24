<?php

declare(strict_types=1);

namespace Workerman;

/**
 * Minimal stub for the host-supplied Workerman Timer.
 *
 * The real class lives in the phlix-server runtime (`workerman/workerman`) and
 * is not part of this plugin's dependency closure, so before this stub existed
 * every unit test silently took the plugin's synchronous fallback branch and the
 * timer-registration arguments were never exercised at all — which is how
 * `Timer::add(0, $cb)` (review trakt__srphp C3: a PERSISTENT 0ms loop, i.e. an
 * immortal scrobble spammer) stayed green while production burned the worker.
 *
 * The stub models exactly the semantics the fix must be pinned against:
 *
 *  - the real signature INCLUDING `bool $persistent = true`, so an arm that
 *    forgets the 4th argument is recorded as persistent — the defect shape;
 *  - QUEUE UNTIL TICKED (S-trakt-051, finding trakt-062): `add()` records the
 *    arm and its callback and returns the id — it NEVER invokes the callback.
 *    A test drives the loop with `Timer::tick()`, the explicit stand-in for the
 *    event loop reaching that timer;
 *  - a recurring arm (`repeat()`) is recorded but never fired, not even by a
 *    tick, so the periodic sync timer can be inspected from onEnable() without
 *    driving a network call; its tick behaviour is pinned by calling
 *    `runScheduledSync()` through reflection (TraktPluginOnEnableCoverageTest).
 *
 * Why the queue matters: while `add()` fired one-shots inline the callback ran
 * on the *handler's own stack*, so "no HTTP executes in the dispatch body" and
 * "leg A runs before leg B" were unfalsifiable — they held whether or not the
 * plugin deferred anything at all. Driving ticks explicitly is what turns those
 * ordering laws into real assertions, and reintroducing sync-fire reddens them
 * loudly (see the stub-contract pin in TraktScrobbleTimerOneShotTest).
 *
 * @internal test double
 */
class Timer
{
    /**
     * Every arm made since the last reset().
     *
     * @var list<array{interval: float, persistent: bool}>
     */
    public static array $arms = [];

    /**
     * Every cancel (del) made since the last reset().
     *
     * @var list<int>
     */
    public static array $cancels = [];

    /**
     * Arms waiting for a tick, keyed by the timer id add() returned.
     *
     * @var array<int, array{func: callable, args: array<mixed>|null, persistent: bool}>
     */
    private static array $queue = [];

    /**
     * Add a timer — mirrors `Workerman\Timer::add()` (upstream src/Timer.php).
     *
     * Queues the callback; nothing runs until {@see self::tick()}.
     *
     * @param float $timeInterval Seconds between/after firing; 0 means "next tick"
     * @param callable $func Callback to invoke
     * @param array<mixed>|null $args Arguments forwarded to the callback
     * @param bool $persistent True repeats, false fires once
     *
     * @return int Timer id
     */
    public static function add(float $timeInterval, callable $func, ?array $args = [], bool $persistent = true): int
    {
        self::$arms[] = ['interval' => $timeInterval, 'persistent' => $persistent];
        $timerId = count(self::$arms);
        self::$queue[$timerId] = ['func' => $func, 'args' => $args, 'persistent' => $persistent];

        return $timerId;
    }

    /**
     * Drive one pass of the event loop: fire every pending one-shot arm.
     *
     * One-shots run in registration order and are consumed by the tick, so a
     * callback that arms a fresh one-shot during a tick is deferred to the NEXT
     * tick — the way the real loop schedules work at `now + interval` instead of
     * running it inside the callback that is already on the stack. Recurring arms
     * stay queued (see the class docblock), and a cancelled id is gone from the
     * queue, so work the plugin relinquished can never run after it.
     *
     * @return int How many callbacks ran in this tick
     */
    public static function tick(): int
    {
        $fired = 0;

        // Iterating the by-value snapshot keeps arms made during this tick for
        // the next one.
        foreach (self::$queue as $timerId => $arm) {
            if ($arm['persistent']) {
                continue;
            }

            unset(self::$queue[$timerId]);
            ($arm['func'])(...($arm['args'] ?? []));
            $fired++;
        }

        return $fired;
    }

    /**
     * Cancel a timer — mirrors `Workerman\Timer::del()` (upstream src/Timer.php,
     * which answers bool: false for an unknown id, true once cancelled).
     *
     * Recorded so tests can pin that the plugin relinquishes what it armed
     * (the periodic pull timer must die with onDisable(), review
     * trakt__srphp m14), and dropped from the queue so a cancelled arm never
     * runs on a later tick.
     *
     * @param int $timerId Id previously returned by add()
     *
     * @return bool the stub has no unknown-id world to fail, so every cancel
     *              answers true; the return TYPE mirrors upstream (S-trakt-028
     *              signature guard — the stub used to declare void here)
     */
    public static function del(int $timerId): bool
    {
        self::$cancels[] = $timerId;
        unset(self::$queue[$timerId]);

        return true;
    }

    /**
     * Discard recorded arms, cancels and queued callbacks (call from test setUp).
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$arms = [];
        self::$cancels = [];
        self::$queue = [];
    }
}
