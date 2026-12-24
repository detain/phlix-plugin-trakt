<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Media\Library\MediaItem;
use Phlix\Plugins\Scrobbler\Trakt\HttpClientInterface;
use Phlix\Plugins\Scrobbler\Trakt\SodiumTokenCipher;
use Phlix\Plugins\Scrobbler\Trakt\TraktApi;
use Phlix\Plugins\Scrobbler\Trakt\TraktApiException;
use Phlix\Plugins\Scrobbler\Trakt\TraktAuthenticationException;
use Phlix\Plugins\Scrobbler\Trakt\TraktPlugin;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettingsRepository;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettingsReader;
use Phlix\Tests\Unit\Plugins\Scrobbler\Trakt\Support\RawSettingsSeam;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

/**
 * Second-plugin-generation (restart-simulating) custody pins for the
 * S-trakt-04 token-persist law.
 *
 * The single-process loops live in TraktPluginTest; this file crosses the
 * process boundary by feeding generation A's recorded store verbatim into a
 * freshly constructed generation B — the exact bytes a restart reads back.
 *
 * Covers:
 * - phlix-trakt-015: `token_encrypted` and the plaintext-downgrade gate key
 *   off the STORED form carried across the boundary, not the live cipher's
 *   mere presence.
 * - phlix-trakt-004: a failed rotate-persist parks (dirty flag) and is
 *   flushed before any further rotation, so the next generation boots from
 *   the CURRENT pair rather than resurrecting the consumed one.
 * - phlix-trakt-004 (S-trakt-04b): the exchange itself is serialized ACROSS
 *   processes by an advisory flock on a shared lock file — a sibling process
 *   mid-exchange makes this process refuse the POST (never a concurrent
 *   double-rotation of the one-time refresh token), on both the proactive
 *   and the 401-recovery owner paths.
 * - phlix-trakt-004 (S-trakt-04c, the 04b-deferred read-seam half): a
 *   generation whose in-memory credential is stale against storage ADOPTS
 *   the advanced stored pair instead of exchanging (or clobbering) it — on
 *   both owner paths, at park-flush time, and in the write-time merge base.
 * - phlix-trakt-004 (S-trakt-043, finding trakt-047): the adoption drift
 *   predicate compares the whole credential triple — an expiry-only advance
 *   in storage is adopted pair-preservingly instead of read as no drift.
 */
final class CrossProcessRefreshRaceTest extends TestCase
{
    use RawSettingsSeam;

    /**
     * Rotation persists ciphertext; the NEXT generation — same stored bytes,
     * no cipher available at all — must (a) report token_encrypted from the
     * stored form and (b) refuse to re-persist over the envelopes with
     * plaintext rather than silently downgrade them.
     */
    public function testEncryptedFormTravelsAcrossGenerationsAndRefusesDowngrade(): void
    {
        $cipher = new SodiumTokenCipher(str_repeat("\x11", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));

        $repoA = new RaceRecordingRepository();
        $apiA = new RaceRotateApi();
        $apiA->refreshResult = [
            'access_token' => 'gen2-access',
            'refresh_token' => 'gen2-refresh',
            'expires_in' => 7200,
        ];

        $settingsA = new TraktSettings(
            accessToken: 'gen1-access',
            refreshToken: 'gen1-refresh',
            expiresAt: time() - 10,
            username: 'erin',
        );

        $genA = new TraktPlugin($settingsA, new NullLogger(), $apiA, $repoA, $cipher);
        $genA->configure(array_merge($settingsA->toArray(), ['enabled' => true, 'client_id' => 'cid-7']));

        $this->assertTrue($genA->ensureFreshToken());
        $this->assertCount(1, $repoA->saved);
        $stored = $repoA->saved[0];

        // Generation A wrote envelopes and carried the host keys along.
        $this->assertStringStartsWith('v1:', (string) $stored['access_token']);
        $this->assertStringStartsWith('v1:', (string) $stored['refresh_token']);
        $this->assertTrue($stored['enabled']);
        $this->assertSame('cid-7', $stored['client_id']);
        $this->assertTrue($genA->getSettingsForSpa()['token_encrypted']);

        // Generation B: same stored bytes, cipher GONE (rotated/missing key).
        $repoB = new RaceRecordingRepository();
        $genB = new TraktPlugin(
            TraktSettings::fromArray($stored),
            new NullLogger(),
            null,
            $repoB,
            null,
        );
        $genB->configure($stored);

        // Stored-form truth: encrypted at rest even with no cipher loaded.
        $this->assertTrue($genB->getSettingsForSpa()['token_encrypted']);

        // A credential change now must NOT rewrite the row as plaintext.
        $genB->setAccessToken('post-loss-plaintext');

        $this->assertSame([], $repoB->saved, 'ciphertext row must not be clobbered with plaintext');
        $this->assertNull($this->rawSettings($genB)->accessToken, 'fail closed in memory on refusal');
        $this->assertFalse($genB->getSettingsForSpa()['has_tokens']);
    }

    /**
     * A dropped rotate-persist parks the credential; before any further
     * rotation the flush retries it. Once it lands, the next boot reads the
     * CURRENT pair from storage (no resurrection of the consumed one) and
     * finds the tokens fresh — no re-rotation at all.
     */
    public function testDeferredWriteFlushesAndNextGenerationNeedsNoReRotation(): void
    {
        $repoA = new RaceRecordingRepository();
        $repoA->failNext = true;
        $apiA = new RaceRotateApi();
        $apiA->refreshResult = [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];

        $settingsA = new TraktSettings(
            accessToken: 'old-access',
            refreshToken: 'old-refresh',
            expiresAt: time() - 3600,
            username: 'frank',
        );

        // Plaintext stored form + no cipher: the legacy degrade arm still
        // persists (documented S1 posture), but the first write fails.
        $genA = new TraktPlugin($settingsA, new NullLogger(), $apiA, $repoA, null);
        $genA->configure(array_merge($settingsA->toArray(), ['enabled' => true, 'client_id' => 'cid-9']));

        $this->assertTrue($genA->ensureFreshToken(), 'rotation succeeds in memory');
        $this->assertSame(1, $apiA->refreshCalls);
        $this->assertSame([], $repoA->saved, 'failed write recorded nothing');

        // Retry before anything else touches the credential.
        $this->assertTrue($genA->ensureFreshToken());
        $this->assertSame(1, $apiA->refreshCalls, 'flush must not re-rotate');
        $this->assertCount(1, $repoA->saved);
        $stored = $repoA->saved[0];
        $this->assertSame('rotated-access', $stored['access_token']);
        $this->assertTrue($stored['enabled']);

        // Generation B boots from the flushed row: the current pair is
        // already fresh (expires_in 7200 written seconds ago), so the very
        // first ensureFreshToken is a no-op — the consumed old pair is
        // nowhere in the chain.
        $apiB = new RaceRotateApi();
        $repoB = new RaceRecordingRepository();
        $genB = new TraktPlugin(TraktSettings::fromArray($stored), new NullLogger(), $apiB, $repoB, null);
        $genB->configure($stored);

        $this->assertTrue($genB->ensureFreshToken());
        $this->assertSame(0, $apiB->refreshCalls, 'next generation must not re-rotate');
        $this->assertSame('rotated-access', $this->rawSettings($genB)->accessToken);
        $this->assertFalse(
            $genB->getSettingsForSpa()['token_encrypted'],
            'plaintext-stored row reports its true form',
        );
    }

