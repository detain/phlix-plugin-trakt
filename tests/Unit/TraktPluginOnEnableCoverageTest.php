<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Plugins\Scrobbler\Trakt\TraktApi;
use Phlix\Plugins\Scrobbler\Trakt\TraktApiException;
use Phlix\Plugins\Scrobbler\Trakt\TraktAuthenticationException;
use Phlix\Plugins\Scrobbler\Trakt\TraktHistorySync;
use Phlix\Plugins\Scrobbler\Trakt\TraktPlugin;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettingsRepository;
use Phlix\Plugins\Scrobbler\Trakt\TokenCipher;
use Phlix\Tests\Unit\Plugins\Scrobbler\Trakt\Support\TraktTestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Tests for TraktPlugin private method branches via onEnable.
 *
 * These tests exercise the private resolveSettingsRepository and resolveTokenCipher
 * methods indirectly through onEnable to improve code coverage.
 */
final class TraktPluginOnEnableCoverageTest extends TraktTestCase
{
    /**
     * TRK-1 regression pin: the lazy self-wire inside syncHistoryFromTrakt()
     * on a transient instance must NOT arm a persistent timer (arming is
     * host-lifecycle-only, via onEnable()).
     */
    public function testLazySelfWireInSyncHistoryRecordsZeroArms(): void
    {
        \Workerman\Timer::reset();
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            username: 'testuser',
            syncEnabled: true,
        );
        $plugin = new TraktPlugin($settings, new NullLogger());
        $enabled = new \ReflectionProperty(TraktPlugin::class, 'enabled');
        $enabled->setAccessible(true);
        $enabled->setValue($plugin, true);
        $container = new StubContainerWithAdd([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepositoryForCoverageTest(),
            \Phlix\Auth\WatchHistory::class => null,
            \Workerman\MySQL\Connection::class => new FakeDbConnection(),
        ]);

        $plugin->syncHistoryFromTrakt($container);

