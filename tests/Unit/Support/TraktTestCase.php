<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt\Support;

use Phlix\Plugins\Scrobbler\Trakt\TraktHistorySync;
use PHPUnit\Framework\TestCase;

/**
 * Base TestCase for every suite that can advance the process-lifetime
 * history watermark (trakt-095, S-trakt-062).
 *
 * `TraktHistorySync::$historyWatermarks` is a static store — resident
 * workers share it by design, and so do PHPUnit tests in one process.
 * The reset used to live in exactly one test file, so every other suite
 * that pulled history relied on username-namespacing luck: under
 * `--order=random` a shuffled run inherits a stale frontier and
 * second-tick assertions read another suite's state. The reset now runs
 * around every test of every suite that touches the store, in setUp AND
 * tearDown, so no ordering can leak a watermark across tests.
 */
abstract class TraktTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->resetHistoryWatermarks();
    }

    protected function tearDown(): void
    {
        $this->resetHistoryWatermarks();

        parent::tearDown();
    }

    /**
     * Clear the static watermark store on the class under test.
     *
     * Reflection-based, the same idiom the per-file resets it replaces
     * used: the store is private static state and src/ must not grow a
     * test-only mutator for it.
     */
    protected function resetHistoryWatermarks(): void
    {
        $property = new \ReflectionProperty(TraktHistorySync::class, 'historyWatermarks');
        $property->setAccessible(true);
        $property->setValue(null, []);
    }
}