    /**
     * S-trakt-04b (phlix-trakt-004, cross-process half): while a sibling
     * process holds the advisory exchange lock, ensureFreshToken() must
     * REFUSE the rotation outright — no POST of the one-time refresh token
     * into a concurrent exchange. Once the sibling releases, the very next
     * call rotates, and a successful exchange releases the lock again (no
     * leaked fd that would deadlock the box until process exit).
     */
    public function testRotationIsRefusedWhileAnotherProcessHoldsTheExchangeLock(): void
    {
        $lockPath = self::scratchLockPath('rotate');
        $holder = self::holdLock($lockPath);

        try {
            $repo = new RaceRecordingRepository();
            $api = new RaceRotateApi();
            $settings = new TraktSettings(
                accessToken: 'stale-access',
                refreshToken: 'stale-refresh',
                expiresAt: time() - 60,
                username: 'hank',
            );

            $plugin = new TraktPlugin($settings, new NullLogger(), $api, $repo, null, $lockPath);
            $plugin->configure(array_merge($settings->toArray(), ['enabled' => true, 'client_id' => 'cid-rt']));

            $this->assertFalse(
                $plugin->ensureFreshToken(),
                'a sibling process mid-exchange must block this rotation',
            );
            $this->assertSame(0, $api->refreshCalls, 'refused by the gate: no concurrent POST of the one-time token');
            $this->assertSame([], $repo->saved, 'a refused exchange persists nothing');

            self::releaseLock($holder);

            $this->assertTrue($plugin->ensureFreshToken(), 'once the sibling finishes, the retry rotates');
            $this->assertSame(1, $api->refreshCalls);
            $this->assertCount(1, $repo->saved);

            // After the successful owner section the lock must be free again.
            $probe = fopen($lockPath, 'c');
            $this->assertNotFalse($probe);
            $this->assertTrue(
                flock($probe, LOCK_EX | LOCK_NB),
                'a completed exchange must release the process lock (no leaked handle)',
            );
            flock($probe, LOCK_UN);
            fclose($probe);
        } finally {
            @unlink($lockPath);
        }
    }

    /**
     * The 401-recovery owner path runs THROUGH the same process-wide gate:
     * while a sibling holds the lock, the auth-failure exchange is refused
     * (no second rotation, no retry), and the credential stays untouched.
     * After release the same path rotates once and retries the scrobble.
     *
     * executeScrobble() is reached by reflection because the full event
     * wiring (container, item repository alias) belongs to TraktPluginTest's
     * harness; the gate behaviour under test lives entirely in the plugin.
     */
    public function testAuthFailureExchangeIsRefusedWhileAnotherProcessIsRotating(): void
    {
        $lockPath = self::scratchLockPath('authfail');
        $holder = self::holdLock($lockPath);

        try {
            $repo = new RaceRecordingRepository();
            $api = new RaceAuthFailApi();
            $settings = new TraktSettings(
                accessToken: 'current-access',
                refreshToken: 'current-refresh',
                expiresAt: time() + 3600,
                username: 'gina',
            );

            $plugin = new TraktPlugin($settings, new NullLogger(), $api, $repo, null, $lockPath);
            $plugin->configure(array_merge($settings->toArray(), ['enabled' => true, 'client_id' => 'cid-af']));

            $item = MediaItem::fromRow([
                'id' => 'mi-1',
                'name' => 'Test Movie',
                'type' => 'movie',
                'path' => '/movies/test.mkv',
                'metadata_json' => '{}',
            ]);
            $execute = new ReflectionMethod(TraktPlugin::class, 'executeScrobble');

            $execute->invoke($plugin, 'stop', $item, 50.0, 'current-access', $api);

            $this->assertSame(0, $api->refreshCalls, 'cross-process gate must refuse the 401-path exchange');
            $this->assertSame(1, $api->scrobbleStopCalls, 'a refused recovery must not retry the scrobble');
            $this->assertSame('current-refresh', $this->rawSettings($plugin)->refreshToken, 'credential untouched');
            $this->assertSame([], $repo->saved);

            self::releaseLock($holder);

            $execute->invoke($plugin, 'stop', $item, 50.0, 'current-access', $api);

            $this->assertSame(1, $api->refreshCalls, 'once the gate clears, 401 recovery rotates exactly once');
            $this->assertSame(3, $api->scrobbleStopCalls, '401 + retry after the rotation');
            $this->assertSame('post-401-access', $this->rawSettings($plugin)->accessToken);
            $this->assertCount(1, $repo->saved, 'the rotated pair is persisted');
        } finally {
            @unlink($lockPath);
        }
    }