        $this->assertSame([], \Workerman\Timer::$arms, 'lazy wire must not arm timers');
    }

    /**
     * Companion: the host-lifecycle onEnable() still arms the periodic timer.
     */
    public function testOnEnableStillArmsPeriodicTimer(): void
    {
        \Workerman\Timer::reset();
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            username: 'testuser',
            syncEnabled: true,
        );
        $plugin = new TraktPlugin($settings, new NullLogger());
        $enabled = new \ReflectionProperty(TraktPlugin::class, 'enabled');
        $enabled->setAccessible(true);
        $enabled->setValue($plugin, true);
        $container = new StubContainerWithAdd([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepositoryForCoverageTest(),
            \Phlix\Auth\WatchHistory::class => null,
            \Workerman\MySQL\Connection::class => new FakeDbConnection(),
        ]);

        $plugin->onEnable($container);

        $this->assertCount(1, \Workerman\Timer::$arms);
        $this->assertTrue(\Workerman\Timer::$arms[0]['persistent']);
    }

    public function testOnEnableWithDbConnectionThrows(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            username: 'testuser',
            syncEnabled: true,
        );

        $plugin = new TraktPlugin($settings, new NullLogger());

        // Create a container where Connection get() throws
        $container = new ThrowingServiceContainer(\Workerman\MySQL\Connection::class);
        $container->addService(\Phlix\Media\Library\ItemRepository::class, new FakeItemRepositoryForCoverageTest());
        $container->addService(\Phlix\Auth\WatchHistory::class, null);

        // Should not throw - exception is caught internally
        $plugin->onEnable($container);

        // db should be null due to the exception being caught
        $reflection = new \ReflectionClass($plugin);
        $prop = $reflection->getProperty('db');
        $prop->setAccessible(true);
        $this->assertNull($prop->getValue($plugin));
    }

    public function testOnEnableWithTokenCipherInContainerNotInstance(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            username: 'testuser',
            syncEnabled: true,
        );

        $plugin = new TraktPlugin($settings, new NullLogger());

        // Container has TokenCipher but it's the wrong type (stdClass)
        $container = new StubContainerWithAdd([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepositoryForCoverageTest(),
            \Phlix\Auth\WatchHistory::class => null,
            \Workerman\MySQL\Connection::class => new FakeDbConnection(),
            TokenCipher::class => new \stdClass(), // Not a TokenCipher!
        ]);

        // Should not throw
        $plugin->onEnable($container);

        // tokenCipher should still be resolved via fallback (fromConfig)
        $reflection = new \ReflectionClass($plugin);
        $prop = $reflection->getProperty('tokenCipher');
        $prop->setAccessible(true);
        $cipher = $prop->getValue($plugin);
        // The fallback is SodiumTokenCipher::fromConfig(null) which returns null
        // because no encryption key is configured
        $this->assertNull($cipher);
    }

    public function testOnEnableWithTokenCipherThrows(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            username: 'testuser',
            syncEnabled: true,
        );

        $plugin = new TraktPlugin($settings, new NullLogger());

        // Create container that throws when getting TokenCipher
        $container = new ThrowingServiceContainer(TokenCipher::class);
        $container->addService(\Phlix\Media\Library\ItemRepository::class, new FakeItemRepositoryForCoverageTest());
        $container->addService(\Phlix\Auth\WatchHistory::class, null);
        $container->addService(\Workerman\MySQL\Connection::class, new FakeDbConnection());

        // Should not throw - exception is caught internally
        $plugin->onEnable($container);

        // tokenCipher should fallback to SodiumTokenCipher::fromConfig(null) which is null
        $reflection = new \ReflectionClass($plugin);
        $prop = $reflection->getProperty('tokenCipher');
        $prop->setAccessible(true);
        $this->assertNull($prop->getValue($plugin));
    }

    public function testOnEnableWithSettingsRepositoryNotInstance(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            username: 'testuser',
            syncEnabled: true,
        );

        $plugin = new TraktPlugin($settings, new NullLogger());

        // Container has TraktSettingsRepository but it's the wrong type
        $container = new StubContainerWithAdd([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepositoryForCoverageTest(),
            \Phlix\Auth\WatchHistory::class => null,
            \Workerman\MySQL\Connection::class => new FakeDbConnection(),
            TraktSettingsRepository::class => new \stdClass(), // Wrong type!
        ]);

        // Should not throw
        $plugin->onEnable($container);

        // settingsRepository should be null because stdClass is not TraktSettingsRepository
        $reflection = new \ReflectionClass($plugin);
        $prop = $reflection->getProperty('settingsRepository');
        $prop->setAccessible(true);
        $this->assertNull($prop->getValue($plugin));
    }

    /**
     * PG-139 (review trakt__srphp m19): a boot with LINKED tokens but no
     * settings writer is the exact precondition for credential-stranding,
     * and until now it announced nothing at all (the persist-time warning
     * only fires once a rotation has already happened). onEnable must name
     * it at ERROR level, before any rotation can run.
     */
    public function testOnEnableWithLinkedTokensAndNoWriterAnnouncesTheCustodyGap(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            username: 'testuser',
            syncEnabled: true,
        );

        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('settings writer'));

        $plugin = new TraktPlugin($settings, $logger);

        // Deliberately NO TraktSettingsRepository binding in the container.
        $container = new StubContainerWithAdd([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepositoryForCoverageTest(),
            \Phlix\Auth\WatchHistory::class => null,
            \Workerman\MySQL\Connection::class => new FakeDbConnection(),
        ]);

        $plugin->onEnable($container);

        $reflection = new \ReflectionClass($plugin);
        $prop = $reflection->getProperty('settingsRepository');
        $prop->setAccessible(true);
        $this->assertNull($prop->getValue($plugin), 'precondition: the writer really is absent');
    }

    /**
     * phlix-trakt-003 / S-trakt-003: the unbound-seam boot ERROR is no longer
     * gated on an existing link. The shipped host binds NEITHER settings seam
     * (grep its src/config/start.php/bin: zero bindings), so "writer unbound"
     * is the default posture rather than a rare misconfiguration — and an
     * UNLINKED install is already on the same clock: with no writer,
     * plugin-side credential changes never reach storage, rotation is refused
     * (PG-139) and a link made here dies when its credential ages out (Trakt
     * refresh tokens expire roughly 90 days after last use). Red at parent:
     * the boot ERROR fired only once hasTokens() was true, so a stock
     * unlinked boot was silent about it.
     */
    public function testOnEnableAnnouncesTheUnboundWriterAtBootEvenUnlinked(): void
    {
        $errors = [];
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('error')
            ->willReturnCallback(function ($message) use (&$errors): void {
                $errors[] = (string) $message;
            });

        // Deliberately UNLINKED — no tokens at all.
        $plugin = new TraktPlugin(new TraktSettings(), $logger);

        // No TraktSettingsRepository binding in the container: the shipped
        // host's real shape.
        $container = new StubContainerWithAdd([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepositoryForCoverageTest(),
            \Phlix\Auth\WatchHistory::class => null,
            \Workerman\MySQL\Connection::class => new FakeDbConnection(),
        ]);

        $plugin->onEnable($container);

        $this->assertCount(1, $errors, 'one ERROR-level boot line names the unbound seam');
        $this->assertStringContainsString('settings writer', $errors[0]);
        $this->assertStringContainsString(
            TraktSettingsRepository::class,
            $errors[0],
            'the ERROR must name the class an operator has to bind'
        );
        $this->assertStringContainsString(
            '90',
            $errors[0],
            'the ERROR states the rotation-death horizon the missing binding implies'
        );
    }

    /**
     * S-trakt-003: the READ half of the seam gets a boot voice too. A
     * writer-only binding leaves every stale-aware custody protection
     * structurally inactive, and until now that posture was named only at the
     * first persist through such a writer — an install whose plugin never
     * triggers a write (host-side saves only) never saw the note at all. It
     * shares the persist path's one-shot flag, so boot plus a later persist
     * is still exactly one line per instance.
     */
    public function testOnEnableWithWriterOnlyBindingNotesTheMissingReaderOnce(): void
    {
        $warnings = [];
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        // atLeastOnce: boot always warns at least about the missing operator
        // config, and the expectation keeps the mock from tripping PHPUnit's
        // "no expectations configured" notice (use a stub if it never warned).
        $logger->expects($this->atLeastOnce())->method('warning')
            ->willReturnCallback(function ($message) use (&$warnings): void {
                $warnings[] = (string) $message;
            });

        $repo = new BootPinWriterOnlyRepository();
        $plugin = new TraktPlugin(new TraktSettings(), $logger);

        $container = new StubContainerWithAdd([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepositoryForCoverageTest(),
            \Phlix\Auth\WatchHistory::class => null,
            \Workerman\MySQL\Connection::class => new FakeDbConnection(),
            TraktSettingsRepository::class => $repo,
        ]);

        $plugin->onEnable($container);

        $note = static fn (string $m): bool => str_contains($m, 'no settings reader bound');
        $this->assertSame(
            1,
            count(array_filter($warnings, $note)),
            'boot names the writer-only posture without waiting for a write'
        );

        // A persist through the same writer must not repeat the note.
        $persist = new \ReflectionMethod(TraktPlugin::class, 'persistSettings');
        $persist->setAccessible(true);
        $persist->invoke($plugin);

        $this->assertCount(1, $repo->saves, 'precondition: the persist really reached the writer');
        $this->assertSame(
            1,
            count(array_filter($warnings, $note)),
            'the degrade note stays one-shot per instance across boot and persist'
        );
    }

    /**
     * TRK-18: a sparse container (every lookup throws) degrades to warnings;
     * onEnable never throws.
     */
    public function testOnEnableWithFullySparseContainerNeverThrows(): void
    {
        $plugin = new TraktPlugin(new TraktSettings(), new NullLogger());
        $container = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new \RuntimeException('not bound: ' . $id);
            }

            public function has(string $id): bool
            {
                return false;
            }
        };

        $plugin->onEnable($container);

        $ref = new \ReflectionClass($plugin);
        foreach (['itemRepository', 'watchHistory', 'db'] as $name) {
            $prop = $ref->getProperty($name);
            $prop->setAccessible(true);
            $this->assertNull($prop->getValue($plugin), $name);
        }
    }

    // ------------------------------------------------------- shared-ledger coordination (phlix-trakt-002)

    /**
     * The plugin-owned due decision must match the host sweep's
     * TraktSyncBoot::isDue branch for branch: never-ran and clock-backwards
     * stamps are always due; elapsed shortens the wait to nothing.
     */
    public function testScheduledPullDueMirrorsTheHostDecision(): void
    {
        $now = 1_700_000_000;

        $this->assertTrue(TraktPlugin::scheduledPullDue(null, 1800, $now), 'never-ran is due');
        $this->assertTrue(TraktPlugin::scheduledPullDue($now + 60, 1800, $now), 'clock-backwards is due');
        $this->assertFalse(TraktPlugin::scheduledPullDue($now - 1799, 1800, $now), 'inside the interval is not due');
        $this->assertTrue(TraktPlugin::scheduledPullDue($now - 1800, 1800, $now), 'exactly at the interval is due');
        $this->assertTrue(TraktPlugin::scheduledPullDue($now - 99_999, 1800, $now), 'long-stale is due');
        $this->assertTrue(TraktPlugin::scheduledPullDue($now - 5, 0, $now), 'zero cadence with a past stamp is due');
    }

    /**
     * THE FIX (finding phlix-trakt-002): a resident process whose enable
     * lands while the shared ledger shows a pull completed inside the
     * interval must NOT arm — the host sweep (worker 0, same ledger) owns
     * the cadence. Red at parent: every boot process armed regardless.
     */
    public function testOnEnableDoesNotArmWhenSharedLedgerShowsFreshPull(): void
    {
        \Workerman\Timer::reset();

        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            username: 'testuser',
            syncEnabled: true,
        );

        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with($this->stringContains('not armed'));

        $plugin = new TraktPlugin($settings, $logger);
        $prop = new \ReflectionProperty(TraktPlugin::class, 'enabled');
        $prop->setAccessible(true);
        $prop->setValue($plugin, true);

        $container = new StubContainerWithAdd([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepositoryForCoverageTest(),
            \Phlix\Auth\WatchHistory::class => null,
            \Workerman\MySQL\Connection::class => new FakeDbConnection(),
            \Phlix\Admin\SettingsRepository::class => new FakeSyncStateStore(time()),
        ]);

        $plugin->onEnable($container);

        $this->assertSame([], \Workerman\Timer::$arms, 'a fresh shared stamp must suppress the arm');
    }

    /**
     * A stale ledger (older than one interval) still arms: the gate throttles
     * duplicate pulls, it never disables the plugin on a host that stopped
     * sweeping.
     */
    public function testOnEnableArmsWhenSharedLedgerIsStale(): void
    {
        \Workerman\Timer::reset();

        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            username: 'testuser',
            syncEnabled: true,
        );

        $plugin = new TraktPlugin($settings, new NullLogger());
        $prop = new \ReflectionProperty(TraktPlugin::class, 'enabled');
        $prop->setAccessible(true);
        $prop->setValue($plugin, true);

        $container = new StubContainerWithAdd([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepositoryForCoverageTest(),
            \Phlix\Auth\WatchHistory::class => null,
            \Workerman\MySQL\Connection::class => new FakeDbConnection(),
            \Phlix\Admin\SettingsRepository::class => new FakeSyncStateStore(time() - 200_000),
        ]);

        $plugin->onEnable($container);

        $this->assertCount(1, \Workerman\Timer::$arms);
        $this->assertTrue(\Workerman\Timer::$arms[0]['persistent']);
    }

    /**
     * Never-ran (no row) and garbage rows (non-int, zero, negative) all read
     * as never-ran and arm: a corrupt or absent ledger must not silence the
     * plugin's own cadence.
     */
    public function testOnEnableArmsWhenSharedLedgerIsAbsentOrGarbage(): void
    {
        foreach ([null, 'yesterday', 0, -5] as $stamp) {
            \Workerman\Timer::reset();

            $settings = new TraktSettings(
                accessToken: 'test-access',
                refreshToken: 'test-refresh',
                username: 'testuser',
                syncEnabled: true,
            );

            $plugin = new TraktPlugin($settings, new NullLogger());
            $prop = new \ReflectionProperty(TraktPlugin::class, 'enabled');
            $prop->setAccessible(true);
            $prop->setValue($plugin, true);

            $container = new StubContainerWithAdd([
                \Phlix\Media\Library\ItemRepository::class => new FakeItemRepositoryForCoverageTest(),
                \Phlix\Auth\WatchHistory::class => null,
                \Workerman\MySQL\Connection::class => new FakeDbConnection(),
                \Phlix\Admin\SettingsRepository::class => new FakeSyncStateStore($stamp),
            ]);

            $plugin->onEnable($container);

            $this->assertCount(1, \Workerman\Timer::$arms, 'ledger stamp ' . var_export($stamp, true) . ' must arm');
        }
    }

    /**
     * A store that cannot write the completion stamp (the bootstrap stub
     * has getOverride but no set) is refused by the resolver: arming stays
     * legacy-ungated rather than suppressing every arm with no one left to
     * refresh the ledger.
     */
    public function testOnEnableArmsWhenSharedStoreCannotWriteLedger(): void
    {
        \Workerman\Timer::reset();

        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            username: 'testuser',
            syncEnabled: true,
        );

        $plugin = new TraktPlugin($settings, new NullLogger());
        $prop = new \ReflectionProperty(TraktPlugin::class, 'enabled');
        $prop->setAccessible(true);
        $prop->setValue($plugin, true);

        $container = new StubContainerWithAdd([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepositoryForCoverageTest(),
            \Phlix\Auth\WatchHistory::class => null,
            \Workerman\MySQL\Connection::class => new FakeDbConnection(),
            \Phlix\Admin\SettingsRepository::class => new \Phlix\Admin\SettingsRepository(),
        ]);

        $plugin->onEnable($container);

        $this->assertCount(1, \Workerman\Timer::$arms, 'a read-only store must not suppress the arm');

        $storeProp = new \ReflectionProperty(TraktPlugin::class, 'syncStateStore');
        $storeProp->setAccessible(true);
        $this->assertNull($storeProp->getValue($plugin), 'the resolver refuses a store without a write leg');
    }

    /**
     * THE TICK GATE: when the shared ledger is fresh at tick time the pull
     * never runs (the host sweep owns this interval) and nothing stamps —
     * no process claims completion for work it did not do. Red at parent:
     * the shared-state property does not exist yet.
     */
    public function testScheduledTickSkipsPullWhenSharedLedgerIsFresh(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            username: 'testuser',
            syncEnabled: true,
        );

        $seam = new GatedRecordingSync(
            new TickProbeApi(),
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );
        $plugin = $this->buildGatedTickPlugin($settings, $seam);

        $store = new FakeSyncStateStore(time());
        $ref = new \ReflectionClass($plugin);
        $storeProp = $ref->getParentClass()->getProperty('syncStateStore');
        $storeProp->setAccessible(true);
        $storeProp->setValue($plugin, $store);

        $tick = $ref->getMethod('runScheduledSync');
        $tick->setAccessible(true);
        $tick->invoke($plugin);

        $this->assertSame(0, $seam->pullCalls, 'a fresh shared ledger must skip the pull');
        $this->assertSame([], $store->writes, 'a skipped tick must not stamp completion');
    }

    /**
     * A due tick pulls (default profile) and then stamps the shared ledger
     * with an int completion time under the host's key — this is what
     * silences the other processes' ticks and re-arms suppressions on later
     * enables.
     */
    public function testScheduledTickPullsAndStampsLedgerWhenDue(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            expiresAt: time() + 3600, // trakt-044: null expiry now refreshes proactively
            username: 'testuser',
            syncEnabled: true,
        );

        $seam = new GatedRecordingSync(
            new TickProbeApi(),
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );
        $plugin = $this->buildGatedTickPlugin($settings, $seam);

        $store = new FakeSyncStateStore(time() - 200_000);
        $ref = new \ReflectionClass($plugin);
        $storeProp = $ref->getParentClass()->getProperty('syncStateStore');
        $storeProp->setAccessible(true);
        $storeProp->setValue($plugin, $store);

        $tick = $ref->getMethod('runScheduledSync');
        $tick->setAccessible(true);
        $tick->invoke($plugin);

        $this->assertSame(1, $seam->pullCalls);
        $this->assertSame(TraktPlugin::DEFAULT_PROFILE_ID, $seam->lastProfileId);
        $this->assertCount(1, $store->writes);
        $this->assertSame(TraktPlugin::SYNC_STATE_KEY, $store->writes[0][0]);
        $this->assertIsInt($store->writes[0][1]);
        $this->assertSame('int', $store->writes[0][2]);
    }

    /**
     * Without a resolvable store (standalone hosts) the tick behaves exactly
     * as before this finding: the pull runs and nothing stamps. Green at
     * parent too — this pins the ungated legacy path stays intact.
     */
    public function testScheduledTickWithoutStoreStillPulls(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            expiresAt: time() + 3600, // trakt-044: null expiry now refreshes proactively
            username: 'testuser',
            syncEnabled: true,
        );

        $seam = new GatedRecordingSync(
            new TickProbeApi(),
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );
        $plugin = $this->buildGatedTickPlugin($settings, $seam);

        $ref = new \ReflectionClass($plugin);
        $tick = $ref->getMethod('runScheduledSync');
        $tick->setAccessible(true);
        $tick->invoke($plugin);

        $this->assertSame(1, $seam->pullCalls, 'no store means the legacy ungated tick still pulls');
    }

    /**
     * S-trakt-015 (finding trakt-015) arm 1 — credential dead: a due tick
     * whose token is expired and whose refresh fails skips the pull, and the
     * SKIP must never stamp the shared completion ledger. Stamping a pull
     * that never reached Trakt would claim the interval as done and silence
     * every sibling process' retry until the next full cadence.
     */
    public function testScheduledTickDoesNotStampWhenCredentialIsDead(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            expiresAt: time() - 10,
            username: 'testuser',
            syncEnabled: true,
        );

        $seam = new GatedRecordingSync(
            new TickProbeApi(),
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );
        $api = new TickDeadRefreshApi();
        // PG-139: performTokenRefresh refuses to POST without a settings
        // writer (the rotated pair could not be persisted). Bind the
        // file-local writer double so the arm under test is the DEAD
        // EXCHANGE, not the missing writer.
        $plugin = $this->buildGatedTickPlugin($settings, $seam, $api, new BootPinWriterOnlyRepository());

        $store = new FakeSyncStateStore(time() - 200_000);
        $ref = new \ReflectionClass($plugin);
        $storeProp = $ref->getParentClass()->getProperty('syncStateStore');
        $storeProp->setAccessible(true);
        $storeProp->setValue($plugin, $store);

        $tick = $ref->getMethod('runScheduledSync');
        $tick->setAccessible(true);
        $tick->invoke($plugin);

        $this->assertSame(1, $api->refreshCalls, 'the tick attempts the rotation once');
        $this->assertSame(0, $seam->pullCalls, 'a dead credential must skip the pull');
        $this->assertSame([], $store->writes, 'a skipped pull must not stamp the shared ledger');
    }

    /**
     * S-trakt-015 arm 2 — refresh-failed: a 401 raised INSIDE the pull whose
     * gated recovery fails skips the re-pull and must not stamp. The pull
     * attempted one real call (pullCalls 1) and still ended as a skip.
     */
    public function testScheduledTickDoesNotStampWhenRefreshAfter401Fails(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            expiresAt: time() + 3600, // trakt-044: the arm is REACTIVE 401, so pin a provably fresh expiry
            username: 'testuser',
            syncEnabled: true,
        );

        $seam = new GatedRecordingSync(
            new TickProbeApi(),
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );
        $seam->throwAuthOnCalls = 1;
        $api = new TickDeadRefreshApi();
        $plugin = $this->buildGatedTickPlugin($settings, $seam, $api);

        $store = new FakeSyncStateStore(time() - 200_000);
        $ref = new \ReflectionClass($plugin);
        $storeProp = $ref->getParentClass()->getProperty('syncStateStore');
        $storeProp->setAccessible(true);
        $storeProp->setValue($plugin, $store);

        $tick = $ref->getMethod('runScheduledSync');
        $tick->setAccessible(true);
        $tick->invoke($plugin);

        $this->assertSame(1, $seam->pullCalls, 'the pull ran once and raised the 401');
        $this->assertSame(1, $api->refreshCalls, 'exactly one gated recovery attempt');
        $this->assertSame([], $store->writes, 'a failed recovery must not stamp the shared ledger');
    }

    /**
     * S-trakt-015 arm 3 — still-401 after refresh: the recovery rotates the
     * pair, the single re-pull is rejected again, and the tick ends as a
     * skip. Two real pull attempts, zero stamps — the next tick retries on
     * cadence instead of waiting out a full interval behind a false
     * completion. (The positive control — a normally returned pull, even one
     * writing 0 rows, DOES stamp — is
     * testScheduledTickPullsAndStampsLedgerWhenDue above.)
     */
    public function testScheduledTickDoesNotStampWhenStillUnauthorizedAfterRefresh(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access',
            refreshToken: 'test-refresh',
            expiresAt: time() + 3600, // trakt-044: the arm is REACTIVE 401, so pin a provably fresh expiry
            username: 'testuser',
            syncEnabled: true,
        );

        $seam = new GatedRecordingSync(
            new TickProbeApi(),
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );
        $seam->throwAuthOnCalls = 2;
        $api = new TickRotatingApi();
        $plugin = $this->buildGatedTickPlugin($settings, $seam, $api);

        $store = new FakeSyncStateStore(time() - 200_000);
        $ref = new \ReflectionClass($plugin);
        $storeProp = $ref->getParentClass()->getProperty('syncStateStore');
        $storeProp->setAccessible(true);
        $storeProp->setValue($plugin, $store);

        $tick = $ref->getMethod('runScheduledSync');
        $tick->setAccessible(true);
        $tick->invoke($plugin);

        $this->assertSame(2, $seam->pullCalls, 'attempt + exactly one re-pull, never a loop');
        $this->assertSame(1, $api->refreshCalls, 'exactly one gated rotation');
        $this->assertSame([], $store->writes, 'a still-dead credential must not stamp the shared ledger');
    }

    /**
     * Tick-capable seam plugin with runScheduledSync's preconditions met
     * (master ON, configured, collaborators set); the shared-ledger property
     * is left unset for each test to install its own store. The API defaults
     * to the zero-I/O probe; the S-trakt-015 stamp pins pass a refresh
     * double instead.
     */
    private function buildGatedTickPlugin(
        TraktSettings $settings,
        GatedRecordingSync $seam,
        ?TraktApi $api = null,
        ?TraktSettingsRepository $repo = null,
    ): GatedSeamPlugin {
        $plugin = new GatedSeamPlugin($settings, new NullLogger(), $api ?? new TickProbeApi(), $repo);
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));
        $plugin->historySyncSeam = $seam;

        $ref = new \ReflectionClass($plugin);

        $watchHistoryProp = $ref->getParentClass()->getProperty('watchHistory');
        $watchHistoryProp->setAccessible(true);
        $watchHistoryProp->setValue($plugin, new \Phlix\Auth\WatchHistory());

        $dbProp = $ref->getParentClass()->getProperty('db');
        $dbProp->setAccessible(true);
        $dbProp->setValue($plugin, new \Workerman\MySQL\TestableConnection());

        return $plugin;
    }
}