    /**
     * Operator posture: TRAKT_TOKEN_REFRESH_LOCK points every process of
     * the install at ONE shared lock file. Read through the env tier (no
     * constructor seam), the gate serializes against the env path.
     */
    public function testTokenRefreshLockEnvOverrideSelectsTheSharedLockFile(): void
    {
        $lockPath = self::scratchLockPath('env');
        putenv('TRAKT_TOKEN_REFRESH_LOCK=' . $lockPath);

        try {
            $repo = new RaceRecordingRepository();
            $api = new RaceRotateApi();
            $settings = new TraktSettings(
                accessToken: 'env-access',
                refreshToken: 'env-refresh',
                expiresAt: time() - 30,
                username: 'iris',
            );

            // No lock-path seam: resolution must fall to the env tier.
            $plugin = new TraktPlugin($settings, new NullLogger(), $api, $repo, null);
            $plugin->configure(array_merge($settings->toArray(), ['enabled' => true, 'client_id' => 'cid-env']));

            $holder = self::holdLock($lockPath);
            $this->assertFalse(
                $plugin->ensureFreshToken(),
                'the env-named lock file is the one the gate takes',
            );
            $this->assertSame(0, $api->refreshCalls);
            self::releaseLock($holder);

            $this->assertTrue($plugin->ensureFreshToken());
            $this->assertSame(1, $api->refreshCalls);
        } finally {
            putenv('TRAKT_TOKEN_REFRESH_LOCK');
            @unlink($lockPath);
        }
    }

    /**
     * With neither seam nor env, the default lock file is derived from the
     * configured OAuth client_id (identity-scoped so distinct accounts on
     * one box never queue behind each other, while same-row processes do)
     * and lives under the plugin's own data dir — NOT the system temp dir,
     * which the shipped unit's PrivateTmp=true turns into a per-process
     * namespace where the flock never crosses (S-trakt-005, finding
     * trakt-005). The expected path is computed independently here — a pin,
     * not a re-call of the implementation.
     */
    public function testDefaultLockFileIsDerivedFromTheAccountId(): void
    {
        $dataDir = dirname(__DIR__, 2) . '/data';
        $expected = $dataDir . '/phlix-trakt-refresh-'
            . substr(hash('sha256', 'cid-default'), 0, 32) . '.lock';

        // The test plays the sibling process, so it must be able to create
        // the file before the plugin ever runs; the plugin's own lazy mkdir
        // (with its 0700 enforcement) is pinned separately below.
        $this->assertTrue(is_dir($dataDir) || @mkdir($dataDir, 0700, true) || is_dir($dataDir));

        $holder = self::holdLock($expected);

        try {
            $repo = new RaceRecordingRepository();
            $api = new RaceRotateApi();
            $settings = new TraktSettings(
                accessToken: 'def-access',
                refreshToken: 'def-refresh',
                expiresAt: time() - 5,
                username: 'june',
            );

            $plugin = new TraktPlugin($settings, new NullLogger(), $api, $repo, null);
            $plugin->configure(array_merge($settings->toArray(), ['enabled' => true, 'client_id' => 'cid-default']));

            $this->assertFalse($plugin->ensureFreshToken(), 'the client_id-derived default gate is in force');
            $this->assertSame(0, $api->refreshCalls);

            // Dir perms are the squat defense trakt-005 asked for: the
            // default home must be private to this process's UID.
            $perms = @fileperms($dataDir);
            $this->assertNotFalse($perms);
            $this->assertSame(0700, $perms & 0777, 'the lock data dir is mode 0700');
        } finally {
            self::releaseLock($holder);
            @unlink($expected);
        }
    }

    /**
     * trakt-005 fail-closed arm: when the lock file cannot be opened the
     * exchange is REFUSED outright — the old behaviour degraded to the
     * process-local single-flight (fail-open), silently dissolving the
     * cross-process serialization and leaving the one-time refresh token
     * exposed to a double POST. Driven through the env tier pointed at a
     * path whose parent is a regular file, so fopen cannot succeed.
     */
    public function testUnopenableLockPathFailsClosedRefusingTheExchange(): void
    {
        $notADir = sys_get_temp_dir() . '/phlix-trakt-race-notadir-' . getmypid();
        file_put_contents($notADir, '');
        $lockPath = $notADir . '/refresh.lock';
        putenv('TRAKT_TOKEN_REFRESH_LOCK=' . $lockPath);

        try {
            $repo = new RaceRecordingRepository();
            $api = new RaceRotateApi();
            $logger = new RaceCapturingLogger();
            $settings = new TraktSettings(
                accessToken: 'fc-access',
                refreshToken: 'fc-refresh',
                expiresAt: time() - 5,
                username: 'tess',
            );

            $plugin = new TraktPlugin($settings, $logger, $api, $repo, null);
            $plugin->configure(array_merge($settings->toArray(), ['enabled' => true, 'client_id' => 'cid-fc']));

            $this->assertFalse(
                $plugin->ensureFreshToken(),
                'no lock, no exchange: the gate fails closed instead of degrading',
            );
            $this->assertSame(0, $api->refreshCalls, 'the one-time refresh token is never POSTed unserialized');
            $this->assertSame([], $repo->saved, 'a fail-closed refusal persists nothing');
            $this->assertTrue(
                $logger->hasErrorContaining('refusing the exchange (fail closed)'),
                'the refusal is loud at ERROR level, not a quiet warning',
            );
        } finally {
            putenv('TRAKT_TOKEN_REFRESH_LOCK');
            @unlink($notADir);
        }
    }

    /**
     * S-trakt-04c (phlix-trakt-004, the 04b-deferred read-seam half): a
     * second process rotated AND persisted while this generation idled —
     * storage now holds a newer pair than this instance's stale, already-
     * expired in-memory one. ensureFreshToken() must ADOPT the advanced
     * stored pair under the exchange lock instead of POSTing the (stale)
     * refresh token it still carries: Trakt has already consumed it once,
     * a second exchange of the same generation is exactly what invalidates
     * the account. Adoption writes nothing back — storage is current.
     */
    public function testStaleGenerationAdoptsAdvancedStorageInsteadOfExchanging(): void
    {
        $repo = new RaceRecordingRepository();
        $api = new RaceRotateApi();
        $logger = new RaceCapturingLogger();

        $stale = new TraktSettings(
            accessToken: 'genA-access',
            refreshToken: 'genA-refresh',
            expiresAt: time() - 60,
            username: 'nora',
        );

        // Generation A persisted its rotated pair; this (B) generation
        // hydrated a stale document (configure-time copy) and storage has
        // since advanced past it.
        $advanced = array_merge(
            $stale->toArray(),
            [
                'enabled' => true,
                'client_id' => 'cid-adv',
                'access_token' => 'advanced-access',
                'refresh_token' => 'advanced-refresh',
                'expires_at' => time() + 7200,
            ]
        );
        $repo->stored = $advanced;

        $plugin = new TraktPlugin($stale, $logger, $api, $repo, null, self::scratchLockPath('adopt'));
        $plugin->configure(array_merge($stale->toArray(), ['enabled' => true, 'client_id' => 'cid-adv']));

        $this->assertTrue($plugin->ensureFreshToken(), 'the adopted stored pair serves the caller');
        $this->assertSame(0, $api->refreshCalls, 'storage is ahead — the exchange must not fire at all');
        $this->assertSame([], $repo->saved, 'adoption writes nothing back; storage is already current');
        $this->assertSame('advanced-access', $this->rawSettings($plugin)->accessToken);
        $this->assertTrue($logger->hasWarningContaining('adopted credential state from storage'));
    }