/**
 * Writer-only settings repository for the S-trakt-003 boot pins: implements
 * the write seam but deliberately NOT {@see \Phlix\Plugins\Scrobbler\Trakt\TraktSettingsReader},
 * the shape of an older host binding whose stale-aware custody protections
 * are structurally inactive. Records saves so a test can prove a persist
 * reached it.
 */
final class BootPinWriterOnlyRepository implements TraktSettingsRepository
{
    /** @var list<array<string, mixed>> */
    public array $saves = [];

    public function save(array $settings): void
    {
        $this->saves[] = $settings;
    }
}

/**
 * Container that throws when a specific service is requested.
 */
final class ThrowingServiceContainer implements ContainerInterface
{
    private string $throwingService;
    /** @var array<string, mixed> */
    private array $services;

    public function __construct(string $throwingService)
    {
        $this->throwingService = $throwingService;
        $this->services = [];
    }

    public function addService(string $id, mixed $service): void
    {
        $this->services[$id] = $service;
    }

    public function get(string $id): mixed
    {
        if ($id === $this->throwingService) {
            throw new \RuntimeException('Container service unavailable');
        }
        return $this->services[$id] ?? null;
    }

    public function has(string $id): bool
    {
        return $id === $this->throwingService || array_key_exists($id, $this->services);
    }
}