    /**
     * S-trakt-043 (finding trakt-047): storage advanced the deadline while
     * the token bytes stayed identical — an expiry-only rotation. The pair
     * is the same credential generation, so a predicate comparing only the
     * token bytes read this as no drift and kept acting on the stale local
     * deadline. The triple now compares: ensureFreshToken() must ADOPT the
     * newer expiry pair-preservingly (no exchange, no write-back) rather
     * than rotate early or trust the revoked validity.
     */
    public function testExpiryOnlyAdvanceIsAdoptedPairPreservingly(): void
    {
        $repo = new RaceRecordingRepository();
        $api = new RaceRotateApi();
        $logger = new RaceCapturingLogger();

        $stale = new TraktSettings(
            accessToken: 'same-access',
            refreshToken: 'same-refresh',
            expiresAt: time() - 60,
            username: 'adalyn',
        );

        // A sibling process re-stamped the deadline without rotating the
        // bytes: same pair, newer expires_at.
        $advanced = array_merge(
            $stale->toArray(),
            [
                'enabled' => true,
                'client_id' => 'cid-exp',
                'expires_at' => time() + 7200,
            ]
        );
        $repo->stored = $advanced;

        $plugin = new TraktPlugin($stale, $logger, $api, $repo, null, self::scratchLockPath('adopt-exp'));
        $plugin->configure(array_merge($stale->toArray(), ['enabled' => true, 'client_id' => 'cid-exp']));

        $this->assertTrue($plugin->ensureFreshToken(), 'the adopted stored deadline serves the caller');
        $this->assertSame(0, $api->refreshCalls, 'an expiry-only advance must not trigger an exchange');
        $this->assertSame([], $repo->saved, 'adoption writes nothing back; storage is already current');

        $raw = $this->rawSettings($plugin);
        $this->assertSame('same-access', $raw->accessToken, 'adoption persists the pair');
        $this->assertSame('same-refresh', $raw->refreshToken, 'adoption persists the pair');
        $this->assertSame($advanced['expires_at'], $raw->expiresAt, 'the newer deadline is adopted');
        $this->assertTrue($logger->hasWarningContaining('adopted credential state from storage'));
    }

    /**
     * The same stale-aware adoption guards the 401-recovery owner path:
     * when the live POST's pair is dead AND storage has moved on, recovery
     * adopts rather thanPOSTing the dead pair's refresh token. The retry
     * then runs on the adopted access token (a second 401 never happens).
     */
    public function testAuthFailureRecoveryAdoptsAdvancedStorageInsteadOfExchanging(): void
    {
        $repo = new RaceRecordingRepository();
        $api = new RaceAuthFailApi();

        $stale = new TraktSettings(
            accessToken: 'current-access',
            refreshToken: 'current-refresh',
            expiresAt: time() + 3600,
            username: 'gina',
        );

        // Another process already replaced the pair the 401 just killed.
        $repo->stored = array_merge(
            $stale->toArray(),
            [
                'enabled' => true,
                'client_id' => 'cid-adv401',
                'access_token' => 'advanced-access',
                'refresh_token' => 'advanced-refresh',
                'expires_at' => time() + 7200,
            ]
        );

        $plugin = new TraktPlugin($stale, new NullLogger(), $api, $repo, null, self::scratchLockPath('adv401'));
        $plugin->configure(array_merge($stale->toArray(), ['enabled' => true, 'client_id' => 'cid-adv401']));

        $item = MediaItem::fromRow([
            'id' => 'mi-1',
            'name' => 'Test Movie',
            'type' => 'movie',
            'path' => '/movies/test.mkv',
            'metadata_json' => '{}',
        ]);
        $execute = new ReflectionMethod(TraktPlugin::class, 'executeScrobble');

        $execute->invoke($plugin, 'stop', $item, 50.0, 'current-access', $api);

        $this->assertSame(0, $api->refreshCalls, 'advanced storage serves the 401; no POST of the dead pair');
        $this->assertSame(2, $api->scrobbleStopCalls, '401, then the retry runs on the adopted pair');
        $this->assertSame('advanced-access', $this->rawSettings($plugin)->accessToken);
        $this->assertSame([], $repo->saved, 'adoption alone persists nothing');
    }