/**
 * Stub container with add method for building up services.
 */
final class StubContainerWithAdd implements ContainerInterface
{
    /** @var array<string, mixed> */
    public array $services;

    public function __construct(array $services = [])
    {
        $this->services = $services;
    }

    public function get(string $id): mixed
    {
        return $this->services[$id] ?? null;
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->services);
    }
}

/**
 * Fake ItemRepository for testing.
 *
 * Host-hydrated row shape (phlix-server ItemRepository hydrateItem): the
 * faithful MediaItem::fromRow() consumes `metadata_json`, so the row must
 * carry it (finding phlix-trakt-022).
 */
final class FakeItemRepositoryForCoverageTest
{
    public function findById(string $id): ?array
    {
        $metadata = [
            'trakt_id' => 1,
            'imdb_id' => 'tt0000001',
            'tmdb_id' => 42,
            'duration_seconds' => 7200,
        ];

        return [
            'id' => $id,
            'name' => 'Test Movie',
            'type' => 'movie',
            'path' => '/movies/test.mkv',
            'metadata_json' => json_encode($metadata),
            'metadata' => $metadata,
        ];
    }
}

/**
 * Fake DB connection for testing.
 */
final class FakeDbConnection
{
    public function query(string $sql, array $params = []): array
    {
        return [];
    }
}