    /**
     * Park-vs-storage race: a rotate-persist failed (the rotated pair is
     * queued), and while it sat queued ANOTHER process advanced storage.
     * The flush must see the newer generation and DISCARD the park (ERROR)
     * rather than clobber it with our older, already-consumed pair — then
     * boot from the adopted row, no re-rotation.
     */
    public function testQueuedCredentialWriteIsDiscardedWhenStorageAdvancedPastIt(): void
    {
        $repo = new RaceRecordingRepository();
        $api = new RaceRotateApi();
        $logger = new RaceCapturingLogger();

        $settings = new TraktSettings(
            accessToken: 'old-access',
            refreshToken: 'old-refresh',
            expiresAt: time() - 3600,
            username: 'petra',
        );

        $plugin = new TraktPlugin($settings, $logger, $api, $repo, null, self::scratchLockPath('discard'));
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true, 'client_id' => 'cid-dsc']));

        // Rotate succeeds in memory; the persist fails and parks.
        $repo->failNext = true;
        $this->assertTrue($plugin->ensureFreshToken());
        $this->assertSame(1, $api->refreshCalls);

        // A sibling process lands its own newer generation in storage while
        // our write is queued.
        $repo->stored = array_merge(
            $settings->toArray(),
            [
                'enabled' => true,
                'client_id' => 'cid-dsc',
                'access_token' => 'sibling-access',
                'refresh_token' => 'sibling-refresh',
                'expires_at' => time() + 7200,
            ]
        );

        $this->assertTrue($plugin->ensureFreshToken(), 'the flushed cycle serves the caller via adoption');
        $this->assertSame([], $repo->saved, 'the queued pair must never clobber the newer stored generation');
        $this->assertTrue(
            $logger->hasErrorContaining('deferred credential write discarded'),
            'dropping a credential we failed to persist is ERROR-loud'
        );
        $this->assertSame(1, $api->refreshCalls, 'adoption served the fresh pair — no second exchange');
        $this->assertSame('sibling-access', $this->rawSettings($plugin)->accessToken);
    }

    /**
     * Write-time merge base is the CURRENT stored document, not only the
     * configure()-time copy: a host key added to the row after our last
     * configure() (no credential change, so no drift) must still survive
     * the whole-column write.
     */
    public function testPersistMergeCarriesHostKeysAddedToStorageAfterConfigure(): void
    {
        $repo = new RaceRecordingRepository();
        $api = new RaceRotateApi();

        $settings = new TraktSettings(
            accessToken: 'same-access',
            refreshToken: 'same-refresh',
            expiresAt: time() - 5,
            username: 'quinn',
        );

        // Storage holds the SAME credential generation plus a key added
        // after configure(): no drift (adoption must NOT fire), but the
        // key is newer than our baseline document.
        $repo->stored = array_merge(
            $settings->toArray(),
            ['enabled' => true, 'client_id' => 'cid-mrg', 'scrobbler_weight' => 7]
        );

        $plugin = new TraktPlugin($settings, new NullLogger(), $api, $repo, null, self::scratchLockPath('merge'));
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true, 'client_id' => 'cid-mrg']));

        $this->assertTrue($plugin->ensureFreshToken());
        $this->assertSame(1, $api->refreshCalls, 'no drift: the ordinary rotation still owns the exchange');
        $this->assertCount(1, $repo->saved);
        $this->assertSame(7, $repo->saved[0]['scrobbler_weight'], 'the late host key rides the whole-column write');
        $this->assertSame('rotated-access', $repo->saved[0]['access_token']);
    }

    /**
     * Operator posture (legacy binding): a writer that exposes no read seam
     * keeps persisting exactly as before — but the stale-aware protections
     * it cannot serve are named, ONCE, not silently.
     */
    public function testWriterWithoutReadSeamDegradesLoudlyOnceAndPersistsAnyway(): void
    {
        $repo = new RaceWriterOnlyRepository();
        $api = new RaceRotateApi();
        $logger = new RaceCapturingLogger();

        $settings = new TraktSettings(
            accessToken: 'legacy-access',
            refreshToken: 'legacy-refresh',
            expiresAt: time() - 5,
            username: 'walt',
        );

        $plugin = new TraktPlugin($settings, $logger, $api, $repo, null, self::scratchLockPath('legacy'));
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true, 'client_id' => 'cid-lgy']));

        $this->assertTrue($plugin->ensureFreshToken());
        $this->assertSame(1, $api->refreshCalls, 'the ordinary rotation proceeds');
        $this->assertCount(1, $repo->saved, 'legacy write proceeds unchanged');
        $this->assertSame(
            1,
            $logger->countWarningsContaining('no settings reader bound'),
            'the inactive-protection note fires once per generation'
        );

        // A second persist through the same writer must not repeat the note.
        $plugin->setAccessToken('later-access');
        $this->assertCount(2, $repo->saved, 'the second write proceeds unchanged');
        $this->assertSame(
            1,
            $logger->countWarningsContaining('no settings reader bound'),
            'still one note — it is a posture, not a per-write event'
        );
    }

    // --- read-seam unlink detection (S-trakt-053 MAJOR-1 cure, d23oh r1) ----

    /**
     * The shipped host's Disconnect reaches STORAGE only — it never
     * re-delivers settings to the resident plugin (finding trakt-021), so
     * the configure() delivery edge cannot fire. The production-reachable
     * unlink signal is the plugin's own read seam, consulted from
     * ensureFreshToken(): when storage no longer carries the credential
     * this instance holds (and the baseline it last observed did), local
     * custody drops on the spot and the dropped pair rides a best-effort
     * upstream revoke.
     */
    public function testStorageClearDropsCustodyAndRevokesViaReadSeam(): void
    {
        $repo = new RaceRecordingRepository();
        $api = new RaceUnlinkApi();
        $logger = new RaceCapturingLogger();

        $held = new TraktSettings(
            accessToken: 'live-access',
            refreshToken: 'live-refresh',
            expiresAt: time() + 3600,
            username: 'nora',
        );

        // The host's disconnect write shape (TraktOAuthController::
        // disconnect()): the whole document stays, the token fields go to
        // null — a NON-EMPTY tokenless document, distinguishable from the
        // "no observable row" [] the reader contract reserves.
        $repo->stored = array_merge($held->toArray(), [
            'enabled' => true,
            'access_token' => null,
            'refresh_token' => null,
            'expires_at' => null,
            'username' => '',
        ]);

        $plugin = new TraktPlugin($held, $logger, $api, $repo, null, self::scratchLockPath('clear'));
        // Re-deliver the HELD document: the delivery edge sees no unlink
        // (storage-as-delivered still carries the pair); only the read
        // seam below can see the clear.
        $plugin->configure(array_merge($held->toArray(), ['enabled' => true]));
        $this->assertSame(0, $api->revokeCalls, 'the delivery edge did not fire');

        $armsBefore = count(\Workerman\Timer::$arms);
        $this->assertFalse($plugin->ensureFreshToken(), 'a cleared credential cannot serve the caller');

        $settings = $this->rawSettings($plugin);
        $this->assertFalse($settings->hasTokens(), 'local custody drops inline — the unlink stops this process now');
        $this->assertTrue($logger->hasWarningContaining('unlink detected through the read seam'));
        $this->assertSame([], $repo->saved, 'detection writes nothing back; storage is already cleared');

        // INFO-1 cure: the leg rides the house one-shot timer arm, it does
        // not run inline on the caller's path. S-trakt-051 makes that directly
        // observable: the stub now queues (never fires inline), so the revoke
        // has NOT run by the time ensureFreshToken() returns — the arm record
        // pins the deferral SHAPE, and only an explicit tick runs the leg.
        $this->assertCount(
            $armsBefore + 1,
            \Workerman\Timer::$arms,
            'the revoke rode exactly one timer arm'
        );
        $this->assertFalse(
            \Workerman\Timer::$arms[$armsBefore]['persistent'],
            'the revoke arm is a one-shot, never a repeating timer'
        );
        $this->assertSame(0, $api->revokeCalls, 'the revoke did not run inline on the caller path (INFO-1)');
        $this->assertSame(1, \Workerman\Timer::tick(), 'the queued revoke runs on the explicit tick');
        $this->assertSame(1, $api->revokeCalls, 'the revoke ran via the deferred one-shot');
        $this->assertSame('live-refresh', $api->lastRevokeToken, 'the refresh token is the preferred subject');
    }

    /**
     * Failure arm of the read-seam edge: a throwing revoke never blocks or
     * reverses the local custody drop, and is logged loudly with the manual
     * remedy.
     */
    public function testReadSeamUnlinkRevokeFailureStillDropsCustody(): void
    {
        $repo = new RaceRecordingRepository();
        $api = new RaceUnlinkApi();
        $api->throwOnRevoke = true;
        $logger = new RaceCapturingLogger();

        $held = new TraktSettings(
            accessToken: 'live-access',
            refreshToken: 'live-refresh',
            expiresAt: time() + 3600,
            username: 'nora',
        );
        $repo->stored = array_merge($held->toArray(), [
            'enabled' => true,
            'access_token' => null,
            'refresh_token' => null,
            'expires_at' => null,
            'username' => '',
        ]);

        $plugin = new TraktPlugin($held, $logger, $api, $repo, null, self::scratchLockPath('clearfail'));
        $plugin->configure(array_merge($held->toArray(), ['enabled' => true]));

        $this->assertFalse($plugin->ensureFreshToken());

        $this->assertFalse($this->rawSettings($plugin)->hasTokens(), 'the unlink stands regardless of the leg');
        // S-trakt-051: the revoke rides the deferred one-shot — drive the tick.
        $this->assertSame(0, $api->revokeCalls, 'the revoke is queued, not run inline');
        $this->assertSame(1, \Workerman\Timer::tick(), 'the queued revoke runs on the explicit tick');
        $this->assertSame(1, $api->revokeCalls);
        $this->assertTrue($logger->hasWarningContaining('unlink revoke failed'));
    }

    /**
     * The [] refusal: "no observable row" is NOT a clear — a transient
     * empty read (or an install whose storage the plugin cannot see) must
     * never strand live credentials or fake an unlink revoke.
     */
    public function testTransientEmptyReadNeverFakesAnUnlink(): void
    {
        $repo = new RaceRecordingRepository();
        $api = new RaceUnlinkApi();

        $held = new TraktSettings(
            accessToken: 'live-access',
            refreshToken: 'live-refresh',
            expiresAt: time() + 3600,
            username: 'nora',
        );
        // stored stays null => current() answers [] ("no row observable").

        $plugin = new TraktPlugin($held, new NullLogger(), $api, $repo, null, self::scratchLockPath('empty'));
        $plugin->configure(array_merge($held->toArray(), ['enabled' => true]));

        $this->assertTrue($plugin->ensureFreshToken(), 'the fresh pair still serves — no fake clear');
        $this->assertTrue($this->rawSettings($plugin)->hasTokens(), 'custody is untouched');
        $this->assertSame(0, $api->revokeCalls);
    }

    /**
     * The unlanded-link refusal: an instance that HOLDS a credential but
     * whose baseline never observed a linked row (a first persist that has
     * not landed yet) must not read a tokenless row as an operator clear —
     * revoking here would kill the credential the operator just minted.
     */
    public function testTokenlessBaselineNeverReadsAsAClear(): void
    {
        $repo = new RaceRecordingRepository();
        $api = new RaceUnlinkApi();

        $held = new TraktSettings(
            accessToken: 'fresh-access',
            refreshToken: 'fresh-refresh',
            expiresAt: time() + 3600,
            username: 'nora',
        );
        // A linked-shaped row with no credential bytes, written by someone
        // else while our first persist is still pending: non-empty, so the
        // [] refusal above does not cover it — the BASELINE check does.
        $repo->stored = ['enabled' => true, 'access_token' => null, 'refresh_token' => null, 'username' => ''];

        // No configure(): configuredSettings is null, i.e. this generation
        // never observed a linked document.
        $plugin = new TraktPlugin($held, new NullLogger(), $api, $repo, null, self::scratchLockPath('nobase'));

        $this->assertTrue($plugin->ensureFreshToken());
        $this->assertTrue($this->rawSettings($plugin)->hasTokens());
        $this->assertSame(0, $api->revokeCalls);
    }

    /**
     * Flush law mirrored: a credential write parked by a failed persist is
     * DISCARDED (loudly) when storage is cleared while it queues — the
     * deferred flush must never resurrect a pair the operator dropped.
     */
    public function testReadSeamClearDiscardsQueuedCredentialWrite(): void
    {
        $repo = new RaceRecordingRepository();
        $api = new RaceUnlinkApi();
        $logger = new RaceCapturingLogger();

        $held = new TraktSettings(
            accessToken: 'live-access',
            refreshToken: 'live-refresh',
            expiresAt: time() + 3600,
            username: 'nora',
        );
        $repo->stored = array_merge($held->toArray(), ['enabled' => true]);

        $plugin = new TraktPlugin($held, $logger, $api, $repo, null, self::scratchLockPath('park'));
        $plugin->configure(array_merge($held->toArray(), ['enabled' => true]));

        // Park a rotated pair: storage write fails.
        $repo->failNext = true;
        $plugin->setAccessToken('rotated-then-parked');
        $park = (new \ReflectionClass(TraktPlugin::class))->getProperty('pendingPersist');
        $this->assertIsArray($park->getValue($plugin), 'the failed write is queued');

        // Operator presses Disconnect: storage now carries no credential.
        $repo->stored = array_merge($held->toArray(), [
            'enabled' => true,
            'access_token' => null,
            'refresh_token' => null,
            'expires_at' => null,
            'username' => '',
        ]);

        $this->assertFalse($plugin->ensureFreshToken());
        $this->assertNull($park->getValue($plugin), 'the park is discarded, never flushed over a clear');
        $this->assertTrue(
            $logger->hasErrorContaining('storage was cleared while the write was queued'),
            'the discard is named'
        );
        // S-trakt-051: the revoke rides the deferred one-shot; drive the tick.
        $this->assertSame(0, $api->revokeCalls, 'the revoke is queued at detection, not inline');
        $this->assertSame(1, \Workerman\Timer::tick(), 'the queued revoke runs on the explicit tick');
        $this->assertSame(1, $api->revokeCalls, 'the dropped generation rides the revoke');
        $this->assertSame(
            'live-refresh',
            $api->lastRevokeToken,
            'the in-memory refresh token is the subject — revoking it ends the whole grant, parked rotation included'
        );
    }

    // --- settings read-modify-write under the rotation lock (S-trakt-020) ----

    /**
     * trakt-020 (S-trakt-020): the merge-base read and the whole-column save
     * are ONE critical section with the token exchange — the same flock.
     * While a sibling process holds it, a host-side save must DEFER rather
     * than write over a base the rotation is advancing; the deferred
     * credential rides the park, and when the sibling's generation lands the
     * flush DISCARDS it (never writes it). A consumed token generation can
     * therefore never be resurrected by an interleaved save.
     */
    public function testHostSideSaveDefersWhileASiblingHoldsTheExchangeLock(): void
    {
        $lockPath = self::scratchLockPath('rmw');
        $holder = self::holdLock($lockPath);

        try {
            $repo = new RaceRecordingRepository();
            $api = new RaceRotateApi();
            $logger = new RaceCapturingLogger();

            $held = new TraktSettings(
                accessToken: 'held-access',
                refreshToken: 'held-refresh',
                expiresAt: time() + 3600,
                username: 'rita',
            );
            $repo->stored = array_merge($held->toArray(), ['enabled' => true, 'client_id' => 'cid-rmw']);

            $plugin = new TraktPlugin($held, $logger, $api, $repo, null, $lockPath);
            $plugin->configure(array_merge($held->toArray(), ['enabled' => true, 'client_id' => 'cid-rmw']));

            // A host-side credential save while the sibling is mid-exchange.
            $plugin->setAccessToken('late-access');

            $this->assertSame([], $repo->saved, 'an interleaved save writes nothing while the lock is held');
            $park = (new \ReflectionClass(TraktPlugin::class))->getProperty('pendingPersist');
            $this->assertIsArray($park->getValue($plugin), 'the deferred credential is parked, never dropped');
            $this->assertSame(
                'late-access',
                $this->rawSettings($plugin)->accessToken,
                'in-memory custody is kept for the flush'
            );
            $this->assertTrue(
                $logger->hasErrorContaining('refusing to write settings over a base a rotation may be'),
                'the deferral is ERROR-loud: custody is at risk until the flush'
            );

            // The sibling's rotation lands in storage while our write queues.
            $repo->stored = array_merge($held->toArray(), [
                'enabled' => true,
                'client_id' => 'cid-rmw',
                'access_token' => 'sibling-access',
                'refresh_token' => 'sibling-refresh',
                'expires_at' => time() + 7200,
            ]);

            self::releaseLock($holder);
            $holder = null;

            $this->assertTrue($plugin->ensureFreshToken(), 'the sibling generation serves the caller');
            $this->assertSame(0, $api->refreshCalls, 'the adopted pair is fresh: no second exchange');
            $this->assertSame(
                [],
                $repo->saved,
                'the parked save must never bury the newer stored generation'
            );
            $this->assertTrue(
                $logger->hasErrorContaining('deferred credential write discarded'),
                'the discard of our own unlanded write is named'
            );
            $this->assertSame('sibling-access', $this->rawSettings($plugin)->accessToken);
        } finally {
            if ($holder !== null) {
                self::releaseLock($holder);
            }
            @unlink($lockPath);
        }
    }

    /**
     * Re-entrancy pin (trakt-020): the rotation owner section already holds
     * the flock when its persist runs, so persistSettings() must neither
     * self-refuse nor release the sibling's boundary — the owner's finally
     * stays the single release. After a completed rotation the lock must be
     * free again (no leaked fd), and a standalone save that took the lock
     * itself releases it the same way.
     */
    public function testRotationPersistsUnderItsOwnLockAndLeavesItFreeAfterwards(): void
    {
        $lockPath = self::scratchLockPath('reentrant');

        try {
            $repo = new RaceRecordingRepository();
            $api = new RaceRotateApi();
            $logger = new RaceCapturingLogger();

            $settings = new TraktSettings(
                accessToken: 'pre-access',
                refreshToken: 'pre-refresh',
                expiresAt: time() - 60,
                username: 'sue',
            );

            $plugin = new TraktPlugin($settings, $logger, $api, $repo, null, $lockPath);
            $plugin->configure(array_merge($settings->toArray(), ['enabled' => true, 'client_id' => 'cid-ren']));

            $this->assertTrue($plugin->ensureFreshToken());
            $this->assertSame(1, $api->refreshCalls, 'the owner section is not blocked by its own lock');
            $this->assertCount(1, $repo->saved, 'the rotation persists exactly once, under the held lock');
            $this->assertSame('rotated-access', $repo->saved[0]['access_token']);
            $this->assertSame(
                [],
                array_filter($logger->errors, static fn (string $m): bool => str_contains($m, 'lock busy')),
                'no deferral fired on the owner path'
            );

            // A standalone save (no owner section) takes and releases the lock.
            $plugin->setAccessToken('standalone-access');
            $this->assertCount(2, $repo->saved, 'the standalone persist lands');

            $probe = fopen($lockPath, 'c');
            $this->assertNotFalse($probe);
            $this->assertTrue(
                flock($probe, LOCK_EX | LOCK_NB),
                'a completed persist must release the lock it took (no leaked handle)'
            );
            flock($probe, LOCK_UN);
            fclose($probe);
        } finally {
            @unlink($lockPath);
        }
    }

    /**
     * Tokenless deferral arm (trakt-020): a save carrying no credential has
     * nothing in custody to park — it is named once at warning level and
     * nothing is written, so a later persist simply retries it.
     */
    public function testTokenlessSaveWhileLockIsBusyDefersQuietlyWithoutParkedBytes(): void
    {
        $lockPath = self::scratchLockPath('tokenless');
        $holder = self::holdLock($lockPath);

        try {
            $repo = new RaceRecordingRepository();
            $logger = new RaceCapturingLogger();

            $plugin = new TraktPlugin(new TraktSettings(username: 'ana'), $logger, null, $repo, null, $lockPath);
            $plugin->configure(['enabled' => true, 'client_id' => 'cid-tls']);

            (new ReflectionMethod(TraktPlugin::class, 'persistSettings'))->invoke($plugin);

            $this->assertSame([], $repo->saved, 'the tokenless write is deferred, not performed');
            $this->assertNull(
                (new \ReflectionClass(TraktPlugin::class))->getProperty('pendingPersist')->getValue($plugin),
                'nothing is parked: a tokenless document is not a custody event'
            );
            $this->assertTrue($logger->hasWarningContaining('settings write deferred to the next persist'));
            $this->assertSame([], $logger->errors, 'the tokenless deferral never cries credential-custody wolf');
        } finally {
            self::releaseLock($holder);
            @unlink($lockPath);
        }
    }

    private static function scratchLockPath(string $key): string
    {
        return sys_get_temp_dir() . '/phlix-trakt-race-' . $key . '-' . getmypid() . '.lock';
    }

    /**
     * @return resource an open handle holding LOCK_EX on $path
     */
    private static function holdLock(string $path)
    {
        $handle = fopen($path, 'c');
        if ($handle === false) {
            throw new \RuntimeException('cannot open scratch lock ' . $path);
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new \RuntimeException('scratch lock already held: ' . $path);
        }

        return $handle;
    }

    /**
     * @param resource $handle
     */
    private static function releaseLock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * @internal test seam — whole-document recorder with a one-shot failure arm,
 * self-contained so this file never depends on class order across test files.
 */
final class RaceRecordingRepository implements TraktSettingsRepository, TraktSettingsReader
{
    /** @var array<int, array<string, mixed>> */
    public array $saved = [];

    public bool $failNext = false;

    /**
     * The observable stored row: mirrors every successful save, and tests
     * overwrite it directly to simulate ANOTHER process advancing storage.
     *
     * @var array<string, mixed>|null
     */
    public ?array $stored = null;

    public function save(array $settings): void
    {
        if ($this->failNext) {
            $this->failNext = false;
            throw new \RuntimeException('simulated write failure');
        }
        $this->saved[] = $settings;
        $this->stored = $settings;
    }

    public function current(): array
    {
        return $this->stored ?? [];
    }
}

/**
 * @internal test seam — pre-S-trakt-04c writer-only binding (no read seam),
 * the legacy host posture the degrade note must name once.
 */
final class RaceWriterOnlyRepository implements TraktSettingsRepository
{
    /** @var array<int, array<string, mixed>> */
    public array $saved = [];

    public function save(array $settings): void
    {
        $this->saved[] = $settings;
    }
}

/**
 * @internal test seam — PSR-3 recorder for the custody log law. Local to
 * this file so it never depends on class order across test files.
 */
final class RaceCapturingLogger extends NullLogger
{
    /** @var list<string> */
    public array $warnings = [];