/**
 * Shared sync-state store double for the phlix-trakt-002 pins: extends the
 * bootstrap alias of the host's settings repository and adds the write leg
 * the real host class has (the stub's missing set() is itself the
 * half-conformed shape the resolver must refuse). Records every set() call
 * so stamping is observable.
 */
final class FakeSyncStateStore extends \Phlix\Admin\SettingsRepository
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

/**
 * Zero-I/O TraktApi double for the tick pins (FakeTraktApi lives in
 * TraktPluginTest.php; direct-path runs of this file must not depend on
 * cross-file class definitions).
 */
final class TickProbeApi extends TraktApi
{
    public function __construct()
    {
    }
}

/**
 * Seam plugin for the phlix-trakt-002 tick pins — mirrors SeamTraktPlugin
 * from TraktPluginTest without the cross-file class dependency.
 */
final class GatedSeamPlugin extends TraktPlugin
{
    public ?TraktHistorySync $historySyncSeam = null;

    protected function makeHistorySync(): TraktHistorySync
    {
        /** @var TraktHistorySync $seam */
        $seam = $this->historySyncSeam;

        return $seam;
    }
}

/**
 * Records every syncTraktToPhlix() call so tick gating (pull ran or not)
 * is observable without touching the network or history stores.
 */
final class GatedRecordingSync extends TraktHistorySync
{
    public string $lastProfileId = '';
    public int $returnValue = 0;
    public int $pullCalls = 0;

    /**
     * S-trakt-015: when > 0, the first N calls raise a 401 instead of
     * returning — drives the reactive recovery arms of the stamp pins.
     * Default 0 keeps every existing pin's behavior verbatim.
     */
    public int $throwAuthOnCalls = 0;

    public function syncTraktToPhlix(string $profileId): int
    {
        $this->lastProfileId = $profileId;
        $this->pullCalls++;

        if ($this->pullCalls <= $this->throwAuthOnCalls) {
            throw new TraktAuthenticationException('history pull unauthorized (unit test)');
        }

        return $this->returnValue;
    }
}

/**
 * Zero-I/O TraktApi double whose token exchange always fails: the refresh
 * CALLER (ensureFreshToken / refreshAfterAuthFailure) arms the cooldown and
 * reports false, so the pull's skip arms become reachable without network.
 */
final class TickDeadRefreshApi extends TraktApi
{
    public int $refreshCalls = 0;

    public function __construct()
    {
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        $this->refreshCalls++;

        throw new TraktApiException('refresh refused (unit test)');
    }
}

/**
 * Zero-I/O TraktApi double whose token exchange always succeeds with a
 * rotated pair: the reactive recovery lands a fresh credential so the
 * single re-pull runs — the still-401-after-refresh arm needs the recovery
 * to ANSWER while the API keeps rejecting.
 */
final class TickRotatingApi extends TraktApi
{
    public int $refreshCalls = 0;

    public function __construct()
    {
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        $this->refreshCalls++;

        return [
            'access_token' => 'rotated-access-' . $this->refreshCalls,
            'refresh_token' => 'rotated-refresh-' . $this->refreshCalls,
            'expires_in' => 7200,
        ];
    }
}