    /** @var list<string> */
    public array $errors = [];

    public function warning($message, array $context = []): void
    {
        $this->warnings[] = (string) $message;
    }

    public function error($message, array $context = []): void
    {
        $this->errors[] = (string) $message;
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

    public function hasErrorContaining(string $needle): bool
    {
        foreach ($this->errors as $message) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    public function countWarningsContaining(string $needle): int
    {
        $count = 0;
        foreach ($this->warnings as $message) {
            if (str_contains($message, $needle)) {
                $count++;
            }
        }

        return $count;
    }
}

/**
 * @internal test seam — rotates on demand and counts exchanges.
 */
final class RaceRotateApi extends TraktApi
{
    public int $refreshCalls = 0;

    /** @var array<string, mixed> */
    public array $refreshResult = [
        'access_token' => 'rotated-access',
        'refresh_token' => 'rotated-refresh',
        'expires_in' => 7200,
    ];

    public function __construct()
    {
        parent::__construct(new RaceNullClient(), 'client-id', 'client-secret', new NullLogger());
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        $this->refreshCalls++;

        return $this->refreshResult;
    }
}

/**
 * @internal test seam — revoke-capable rotation fake for the read-seam
 * unlink edge (S-trakt-053 MAJOR-1 cure): counts revoke attempts, records
 * the subject, and can drive the failure arm.
 */
final class RaceUnlinkApi extends TraktApi
{
    public int $refreshCalls = 0;

    /** Number of revoke attempts. */
    public int $revokeCalls = 0;

    /** Token last handed to revokeToken(). */
    public ?string $lastRevokeToken = null;

    /** Make revokeToken() throw — the failure arm of the unlink leg. */
    public bool $throwOnRevoke = false;

    /** @var array<string, mixed> */
    public array $refreshResult = [
        'access_token' => 'rotated-access',
        'refresh_token' => 'rotated-refresh',
        'expires_in' => 7200,
    ];

    public function __construct()
    {
        parent::__construct(new RaceNullClient(), 'client-id', 'client-secret', new NullLogger());
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        $this->refreshCalls++;

        return $this->refreshResult;
    }

    public function revokeToken(string $token): void
    {
        $this->revokeCalls++;
        $this->lastRevokeToken = $token;

        if ($this->throwOnRevoke) {
            throw new TraktApiException('revoke boom', 500);
        }
    }
}

/**
 * @internal test seam — scrobbles 401 while the OLD access token is in use
 * (server-side revocation shape) and rotate on demand, so the auth-failure
 * recovery path can be driven deterministically.
 */
final class RaceAuthFailApi extends TraktApi
{
    public int $refreshCalls = 0;

    public int $scrobbleStopCalls = 0;

    /** @var array<string, mixed> */
    public array $refreshResult = [
        'access_token' => 'post-401-access',
        'refresh_token' => 'post-401-refresh',
        'expires_in' => 7200,
    ];

    public function __construct()
    {
        parent::__construct(new RaceNullClient(), 'client-id', 'client-secret', new NullLogger());
    }

    public function scrobbleStop(MediaItem $item, float $progress, string $accessToken): array
    {
        $this->scrobbleStopCalls++;

        if ($accessToken === 'current-access') {
            throw new TraktAuthenticationException('token revoked', 401);
        }

        return [];
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        $this->refreshCalls++;

        return $this->refreshResult;
    }
}

/**
 * @internal test seam
 */
final class RaceNullClient implements HttpClientInterface
{
    public function get(string $url, array $params = [], array $headers = []): array
    {
        return [];
    }

    public function post(string $url, array $data = [], array $headers = []): array
    {
        return [];
    }
}
