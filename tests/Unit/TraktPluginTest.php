<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Plugins\Scrobbler\Trakt\HttpClient;
use Phlix\Plugins\Scrobbler\Trakt\HttpClientInterface;
use Phlix\Plugins\Scrobbler\Trakt\TraktApi;
use Phlix\Plugins\Scrobbler\Trakt\TraktApiException;
use Phlix\Plugins\Scrobbler\Trakt\TraktAuthenticationException;
use Phlix\Plugins\Scrobbler\Trakt\TokenCipher;
use Phlix\Plugins\Scrobbler\Trakt\TraktHistorySync;
use Phlix\Plugins\Scrobbler\Trakt\TraktPlugin;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettingsRepository;
use Phlix\Plugins\Scrobbler\Trakt\SodiumTokenCipher;
use Phlix\Tests\Unit\Plugins\Scrobbler\Trakt\Support\RawSettingsSeam;
use Phlix\Tests\Unit\Plugins\Scrobbler\Trakt\Support\TraktTestCase;
use Phlix\Shared\Events\Playback\PlaybackPaused;
use Phlix\Shared\Events\Playback\PlaybackResumed;
use Phlix\Shared\Events\Playback\PlaybackStarted;
use Phlix\Shared\Events\Playback\PlaybackStopped;
use Phlix\Shared\Plugin\ConfigurableInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Workerman\Timer;

final class TraktPluginTest extends TraktTestCase
{
    use RawSettingsSeam;

    /**
     * TRAKT_* names quarantined for the phlix-trakt-003 env-tier pins
     * (see setUp/tearDown); TRAKT_SYNC_INTERVAL is cleared for hygiene.
     *
     * @var list<string>
     */
    private const QUARANTINED_ENV_NAMES = [
        'TRAKT_CLIENT_ID',
        'TRAKT_CLIENT_SECRET',
        'TRAKT_REDIRECT_URI',
        'TRAKT_TOKEN_ENCRYPTION_KEY',
        'TRAKT_SYNC_INTERVAL',
    ];

    /**
     * Values captured before quarantine, replayed verbatim on teardown.
     *
     * @var array<string, string|false>
     */
    private array $envSnapshot = [];

    public function testSubscribedEventsReturnsExpectedEvents(): void
    {
        $plugin = new TraktPlugin(new TraktSettings(), new NullLogger());

        $events = $plugin->subscribedEvents();

        $this->assertArrayHasKey(PlaybackStarted::class, $events);
        $this->assertArrayHasKey(PlaybackStopped::class, $events);
        $this->assertArrayHasKey(PlaybackPaused::class, $events);
        $this->assertArrayHasKey(PlaybackResumed::class, $events);
        $this->assertSame('onPlaybackStarted', $events[PlaybackStarted::class]);
        $this->assertSame('onPlaybackStopped', $events[PlaybackStopped::class]);
        $this->assertSame('onPlaybackPaused', $events[PlaybackPaused::class]);
        $this->assertSame('onPlaybackResumed', $events[PlaybackResumed::class]);
    }

    /**
     * subscribedEvents() must be an exact bijection with the handler methods:
     * the event set is EXACTLY the four host-dispatched playback events, every
     * subscribed handler EXISTS and is public, and each handler's single
     * parameter is type-hinted to the very event class it is mapped from (no
     * event without a handler, no handler subscribed to the wrong event).
     *
     * This locks the resolved "4-events" answer (Trakt's 3-state protocol:
     * start/pause/stop + resume→start, mapped onto the four events the host
     * fires from PlaybackController) and guards against the stale "2-event"
     * shape that the server-embedded copy still carries.
     */
    public function testSubscribedEventsFormBijectionWithHandlers(): void
    {
        $plugin = new TraktPlugin(new TraktSettings(), new NullLogger());
        $events = $plugin->subscribedEvents();

        $expected = [
            PlaybackStarted::class => 'onPlaybackStarted',
            PlaybackPaused::class => 'onPlaybackPaused',
            PlaybackResumed::class => 'onPlaybackResumed',
            PlaybackStopped::class => 'onPlaybackStopped',
        ];

        // Exact key set — no event without a handler, no extra event.
        $this->assertEqualsCanonicalizing(array_keys($expected), array_keys($events));

        $reflection = new \ReflectionObject($plugin);
        foreach ($events as $eventClass => $handler) {
            $this->assertIsString($handler);
            $this->assertSame($expected[$eventClass], $handler, "wrong handler for {$eventClass}");

            // Handler must exist and be public.
            $this->assertTrue($reflection->hasMethod($handler), "missing handler {$handler}");
            $method = $reflection->getMethod($handler);
            $this->assertTrue($method->isPublic(), "handler {$handler} not public");

            // Handler's single parameter must be typed to the mapped event class.
            $params = $method->getParameters();
            $this->assertCount(1, $params, "handler {$handler} must take exactly one arg");
            $type = $params[0]->getType();
            $this->assertInstanceOf(\ReflectionNamedType::class, $type);
            $this->assertSame($eventClass, $type->getName(), "handler {$handler} typed to wrong event");
        }
    }

    /**
     * The boot-safe WIRE step must perform NO network/token I/O. onEnable()
     * resolves host services + constructs the API client + arms the sync timer,
     * but must never hit Trakt (no scrobble, no token refresh, no history pull).
     *
     * We inject a FakeTraktApi (which counts every network call) and a fresh
     * connected settings profile whose token is EXPIRED — the strongest trap,
     * because a careless onEnable that eagerly refreshed the token would flip a
     * counter here. After onEnable() every network counter must still be zero.
     */
    public function testOnEnableDoesNoBlockingIo(): void
    {
        $api = new FakeTraktApi();

        $settings = new TraktSettings(
            accessToken: 'old-access',
            refreshToken: 'old-refresh',
            expiresAt: time() - 3600, // expired: tempts an eager refresh
            syncEnabled: true,
            username: 'testuser',
        );

        $plugin = new TraktPlugin($settings, new NullLogger(), $api, new RecordingSettingsRepository());

        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => null,
        ]);

        $plugin->onEnable($container);

        $this->assertSame(0, $api->refreshCalls, 'onEnable must not refresh the OAuth token');
        $this->assertSame(0, $api->scrobbleStartCalls, 'onEnable must not scrobble');
        $this->assertSame(0, $api->scrobbleStopCalls, 'onEnable must not scrobble');
        $this->assertSame(0, $api->scrobblePauseCalls, 'onEnable must not scrobble');
    }

    public function testImplementsConfigurableInterface(): void
    {
        $plugin = new TraktPlugin(new TraktSettings(), new NullLogger());

        $this->assertInstanceOf(ConfigurableInterface::class, $plugin);
    }

    public function testConfigureStoresSettings(): void
    {
        $plugin = new TraktPlugin(new TraktSettings(), new NullLogger());

        $plugin->configure([
            'enabled' => true,
            'access_token' => 'test-access',
            'refresh_token' => 'test-refresh',
            'username' => 'testuser',
            'scrobble_enabled' => true,
        ]);

        $settings = $this->rawSettings($plugin);
        $this->assertSame('testuser', $settings->username);
        $this->assertSame('test-access', $settings->accessToken);
    }

    public function testGetSettingsReturnsCurrentSettings(): void
    {
        $settings = new TraktSettings(
            accessToken: 'stored-access',
            refreshToken: 'stored-refresh',
            username: 'storeduser'
        );
        $plugin = new TraktPlugin($settings, new NullLogger());

        $result = $this->rawSettings($plugin);

        $this->assertSame('stored-access', $result->accessToken);
        $this->assertSame('stored-refresh', $result->refreshToken);
        $this->assertSame('storeduser', $result->username);
    }

    public function testSetAccessToken(): void
    {
        $plugin = new TraktPlugin(new TraktSettings(), new NullLogger());

        $plugin->setAccessToken('new-access-token');

        $settings = $this->rawSettings($plugin);
        $this->assertSame('new-access-token', $settings->accessToken);
    }

    public function testSetRefreshToken(): void
    {
        $plugin = new TraktPlugin(new TraktSettings(), new NullLogger());

        $plugin->setRefreshToken('new-refresh-token');

        $settings = $this->rawSettings($plugin);
        $this->assertSame('new-refresh-token', $settings->refreshToken);
    }

    public function testDefaultSettingsHaveSensibleDefaults(): void
    {
        $plugin = new TraktPlugin(new TraktSettings(), new NullLogger());

        $settings = $this->rawSettings($plugin);

        $this->assertTrue($settings->syncEnabled);
        $this->assertSame(30, $settings->syncIntervalMinutes);
        $this->assertTrue($settings->scrobbleEnabled);
    }

    public function testConfigureWithDisabledScrobble(): void
    {
        $plugin = new TraktPlugin(new TraktSettings(), new NullLogger());

        $plugin->configure([
            'enabled' => true,
            'access_token' => 'test-access',
            'refresh_token' => 'test-refresh',
            'username' => 'testuser',
            'scrobble_enabled' => false,
        ]);

        $settings = $this->rawSettings($plugin);
        $this->assertFalse($settings->scrobbleEnabled);
    }

    public function testConfigureWithDisabledSync(): void
    {
        $plugin = new TraktPlugin(new TraktSettings(), new NullLogger());

        $plugin->configure([
            'enabled' => true,
            'access_token' => 'test-access',
            'refresh_token' => 'test-refresh',
            'username' => 'testuser',
            'sync_enabled' => false,
        ]);

        $settings = $this->rawSettings($plugin);
        $this->assertFalse($settings->syncEnabled);
    }

    /**
     * PG-126 (review trakt__srphp #2 [Major]): the host's PluginLoader
     * delivers configure() BEFORE onEnable() (phlix-server
     * src/Plugins/PluginLoader.php, "Deliver the persisted settings to the
     * plugin BEFORE onEnable()"), but the token cipher is only resolved
     * INSIDE onEnable() — so the boot hydration ran with a null cipher and
     * the at-rest envelopes stayed verbatim in settings->accessToken.
     * Nothing re-hydrated after the cipher arrived, and the
     * TokenDecryptionFailedException guard in configure() can never fire
     * for the container-resolved cipher (no cipher, no exception) — every
     * later Bearer call loops the envelope into 400/401s.
     *
     * The pre-fix suite hid the hole by injecting the cipher through the
     * constructor — a seam production never uses. This test drives the REAL
     * loader order with NO constructor cipher.
     */
    public function testTokensAreDecryptedWhenTheCipherResolvesAfterConfigure(): void
    {
        $cipher = new RecordingCipher();

        $storage = (new TraktSettings(
            accessToken: 'boot-access',
            refreshToken: 'boot-refresh',
            expiresAt: time() + 3600,
            username: 'testuser',
        ))->toStorageArray($cipher);

        // The persisted payload must be ciphertext, else the fixture proves nothing.
        $this->assertSame('ENC(' . base64_encode('boot-access') . ')', $storage['access_token']);

        $plugin = new TraktPlugin(logger: new NullLogger());
        $plugin->configure(['enabled' => true] + $storage);

        // Before onEnable the cipher is null by loader design: the envelope is
        // all the plugin can hold at this point (verbatim — that alone is not
        // the bug; the bug is that it stayed this way).
        $this->assertStringStartsWith('ENC(', (string) $this->rawSettings($plugin)->accessToken);

        // The host resolves the cipher exactly here — after configure() ran.
        $plugin->onEnable(new StubContainer([TokenCipher::class => $cipher]));

        $settings = $this->rawSettings($plugin);
        $this->assertSame(
            'boot-access',
            $settings->accessToken,
            'tokens hydrated while the cipher was still null must be re-read through the resolved cipher'
        );
        $this->assertSame('boot-refresh', $settings->refreshToken);
        $this->assertTrue($settings->isConfigured(), 'the account must read as linked, not as an envelope');
    }

    /**
     * PG-126 companion law: re-hydration must NOT resurrect stale
     * configure() input over settings injected directly (constructor seam,
     * or a configure() call that never happened). onEnable() without a
     * preceding configure() leaves the injected settings untouched.
     */
    public function testOnEnableWithoutConfigureKeepsConstructorSettingsUntouched(): void
    {
        $cipher = new RecordingCipher();
        $plugin = new TraktPlugin(
            settings: new TraktSettings(
                accessToken: 'injected-access',
                refreshToken: 'injected-refresh',
                username: 'testuser',
            ),
            logger: new NullLogger(),
        );

        $plugin->onEnable(new StubContainer([TokenCipher::class => $cipher]));

        $this->assertSame('injected-access', $this->rawSettings($plugin)->accessToken);
        $this->assertSame('injected-refresh', $this->rawSettings($plugin)->refreshToken);
    }

    /**
     * M-TRAKT-20 (srphp m12): when configure() receives envelopes encrypted
     * under a DIFFERENT key (operator key rotation), the plugin must degrade
     * to UNCONNECTED — prefs survive, tokens are dropped so hasTokens() is
     * false and the reconnect gate applies — instead of riding the literal
     * 'v1:...' ciphertext as a Bearer token. No exception escapes configure.
     */
    public function testConfigureDegradesToUnconnectedOnUndecryptableEnvelope(): void
    {
        $oldKey = str_repeat("\x11", SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $newKey = str_repeat("\x22", SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $oldCipher = new SodiumTokenCipher($oldKey);

        $plugin = new TraktPlugin(
            settings: new TraktSettings(),
            logger: new NullLogger(),
            tokenCipher: new SodiumTokenCipher($newKey),
        );

        $plugin->configure([
            'enabled' => true,
            'access_token' => $oldCipher->encrypt('rotated-out-access'),
            'refresh_token' => $oldCipher->encrypt('rotated-out-refresh'),
            'username' => 'stale-user',
            'sync_enabled' => false,
        ]);

        $settings = $this->rawSettings($plugin);
        $this->assertFalse($settings->hasTokens(), 'undecryptable envelopes must not count as token custody');
        $this->assertFalse($settings->isConfigured(), 'the account must read as needing a fresh link');
        $this->assertNull($settings->accessToken);
        $this->assertNull($settings->expiresAt);
        // The non-custody preferences survive the degrade untouched:
        $this->assertFalse($settings->syncEnabled);
        $this->assertSame('stale-user', $settings->username);
    }

    /**
     * S-trakt-014 (finding trakt-014): the twin of the corruption arm above —
     * storage holds `v1:` envelopes but NO cipher resolved (key removed or
     * never configured). The verbatim pass-through used to hydrate the
     * literal envelope string as the bearer token, so every scrobble rode
     * 'v1:...' in an Authorization header and bounced 401 forever. The pair
     * must drop and the degrade be loud, exactly like the corruption arm:
     * prefs survive, hasTokens() is false, the reconnect gate applies, and
     * no exception escapes configure().
     *
     * Review r1 [major] cure: the loud report must NOT fire during the
     * configure() pass. On the shipped host the cipher is resolved only
     * inside onEnable() (PG-126), so a null cipher at configure() time is the
     * NORMAL boot shape — erroring there told every correctly configured
     * encrypted install to re-link on each start, one pass before the cipher
     * decrypted the pair fine. The drop still happens at configure() (a
     * sealed envelope is never a bearer token), but the alarm is held until
     * cipher resolution has actually failed, and is then raised by
     * resolveTokenCipher() during onEnable().
     */
    public function testSealedPairDropsQuietlyAtConfigureAndIsLoudOnlyAfterCipherResolutionFails(): void
    {
        $cipher = new SodiumTokenCipher(str_repeat("\x33", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $stored = [
            'enabled' => true,
            'access_token' => $cipher->encrypt('sealed-access'),
            'refresh_token' => $cipher->encrypt('sealed-refresh'),
            'expires_at' => time() + 3600,
            'username' => 'hana',
            'sync_enabled' => false,
        ];
        $logger = new CapturingLogger();

        // Boot shape the finding is about: cipher-less plugin, envelope storage.
        $plugin = new TraktPlugin(new TraktSettings(), $logger, new FakeTraktApi(), null, null);
        $plugin->configure($stored);

        $settings = $this->rawSettings($plugin);
        $this->assertNull(
            $settings->accessToken,
            'a sealed envelope with no key to open it is not a bearer token',
        );
        $this->assertNull($settings->refreshToken);
        $this->assertFalse($settings->hasTokens(), 'the dropped pair must not read as custody');
        $this->assertFalse($settings->isConfigured(), 'the account must read as needing a fresh link');
        $this->assertFalse($plugin->getSettingsForSpa()['has_tokens']);
        // PG-131 (review r1 minor): the expiry drops with the pair, so the SPA
        // cannot show a live clock beside has_tokens: false.
        $this->assertNull($settings->expiresAt);
        $this->assertNull($plugin->getSettingsForSpa()['token_expires_at']);
        // The non-custody preferences survive the degrade untouched:
        $this->assertFalse($settings->syncEnabled);
        $this->assertSame('hana', $settings->username);
        $this->assertFalse(
            $logger->hasErrorContaining('no token cipher'),
            'the configure() pass is the normal boot shape: the drop is silent there',
        );

        // The cipher resolves (and fails to resolve) only inside onEnable().
        // The capture logger must ride the container: wireServices() swaps a
        // NullLogger-descendant (CapturingLogger is one) for the container's
        // LoggerInterface, so an unregistered id would clobber the capture
        // (house pattern, cf. the overlay wiring pins below).
        $plugin->onEnable(new StubContainer([
            \Psr\Log\LoggerInterface::class => $logger,
        ]));

        $this->assertTrue(
            $logger->hasErrorContaining('no token cipher'),
            'the cipher-null drop is loud (ERROR) once resolution has actually failed',
        );
        $this->assertFalse(
            $logger->hasWarningContaining('keeps storing OAuth tokens unencrypted'),
            'the sealed-pair ERROR replaces the plaintext-downgrade warning, it does not join it',
        );
    }

    /**
     * Review r1 [major] false-alarm half: a correctly configured encrypted
     * install must boot SILENTLY about cipher-null. The host delivers
     * configure() before onEnable(), so the pair is dropped on the first pass
     * and restored by the cipher pass — no ERROR may name a re-link the
     * install does not need.
     */
    public function testHealthyCipherBootNeverWarnsOfAMissingCipher(): void
    {
        $key = str_repeat("\x44", SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $cipher = new SodiumTokenCipher($key);
        $stored = [
            'enabled' => true,
            'access_token' => $cipher->encrypt('healthy-access'),
            'refresh_token' => $cipher->encrypt('healthy-refresh'),
            'expires_at' => time() + 3600,
            'username' => 'hana',
        ];
        $logger = new CapturingLogger();

        $plugin = new TraktPlugin(new TraktSettings(), $logger, new FakeTraktApi(), null, null);
        $plugin->configure($stored);

        // The host resolves the cipher exactly here — after configure() ran.
        // Logger rides the container (see the cipher-null pin above).
        $plugin->onEnable(new StubContainer([
            TokenCipher::class => $cipher,
            \Psr\Log\LoggerInterface::class => $logger,
        ]));

        $settings = $this->rawSettings($plugin);
        $this->assertSame('healthy-access', $settings->accessToken);
        $this->assertSame('healthy-refresh', $settings->refreshToken);
        $this->assertTrue($settings->hasTokens(), 'the cipher pass restores the pair configure() had to drop');
        $this->assertFalse(
            $logger->hasErrorContaining('no token cipher'),
            'a healthy encrypted install must not be told to re-link',
        );
    }

    /**
     * S-trakt-014 companion arm: legacy PLAINTEXT storage with no cipher
     * still hydrates verbatim — the pass-through law the upgrade path leans
     * on survives the envelope drop. A plaintext row must also never trip
     * the sealed-pair ERROR; it gets the ordinary no-key warning instead.
     */
    public function testConfigureKeepsLegacyPlaintextWhenNoCipherIsAvailable(): void
    {
        $stored = [
            'enabled' => true,
            'access_token' => 'legacy-access',
            'refresh_token' => 'legacy-refresh',
            'expires_at' => time() + 3600,
            'username' => 'ivy',
        ];
        $logger = new CapturingLogger();

        $plugin = new TraktPlugin(new TraktSettings(), $logger, new FakeTraktApi(), null, null);
        $plugin->configure($stored);

        $settings = $this->rawSettings($plugin);
        $this->assertSame('legacy-access', $settings->accessToken);
        $this->assertSame('legacy-refresh', $settings->refreshToken);
        $this->assertTrue($settings->hasTokens());
        $this->assertFalse(
            $logger->hasErrorContaining('no token cipher'),
            'a plaintext row must not trigger the envelope-drop error',
        );

        // Same posture through the real boot order: the plaintext row keeps
        // the plaintext-downgrade warning, never the sealed-pair ERROR.
        // Logger rides the container (see the cipher-null pin above).
        $plugin->onEnable(new StubContainer([
            \Psr\Log\LoggerInterface::class => $logger,
        ]));
        $this->assertFalse($logger->hasErrorContaining('no token cipher'));
        $this->assertTrue($logger->hasWarningContaining('keeps storing OAuth tokens unencrypted'));
    }

    // --- unlink revoke (S-trakt-053, finding trakt-064) ----------------------

    /**
     * The host clears tokens by re-delivering a tokenless document through
     * configure(); the plugin must hand the credential it just dropped to a
     * best-effort upstream revoke, preferring the refresh token (revoking
     * it ends the whole grant).
     */
    public function testUnlinkDeliveryRevokesGrantUpstream(): void
    {
        $api = new FakeTraktApi();
        $plugin = new TraktPlugin(
            new TraktSettings(accessToken: 'live-access', refreshToken: 'live-refresh', username: 'u'),
            new NullLogger(),
            $api,
        );

        $plugin->configure(['enabled' => true]);

        $this->assertSame(1, $api->revokeCalls);
        $this->assertSame('live-refresh', $api->lastRevokeToken);
    }

    /**
     * Both arms, failure half: a throwing revoke must NEVER block or
     * reverse the local unlink — hydration has already dropped the
     * credential, the failure is logged as a warning, and no exception
     * escapes configure().
     */
    public function testUnlinkRevokeFailureNeverBlocksLocalUnlink(): void
    {
        $api = new FakeTraktApi();
        $api->throwOnRevoke = true;
        $logger = new CapturingLogger();
        $plugin = new TraktPlugin(
            new TraktSettings(accessToken: 'live-access', refreshToken: 'live-refresh', username: 'u'),
            $logger,
            $api,
        );

        $plugin->configure(['enabled' => true]);

        $settings = $this->rawSettings($plugin);
        $this->assertFalse($settings->hasTokens(), 'the local unlink stands regardless of the revoke outcome');
        $this->assertSame(1, $api->revokeCalls, 'the revoke was attempted exactly once');
        $this->assertTrue(
            $logger->hasWarningContaining('unlink revoke failed'),
            'the failed revoke is logged loudly'
        );
    }

    /**
     * A half-link that only ever held an access token revokes that instead
     * (best-effort beats silence; Trakt ends the presented token).
     */
    public function testUnlinkRevokesAccessTokenWhenRefreshTokenAbsent(): void
    {
        $api = new FakeTraktApi();
        $plugin = new TraktPlugin(
            new TraktSettings(accessToken: 'live-access', refreshToken: null, username: 'u'),
            new NullLogger(),
            $api,
        );

        $plugin->configure(['enabled' => true]);

        $this->assertSame(1, $api->revokeCalls);
        $this->assertSame('live-access', $api->lastRevokeToken);
    }

    /**
     * A fresh install's first tokenless configure() is not an unlink —
     * nothing was ever held, nothing is revoked.
     */
    public function testTokenlessConfigureOnFreshInstallNeverRevokes(): void
    {
        $api = new FakeTraktApi();
        $plugin = new TraktPlugin(new TraktSettings(), new NullLogger(), $api);

        $plugin->configure(['enabled' => true]);

        $this->assertSame(0, $api->revokeCalls);
    }

    /**
     * A re-save that KEEPS the tokens is not an unlink either: the revoke
     * must fire only on the credential-bearing → credential-less edge.
     */
    public function testReSaveWithTokensNeverRevokes(): void
    {
        $api = new FakeTraktApi();
        $plugin = new TraktPlugin(
            new TraktSettings(accessToken: 'live-access', refreshToken: 'live-refresh', username: 'u'),
            new NullLogger(),
            $api,
        );

        $plugin->configure([
            'enabled' => true,
            'access_token' => 'live-access',
            'refresh_token' => 'live-refresh',
            'username' => 'u',
            'sync_interval_minutes' => 60,
        ]);

        $this->assertSame(0, $api->revokeCalls);
    }

    /**
     * No API client (operator config never supplied credentials): the
     * unlink still stands, and the impossibility of revoking is named —
     * the credential staying live upstream is a privacy fact the
     * operator must be told, not a silent gap.
     */
    public function testUnlinkWithoutApiClientLogsWarningNotCrash(): void
    {
        $logger = new CapturingLogger();
        $plugin = new TraktPlugin(
            new TraktSettings(accessToken: 'live-access', refreshToken: 'live-refresh', username: 'u'),
            $logger,
            // no api injected — the production initApi never ran
        );

        $plugin->configure(['enabled' => true]);

        $settings = $this->rawSettings($plugin);
        $this->assertFalse($settings->hasTokens());
        $this->assertTrue(
            $logger->hasWarningContaining('no API client is available to revoke'),
            'the un-revocable posture is logged'
        );
    }

    /**
     * The unlink revoke rides its OWN short-budget transport (acceptance:
     * "short timeout"): initApi must wire an HttpClient capped at
     * REVOKE_TIMEOUT_SEC as the TraktApi revoke leg, distinct from the
     * general 15 s transport.
     */
    public function testInitApiWiresShortBudgetRevokeTransport(): void
    {
        $plugin = new TraktPlugin(new TraktSettings(), new NullLogger());

        $init = new ReflectionMethod(TraktPlugin::class, 'initApi');
        $init->setAccessible(true);
        $init->invoke($plugin, ['client_id' => 'cid', 'client_secret' => 'csecret']);

        $apiProp = new ReflectionClass(TraktPlugin::class);
        $api = $apiProp->getProperty('api')->getValue($plugin);
        $this->assertInstanceOf(TraktApi::class, $api);

        $revokeHttp = (new ReflectionClass(TraktApi::class))->getProperty('revokeHttp')->getValue($api);
        $this->assertInstanceOf(HttpClient::class, $revokeHttp, 'the revoke leg is a real transport');

        $generalHttp = (new ReflectionClass(TraktApi::class))->getProperty('http')->getValue($api);
        $this->assertNotSame($revokeHttp, $generalHttp, 'the revoke leg is its own client');

        $timeout = (new ReflectionClass(HttpClient::class))->getProperty('timeout')->getValue($revokeHttp);
        $expected = (new ReflectionClass(TraktPlugin::class))->getConstant('REVOKE_TIMEOUT_SEC');
        $this->assertSame($expected, $timeout, 'the revoke transport is capped at the short budget');
        $this->assertLessThan(15, $expected, 'the revoke budget is shorter than the default leg timeout');
    }

    // --- onDisable -----------------------------------------------------------

    public function testOnDisableClearsReferences(): void
    {
        $api = new FakeTraktApi();
        $plugin = new TraktPlugin(
            $this->freshSettings(),
            new NullLogger(),
            $api,
            new RecordingSettingsRepository(),
        );

        // Use reflection to set internal state before onDisable
        $ref = new \ReflectionClass($plugin);
        $itemRepoProp = $ref->getProperty('itemRepository');
        $itemRepoProp->setAccessible(true);
        $itemRepoProp->setValue($plugin, new FakeItemRepository());

        $watchHistProp = $ref->getProperty('watchHistory');
        $watchHistProp->setAccessible(true);
        $watchHistProp->setValue($plugin, new \Phlix\Auth\WatchHistory());

        $plugin->onDisable();

        $this->assertNull($itemRepoProp->getValue($plugin));
        $this->assertNull($watchHistProp->getValue($plugin));
    }

    // --- runScheduledSync ----------------------------------------------------

    public function testRunScheduledSyncDoesNothingWhenNotConfigured(): void
    {
        $api = new FakeTraktApi();
        $settings = new TraktSettings(
            accessToken: null,
            refreshToken: null,
            username: '', // not configured
            syncEnabled: true,
        );

        $plugin = new TraktPlugin($settings, new NullLogger(), $api);
        // Master switch ON: the missing credentials must be the sole reason the
        // tick skips (the gate below would also honour `enabled` — a false
        // master here would confound the cause this test pins).
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        // Use reflection to set internal collaborators for this test
        $ref = new \ReflectionClass($plugin);
        $apiProp = $ref->getProperty('api');
        $apiProp->setAccessible(true);
        $apiProp->setValue($plugin, $api);

        $watchHistProp = $ref->getProperty('watchHistory');
        $watchHistProp->setAccessible(true);
        $watchHistProp->setValue($plugin, new \Phlix\Auth\WatchHistory());

        $dbProp = $ref->getProperty('db');
        $dbProp->setAccessible(true);
        $dbProp->setValue($plugin, new \Workerman\MySQL\TestableConnection());

        // Use reflection to call runScheduledSync
        $method = $ref->getMethod('runScheduledSync');
        $method->setAccessible(true);
        $method->invoke($plugin);

        // No scrobble or refresh should happen when not configured
        $this->assertSame(0, $api->refreshCalls);
        $this->assertSame(0, $api->scrobbleStartCalls);
        $this->assertSame(0, $api->scrobbleStopCalls);
    }

    public function testRunScheduledSyncDoesNothingWhenSyncDisabled(): void
    {
        $api = new FakeTraktApi();
        $settings = new TraktSettings(
            accessToken: 'a',
            refreshToken: 'r',
            username: 'testuser',
            syncEnabled: false, // sync disabled
        );

        $plugin = new TraktPlugin($settings, new NullLogger(), $api);
        // Master switch ON: `sync_enabled = false` must be the sole blocker.
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        // Use reflection to set internal collaborators
        $ref = new \ReflectionClass($plugin);
        $apiProp = $ref->getProperty('api');
        $apiProp->setAccessible(true);
        $apiProp->setValue($plugin, $api);

        $watchHistProp = $ref->getProperty('watchHistory');
        $watchHistProp->setAccessible(true);
        $watchHistProp->setValue($plugin, new \Phlix\Auth\WatchHistory());

        $dbProp = $ref->getProperty('db');
        $dbProp->setAccessible(true);
        $dbProp->setValue($plugin, new \Workerman\MySQL\TestableConnection());

        $method = $ref->getMethod('runScheduledSync');
        $method->setAccessible(true);
        $method->invoke($plugin);

        $this->assertSame(0, $api->refreshCalls);
    }

    public function testRunScheduledSyncCallsHistorySyncOnConfiguredPlugin(): void
    {
        $api = new FakeTraktApi();
        $settings = new TraktSettings(
            accessToken: 'a',
            refreshToken: 'r',
            username: 'testuser',
            syncEnabled: true,
        );

        // Create a custom plugin that records makeHistorySync calls
        $seam = new RecordingHistorySync(
            $api,
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );
        $seam->returnValue = 5;

        $plugin = new SeamTraktPlugin($settings, new NullLogger(), $api, new RecordingSettingsRepository());
        // Production wiring order: the host delivers settings via configure()
        // (master ON here) before onEnable()/ticks ever run.
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));
        $plugin->historySyncSeam = $seam;

        $ref = new \ReflectionClass($plugin);
        $watchHistProp = $ref->getParentClass()->getProperty('watchHistory');
        $watchHistProp->setAccessible(true);
        $watchHistProp->setValue($plugin, new \Phlix\Auth\WatchHistory());

        $dbProp = $ref->getParentClass()->getProperty('db');
        $dbProp->setAccessible(true);
        $dbProp->setValue($plugin, new \Workerman\MySQL\TestableConnection());

        $method = $ref->getMethod('runScheduledSync');
        $method->setAccessible(true);
        $method->invoke($plugin);

        $this->assertSame('default', $seam->lastProfileId);
    }

    /**
     * MASTER SWITCH (review trakt__docmaint M1): a tick with the plugin's
     * `enabled` master off must NOT pull Trakt history, no matter how the
     * per-feature `sync_enabled` toggle and credentials read. The README
     * Settings table and plugin.json sell `enabled` as "Trakt scrobbling
     * and sync" on/off switch; the scheduled pull used to ignore it and kept
     * reconciling WatchHistory every tick with the switch off.
     *
     * Mutation-proven: reverting the `!$this->enabled` guard in
     * runScheduledSync() reddens this test (the seam records 'default').
     */
    public function testRunScheduledSyncSkipsPullWhenMasterSwitchOff(): void
    {
        $api = new FakeTraktApi();
        $settings = new TraktSettings(
            accessToken: 'a',
            refreshToken: 'r',
            username: 'testuser',
            syncEnabled: true, // per-feature sync ON — only the master blocks
        );

        $seam = new RecordingHistorySync(
            $api,
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );

        $plugin = new SeamTraktPlugin($settings, new NullLogger(), $api, new RecordingSettingsRepository());
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => false]));
        $plugin->historySyncSeam = $seam;

        $ref = new \ReflectionClass($plugin);
        $watchHistProp = $ref->getParentClass()->getProperty('watchHistory');
        $watchHistProp->setAccessible(true);
        $watchHistProp->setValue($plugin, new \Phlix\Auth\WatchHistory());

        $dbProp = $ref->getParentClass()->getProperty('db');
        $dbProp->setAccessible(true);
        $dbProp->setValue($plugin, new \Workerman\MySQL\TestableConnection());

        $method = $ref->getMethod('runScheduledSync');
        $method->setAccessible(true);
        $method->invoke($plugin);

        $this->assertSame('', $seam->lastProfileId, 'a tick with the master switch off must never reach the pull');
    }

    // --- B2: token-refresh wiring + persistence -----------------------------

    /**
     * (a) An expired token causes exactly ONE refresh on scrobble, and the
     * persisted settings carry the rotated tokens + a recomputed expires_at.
     */
    public function testScrobbleRefreshesExpiredTokenExactlyOnceAndPersists(): void
    {
        $repo = new RecordingSettingsRepository();
        $api = new FakeTraktApi();
        $api->refreshResult = [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];

        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: $repo,
            settings: $this->expiredSettings(),
        );

        $before = time();
        $plugin->onPlaybackStopped($this->stopEvent());
        // S-trakt-051: the stop legs ride a queued one-shot; drive the tick.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->refreshCalls, 'expected exactly one refresh');
        $this->assertSame(1, $api->scrobbleStopCalls, 'scrobble should still be submitted');

        $settings = $this->rawSettings($plugin);
        $this->assertSame('rotated-access', $settings->accessToken);
        $this->assertSame('rotated-refresh', $settings->refreshToken);
        $this->assertNotNull($settings->expiresAt);
        $this->assertGreaterThanOrEqual($before + 7200, $settings->expiresAt);

        // (c) the persistence writer was invoked with the rotated token map.
        $this->assertNotEmpty($repo->saved, 'persistence writer must be invoked');
        $last = $repo->saved[count($repo->saved) - 1];
        $this->assertSame('rotated-access', $last['access_token']);
        $this->assertSame('rotated-refresh', $last['refresh_token']);
        $this->assertSame($settings->expiresAt, $last['expires_at']);
    }

    /**
     * A fresh (non-expired) token must NOT trigger a refresh before scrobble.
     */
    public function testFreshTokenDoesNotRefreshBeforeScrobble(): void
    {
        $repo = new RecordingSettingsRepository();
        $api = new FakeTraktApi();

        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: $repo,
            settings: $this->freshSettings(),
        );

        $plugin->onPlaybackStarted($this->startEvent());
        // S-trakt-051: the scrobble rides a queued one-shot; drive the tick.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(0, $api->refreshCalls, 'fresh token must not refresh');
        $this->assertSame(1, $api->scrobbleStartCalls);
        $this->assertSame([], $repo->saved, 'no token rotation, so nothing persisted');
    }

    /**
     * (b) A 401 on the first scrobble triggers a refresh + a SINGLE retry.
     */
    public function testAuthFailureTriggersRefreshAndSingleRetry(): void
    {
        $repo = new RecordingSettingsRepository();
        $api = new FakeTraktApi();
        $api->throwAuthOnFirstScrobble = true;
        $api->refreshResult = [
            'access_token' => 'recovered-access',
            'refresh_token' => 'recovered-refresh',
            'expires_in' => 3600,
        ];

        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: $repo,
            settings: $this->freshSettings(),
        );

        $plugin->onPlaybackStopped($this->stopEvent());
        // S-trakt-051: the 401→refresh→retry ceremony rides the queued stop
        // arm; drive the tick before measuring the legs.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->refreshCalls, 'one refresh after the 401');
        $this->assertSame(2, $api->scrobbleStopCalls, 'first call (401) + exactly one retry');

        $settings = $this->rawSettings($plugin);
        $this->assertSame('recovered-access', $settings->accessToken);
        $this->assertSame('recovered-refresh', $settings->refreshToken);

        // The retry used the rotated access token.
        $this->assertSame('recovered-access', $api->lastScrobbleToken);

        // The rotated tokens were persisted.
        $this->assertNotEmpty($repo->saved);
        $last = $repo->saved[count($repo->saved) - 1];
        $this->assertSame('recovered-access', $last['access_token']);
    }

    /**
     * trakt-019 (S-trakt-019): a refresh reply whose access_token is longer
     * than the ingest ceiling (4096 bytes) is rejected WHOLE — the previous
     * pair stands, the rejection is logged (naming the field, never echoing
     * the credential), the reply's expires_in never re-stamps the kept pair,
     * and nothing persists. The refusal behaves like a failed exchange: the
     * cooldown is armed, so the next event defers instead of re-paying the
     * doomed POST.
     */
    public function testOverlongAccessTokenInRefreshReplyKeepsOldPairAndLogs(): void
    {
        $repo = new RecordingSettingsRepository();
        $logger = new CapturingLogger();
        $api = new FakeTraktApi();
        $poison = str_repeat('a', 4097);
        $api->refreshResult = [
            'access_token' => $poison,
            'refresh_token' => 'poison-refresh',
            'expires_in' => 7200,
        ];

        $settings = $this->expiredSettings();
        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: $repo,
            settings: $settings,
            logger: $logger,
        );

        $plugin->onPlaybackStopped($this->stopEvent());
        // S-trakt-051: drive the queued stop arm — the exchange and the PG-132
        // skip both run inside it.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->refreshCalls, 'the exchange is attempted once');
        $this->assertSame(0, $api->scrobbleStopCalls, 'the refused rotation leaves the credential expired: PG-132 skip');

        $after = $this->rawSettings($plugin);
        $this->assertSame('old-access', $after->accessToken, 'the poisoned reply must not displace the stored access token');
        $this->assertSame('old-refresh', $after->refreshToken, 'the triplet moves as one unit: the whole reply is refused');
        $this->assertSame($settings->expiresAt, $after->expiresAt, 'the borrowed expires_in must not re-stamp the kept pair');
        $this->assertSame([], $repo->saved, 'nothing rotated, so nothing is persisted');

        $this->assertSame(
            1,
            count(array_filter(
                $logger->warnings,
                static fn (string $m): bool => str_contains($m, 'unusable access_token')
            )),
            'the rejection is logged once, naming the field'
        );
        foreach ($logger->warnings as $message) {
            $this->assertStringNotContainsString('aaaa', $message, 'the rejected credential is never echoed');
        }

        $plugin->onPlaybackStopped($this->stopEvent());
        // S-trakt-051: the second stop arms again; the tick runs it so the
        // cooldown gate (checked inside the arm) is actually exercised — no
        // second exchange is paid for the doomed credential.
        $this->assertSame(1, Timer::tick());
        $this->assertSame(1, $api->refreshCalls, 'the refusal arms the refresh cooldown');
    }

    /**
     * trakt-019 (S-trakt-019): CR/LF in a token field — the request-splitting
     * family the transport guard exists for — rejects the reply whole. A
     * clean access_token in the same reply does NOT rescue it: half-adopting
     * a poisoned rotation would custody a mismatched pair (PG-131).
     */
    public function testControlByteTokenInRefreshReplyKeepsOldPairAndLogs(): void
    {
        $repo = new RecordingSettingsRepository();
        $logger = new CapturingLogger();
        $api = new FakeTraktApi();
        $api->refreshResult = [
            'access_token' => 'clean-access',
            'refresh_token' => "evil\r\nrefresh",
            'expires_in' => 7200,
        ];

        $settings = $this->expiredSettings();
        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: $repo,
            settings: $settings,
            logger: $logger,
        );

        $plugin->onPlaybackStopped($this->stopEvent());
        // S-trakt-051: the exchange + rejection happen inside the queued arm.
        $this->assertSame(1, Timer::tick());

        $after = $this->rawSettings($plugin);
        $this->assertSame('old-access', $after->accessToken, 'no part of a poisoned reply enters custody');
        $this->assertSame('old-refresh', $after->refreshToken, 'the CR/LF token never reaches storage');
        $this->assertSame($settings->expiresAt, $after->expiresAt);
        $this->assertSame([], $repo->saved);

        $this->assertSame(
            1,
            count(array_filter(
                $logger->warnings,
                static fn (string $m): bool => str_contains($m, 'unusable refresh_token')
            )),
            'the rejection names the offending field'
        );
        foreach ($logger->warnings as $message) {
            $this->assertStringNotContainsString('evil', $message, 'the rejected credential is never echoed');
        }
    }

    /**
     * trakt-019 (S-trakt-019) boundary honesty: exactly 4096 clean bytes is
     * ACCEPTED. With the "Bearer " framing that rides 4103 bytes — far
     * inside HttpClient::MAX_HEADER_VALUE_LENGTH (8192) — so a legal long
     * token can never trip assertSafeRequestHeaders() on a later call; that
     * is the permanent-wedge half of the acceptance, proven by the bound
     * sitting strictly below the transport ceiling.
     */
    public function testFourThousandNinetySixByteTokenIsAcceptedAtIngest(): void
    {
        $repo = new RecordingSettingsRepository();
        $logger = new CapturingLogger();
        $api = new FakeTraktApi();
        $long = str_repeat('a', 4096);
        $api->refreshResult = [
            'access_token' => $long,
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];

        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: $repo,
            settings: $this->expiredSettings(),
            logger: $logger,
        );

        $plugin->onPlaybackStopped($this->stopEvent());
        // S-trakt-051: rotation + persist ride the queued stop arm.
        $this->assertSame(1, Timer::tick());

        $after = $this->rawSettings($plugin);
        $this->assertSame($long, $after->accessToken, 'the 4096-byte boundary passes ingest');
        $this->assertSame('rotated-refresh', $after->refreshToken);
        $this->assertNotEmpty($repo->saved, 'the rotation persists normally');
        foreach ($logger->warnings as $message) {
            $this->assertStringNotContainsString('unusable', $message, 'a legal reply logs no rejection');
        }
    }

    /**
     * trakt-019 (S-trakt-019): the reactive half — a poisoned reply to the
     * 401-driven refresh keeps the old pair and skips the retry (no doomed
     * second request rides a dead token). The credential at rest stays
     * header-legal, which is the whole point: assertSafeRequestHeaders()
     * can never fire as a permanent wedge because the poison was refused
     * at ingest, before custody.
     */
    public function testPoisonedReactiveRefreshKeepsOldPairAndSkipsRetry(): void
    {
        $repo = new RecordingSettingsRepository();
        $logger = new CapturingLogger();
        $api = new FakeTraktApi();
        $api->throwAuthOnFirstScrobble = true;
        $api->refreshResult = [
            'access_token' => "bad\taccess",
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 3600,
        ];

        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: $repo,
            settings: $this->freshSettings(),
            logger: $logger,
        );

        $plugin->onPlaybackStopped($this->stopEvent());
        // S-trakt-051: the 401→reactive-refresh→skip-retry path rides the arm.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->refreshCalls, 'one exchange after the 401');
        $this->assertSame(1, $api->scrobbleStopCalls, 'the refused rotation skips the retry');

        $after = $this->rawSettings($plugin);
        $this->assertSame('fresh-access', $after->accessToken, 'the old pair stands');
        $this->assertSame('fresh-refresh', $after->refreshToken);
        $this->assertSame([], $repo->saved);

        $this->assertSame(
            1,
            count(array_filter(
                $logger->warnings,
                static fn (string $m): bool => str_contains($m, 'unusable access_token')
            )),
            'the reactive rejection is logged too'
        );
    }

    /**
     * (d) PG-139 flipped the old law this test used to pin: without a
     * persistence writer the refresh is now REFUSED before the exchange —
     * Trakt one-time-rotates the refresh token, so rotating into memory
     * that cannot persist destroys the link at next boot. On the stop
     * path that means no exchange call, no scrobble (the PG-132 early
     * return), and the stored credential left byte-identical.
     */
    public function testRefreshWithoutPersistenceWriterIsDeclinedToPreserveTheCredential(): void
    {
        $api = new FakeTraktApi();
        $api->refreshResult = [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];

        // No repository injected.
        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: null,
            settings: $this->expiredSettings(),
        );

        $plugin->onPlaybackStopped($this->stopEvent());

        $this->assertSame(0, $api->refreshCalls, 'custody gate refuses the exchange without a writer');
        $this->assertSame(0, $api->scrobbleStopCalls, 'declined credential short-circuits the scrobble');

        $settings = $this->rawSettings($plugin);
        $this->assertSame('old-access', $settings->accessToken);
        $this->assertSame('old-refresh', $settings->refreshToken);
    }

    /**
     * setAccessToken / setRefreshToken route the rebuilt settings through the
     * SAME persist call (Q3 consolidation) so they are no longer dropped.
     */
    public function testSetTokensPersistThroughRepository(): void
    {
        $repo = new RecordingSettingsRepository();
        $plugin = new TraktPlugin(
            new TraktSettings(accessToken: 'a', refreshToken: 'r', username: 'u'),
            new NullLogger(),
            new FakeTraktApi(),
            $repo,
        );

        $plugin->setAccessToken('manual-access');
        $plugin->setRefreshToken('manual-refresh');

        $this->assertCount(2, $repo->saved);
        $this->assertSame('manual-access', $repo->saved[0]['access_token']);
        $this->assertSame('manual-refresh', $repo->saved[1]['refresh_token']);
        $this->assertSame('manual-access', $repo->saved[1]['access_token']);
    }

    /**
     * PG-139 (review trakt__srphp m19): a refresh cycle against a null
     * settings writer burned its own credential. Trakt ONE-TIME rotates
     * the refresh token per exchange; without a writer the rotated pair
     * lived only in process memory, so the next boot resurrected the
     * EXPIRED pair from storage — a dead link that no log ever named.
     * The missing writer is now a hard precondition once the plugin is
     * linked: the exchange is REFUSED before it can strand a credential.
     * On the parent this test is RED on both arms: the exchange happens
     * (refreshCalls 1) and ensureFreshToken returns true.
     */
    public function testTokenRotationIsRefusedWhenRotatedTokensCannotBePersisted(): void
    {
        $api = new FakeTraktApi();

        $plugin = new TraktPlugin($this->expiredSettings(), new NullLogger(), $api, null);

        $this->assertFalse(
            $plugin->ensureFreshToken(),
            'PG-139: without a settings writer a linked plugin must not rotate into oblivion',
        );
        $this->assertSame(
            0,
            $api->refreshCalls,
            'PG-139: the exchange must be refused BEFORE burning the one-time refresh token',
        );
    }

    /**
     * PG-139 invariant pin (green on both sides): with a writer bound,
     * rotation works exactly as before — the precondition gates custody
     * loss, not the refresh itself.
     */
    public function testTokenRotationStillProceedsWhenTheWriterExists(): void
    {
        $api = new FakeTraktApi();
        $repo = new RecordingSettingsRepository();

        $plugin = new TraktPlugin($this->expiredSettings(), new NullLogger(), $api, $repo);

        $this->assertTrue($plugin->ensureFreshToken());
        $this->assertSame(1, $api->refreshCalls);
        $this->assertCount(1, $repo->saved, 'the rotated pair must land in the writer');
    }

    /**
     * trakt-044 (S-trakt-041): a legacy/corrupt row — tokens present,
     * expires_at null (the shape fromArray() coerces a missing/non-int
     * expiry into) — must trigger the PROACTIVE refresh instead of leaning
     * on reactive 401 recovery. On the parent this is RED: the null expiry
     * with a present token read as "not expired", the fast path returned
     * true, and the dead link kept its owner scrobble-less until a request
     * bounced.
     */
    public function testNullExpiryTriggersProactiveRefresh(): void
    {
        $api = new FakeTraktApi();
        $api->refreshResult = [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];
        $repo = new RecordingSettingsRepository();

        $plugin = new TraktPlugin(
            new TraktSettings(
                accessToken: 'legacy-access',
                refreshToken: 'legacy-refresh',
                // expiresAt deliberately null: the stored row written
                // before expiry was kept.
                username: 'testuser',
            ),
            new NullLogger(),
            $api,
            $repo,
        );

        $this->assertTrue($plugin->ensureFreshToken(), 'an unknown expiry must heal by rotation');
        $this->assertSame(1, $api->refreshCalls, 'unknown expiry must refresh proactively, not wait for a 401');

        $settings = $this->rawSettings($plugin);
        $this->assertNotNull($settings->expiresAt, 'after rotation the row carries a real expiry');
        $this->assertFalse($settings->isTokenExpired(), 'the healed row is no longer read as expired');
    }

    /**
     * PG-139: with a linked account the no-writer persist is a credential
     * custody incident, not a cosmetic miss — it must log at ERROR, and
     * name the missing binding (parent logged a warning).
     */
    public function testManualTokenWriteWithoutWriterLogsAtErrorOnceLinked(): void
    {
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('settings writer'));

        $plugin = new TraktPlugin(
            new TraktSettings(accessToken: 'a', refreshToken: 'r', username: 'u'),
            $logger,
            new FakeTraktApi(),
            null,
        );

        $plugin->setAccessToken('manual-access');
    }

    /**
     * PG-139 proportionality pin: an UNLINKED write (nothing to custody)
     * keeps the old warning-level no-op — the escalation is about lost
     * credentials, and there are none before the link exists.
     */
    public function testUnlinkedTokenWriteWithoutWriterStaysAtWarning(): void
    {
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with($this->stringContains('not persisted'));
        $logger->expects($this->never())->method('error');

        $plugin = new TraktPlugin(new TraktSettings(), $logger, new FakeTraktApi(), null);

        $plugin->setRefreshToken('only-refresh');
    }

    /**
     * TRK-4 (refusal arm): the FIRST persist of a newly linked account
     * without a token cipher is refused outright — nothing reaches the
     * writer and an ERROR names the missing key/binding. On the parent the
     * writer received two plaintext payloads (the lone access token, then
     * the pair) behind a mere warning.
     */
    public function testFirstPersistOfNewLinkIsRefusedWithoutCipher(): void
    {
        $repo = new RecordingSettingsRepository();
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('error')
            ->with($this->stringContains('refusing to persist a newly linked account unencrypted'));
        // S-trakt-04c re-pin (measured red at tip bf5f5c28): this fixture's
        // repository is writer-only, so the one-shot degrade note is now the
        // first warning of the refusal story; the plaintext warning itself
        // must still never appear behind a refusal.
        $logger->expects($this->once())->method('warning')
            ->with($this->stringContains('no settings reader bound'));

        $plugin = new TraktPlugin(new TraktSettings(), $logger, new FakeTraktApi(), $repo, null);

        $plugin->setAccessToken('new-access');
        $plugin->setRefreshToken('new-refresh');

        $this->assertSame([], $repo->saved, 'TRK-4: no plaintext credential may be minted at rest');
        // TRK-S4: the refused tokens are dropped in memory (fail closed).
        $this->assertFalse($this->rawSettings($plugin)->hasTokens());
        $this->assertNull($this->rawSettings($plugin)->accessToken);
        $this->assertNull($this->rawSettings($plugin)->refreshToken);
    }

    /**
     * TRK-4 (refusal arm via the host path): configure() with an UNLINKED
     * stored array marks the store as unlinked, so the first token write is
     * refused even though the plugin was configured normally.
     */
    public function testConfiguredUnlinkedStoreRefusesFirstPersistWithoutCipher(): void
    {
        $repo = new RecordingSettingsRepository();
        $plugin = new TraktPlugin(null, new NullLogger(), new FakeTraktApi(), $repo, null);
        $plugin->configure(['enabled' => true, 'username' => 'u']);

        $plugin->setAccessToken('new-access');

        $this->assertSame([], $repo->saved);
    }

    /**
     * TRK-4 (degrade arm): a link that already sits in storage keeps the
     * legacy warn-and-continue — refusing there would strand a working
     * account behind a missing or rotated key.
     */
    public function testPreExistingLinkKeepsWarnAndContinueWithoutCipher(): void
    {
        $repo = new RecordingSettingsRepository();
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        // S-trakt-04c re-pin (measured red at tip bf5f5c28): the writer-only
        // fixture now opens with the one-shot "no settings reader bound"
        // note; the legacy plaintext-degrade warning still carries on.
        $messages = [];
        $logger->expects($this->exactly(2))->method('warning')
            ->willReturnCallback(function ($message, array $context = []) use (&$messages): void {
                $messages[] = (string) $message;
            });
        $logger->expects($this->never())->method('error');

        $plugin = new TraktPlugin(null, $logger, new FakeTraktApi(), $repo, null);
        $plugin->configure(['enabled' => true, 'access_token' => 'old-a', 'refresh_token' => 'old-r']);

        $plugin->setAccessToken('rotated-a');

        $this->assertCount(1, $repo->saved);
        $this->assertSame('rotated-a', $repo->saved[0]['access_token']);
        $this->assertSame('old-r', $repo->saved[0]['refresh_token']);
        $this->assertSame(
            1,
            count(array_filter($messages, static fn (string $m): bool => str_contains($m, 'no settings reader bound'))),
            'the degrade note names the writer-only posture exactly once'
        );
        $this->assertSame(
            1,
            count(array_filter($messages, static fn (string $m): bool => str_contains($m, 'unencrypted'))),
            'the legacy plaintext-degrade warning still rides the write'
        );
    }

    /**
     * TRK-4 invariant pin: with a cipher wired the new link persists
     * normally — encrypted at rest — and later writes keep flowing.
     */
    public function testNewLinkPersistsEncryptedWhenCipherIsWired(): void
    {
        $repo = new RecordingSettingsRepository();
        $cipher = new SodiumTokenCipher(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $plugin = new TraktPlugin(new TraktSettings(), new NullLogger(), new FakeTraktApi(), $repo, $cipher);

        $plugin->setAccessToken('new-access');
        $plugin->setRefreshToken('new-refresh');

        $this->assertCount(2, $repo->saved);
        $this->assertIsString($repo->saved[1]['access_token']);
        $this->assertIsString($repo->saved[1]['refresh_token']);
        $this->assertNotSame('new-access', $repo->saved[1]['access_token']);
        $this->assertSame('new-access', $cipher->decrypt($repo->saved[1]['access_token']));
        $this->assertSame('new-refresh', $cipher->decrypt($repo->saved[1]['refresh_token']));
    }

    /**
     * ensureFreshToken is a safe no-op (returns true) when the token is valid.
     */
    public function testEnsureFreshTokenReturnsTrueForValidToken(): void
    {
        $api = new FakeTraktApi();
        $plugin = new TraktPlugin(
            $this->freshSettings(),
            new NullLogger(),
            $api,
            new RecordingSettingsRepository(),
        );

        $this->assertTrue($plugin->ensureFreshToken());
        $this->assertSame(0, $api->refreshCalls);
    }

    // --- B6: pause/resume scrobble handlers ---------------------------------

    /**
     * onPlaybackPaused calls scrobblePause on the API with correct parameters.
     */
    public function testOnPlaybackPausedSubmitsScrobblePause(): void
    {
        $api = new FakeTraktApi();

        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: new RecordingSettingsRepository(),
            settings: $this->freshSettings(),
        );

        $plugin->onPlaybackPaused($this->pauseEvent());
        // S-trakt-051: the pause scrobble rides a queued one-shot.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->scrobblePauseCalls);
        $this->assertSame(0, $api->scrobbleStartCalls);
        $this->assertSame(0, $api->scrobbleStopCalls);
    }

    /**
     * onPlaybackPaused does nothing when scrobble is disabled.
     */
    public function testOnPlaybackPausedDoesNothingWhenScrobbleDisabled(): void
    {
        $api = new FakeTraktApi();

        $settings = $this->freshSettings();
        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: new RecordingSettingsRepository(),
            settings: $settings,
        );
        $plugin->configure(array_merge($settings->toArray(), [
            'enabled' => true,
            'scrobble_enabled' => false,
        ]));

        $plugin->onPlaybackPaused($this->pauseEvent());

        $this->assertSame(0, $api->scrobblePauseCalls);
    }

    /**
     * onPlaybackResumed calls scrobbleStart on the API (Trakt uses start to resume).
     */
    public function testOnPlaybackResumedSubmitsScrobbleStart(): void
    {
        $api = new FakeTraktApi();

        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: new RecordingSettingsRepository(),
            settings: $this->freshSettings(),
        );

        $plugin->onPlaybackResumed($this->resumeEvent());
        // S-trakt-051: resume maps onto the start leg, which rides a one-shot.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->scrobbleStartCalls);
        $this->assertSame(0, $api->scrobblePauseCalls);
        $this->assertSame(0, $api->scrobbleStopCalls);
    }

    /**
     * onPlaybackResumed does nothing when scrobble is disabled.
     */
    public function testOnPlaybackResumedDoesNothingWhenScrobbleDisabled(): void
    {
        $api = new FakeTraktApi();

        $settings = $this->freshSettings();
        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: new RecordingSettingsRepository(),
            settings: $settings,
        );
        $plugin->configure(array_merge($settings->toArray(), [
            'enabled' => true,
            'scrobble_enabled' => false,
        ]));

        $plugin->onPlaybackResumed($this->resumeEvent());

        $this->assertSame(0, $api->scrobbleStartCalls);
    }

    // --- B4: single-flight lock around token refresh ------------------------

    /**
     * Single-flight guard: while a refresh is in flight, a SECOND caller that
     * re-enters ensureFreshToken() must NOT trigger a second refresh of the
     * SAME (now-rotating) refresh token. Trakt rotates the refresh token on
     * every exchange, so a second exchange would invalidate the account.
     *
     * The fake re-enters ensureFreshToken() from inside refreshAccessToken()
     * (i.e. while the gate is held), then returns the rotated tokens. We assert
     * the API's refresh endpoint was hit EXACTLY once across both callers.
     */
    public function testConcurrentRefreshTriggersExactlyOneExchange(): void
    {
        $api = new ReentrantRefreshApi();
        $api->refreshResult = [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];

        $plugin = new TraktPlugin(
            $this->expiredSettings(),
            new NullLogger(),
            $api,
            new RecordingSettingsRepository(),
        );

        // Let the fake re-enter ensureFreshToken() on this same plugin while the
        // single-flight gate is held (simulating a second near-simultaneous
        // playback event arriving mid-refresh).
        $api->plugin = $plugin;

        $result = $plugin->ensureFreshToken();

        $this->assertTrue($result, 'the owning caller obtains a fresh token');
        $this->assertSame(
            1,
            $api->refreshCalls,
            'the refresh-token exchange must happen exactly once despite the concurrent caller',
        );
        $this->assertFalse(
            $api->reentrantRefreshedAgain,
            'the second (re-entrant) caller must NOT exchange the rotating refresh token again',
        );

        // The owning caller rotated the tokens.
        $settings = $this->rawSettings($plugin);
        $this->assertSame('rotated-access', $settings->accessToken);
        $this->assertSame('rotated-refresh', $settings->refreshToken);
    }

    /**
     * The guard is released after a refresh (success path): a SUBSEQUENT,
     * later refresh can proceed. A wedged guard would block all future
     * refreshes after the first one.
     */
    public function testGuardIsReleasedSoLaterRefreshProceeds(): void
    {
        $api = new FakeTraktApi();
        $api->refreshResult = [
            'access_token' => 'first-access',
            'refresh_token' => 'first-refresh',
            'expires_in' => -10, // immediately re-expired so a 2nd refresh is needed
        ];

        $plugin = new TraktPlugin(
            $this->expiredSettings(),
            new NullLogger(),
            $api,
            new RecordingSettingsRepository(),
        );

        $this->assertTrue($plugin->ensureFreshToken());
        $this->assertSame(1, $api->refreshCalls);

        // The first refresh produced an already-expired token; the guard must
        // be free for the next refresh to run.
        $api->refreshResult = [
            'access_token' => 'second-access',
            'refresh_token' => 'second-refresh',
            'expires_in' => 7200,
        ];

        $this->assertTrue($plugin->ensureFreshToken());
        $this->assertSame(2, $api->refreshCalls, 'guard must be released so a later refresh proceeds');

        $settings = $this->rawSettings($plugin);
        $this->assertSame('second-access', $settings->accessToken);
    }

    /**
     * The guard is released even when the refresh THROWS (try/finally): a
     * failed refresh must not wedge all future refreshes.
     */
    public function testGuardIsReleasedWhenRefreshThrows(): void
    {
        $api = new FakeTraktApi();
        $api->throwOnFirstRefresh = true; // first refresh blows up
        $api->refreshResult = [
            'access_token' => 'recovered-access',
            'refresh_token' => 'recovered-refresh',
            'expires_in' => 7200,
        ];

        $plugin = new TraktPlugin(
            $this->expiredSettings(),
            new NullLogger(),
            $api,
            new RecordingSettingsRepository(),
        );

        $this->assertFalse($plugin->ensureFreshToken(), 'a throwing refresh reports failure');
        $this->assertSame(1, $api->refreshCalls);

        // A later refresh must still be able to run (guard not wedged).
        $this->assertTrue($plugin->ensureFreshToken());
        $this->assertSame(2, $api->refreshCalls, 'guard released on the exception path');

        $settings = $this->rawSettings($plugin);
        $this->assertSame('recovered-access', $settings->accessToken);
    }

    /**
     * End-to-end coroutine proof (requires ext-swoole): two coroutines call
     * ensureFreshToken() near-simultaneously on the SAME plugin. The first
     * acquires the single-flight gate and performs a refresh that yields; the
     * second blocks (yields) on the gate, then — via double-checked locking —
     * observes the rotated token and returns WITHOUT a second exchange.
     */
    public function testCoroutineSingleFlightExchangesOnce(): void
    {
        if (!\extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole not available; covered by the re-entrant unit test');
        }

        $api = new YieldingRefreshApi();
        $api->refreshResult = [
            'access_token' => 'coro-access',
            'refresh_token' => 'coro-refresh',
            'expires_in' => 7200,
        ];

        $plugin = new TraktPlugin(
            $this->expiredSettings(),
            new NullLogger(),
            $api,
            new RecordingSettingsRepository(),
        );

        /** @var array<int, bool> $results */
        $results = [];

        \Swoole\Coroutine\run(static function () use ($plugin, &$results): void {
            \Swoole\Coroutine\go(static function () use ($plugin, &$results): void {
                $results['a'] = $plugin->ensureFreshToken();
            });
            \Swoole\Coroutine\go(static function () use ($plugin, &$results): void {
                $results['b'] = $plugin->ensureFreshToken();
            });
        });

        $this->assertTrue($results['a'] ?? false, 'coroutine A obtains a fresh token');
        $this->assertTrue($results['b'] ?? false, 'coroutine B obtains the rotated token via double-check');
        $this->assertSame(1, $api->refreshCalls, 'exactly one /oauth/token exchange across both coroutines');

        $settings = $this->rawSettings($plugin);
        $this->assertSame('coro-access', $settings->accessToken);
        $this->assertSame('coro-refresh', $settings->refreshToken);
    }

    /**
     * The 401-recovery path must run THROUGH the single-flight rotation gate
     * (review trakt__secaudit Major-1 / trakt__srphp M4: refreshAfterAuthFailure()
     * called the exchange directly, so the account-invalidation race reopened
     * exactly where Trakt rotates the refresh token). The fake's first exchange
     * re-enters the plugin with a SECOND stop event — mid-exchange, while the
     * gate is held — whose scrobble also 401s. The re-entrant caller must not
     * POST the same refresh token a second time.
     */
    public function testConcurrent401RecoveryTriggersExactlyOneExchange(): void
    {
        $api = new ReentrantAuth401Api();
        $api->refreshResult = [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];
        $repo = new RecordingSettingsRepository();
        $settings = $this->freshSettings();

        $plugin = new TraktPlugin($settings, new NullLogger(), $api, $repo);
        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => null,
        ]);
        $plugin->onEnable($container);
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        $api->plugin = $plugin;

        $plugin->onPlaybackStopped($this->stopEvent());
        // S-trakt-051: drive the owner's stop arm; its refresh re-enters (and
        // ticks) the second stop inside the fake.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(
            1,
            $api->refreshCalls,
            'the /oauth/token exchange behind a 401 recovery must happen exactly once',
        );
        $this->assertFalse(
            $api->reentrantExchange,
            'a 401 recovery arriving while the gate is held must NOT exchange the rotating refresh token again',
        );
        // outer 401 + re-entrant 401 + the owner's single retry.
        $this->assertSame(3, $api->scrobbleStopCalls);

        $rotated = $this->rawSettings($plugin);
        $this->assertSame('rotated-access', $rotated->accessToken);
        $this->assertSame('rotated-refresh', $rotated->refreshToken);
        $this->assertNotEmpty($repo->saved, 'the rotated pair is persisted once');
    }

    /**
     * Two coroutines whose scrobbles both 401 while one gate-owned refresh is
     * mid-exchange: the awaiter must observe the rotation (double-checked
     * locking) and retry WITHOUT a second exchange. ext-swoole only.
     */
    public function testCoroutineConcurrent401RecoveriesExchangeOnce(): void
    {
        if (!\extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole not available; covered by the re-entrant 401 unit test');
        }

        $api = new YieldingAuth401Api();
        $repo = new RecordingSettingsRepository();
        $settings = $this->freshSettings();

        $plugin = new TraktPlugin($settings, new NullLogger(), $api, $repo);
        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => null,
        ]);
        $plugin->onEnable($container);
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        \Swoole\Coroutine\run(static function () use ($plugin): void {
            \Swoole\Coroutine\go(static function () use ($plugin): void {
                $plugin->onPlaybackStopped(new PlaybackStopped('sess-a', 'user-1', 'mi-1', 'dev-1', 1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND, false));
                // S-trakt-051: the stop legs ride a queued one-shot; drive it
                // inside this coroutine so the 401→await→retry race still runs
                // cooperatively (the shipped inline stub fired it here).
                Timer::tick();
            });
            \Swoole\Coroutine\go(static function () use ($plugin): void {
                $plugin->onPlaybackStopped(new PlaybackStopped('sess-b', 'user-1', 'mi-1', 'dev-1', 1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND, false));
                Timer::tick();
            });
        });

        $this->assertSame(1, $api->refreshCalls, 'exactly one /oauth/token exchange across both coroutines');
        // two first-pass 401s + two retries with the rotated token.
        $this->assertSame(4, $api->scrobbleStopCalls);
        $this->assertSame('rotated-access', $this->rawSettings($plugin)->accessToken);
    }

    // --- S1: encrypt tokens at rest on the persist path ---------------------

    /**
     * When a cipher is wired, a token refresh persists CIPHERTEXT for the
     * access/refresh tokens (never the raw rotated values) and the in-memory
     * settings still hold the decrypted tokens for subsequent scrobbles.
     */
    public function testPersistedTokensAreEncryptedAtRest(): void
    {
        $repo = new RecordingSettingsRepository();
        $api = new FakeTraktApi();
        $api->refreshResult = [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];
        $cipher = new RecordingCipher();

        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: $repo,
            settings: $this->expiredSettings(),
            cipher: $cipher,
        );

        $plugin->onPlaybackStopped($this->stopEvent());
        // S-trakt-051: rotation + encrypted persist ride the queued stop arm.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->refreshCalls);
        $this->assertNotEmpty($repo->saved, 'persistence writer must be invoked');

        $last = $repo->saved[count($repo->saved) - 1];

        // The STORED payload must be ciphertext, not the raw rotated tokens.
        $this->assertNotSame('rotated-access', $last['access_token']);
        $this->assertNotSame('rotated-refresh', $last['refresh_token']);
        $this->assertStringStartsWith('ENC(', (string) $last['access_token']);
        $this->assertStringStartsWith('ENC(', (string) $last['refresh_token']);
        $this->assertStringNotContainsString('rotated-access', (string) $last['access_token']);

        // The cipher actually encrypted both token fields.
        $this->assertContains('rotated-access', $cipher->encrypted);
        $this->assertContains('rotated-refresh', $cipher->encrypted);

        // In-memory settings keep the decrypted token for the next scrobble.
        $this->assertSame('rotated-access', $this->rawSettings($plugin)->accessToken);

        // And the stored ciphertext round-trips back through the cipher.
        $this->assertSame('rotated-access', $cipher->decrypt((string) $last['access_token']));
    }

    /**
     * Graceful degrade (S1): with NO cipher available the persist path stores
     * the tokens as-is and does not crash; the suite's other tests already cover
     * the rotation, this asserts the no-cipher storage is plaintext (and safe).
     */
    public function testPersistWithoutCipherStoresPlaintextWithoutCrashing(): void
    {
        $repo = new RecordingSettingsRepository();
        $api = new FakeTraktApi();
        $api->refreshResult = [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];

        // No cipher injected.
        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: $repo,
            settings: $this->expiredSettings(),
            cipher: null,
        );

        $plugin->onPlaybackStopped($this->stopEvent());
        // S-trakt-051: the rotation + plaintext persist ride the queued arm.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->refreshCalls);
        $this->assertNotEmpty($repo->saved);
        $last = $repo->saved[count($repo->saved) - 1];

        // Degrade: stored as-is (the host logs a warning separately).
        $this->assertSame('rotated-access', $last['access_token']);
        $this->assertSame('rotated-refresh', $last['refresh_token']);
    }

    /**
     * The plugin's SPA projection never exposes the raw OAuth tokens.
     */
    public function testGetSettingsForSpaRedactsTokens(): void
    {
        $plugin = new TraktPlugin(
            new TraktSettings(
                accessToken: 'spa-secret-access',
                refreshToken: 'spa-secret-refresh',
                expiresAt: 1700000000,
                username: 'carol',
            ),
            new NullLogger(),
        );

        $spa = $plugin->getSettingsForSpa();

        $serialized = json_encode($spa);
        $this->assertIsString($serialized);
        $this->assertStringNotContainsString('spa-secret-access', $serialized);
        $this->assertStringNotContainsString('spa-secret-refresh', $serialized);
        $this->assertArrayNotHasKey('access_token', $spa);
        $this->assertArrayNotHasKey('refresh_token', $spa);
        $this->assertTrue($spa['has_tokens']);
        $this->assertSame('carol', $spa['username']);
    }

    /**
     * phlix-trakt-025 (S-trakt-15): the raw token-bearing accessor must stay
     * off the public surface. It is protected in-process state for the
     * plugin's own hierarchy (tests reach it through the RawSettingsSeam
     * reflection trait); the redacted getSettingsForSpa() projection is the
     * only settings view the plugin exposes publicly. This pin reddens the
     * moment getSettings() drifts back to public.
     */
    public function testRawSettingsAccessorIsNotPublic(): void
    {
        $method = new ReflectionMethod(TraktPlugin::class, 'getSettings');

        $this->assertFalse(
            $method->isPublic(),
            'phlix-trakt-025: getSettings() must not return to the public surface',
        );
        $this->assertTrue($method->isProtected());
    }

    /**
     * phlix-trakt-025 (S-trakt-15): no PUBLIC method on the plugin may hand
     * out the raw TraktSettings object, under any name — walking the whole
     * public reflection surface keeps a future `public function anything()`
     * from silently re-opening the exposure this step closed. Anti-vacuity:
     * the redacted projection must itself be public, or the sweep proves
     * nothing about the surface it walks.
     */
    public function testNoPublicMethodReturnsRawSettingsObject(): void
    {
        $class = new ReflectionClass(TraktPlugin::class);

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $publicMethod) {
            $returnType = $publicMethod->getReturnType();

            if ($returnType instanceof ReflectionNamedType && $returnType->getName() === TraktSettings::class) {
                $this->fail(sprintf(
                    'phlix-trakt-025: public method %s() declares a raw TraktSettings return type',
                    $publicMethod->getName(),
                ));
            }
        }

        $this->assertTrue(
            $class->getMethod('getSettingsForSpa')->isPublic(),
            'the redacted projection must stay public for this sweep to bind',
        );
    }

    /**
     * S-trakt-04 (phlix-trakt-015): the flag answers "is the stored form of
     * the tokens encrypted?", NOT "did a TokenCipher resolve?". A wired cipher
     * over legacy plaintext storage reports false; an absent cipher over
     * envelope storage reports true. The SPA mirror must never promise a
     * protection the storage does not carry.
     */
    public function testTokenEncryptedReportsStoredFormNotPosture(): void
    {
        $real = new SodiumTokenCipher(str_repeat("\x0f", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));

        // Cipher wired, but the observed state is plaintext credentials
        // (constructor path — no encrypted stored form has been seen).
        $cipheredPlain = new TraktPlugin(
            settings: new TraktSettings(
                accessToken: 'plain-access',
                refreshToken: 'plain-refresh',
                expiresAt: time() + 3600,
                username: 'erin',
            ),
            logger: new NullLogger(),
            tokenCipher: $real,
        );
        $this->assertFalse(
            $cipheredPlain->getSettingsForSpa()['token_encrypted'],
            'a configured cipher must not impersonate an encrypted stored form',
        );

        // Envelope storage, NO cipher resolved: storage genuinely holds
        // ciphertext, so the honest report is true.
        $stored = [
            'access_token' => $real->encrypt('frank-access'),
            'refresh_token' => $real->encrypt('frank-refresh'),
            'expires_at' => time() + 3600,
            'username' => 'frank',
        ];
        $uncipheredEnvelope = new TraktPlugin(TraktSettings::fromArray($stored), new NullLogger());
        $uncipheredEnvelope->configure($stored);
        $this->assertTrue(
            $uncipheredEnvelope->getSettingsForSpa()['token_encrypted'],
            'stored envelopes are ciphertext even with no cipher resolved',
        );

        // Legacy plaintext storage with a cipher wired: still plaintext at
        // rest until a persist actually rewrites it through the cipher.
        $legacy = [
            'access_token' => 'legacy-access',
            'refresh_token' => 'legacy-refresh',
            'expires_at' => time() + 3600,
            'username' => 'gina',
        ];
        $legacyStored = new TraktPlugin(
            TraktSettings::fromArray($legacy),
            new NullLogger(),
            null,
            null,
            $real,
        );
        $legacyStored->configure($legacy);
        $this->assertFalse($legacyStored->getSettingsForSpa()['token_encrypted']);
    }

    // --- A3: scrobble progress is a percentage (0-100), not raw seconds -----

    /**
     * A scrobble must report `progress` as a PERCENTAGE of the media duration,
     * derived from position + duration — NOT the raw position in seconds.
     *
     * The item is 200s long and the event position is 100s (half), so the
     * expected progress is 50.0%. The historic bug sent 100 (the raw seconds),
     * so this test discriminates the fix from the defect.
     */
    public function testScrobbleReportsProgressAsPercentageNotSeconds(): void
    {
        $api = new FakeTraktApi();
        $settings = $this->freshSettings();

        $plugin = new TraktPlugin($settings, new NullLogger(), $api, new RecordingSettingsRepository());
        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new DurationItemRepository(200),
            \Phlix\Auth\WatchHistory::class => null,
        ]);
        $plugin->onEnable($container);
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        // 100 seconds into a 200-second movie → 50%.
        $plugin->onPlaybackStarted(new PlaybackStarted(
            sessionId: 'sess-1',
            userId: 'user-1',
            mediaItemId: 'mi-1',
            deviceId: 'dev-1',
            positionTicks: 100 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
        ));
        // S-trakt-051: the scrobble (and its computed progress) ride the arm.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->scrobbleStartCalls);
        $this->assertSame(50.0, $api->lastProgress, 'progress must be the percent, not the raw 100 seconds');
    }

    /**
     * A position beyond the media duration must clamp the reported progress to
     * 100% (Trakt rejects anything above 100), never overflow.
     */
    public function testScrobbleProgressClampsToOneHundred(): void
    {
        $api = new FakeTraktApi();
        $settings = $this->freshSettings();

        $plugin = new TraktPlugin($settings, new NullLogger(), $api, new RecordingSettingsRepository());
        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new DurationItemRepository(100),
            \Phlix\Auth\WatchHistory::class => null,
        ]);
        $plugin->onEnable($container);
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        // 500 seconds into a 100-second movie → clamped to 100%.
        $plugin->onPlaybackStopped(new PlaybackStopped(
            sessionId: 'sess-1',
            userId: 'user-1',
            mediaItemId: 'mi-1',
            deviceId: 'dev-1',
            finalPositionTicks: 500 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
            reachedEnd: false,
        ));
        // S-trakt-051: the stop scrobble rides the queued arm.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->scrobbleStopCalls);
        $this->assertSame(100.0, $api->lastProgress);
    }

    /**
     * When the media carries no usable duration, progress falls back to 0.0
     * (a safe in-range value) rather than a bogus raw-seconds figure.
     */
    public function testScrobbleProgressIsZeroWhenDurationUnknown(): void
    {
        $api = new FakeTraktApi();
        $settings = $this->freshSettings();

        // FakeItemRepository returns a movie row WITHOUT any duration metadata.
        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: new RecordingSettingsRepository(),
            settings: $settings,
        );

        $plugin->onPlaybackPaused(new PlaybackPaused(
            sessionId: 'sess-1',
            userId: 'user-1',
            mediaItemId: 'mi-1',
            deviceId: 'dev-1',
            positionTicks: 90 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
        ));
        // S-trakt-051: the pause scrobble rides the queued arm.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->scrobblePauseCalls);
        $this->assertSame(0.0, $api->lastProgress);
    }

    // --- A2: on-demand Trakt→Phlix pull entry point -------------------------

    /**
     * syncHistoryFromTrakt() must delegate to TraktHistorySync::syncTraktToPhlix
     * for the requested profile and return its integer result verbatim.
     */
    public function testSyncHistoryFromTraktDelegatesAndReturnsWrittenCount(): void
    {
        $api = new FakeTraktApi();
        $settings = $this->freshSettings();

        $seam = new RecordingHistorySync(
            $api,
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );
        $seam->returnValue = 7;

        $plugin = new SeamTraktPlugin($settings, new NullLogger(), $api, new RecordingSettingsRepository());
        $plugin->historySyncSeam = $seam;
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => new \Phlix\Auth\WatchHistory(),
            \Workerman\MySQL\Connection::class => new \Workerman\MySQL\TestableConnection(),
        ]);

        $written = $plugin->syncHistoryFromTrakt($container, 'profile-x');

        $this->assertSame(7, $written, 'must return syncTraktToPhlix result');
        $this->assertSame('profile-x', $seam->lastProfileId, 'must delegate the requested profile');
    }

    /**
     * syncHistoryFromTrakt() returns 0 (and does NOT delegate) when two-way
     * sync is disabled — the timer tick must be a cheap no-op in that case.
     */
    public function testSyncHistoryFromTraktReturnsZeroWhenSyncDisabled(): void
    {
        $api = new FakeTraktApi();
        $settings = new TraktSettings(
            accessToken: 'fresh-access',
            refreshToken: 'fresh-refresh',
            expiresAt: time() + 3600,
            syncEnabled: false,
            username: 'testuser',
        );

        $seam = new RecordingHistorySync(
            $api,
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );
        $seam->returnValue = 99;

        $plugin = new SeamTraktPlugin($settings, new NullLogger(), $api, new RecordingSettingsRepository());
        $plugin->historySyncSeam = $seam;
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true, 'sync_enabled' => false]));

        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => new \Phlix\Auth\WatchHistory(),
            \Workerman\MySQL\Connection::class => new \Workerman\MySQL\TestableConnection(),
        ]);

        $written = $plugin->syncHistoryFromTrakt($container);

        $this->assertSame(0, $written);
        $this->assertSame('', $seam->lastProfileId, 'must not delegate when sync is disabled');
    }

    // --- pull-path token lifecycle (M-TRAKT-07 / M-TRAKT-11) ----------------

    /**
     * A scheduled tick with an EXPIRED token must rotate it via the
     * single-flight gate BEFORE pulling (review trakt__secaudit Major-2 /
     * trakt__srphp M6: the pull path never refreshed at all — once the ~3-month
     * access token expired, history pull died silently forever, and with
     * scrobble_enabled off nothing ever called ensureFreshToken()).
     */
    public function testScheduledPullRefreshesExpiredTokenBeforeFetching(): void
    {
        $api = new FakeTraktApi();
        $api->refreshResult = [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];
        $settings = $this->expiredSettings();

        $seam = new RecordingHistorySync(
            $api,
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );

        $plugin = new SeamTraktPlugin($settings, new NullLogger(), $api, new RecordingSettingsRepository());
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));
        $plugin->historySyncSeam = $seam;

        $ref = new \ReflectionClass($plugin);
        $watchHistProp = $ref->getParentClass()->getProperty('watchHistory');
        $watchHistProp->setAccessible(true);
        $watchHistProp->setValue($plugin, new \Phlix\Auth\WatchHistory());
        $dbProp = $ref->getParentClass()->getProperty('db');
        $dbProp->setAccessible(true);
        $dbProp->setValue($plugin, new \Workerman\MySQL\TestableConnection());

        $method = $ref->getMethod('runScheduledSync');
        $method->setAccessible(true);
        $method->invoke($plugin);

        $this->assertSame(1, $api->refreshCalls, 'an expired token must be rotated proactively before the pull');
        $this->assertSame(1, $seam->pullCalls, 'the tick must still pull after the successful rotation');
        $this->assertSame('default', $seam->lastProfileId);
    }

    /**
     * When the proactive rotation cannot succeed, the tick must skip the pull
     * (no doomed HTTP round-trip, silent-death warning logged) instead of
     * grinding every subsequent tick against a dead credential.
     */
    public function testScheduledPullSkipsTickWhenRefreshImpossible(): void
    {
        $api = new FakeTraktApi();
        $api->throwOnFirstRefresh = true;
        $settings = $this->expiredSettings();

        $seam = new RecordingHistorySync(
            $api,
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );

        $plugin = new SeamTraktPlugin($settings, new NullLogger(), $api, new RecordingSettingsRepository());
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));
        $plugin->historySyncSeam = $seam;

        $ref = new \ReflectionClass($plugin);
        $watchHistProp = $ref->getParentClass()->getProperty('watchHistory');
        $watchHistProp->setAccessible(true);
        $watchHistProp->setValue($plugin, new \Phlix\Auth\WatchHistory());
        $dbProp = $ref->getParentClass()->getProperty('db');
        $dbProp->setAccessible(true);
        $dbProp->setValue($plugin, new \Workerman\MySQL\TestableConnection());

        $method = $ref->getMethod('runScheduledSync');
        $method->setAccessible(true);
        $method->invoke($plugin);

        $this->assertSame(1, $api->refreshCalls, 'the refresh attempt is made once');
        $this->assertSame(0, $seam->pullCalls, 'a failed rotation must skip the doomed pull');
        $this->assertSame('', $seam->lastProfileId);
    }

    /**
     * The host-driven on-demand entry point obeys the same law as the tick:
     * expired token first rotates through the gate, then pulls.
     */
    public function testOnDemandPullRefreshesExpiredTokenBeforeFetching(): void
    {
        $api = new FakeTraktApi();
        $api->refreshResult = [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];
        $settings = $this->expiredSettings();

        $seam = new RecordingHistorySync(
            $api,
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );

        $plugin = new SeamTraktPlugin($settings, new NullLogger(), $api, new RecordingSettingsRepository());
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));
        $plugin->historySyncSeam = $seam;

        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => new \Phlix\Auth\WatchHistory(),
            \Workerman\MySQL\Connection::class => new \Workerman\MySQL\TestableConnection(),
        ]);

        $written = $plugin->syncHistoryFromTrakt($container, 'profile-x');

        $this->assertSame(0, $written, 'the seam returns its configured count (0)');
        $this->assertSame(1, $api->refreshCalls);
        $this->assertSame(1, $seam->pullCalls);
        $this->assertSame('profile-x', $seam->lastProfileId);
    }

    /**
     * An authentication error raised INSIDE the pull is treated as "one gated
     * refresh then ONE re-pull" (review trakt__secaudit Major-2 cure). Before
     * the fix the 401 was swallowed by the sync layer's parent catch — one
     * generic warning line — so a locally-unexpired-but-server-rejected token
     * meant permanent silent sync death until manual re-auth.
     */
    public function testOnDemandPullRecoversWithOneRefreshAndOneRePull(): void
    {
        $api = new FakeTraktApi();
        $api->refreshResult = [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];
        $settings = $this->freshSettings();

        $seam = new RecordingHistorySync(
            $api,
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );
        $seam->throwAuthOnce = true;
        $seam->returnValue = 2;

        $plugin = new SeamTraktPlugin($settings, new NullLogger(), $api, new RecordingSettingsRepository());
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));
        $plugin->historySyncSeam = $seam;

        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => new \Phlix\Auth\WatchHistory(),
            \Workerman\MySQL\Connection::class => new \Workerman\MySQL\TestableConnection(),
        ]);

        $written = $plugin->syncHistoryFromTrakt($container, 'profile-x');

        $this->assertSame(2, $written, 'the re-pull result reaches the caller');
        $this->assertSame(1, $api->refreshCalls, 'exactly one gated refresh after the 401');
        $this->assertSame(2, $seam->pullCalls, 'one pull, one re-pull — never a retry loop');
        $this->assertSame('rotated-access', $this->rawSettings($plugin)->accessToken);
    }

    /**
     * When the reactive refresh itself fails, the entry point reports 0 and
     * does not re-pull (the scrobble-side warning already names the cause);
     * no exception escapes to the host and no second pull is attempted.
     */
    public function testOnDemandPullGivesUpCleanlyWhenReactiveRefreshFails(): void
    {
        $api = new FakeTraktApi();
        $api->throwOnFirstRefresh = true;
        $settings = $this->freshSettings();

        $seam = new RecordingHistorySync(
            $api,
            new \Phlix\Auth\WatchHistory(),
            $settings,
            new \Workerman\MySQL\TestableConnection(),
            new NullLogger(),
        );
        $seam->throwAuthOnce = true;

        $plugin = new SeamTraktPlugin($settings, new NullLogger(), $api, new RecordingSettingsRepository());
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));
        $plugin->historySyncSeam = $seam;

        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => new \Phlix\Auth\WatchHistory(),
            \Workerman\MySQL\Connection::class => new \Workerman\MySQL\TestableConnection(),
        ]);

        $written = $plugin->syncHistoryFromTrakt($container);

        $this->assertSame(0, $written);
        $this->assertSame(1, $api->refreshCalls);
        $this->assertSame(1, $seam->pullCalls, 'a failed reactive refresh must not re-pull');
    }

    // --- helpers ------------------------------------------------------------

    private function makeWiredPlugin(
        FakeTraktApi $api,
        ?TraktSettingsRepository $repo,
        TraktSettings $settings,
        ?TokenCipher $cipher = null,
        ?\Psr\Log\LoggerInterface $logger = null,
    ): TraktPlugin {
        $plugin = new TraktPlugin($settings, $logger ?? new NullLogger(), $api, $repo, $cipher);

        // Wire enabled + a resolvable media item via a stub container, without
        // overwriting the injected API/repository or the supplied settings.
        // LoggerInterface is registered too: wireServices() re-resolves the
        // logger whenever the injected one is a NullLogger subclass (and
        // CapturingLogger is one), so an unregistered id would clobber the
        // capture with a fresh NullLogger.
        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => null,
            \Psr\Log\LoggerInterface::class => $logger,
        ]);
        $plugin->onEnable($container);

        // configure() resets settings from an array; re-apply our settings via
        // the array path so `enabled` is set AND expiry/tokens are preserved.
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        return $plugin;
    }

    private function freshSettings(): TraktSettings
    {
        return new TraktSettings(
            accessToken: 'fresh-access',
            refreshToken: 'fresh-refresh',
            expiresAt: time() + 3600,
            username: 'testuser',
        );
    }

    private function expiredSettings(): TraktSettings
    {
        return new TraktSettings(
            accessToken: 'old-access',
            refreshToken: 'old-refresh',
            expiresAt: time() - 3600,
            username: 'testuser',
        );
    }

    private function startEvent(): PlaybackStarted
    {
        return new PlaybackStarted(
            sessionId: 'sess-1',
            userId: 'user-1',
            mediaItemId: 'mi-1',
            deviceId: 'dev-1',
            positionTicks: 0,
        );
    }

    private function stopEvent(): PlaybackStopped
    {
        return new PlaybackStopped(
            sessionId: 'sess-1',
            userId: 'user-1',
            mediaItemId: 'mi-1',
            deviceId: 'dev-1',
            finalPositionTicks: 1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
            reachedEnd: false,
        );
    }

    private function pauseEvent(): PlaybackPaused
    {
        return new PlaybackPaused(
            sessionId: 'sess-1',
            userId: 'user-1',
            mediaItemId: 'mi-1',
            deviceId: 'dev-1',
            positionTicks: 5_000_000,
        );
    }

    private function resumeEvent(): PlaybackResumed
    {
        return new PlaybackResumed(
            sessionId: 'sess-1',
            userId: 'user-1',
            mediaItemId: 'mi-1',
            deviceId: 'dev-1',
            positionTicks: 5_000_000,
        );
    }

    /**
     * Repo-root file reader shared by the S-trakt-07 disclosure pins (same
     * path basis as TraktManifestTest's repoPath helper).
     *
     * @return array<string, mixed>
     */
    private function readPluginManifest(): array
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/plugin.json');
        $this->assertIsString($raw, 'plugin.json must be readable');
        $decoded = json_decode($raw, true);
        $this->assertIsArray($decoded, 'plugin.json must parse');
        return $decoded;
    }

    private function readReadme(): string
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/README.md');
        $this->assertIsString($raw, 'README.md must be readable');
        return $raw;
    }

    /**
     * @return array<string, mixed>
     */
    private function manifestSetting(string $key): array
    {
        $settings = $this->readPluginManifest()['settings'];
        $this->assertIsArray($settings, 'manifest settings must be a map');
        $this->assertArrayHasKey($key, $settings, "manifest has no setting {$key}");
        $entry = $settings[$key];
        $this->assertIsArray($entry);
        return $entry;
    }

    /**
     * phlix-trakt-009 (S-trakt-07): the sync_enabled copy discloses that a
     * pulled Trakt completion is stamped at import time rather than at the
     * item's Trakt watched-at instant, and the README settings row mirrors
     * that description byte-for-byte. The disclosure stays load-bearing
     * until the host watch-history write seam gains a timestamp parameter.
     * S-trakt-044 (trakt-048) keeps it honest: the copy must also state
     * that a live in-progress session is skipped outright, so the
     * import-instant stamping never lands on a resume position being
     * watched right now.
     */
    public function testSyncHistoryCopyDisclosesImportTimeChronology(): void
    {
        $description = $this->manifestSetting('sync_enabled')['description'];
        $this->assertIsString($description);

        $this->assertStringContainsString('marked watched at the time the import runs', $description);
        $this->assertStringContainsString('phlix-trakt-009', $description);
        $this->assertStringContainsString('reorder Recently Watched', $description);
        $this->assertStringContainsString('live in-progress Phlix session', $description);
        $this->assertStringContainsString('trakt-048', $description);

        $row = null;
        foreach (explode("\n", $this->readReadme()) as $line) {
            if (str_starts_with($line, '| `sync_enabled` |')) {
                $row = $line;
            }
        }
        $this->assertNotNull($row, 'README must carry a sync_enabled settings row');
        $cells = explode('|', $row);
        $this->assertSame($description, trim($cells[7]));
    }

    /**
     * phlix-trakt-010 (S-trakt-07): both settings descriptions name the
     * single connected Trakt account, and the README states the limitation
     * section covering both history findings. User-visible consequence of
     * the scrobble half: events from every user report under one account.
     */
    public function testPlaybackCopyDisclosesSingleAccountConflation(): void
    {
        $scrobble = $this->manifestSetting('scrobble_enabled')['description'];
        $sync = $this->manifestSetting('sync_enabled')['description'];
        $this->assertIsString($scrobble);
        $this->assertIsString($sync);

        $this->assertStringContainsString('one connected Trakt account', $scrobble);
        $this->assertStringContainsString('phlix-trakt-010', $scrobble);
        $this->assertStringContainsString('phlix-trakt-010', $sync);

        $readme = $this->readReadme();
        $this->assertMatchesRegularExpression(
            '/## History and multi-user limitations.*?phlix-trakt-009.*?phlix-trakt-010/s',
            $readme,
            'the limitations section must exist and name both history findings'
        );
    }

    /**
     * phlix-trakt-010, S-trakt-07b: the scrobble link can be BOUND to one
     * Phlix user (`linked_user_id`). While bound, user B's event does not
     * scrobble under user A's link — the card's acceptance — and the refusal
     * is logged loudly so a mis-set binding is diagnosable from logs alone.
     */
    public function testBoundLinkRejectsForeignPlaybackEvents(): void
    {
        $repo = new RecordingSettingsRepository();
        $api = new FakeTraktApi();
        $logger = new CapturingLogger();

        $plugin = $this->wiredPluginWithLogger(
            api: $api,
            repo: $repo,
            settings: $this->boundSettings(),
            logger: $logger,
        );

        // Control: the owner's own event still scrobbles.
        $plugin->onPlaybackStarted($this->startEvent());
        $this->assertSame(1, Timer::tick(), "the owner's start rides the deferred one-shot");
        $this->assertSame(1, $api->scrobbleStartCalls, "the owner's event passes the gate");

        // User B's event must be refused, not scrobbled under A's link.
        $plugin->onPlaybackStarted(new PlaybackStarted(
            sessionId: 'sess-2',
            userId: 'user-2',
            mediaItemId: 'mi-1',
            deviceId: 'dev-2',
            positionTicks: 0,
        ));
        // S-trakt-051: the refused event arms nothing, so a tick must not add a
        // scrobble — driving it proves the gate held, not merely that we never
        // fired the deferred leg.
        $this->assertSame(0, Timer::tick(), 'a gated event must arm no one-shot');

        $this->assertSame(
            1,
            $api->scrobbleStartCalls,
            "a foreign user's start event must not scrobble under the bound link"
        );
        $gateWarnings = $this->gateWarnings($logger);
        $this->assertCount(1, $gateWarnings);
        $this->assertSame(
            'Trakt plugin: playback event from another user ignored; '
            . 'scrobble link is bound to the linked account owner',
            $gateWarnings[0]
        );
        $this->assertSame([], $repo->saved, 'refusing an event is not a persist event');
    }

    /**
     * The gate's own refusal warnings only: onEnable also warns about the
     * null WatchHistory stub the wiring cannot serve, and that noise is not
     * what these pins are about.
     *
     * @return list<string>
     */
    private function gateWarnings(CapturingLogger $logger): array
    {
        return array_values(array_filter(
            $logger->warnings,
            static fn (string $warning): bool => str_contains($warning, 'another user ignored'),
        ));
    }

    /**
     * phlix-trakt-010, S-trakt-07b: the owner gate covers BOTH legs of a
     * stop — a foreign user's reachedEnd event neither scrobbles a stop nor
     * pushes a completion into the linked account's Trakt history. The
     * owner's own stop keeps the full push-recovery accounting (same pins as
     * the existing recovery test: one refresh, one re-push).
     */
    public function testBoundLinkForeignStopSkipsScrobbleAndCompletionPush(): void
    {
        $api = new PushRecoveryTraktApi();
        $logger = new CapturingLogger();
        $plugin = $this->wirePushRecoveryPlugin(
            api: $api,
            settings: $this->boundSettings(),
            logger: $logger,
        );

        $plugin->onPlaybackStopped(new PlaybackStopped(
            sessionId: 'sess-2',
            userId: 'user-2',
            mediaItemId: 'mi-1',
            deviceId: 'dev-2',
            finalPositionTicks: 1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
            reachedEnd: true,
        ));
        // S-trakt-051: a gated stop arms nothing — the tick stays empty, so the
        // zero below is the gate holding, not an undriven queue.
        $this->assertSame(0, Timer::tick(), 'the foreign stop must not arm a one-shot');

        $this->assertSame(0, $api->scrobbleStopCalls, 'foreign stop must not scrobble');
        $this->assertSame(0, $api->addToHistoryCalls, 'foreign stop must not push a completion');
        $this->assertStringContainsString(
            'another user ignored',
            implode("\n", $logger->warnings),
            'the refused stop must be diagnosable from the warning log'
        );

        // Control: the owner's stop still walks the one-refresh-one-repush leg.
        $plugin->onPlaybackStopped(new PlaybackStopped(
            sessionId: 'sess-3',
            userId: 'user-1',
            mediaItemId: 'mi-1',
            deviceId: 'dev-1',
            finalPositionTicks: 1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
            reachedEnd: true,
        ));
        // S-trakt-051: drive the owner's stop arm (scrobble + push recovery).
        $this->assertSame(1, Timer::tick(), "the owner's stop rides one one-shot");

        $this->assertSame(1, $api->scrobbleStopCalls, "the owner's stop does scrobble");
        $this->assertSame(
            2,
            $api->addToHistoryCalls,
            "the owner's push keeps its 401 -> refresh -> re-push recovery"
        );
    }

    /**
     * phlix-trakt-010, S-trakt-07b: pause and resume ride the same owner
     * gate (resume reports as a start), and every refused event is logged
     * once — no silent conflation, no silent starvation.
     */
    public function testBoundLinkGatesPauseAndResume(): void
    {
        $repo = new RecordingSettingsRepository();
        $api = new FakeTraktApi();
        $logger = new CapturingLogger();

        $plugin = $this->wiredPluginWithLogger(
            api: $api,
            repo: $repo,
            settings: $this->boundSettings(),
            logger: $logger,
        );

        $plugin->onPlaybackPaused(new PlaybackPaused(
            sessionId: 'sess-2',
            userId: 'user-2',
            mediaItemId: 'mi-1',
            deviceId: 'dev-2',
            positionTicks: 5_000_000,
        ));
        // S-trakt-051: gated events arm nothing; the empty tick proves the gate,
        // not an undriven queue.
        $this->assertSame(0, Timer::tick(), 'a gated pause must not arm a one-shot');
        $this->assertSame(0, $api->scrobblePauseCalls, 'foreign pause must not scrobble');

        $plugin->onPlaybackResumed(new PlaybackResumed(
            sessionId: 'sess-2',
            userId: 'user-2',
            mediaItemId: 'mi-1',
            deviceId: 'dev-2',
            positionTicks: 5_000_000,
        ));
        $this->assertSame(0, Timer::tick(), 'a gated resume must not arm a one-shot');
        $this->assertSame(
            0,
            $api->scrobbleStartCalls,
            'foreign resume rides the start action and stays gated'
        );

        $plugin->onPlaybackPaused($this->pauseEvent());
        $this->assertSame(1, Timer::tick(), "the owner's pause rides the deferred one-shot");
        $this->assertSame(1, $api->scrobblePauseCalls, "the owner's pause passes the gate");
        $this->assertCount(
            2,
            $this->gateWarnings($logger),
            'each refused event is warned exactly once'
        );
    }

    /**
     * phlix-trakt-010, S-trakt-07b: with the owner binding UNSET the
     * disclosed legacy mode stands — a playback event from any userId still
     * scrobbles under the installation's one connected Trakt account. This
     * is the limitation README.md "History and multi-user limitations"
     * states; `linked_user_id` is what closes the scrobble leg.
     */
    public function testUnboundLinkScrobblesEveryUserUnderOneAccount(): void
    {
        $repo = new RecordingSettingsRepository();
        $api = new FakeTraktApi();

        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: $repo,
            settings: $this->freshSettings(),
        );

        $plugin->onPlaybackStarted(new PlaybackStarted(
            sessionId: 'sess-2',
            userId: 'user-2',
            mediaItemId: 'mi-1',
            deviceId: 'dev-2',
            positionTicks: 0,
        ));
        // S-trakt-051: the unbound (legacy) start rides the deferred one-shot.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(
            1,
            $api->scrobbleStartCalls,
            'an event from a different userId still scrobbles under the one '
            . 'connected account — the disclosed unbound mode'
        );
        $this->assertSame([], $repo->saved, 'no credential work, nothing persisted');
    }

    /**
     * phlix-trakt-010, S-trakt-07b: the owner binding lives in the same
     * merge-preserving document as the credentials, so a token rotation
     * (or any credential persist) neither drops nor rewrites it.
     */
    public function testBindingSurvivesPersistRoundTrip(): void
    {
        $repo = new RecordingSettingsRepository();
        $api = new FakeTraktApi();

        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: $repo,
            settings: $this->boundSettings(),
        );

        $plugin->setAccessToken('new-access');

        $this->assertNotSame([], $repo->saved, 'the credential write must persist');
        $last = $repo->saved[array_key_last($repo->saved)];
        $this->assertSame(
            'user-1',
            $last['linked_user_id'] ?? null,
            'the owner binding rides the merge-preserving persist'
        );
        $this->assertSame('testuser', $last['username'] ?? null);
    }

    /**
     * phlix-trakt-010, S-trakt-07b: the binding is non-secret operator
     * metadata, so the redacted SPA projection carries it — while the raw
     * tokens stay behind the S-trakt-15 redaction wall.
     */
    public function testSpaProjectionCarriesBindingWithoutTokens(): void
    {
        $repo = new RecordingSettingsRepository();
        $api = new FakeTraktApi();

        $plugin = $this->makeWiredPlugin(
            api: $api,
            repo: $repo,
            settings: $this->boundSettings(),
        );

        $spa = $plugin->getSettingsForSpa();

        $this->assertSame('user-1', $spa['linked_user_id'] ?? null);
        $this->assertArrayNotHasKey('access_token', $spa);
        $this->assertArrayNotHasKey('refresh_token', $spa);
    }

    // --- trakt-065 (S-trakt-054): the owner binding is validated, not trusted ---

    /**
     * A stored `linked_user_id` used to be shown to the admin SPA as plain
     * healthy metadata even when no Phlix user matched it — the exact shape
     * of the failure: a typo'd or since-deleted id silently kills per-user
     * scrobbling (every event is refused by the owner gate) while the
     * settings screen still advertises the binding. With the users-table
     * seam answering, the projection carries the verdict beside the id.
     */
    public function testSpaProjectionReportsALiveOwnerBindingAsOk(): void
    {
        $plugin = $this->makeWiredPlugin(
            api: new FakeTraktApi(),
            repo: new RecordingSettingsRepository(),
            settings: $this->boundSettings(),
        );
        $db = new \Workerman\MySQL\TestableConnection();
        $db->setResults([[['1' => 1]]]);
        $this->injectDb($plugin, $db);

        $spa = $plugin->getSettingsForSpa();

        $this->assertSame('user-1', $spa['linked_user_id']);
        $this->assertSame(TraktSettings::LINKED_USER_OK, $spa['linked_user_status']);

        // C1 db-seam law: the operator-supplied id travels as a bound
        // parameter — the upstream connection exposes no escaping primitive.
        $calls = $db->getCalls();
        $this->assertCount(1, $calls);
        $this->assertStringContainsString('FROM users WHERE id = ?', $calls[0]['sql']);
        $this->assertSame(['user-1'], $calls[0]['params']);
    }

    public function testSpaProjectionReportsADeadOwnerBindingAsUnresolved(): void
    {
        $plugin = $this->makeWiredPlugin(
            api: new FakeTraktApi(),
            repo: new RecordingSettingsRepository(),
            settings: $this->boundSettings('ghost-user'),
        );
        $db = new \Workerman\MySQL\TestableConnection();
        $db->setResults([[]]); // no user row answers the id
        $this->injectDb($plugin, $db);

        $spa = $plugin->getSettingsForSpa();

        $this->assertSame('ghost-user', $spa['linked_user_id']);
        $this->assertNotSame(
            TraktSettings::LINKED_USER_OK,
            $spa['linked_user_status'],
            'a dead id must never read as healthy'
        );
        $this->assertSame(TraktSettings::LINKED_USER_UNRESOLVED, $spa['linked_user_status']);
    }

    /**
     * Unbound is the disclosed single-account mode, not a broken binding:
     * there is nothing to look up, and the SPA read must not pay a query.
     */
    public function testSpaProjectionReportsUnboundWithoutTouchingTheDatabase(): void
    {
        $plugin = $this->makeWiredPlugin(
            api: new FakeTraktApi(),
            repo: new RecordingSettingsRepository(),
            settings: $this->freshSettings(),
        );
        $db = new \Workerman\MySQL\TestableConnection();
        $this->injectDb($plugin, $db);

        $spa = $plugin->getSettingsForSpa();

        $this->assertNull($spa['linked_user_id']);
        $this->assertSame(TraktSettings::LINKED_USER_UNBOUND, $spa['linked_user_status']);
        $this->assertSame([], $db->getCalls(), 'an unbound link has nothing to resolve');
    }

    /**
     * No DB seam (the shipped host may hand the plugin no Connection) means
     * "cannot tell", never "dead": the binding must not be reported as
     * unresolvable just because this process cannot check it.
     */
    public function testSpaProjectionReportsUnknownWhenNoUsersTableSeamIsBound(): void
    {
        $plugin = $this->makeWiredPlugin(
            api: new FakeTraktApi(),
            repo: new RecordingSettingsRepository(),
            settings: $this->boundSettings(),
        );

        // makeWiredPlugin's container registers no Connection, so $db is null.
        $spa = $plugin->getSettingsForSpa();

        $this->assertSame('user-1', $spa['linked_user_id']);
        $this->assertSame(TraktSettings::LINKED_USER_UNKNOWN, $spa['linked_user_status']);
    }

    /**
     * A failed lookup (throw, or upstream's `false` statement signal) is
     * UNKNOWN — folding a transient read failure into UNRESOLVED would let a
     * DB blake rewrite a working operator binding.
     */
    public function testResolveLinkedUserStatusNeverCallsAFailedLookupUnresolved(): void
    {
        $throwing = new class extends \Workerman\MySQL\Connection {
            public function __construct()
            {
                parent::__construct('localhost', '3306', 'user', 'pass', 'test');
            }

            public function query(string $sql, array $params = []): array|false
            {
                throw new \RuntimeException('simulated read failure');
            }
        };
        $logger = new CapturingLogger();
        $plugin = new TraktPlugin($this->boundSettings(), $logger);
        $this->injectDb($plugin, $throwing);

        $this->assertSame(TraktSettings::LINKED_USER_UNKNOWN, $plugin->resolveLinkedUserStatus('user-1'));
        $this->assertTrue(
            $logger->hasWarningContaining('linked_user_id lookup failed'),
            'a failed lookup is named, never silent'
        );

        $failedStatement = new \Workerman\MySQL\TestableConnection();
        $failedStatement->setResults([false]);
        $this->injectDb($plugin, $failedStatement);

        $this->assertSame(TraktSettings::LINKED_USER_UNKNOWN, $plugin->resolveLinkedUserStatus('user-1'));
    }

    /**
     * The persist-side half of the finding: a binding NEWER than the last
     * observed stored document that names no user is refused — the dead id is
     * reverted to storage's value in memory and the credential write of the
     * same call still lands (PG-139 custody outranks the binding check).
     * This is the seam S-trakt-022's ceremony capture consults, so a typo'd
     * authorizer id never reaches settings_json at all.
     */
    public function testPersistRefusesToWriteABindingThatNamesNoUser(): void
    {
        $repo = new BindingStorageRepository();
        // Storage currently binds a live user; memory carries a new, dead one.
        $repo->stored = ['username' => 'testuser', 'linked_user_id' => 'user-live'];
        $logger = new CapturingLogger();
        $plugin = $this->makeWiredPlugin(
            api: new FakeTraktApi(),
            repo: $repo,
            settings: $this->boundSettings('ghost-user'),
            logger: $logger,
        );
        $db = new \Workerman\MySQL\TestableConnection();
        $db->setResults([[]]);
        $this->injectDb($plugin, $db);

        $plugin->setAccessToken('new-access');

        $this->assertNotSame([], $repo->saved, 'the credential write must still land');
        $last = $repo->saved[array_key_last($repo->saved)];
        $this->assertSame(
            'user-live',
            $last['linked_user_id'] ?? null,
            'the refused binding is reverted to the stored value, never written dead'
        );
        $this->assertSame('new-access', $last['access_token'] ?? null);
        $this->assertTrue(
            $logger->hasErrorContaining('refusing to persist an owner binding'),
            'the refusal is loud and names the fix'
        );
        $this->assertSame(
            'user-live',
            $this->rawSettings($plugin)->linkedUserId,
            'fail closed in memory too: the SPA must not show the refused id'
        );
    }

    /**
     * The twin arm: when storage ALREADY holds the dead binding (the user was
     * deleted after the link), refusing the write would strand a working
     * credential rotation, and silently unbinding would flip the disclosed
     * privacy posture from "only the owner scrobbles" to "everyone scrobbles"
     * on its own. So the write proceeds, the binding stays as the operator
     * left it, and the situation is surfaced as a warning plus the SPA
     * verdict on every read.
     */
    public function testAPersistedDeadBindingWarnsButNeverBlocksTheCredentialWrite(): void
    {
        $repo = new BindingStorageRepository();
        $repo->stored = ['username' => 'testuser', 'linked_user_id' => 'ghost-user'];
        $logger = new CapturingLogger();
        $plugin = $this->makeWiredPlugin(
            api: new FakeTraktApi(),
            repo: $repo,
            settings: $this->boundSettings('ghost-user'),
            logger: $logger,
        );
        $db = new \Workerman\MySQL\TestableConnection();
        $db->setResults([[], []]);
        $this->injectDb($plugin, $db);

        $plugin->setAccessToken('new-access');

        $this->assertNotSame([], $repo->saved, 'a dead binding must never block credential custody');
        $last = $repo->saved[array_key_last($repo->saved)];
        $this->assertSame('new-access', $last['access_token'] ?? null);
        $this->assertSame(
            'ghost-user',
            $last['linked_user_id'] ?? null,
            'the binding is not silently rewritten — clearing it changes who may scrobble'
        );
        $this->assertTrue(
            $logger->hasWarningContaining('no longer resolves to a user'),
            'the dead binding is named in the log, not swallowed'
        );
        $this->assertSame(
            [],
            $logger->errors,
            'the warn arm must not escalate to a refusal'
        );
        $this->assertSame(
            TraktSettings::LINKED_USER_UNRESOLVED,
            $plugin->getSettingsForSpa()['linked_user_status'],
            'and the SPA stops dressing the raw id up as healthy'
        );
    }

    /**
     * An unresolvable binding must not stop an UNLINKED preference save from
     * reaching storage either: the revert is the whole intervention.
     */
    public function testPersistRevertsADeadBindingForAPreferenceOnlyWrite(): void
    {
        $repo = new BindingStorageRepository();
        $repo->stored = ['username' => 'testuser', 'linked_user_id' => null];
        $plugin = $this->makeWiredPlugin(
            api: new FakeTraktApi(),
            repo: $repo,
            settings: $this->boundSettings('ghost-user'),
        );
        $db = new \Workerman\MySQL\TestableConnection();
        $db->setResults([[]]);
        $this->injectDb($plugin, $db);

        (new ReflectionMethod(TraktPlugin::class, 'persistSettings'))->invoke($plugin);

        $this->assertNotSame([], $repo->saved);
        $last = $repo->saved[array_key_last($repo->saved)];
        $this->assertArrayHasKey('linked_user_id', $last);
        $this->assertNull(
            $last['linked_user_id'],
            'the dead binding is dropped back to the stored (unbound) value'
        );
    }

    /**
     * Inject the host DB seam the users-table lookup rides (wireServices()
     * leaves it null for a container that registers no Connection).
     */
    private function injectDb(TraktPlugin $plugin, \Workerman\MySQL\Connection $db): void
    {
        $dbProp = (new ReflectionClass($plugin))->getProperty('db');
        $dbProp->setAccessible(true);
        $dbProp->setValue($plugin, $db);
    }

    /**
     * Settings bound to one Phlix user (S-trakt-07b owner binding); owner
     * defaults to startEvent()/pauseEvent()'s userId.
     */
    private function boundSettings(string $ownerUserId = 'user-1'): TraktSettings
    {
        return new TraktSettings(
            accessToken: 'fresh-access',
            refreshToken: 'fresh-refresh',
            expiresAt: time() + 3600,
            username: 'testuser',
            linkedUserId: $ownerUserId,
        );
    }

    /**
     * makeWiredPlugin() with an injected CapturingLogger: gate refusals are
     * warned, and the warning text is part of the contract.
     */
    private function wiredPluginWithLogger(
        FakeTraktApi $api,
        RecordingSettingsRepository $repo,
        TraktSettings $settings,
        CapturingLogger $logger,
    ): TraktPlugin {
        $plugin = new TraktPlugin($settings, $logger, $api, $repo);

        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => null,
            // wireServices adopts the container logger over a NullLogger
            // instance; ours extends NullLogger, so hand it through the
            // container exactly as production would.
            \Psr\Log\LoggerInterface::class => $logger,
        ]);
        $plugin->onEnable($container);
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        return $plugin;
    }

    /**
     * PG-128 end-to-end: the operator config read at the composition root
     * (initApi) is THE source for the OAuth redirect URI — the API client it
     * builds must carry the configured value verbatim, not a value re-read
     * through a second raw include inside TraktApi.
     */
    public function testInitApiFeedsTheOperatorRedirectUriToTheApiClient(): void
    {
        $plugin = new TraktPlugin(null, new CapturingLogger());
        $config = [
            'client_id' => 'cid-1',
            'client_secret' => 'sec-1',
            'redirect_uri' => 'https://cfg.example/api/v1/oauth/trakt/callback',
        ];

        (new \ReflectionMethod(TraktPlugin::class, 'initApi'))->invoke($plugin, $config);

        $api = (new \ReflectionProperty(TraktPlugin::class, 'api'))->getValue($plugin);
        $this->assertNotNull($api, 'operator credentials must build the API client');

        $authUrl = $api->getAuthUrl('state-x', 'verifier-y');
        $this->assertStringContainsString(rawurlencode($config['redirect_uri']), $authUrl);
        $this->assertStringNotContainsString('localhost', $authUrl);
    }

    /**
     * PG-128 fail-loud: with an empty operator config initApi() used to
     * decline in total silence; the missing keys must be named.
     */
    public function testInitApiWarnsNamingMissingOperatorCredentials(): void
    {
        $logger = new CapturingLogger();
        $plugin = new TraktPlugin(null, $logger);

        (new \ReflectionMethod(TraktPlugin::class, 'initApi'))->invoke($plugin, []);

        $this->assertNull((new \ReflectionProperty(TraktPlugin::class, 'api'))->getValue($plugin));
        $joined = implode("\n", $logger->warnings);
        $this->assertStringContainsString('client_id', $joined);
        $this->assertStringContainsString('client_secret', $joined);
    }

    /**
     * S-trakt-040 (finding trakt-042): the built-in localhost default is
     * gone. An operator config with no usable redirect_uri (missing or the
     * empty string, which the composition root normalizes to absent) still
     * builds the client — every API and refresh leg works without a
     * callback — but the authorize leg is REFUSED, loudly, and the warning
     * says the ceremony is gated rather than describing a fallback that no
     * longer exists.
     */
    public function testInitApiWithoutRedirectUriGatesTheCeremonyInsteadOfDefaulting(): void
    {
        $logger = new CapturingLogger();
        $plugin = new TraktPlugin(null, $logger);

        (new \ReflectionMethod(TraktPlugin::class, 'initApi'))->invoke($plugin, [
            'client_id' => 'cid-1',
            'client_secret' => 'sec-1',
            'redirect_uri' => '',
        ]);

        $api = (new \ReflectionProperty(TraktPlugin::class, 'api'))->getValue($plugin);
        $this->assertNotNull($api, 'a missing callback must not disable the API client');

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessageMatches('/without a configured redirect_uri/');
        $api->getAuthUrl('state-x', 'verifier-y');
    }

    /**
     * The no-callback warning must name the setting to set, and must stop
     * describing a default the client can no longer send.
     */
    public function testInitApiNoRedirectUriWarningNamesTheSettingNotADefault(): void
    {
        $logger = new CapturingLogger();
        $plugin = new TraktPlugin(null, $logger);

        (new \ReflectionMethod(TraktPlugin::class, 'initApi'))->invoke($plugin, [
            'client_id' => 'cid-1',
            'client_secret' => 'sec-1',
        ]);

        $joined = implode("\n", $logger->warnings);
        $this->assertStringContainsString('redirect_uri', $joined);
        $this->assertStringContainsString('TRAKT_REDIRECT_URI', $joined);
        $this->assertStringNotContainsString('falling back', $joined);
        $this->assertStringNotContainsString('localhost', $joined);
    }

    /**
     * S-trakt-040 (finding trakt-066): a malformed redirect_uri used to reach
     * the wire and die inside the upstream ceremony. Admission now happens at
     * construction, and the composition root converts the rejection into the
     * same inert posture as missing credentials — one warning, no API client —
     * rather than an exception out of onEnable.
     */
    public function testInitApiRefusesAMalformedRedirectUriAndStaysInert(): void
    {
        $logger = new CapturingLogger();
        $plugin = new TraktPlugin(null, $logger);

        (new \ReflectionMethod(TraktPlugin::class, 'initApi'))->invoke($plugin, [
            'client_id' => 'cid-1',
            'client_secret' => 'sec-1',
            'redirect_uri' => 'http://insecure.example/callback',
        ]);

        $this->assertNull(
            (new \ReflectionProperty(TraktPlugin::class, 'api'))->getValue($plugin),
            'a rejected redirect_uri must not leave a live API client behind'
        );
        $joined = implode("\n", $logger->warnings);
        $this->assertStringContainsString('redirect_uri', $joined);
        $this->assertStringContainsString('https', $joined);
    }

    // --- PG-132: dead credential must not schedule a doomed scrobble --------

    /**
     * All four playback handlers ran ensureFreshToken() and DISCARDED the
     * bool: when the token was expired AND the refresh failed, they still
     * scheduled the scrobble with the known-dead access token — a doomed
     * round-trip per event that additionally re-entered the 401 retry path.
     * The scheduled-sync entry (pullHistoryWithAuthRecovery) already skips
     * on false; the playback legs must honor the same answer.
     */
    public function testPlaybackStartSkipsScrobbleWhenCredentialCannotBeRecovered(): void
    {
        $api = new FakeTraktApi();
        $api->throwOnFirstRefresh = true;
        $plugin = $this->makeWiredPlugin($api, new RecordingSettingsRepository(), $this->expiredSettings());

        $plugin->onPlaybackStarted($this->startEvent());

        $this->assertSame(1, $api->refreshCalls, 'the refresh is attempted once');
        $this->assertSame(0, $api->scrobbleStartCalls, 'a known-dead credential must not scrobble');
    }

    public function testPlaybackPausedSkipsScrobbleWhenCredentialCannotBeRecovered(): void
    {
        $api = new FakeTraktApi();
        $api->throwOnFirstRefresh = true;
        $plugin = $this->makeWiredPlugin($api, new RecordingSettingsRepository(), $this->expiredSettings());

        $plugin->onPlaybackPaused($this->pauseEvent());

        $this->assertSame(1, $api->refreshCalls);
        $this->assertSame(0, $api->scrobblePauseCalls);
    }

    public function testPlaybackResumedSkipsScrobbleWhenCredentialCannotBeRecovered(): void
    {
        $api = new FakeTraktApi();
        $api->throwOnFirstRefresh = true;
        $plugin = $this->makeWiredPlugin($api, new RecordingSettingsRepository(), $this->expiredSettings());

        $plugin->onPlaybackResumed($this->resumeEvent());

        $this->assertSame(1, $api->refreshCalls);
        $this->assertSame(0, $api->scrobbleStartCalls, 'resume maps onto the start leg');
    }

    public function testPlaybackStoppedSkipsScrobbleWhenCredentialCannotBeRecovered(): void
    {
        $api = new FakeTraktApi();
        $api->throwOnFirstRefresh = true;
        $plugin = $this->makeWiredPlugin($api, new RecordingSettingsRepository(), $this->expiredSettings());

        $plugin->onPlaybackStopped($this->stopEvent());
        // S-trakt-051: the credential check now runs INSIDE the deferred stop
        // arm, so the tick is what attempts the refresh and proves the skip.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->refreshCalls);
        $this->assertSame(0, $api->scrobbleStopCalls);
    }

    // --- PG-135: completed-history push carries the pull's recovery law -----

    /**
     * The scheduled pull gets one gated refresh and one re-pull on a 401;
     * the event-driven push had no such path on the parent — syncPhlixToTrakt
     * swallowed the auth error into a silent false, so a revocation at stop
     * time lost the completion credit with no recovery ever attempted. A
     * fresh-credential plugin must rotate once and re-push exactly once.
     */
    public function testHistoryPushRecoversWithOneRefreshAndOneRePush(): void
    {
        $api = new PushRecoveryTraktApi();
        $plugin = $this->wirePushRecoveryPlugin($api);

        $plugin->onPlaybackStopped(new PlaybackStopped(
            sessionId: 'sess-1',
            userId: 'user-1',
            mediaItemId: 'mi-1',
            deviceId: 'dev-1',
            finalPositionTicks: 1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
            reachedEnd: true,
        ));
        // S-trakt-051: the whole stop ceremony (scrobble + push 401→refresh→
        // re-push) rides the queued one-shot; drive the tick.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->refreshCalls, 'exactly one gated refresh after the push 401');
        $this->assertSame(2, $api->addToHistoryCalls, 'the failed push must be replayed exactly once');
        $this->assertSame(
            'rotated-access',
            $api->lastPushToken,
            'the re-push must carry the rotated token, not the dead one'
        );
    }

    /**
     * When the credential cannot be recovered the push degrades LOUDLY and
     * once: no exception may escape the playback handler, and there is
     * exactly one doomed attempt — no retry loop against a dead token.
     */
    public function testHistoryPushDegradesLoudlyWhenCredentialCannotRecover(): void
    {
        $api = new PushRecoveryTraktApi();
        $api->failRefresh = true;
        $plugin = $this->wirePushRecoveryPlugin($api);

        $plugin->onPlaybackStopped(new PlaybackStopped(
            sessionId: 'sess-1',
            userId: 'user-1',
            mediaItemId: 'mi-1',
            deviceId: 'dev-1',
            finalPositionTicks: 1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
            reachedEnd: true,
        ));
        // S-trakt-051: drive the queued stop arm to run the failing ceremony.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->refreshCalls, 'the recovery attempts one exchange');
        $this->assertSame(1, $api->addToHistoryCalls, 'an unrecoverable credential must not be re-grinded');
    }

    /**
     * S-trakt-07 (phlix-trakt-007, stop-path half): one playback stop used
     * to pay TWO identical watch-history SELECTs microseconds apart —
     * `syncToTrakt()` read the row to gate the >= 90% completion, then
     * `syncPhlixToTrakt()` re-read the SAME (profile, item) row to re-judge
     * it. The gate read now rides down the call; one successful stop push
     * costs exactly one read.
     */
    public function testStopPathCompletionPushReadsTheLocalRowOnce(): void
    {
        // The stop push defers inside an open 429 window; start closed so
        // the ceremony takes the push arm, not the journal arm.
        TraktPlugin::resetRateLimit();

        $api = new PushRecoveryTraktApi();
        $watchHistory = new CountingPushWatchHistory();
        // A token the fake accepts on the FIRST attempt: no 401, no
        // refresh, so the ceremony is one push and the gate read is the
        // only row read that can happen.
        $settings = new TraktSettings(
            accessToken: 'rotated-access',
            refreshToken: 'rotated-refresh',
            expiresAt: time() + 3600,
            username: 'testuser',
        );
        $plugin = $this->wirePushRecoveryPlugin($api, $settings, null, $watchHistory);

        $plugin->onPlaybackStopped(new PlaybackStopped(
            sessionId: 'sess-1',
            userId: 'user-1',
            mediaItemId: 'mi-1',
            deviceId: 'dev-1',
            finalPositionTicks: 1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
            reachedEnd: true,
        ));
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->addToHistoryCalls, 'the push landed on the first attempt');
        $this->assertSame(0, $api->refreshCalls);
        $this->assertSame(
            1,
            $watchHistory->reads,
            'the stop gate and the sync layer must share ONE row read, not re-SELECT the same row twice'
        );
    }

    // ------------------------------------------------------------------
    // phlix-trakt-003 — vendored-install resolution: credentials, cipher
    // and the persistence writer must resolve WITHOUT the host config
    // file tier (the <srv>/vendor path resolves above the server root).
    // ------------------------------------------------------------------

    public function testEnvOnlyOperatorConfigInitializesApiWithoutAnyHostFile(): void
    {
        $this->setTraktEnv('TRAKT_CLIENT_ID', 'env-id');
        $this->setTraktEnv('TRAKT_CLIENT_SECRET', 'env-secret');

        // Bare plugin, sparse container: no file tier exists at this venue
        // (the production default path resolves ABOVE the server root in a
        // vendored install — the very shape of the finding), no api seam,
        // no admin store. The env tier alone must let initApi() construct
        // the real client; before phlix-trakt-003 the plugin sat inert with
        // a null api and one warning.
        $plugin = new TraktPlugin();
        $plugin->onEnable(new StubContainer([]));

        $apiProp = new \ReflectionClass($plugin);
        $api = $apiProp->getProperty('api');
        $api->setAccessible(true);

        $this->assertInstanceOf(TraktApi::class, $api->getValue($plugin));
    }

    public function testVendoredInstallPersistsRotatedTokensEncryptedViaEnvCipherAndContainerWriter(): void
    {
        $this->setTraktEnv('TRAKT_CLIENT_ID', 'env-id');
        $this->setTraktEnv('TRAKT_CLIENT_SECRET', 'env-secret');
        $this->setTraktEnv('TRAKT_TOKEN_ENCRYPTION_KEY', base64_encode(random_bytes(32)));

        $repo = new RecordingSettingsRepository();
        $api = new FakeTraktApi();
        $api->refreshResult = [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];

        // The persistence writer arrives through the CONTAINER (the vendored
        // host's only route to it), and the cipher through the ENV tier —
        // no file tier, no repository/cipher constructor seams.
        $settings = $this->expiredSettings();
        $plugin = new TraktPlugin($settings, new NullLogger(), $api);
        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => null,
            TraktSettingsRepository::class => $repo,
        ]);
        $plugin->onEnable($container);
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        $plugin->onPlaybackStopped($this->stopEvent());
        // S-trakt-051: rotation + container-writer persist ride the queued arm.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->refreshCalls, 'expired token must refresh');
        $this->assertNotEmpty($repo->saved, 'container-resolved writer must persist');

        $last = $repo->saved[count($repo->saved) - 1];
        // The env key is what made this persist lawful AND encrypted: with no
        // cipher the pre-existing-link path stores plaintext (warn-and-store),
        // which is exactly what these two assertions convict.
        $this->assertStringStartsWith('v1:', $last['access_token']);
        $this->assertNotSame('rotated-access', $last['access_token']);

        $cipherProp = new \ReflectionClass($plugin);
        $cipher = $cipherProp->getProperty('tokenCipher');
        $cipher->setAccessible(true);
        $this->assertInstanceOf(TokenCipher::class, $cipher->getValue($plugin));
        $this->assertSame(
            'rotated-access',
            $cipher->getValue($plugin)->decrypt($last['access_token'])
        );
    }

    public function testAdminSettingsOverlayResolvedFromContainerBeatsEnvTier(): void
    {
        $this->setTraktEnv('TRAKT_CLIENT_ID', 'env-id');

        $adminStore = new \Phlix\Admin\SettingsRepository([
            'trakt.client_id' => ['value' => 'db-id', 'value_type' => 'string'],
        ]);

        // A host that binds Phlix\Admin\SettingsRepository gets the saved
        // admin Settings applied on the PLUGIN path too (pre phlix-trakt-003
        // the plugin always routed with a null handle — the split brain the
        // finding names). No file tier needed.
        $plugin = new TraktPlugin();
        $plugin->onEnable(new StubContainer([
            \Phlix\Admin\SettingsRepository::class => $adminStore,
        ]));

        $load = new \ReflectionMethod($plugin, 'loadConfig');
        $load->setAccessible(true);
        $result = $load->invoke($plugin, '/nonexistent/trakt_config_test.php');

        $this->assertSame('db-id', $result['client_id'], 'saved setting must beat the env tier');
    }

    /**
     * Publish a TRAKT_* value on every channel the env tier reads.
     *
     * @param string $name  Variable name
     * @param string $value Value
     */
    private function setTraktEnv(string $name, string $value): void
    {
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    protected function setUp(): void
    {
        // S-trakt-062: the base hook clears the static history watermark
        // before every test (trakt-095), so no shuffled run inherits one.
        parent::setUp();

        // S-trakt-051: the Workerman Timer stub now queues one-shots until an
        // explicit tick, so every test must start from a clean arm queue —
        // a leftover pending arm from another test would fire into it.
        Timer::reset();

        $this->envSnapshot = [];

        foreach (self::QUARANTINED_ENV_NAMES as $name) {
            $this->envSnapshot[$name] = getenv($name);
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envSnapshot as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }

            unset($_ENV[$name], $_SERVER[$name]);
        }

        $this->envSnapshot = [];

        parent::tearDown();
    }

    /**
     * Build a plugin wired for the reachedEnd push path: the event leg needs
     * a resolvable media item, and syncToTrakt additionally needs the
     * watch-history + DB collaborators that onEnable leaves null in the
     * stub container (set by reflection, same idiom as the pull tests).
     */
    private function wirePushRecoveryPlugin(
        PushRecoveryTraktApi $api,
        ?TraktSettings $settings = null,
        ?CapturingLogger $logger = null,
        ?\Phlix\Auth\WatchHistory $watchHistory = null,
    ): TraktPlugin {
        $settings ??= $this->freshSettings();
        $logger ??= new NullLogger();
        $plugin = new TraktPlugin($settings, $logger, $api, new RecordingSettingsRepository());

        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => null,
            // onEnable's wireServices adopts the container logger over a
            // NullLogger-shaped injected one; supply ours so captured
            // warnings survive the wiring (production wires the same way).
            \Psr\Log\LoggerInterface::class => $logger,
        ]);
        $plugin->onEnable($container);
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        $ref = new \ReflectionClass($plugin);
        if ($watchHistory === null) {
            // Harness default: a complete row for the pushed item. An
            // injected stub (e.g. the S-trakt-07 read-count pin) keeps its
            // own behavior.
            $watchHistory = $this->createStub(\Phlix\Auth\WatchHistory::class);
            $watchHistory->method('getForMediaItem')->willReturn([
                'media_name' => 'Test Movie',
                'media_type' => 'movie',
                'metadata' => ['tmdb_id' => 42],
                'progress_percent' => 95.0,
                'last_watched_at' => '2024-06-15T12:00:00Z',
                'duration_ticks' => 1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
            ]);
        }
        $watchProp = $ref->getProperty('watchHistory');
        $watchProp->setAccessible(true);
        $watchProp->setValue($plugin, $watchHistory);

        $dbProp = $ref->getProperty('db');
        $dbProp->setAccessible(true);
        $dbProp->setValue($plugin, new \Workerman\MySQL\TestableConnection());

        return $plugin;
    }

    // --- S-trakt-04: persist integrity (phlix-trakt-004/015/016) ---------------

    /**
     * phlix-trakt-016: the host UPDATEs the WHOLE settings_json column with
     * whatever the repository is handed, and the settings VO carries only the
     * eight credential/preference keys — no `enabled`, no unmodeled host keys.
     * A plugin-side persist must therefore merge over the last configuration
     * map (read-modify-write), preserving the gate and unrelated keys, or the
     * next boot reads enabled absent -> false and the sync timer never arms.
     */
    public function testPersistMergesEnabledAndUnrelatedHostKeysIntoPayload(): void
    {
        $repo = new RecordingSettingsRepository();
        $api = new FakeTraktApi();
        $api->refreshResult = [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];
        $cipher = new RecordingCipher();

        $settings = $this->expiredSettings();
        $plugin = new TraktPlugin($settings, new NullLogger(), $api, $repo, $cipher);
        $container = new StubContainer([
            \Phlix\Media\Library\ItemRepository::class => new FakeItemRepository(),
            \Phlix\Auth\WatchHistory::class => null,
        ]);
        $plugin->onEnable($container);
        $plugin->configure(array_merge(
            $settings->toArray(),
            ['enabled' => true, 'client_id' => 'cid-42', 'note' => ['keep' => 'me']],
        ));

        $plugin->onPlaybackStopped($this->stopEvent());
        // S-trakt-051: the merge-preserving persist rides the queued stop arm.
        $this->assertSame(1, Timer::tick());

        $this->assertSame(1, $api->refreshCalls);
        $this->assertNotEmpty($repo->saved, 'persistence writer must be invoked');
        $last = $repo->saved[count($repo->saved) - 1];

        $this->assertTrue($last['enabled'], 'the plugin must never persist its own gate away');
        $this->assertSame('cid-42', $last['client_id'], 'unrelated host keys survive the write');
        $this->assertSame(['keep' => 'me'], $last['note']);
        $this->assertSame('testuser', $last['username']);
        $this->assertStringStartsWith('ENC(', (string) $last['access_token'], 'merge must not bypass encryption');
    }

    /**
     * phlix-trakt-004: a persist failure AFTER a successful rotation is
     * credential-custody loss on the next boot — the rotated refresh token was
     * already consumed upstream, while storage still holds the spent pair.
     * Warning-only was the defect: the write is now flagged dirty (ERROR
     * logged) and retried on the next ensureFreshToken() entry.
     */
    public function testPersistFailureAfterRotationIsErrorLoggedAndRetried(): void
    {
        $repo = new RecordingSettingsRepository();
        $repo->failNext = true;
        $api = new FakeTraktApi();
        $api->refreshResult = [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 7200,
        ];
        $logger = new CapturingLogger();

        $settings = $this->expiredSettings();
        $plugin = new TraktPlugin($settings, $logger, $api, $repo, null);
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));

        $this->assertTrue($plugin->ensureFreshToken(), 'rotation completes in memory');
        $this->assertSame(1, $api->refreshCalls);
        $this->assertSame([], $repo->saved, 'the failing write recorded nothing');
        $this->assertTrue(
            $logger->hasErrorContaining('not durably stored'),
            'a credential-bearing persist failure is ERROR, not a warning',
        );

        $this->assertTrue($plugin->ensureFreshToken());
        $this->assertCount(1, $repo->saved, 'the deferred write must be retried');
        $this->assertSame('rotated-access', $repo->saved[0]['access_token']);

        $this->assertTrue($plugin->ensureFreshToken());
        $this->assertCount(1, $repo->saved, 'a flushed write is not rewritten');
    }

    /**
     * phlix-trakt-015: TRK-4 refused to MINT a fresh plaintext credential, but
     * a pre-existing link whose STORED form is a cipher envelope still degraded
     * to plaintext on re-persist when the cipher went missing. Silent
     * downgrade of existing ciphertext is now refused the same way (ERROR,
     * nothing written), and the in-memory pair the plugin cannot custody is
     * dropped (TRK-S4 fail-closed) rather than advertised as linked.
     */
    public function testEncryptedStoredLinkRefusesSilentPlaintextRepersist(): void
    {
        $cipher = new SodiumTokenCipher(str_repeat("\x22", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $stored = [
            'access_token' => $cipher->encrypt('linked-access'),
            'refresh_token' => $cipher->encrypt('linked-refresh'),
            'expires_at' => time() + 3600,
            'username' => 'dave',
            'enabled' => true,
        ];
        $repo = new RecordingSettingsRepository();
        $logger = new CapturingLogger();

        // No cipher available to the plugin while storage holds envelopes.
        $plugin = new TraktPlugin(TraktSettings::fromArray($stored), $logger, null, $repo, null);
        $plugin->configure($stored);

        $plugin->setAccessToken('brand-new-plaintext');

        $this->assertSame([], $repo->saved, 'ciphertext storage form must not be clobbered with plaintext');
        $this->assertNull(
            $this->rawSettings($plugin)->accessToken,
            'fail closed in memory: the pair that cannot be custodied is dropped',
        );
        $this->assertTrue(
            $logger->hasErrorContaining('refusing'),
            'the refusal is loud (ERROR), naming the fix',
        );
    }

    /**
     * trakt-049 (S-trakt-045): a foreign `v2:` envelope used to read as
     * "not encrypted" — the SPA flag lied and the refuse-re-persist gate
     * went blind, so a later cipher-less save could rewrite the unopenable
     * row as plaintext. The claim now travels: encrypted-unknown in the SPA
     * projection, and the downgrade gate refuses on it.
     */
    public function testForeignEnvelopeClaimsEncryptedAndRefusesPlaintextRepersist(): void
    {
        $stored = [
            'access_token' => 'v2:Zm9yZWlnbi1hY2Nlc3MtYmxvYg',
            'refresh_token' => 'v2:Zm9yZWlnbi1yZWZyZXNoLWJsb2',
            'expires_at' => time() + 3600,
            'username' => 'kim',
            'enabled' => true,
        ];
        $repo = new RecordingSettingsRepository();
        $logger = new CapturingLogger();

        // No cipher: the foreign legs drop at hydrate (nothing here can open
        // them) and the row keeps its encrypted claim.
        $plugin = new TraktPlugin(TraktSettings::fromArray($stored), $logger, null, $repo, null);
        $plugin->configure($stored);

        $spa = $plugin->getSettingsForSpa();
        $this->assertTrue($spa['token_encrypted'], 'a foreign envelope is still an encrypted claim');
        $this->assertSame(
            TraktSettings::STORAGE_FORM_ENCRYPTED_UNKNOWN,
            $spa['token_storage_form'],
            'and the SPA can tell it apart from our own v1: form',
        );

        // The refuse gate must see the row: a plaintext re-persist over
        // credentials this plugin cannot open is exactly the rewrite the
        // phlix-trakt-015 gate exists to stop.
        $plugin->setAccessToken('brand-new-plaintext');

        $this->assertSame([], $repo->saved, 'an unopenable encrypted row must not be clobbered with plaintext');
        $this->assertTrue($logger->hasErrorContaining('refusing'));
    }

    /**
     * trakt-049 (S-trakt-045): with a cipher BOUND, a foreign envelope is a
     * settled verdict at hydrate, not the PG-126 boot shape — the pair drops
     * (it never reaches decrypt()'s pass-through as a literal Bearer string)
     * and the blind spot is named loudly.
     */
    public function testForeignEnvelopeDropsAndReportsOnceCipherIsBound(): void
    {
        $stored = [
            'access_token' => 'v2:Zm9yZWlnbi1hY2Nlc3MtYmxvYg',
            'refresh_token' => 'v2:Zm9yZWlnbi1yZWZyZXNoLWJsb2',
            'expires_at' => time() + 3600,
            'username' => 'kim',
            'enabled' => true,
        ];
        $logger = new CapturingLogger();
        $cipher = new SodiumTokenCipher(str_repeat("\x5c", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));

        $plugin = new TraktPlugin(new TraktSettings(), $logger, new FakeTraktApi(), null, $cipher);
        $plugin->configure($stored);

        $settings = $this->rawSettings($plugin);
        $this->assertNull($settings->accessToken, 'a foreign envelope is not a bearer token');
        $this->assertFalse($settings->hasTokens());
        $this->assertTrue($logger->hasErrorContaining('cannot open'));
    }

    /**
     * trakt-067 (S-trakt-045): the substitution case. A row stamped by a past
     * encrypted adoption whose token fields now hold legacy-SHAPED plaintext
     * — a settings-column writer swapped the ciphertext out. The stamp says
     * this row was never pre-encryption, so the plain-looking legs are
     * refused and the substitution is named, not passed through as the
     * account's credential.
     */
    public function testProvenanceStampedSubstitutionIsRefusedAndReported(): void
    {
        $stored = [
            TraktSettings::TOKEN_PROVENANCE_KEY => TraktSettings::TOKEN_PROVENANCE_V1,
            'access_token' => 'substituted-access',
            'refresh_token' => 'substituted-refresh',
            'expires_at' => time() + 3600,
            'username' => 'kim',
            'enabled' => true,
        ];
        $logger = new CapturingLogger();
        $cipher = new SodiumTokenCipher(str_repeat("\x5c", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));

        $plugin = new TraktPlugin(new TraktSettings(), $logger, new FakeTraktApi(), null, $cipher);
        $plugin->configure($stored);

        $settings = $this->rawSettings($plugin);
        $this->assertNull($settings->accessToken, 'unmarked legs under an encrypted claim are refused');
        $this->assertFalse($settings->hasTokens());
        $this->assertTrue($logger->hasErrorContaining('substitution was refused'));

        $spa = $plugin->getSettingsForSpa();
        $this->assertTrue($spa['token_encrypted']);
        $this->assertSame(TraktSettings::STORAGE_FORM_ENCRYPTED_UNKNOWN, $spa['token_storage_form']);
    }

    /**
     * trakt-067 (S-trakt-045) companion law: the first encrypted persist is
     * what stamps the row, and the stamp rides every later save — so the
     * provenance claim outlives each individual credential generation.
     */
    public function testEncryptedPersistStampsProvenanceIntoStorage(): void
    {
        $cipher = new SodiumTokenCipher(str_repeat("\x22", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $repo = new RecordingSettingsRepository();
        $settings = new TraktSettings(
            accessToken: 'stamp-access',
            refreshToken: 'stamp-refresh',
            expiresAt: time() + 3600,
            username: 'erin',
        );

        $plugin = new TraktPlugin($settings, new NullLogger(), null, $repo, $cipher);
        $plugin->configure(array_merge($settings->toArray(), ['enabled' => true]));
        $plugin->setAccessToken('rotated-access');

        $this->assertCount(1, $repo->saved);
        $this->assertSame(
            TraktSettings::TOKEN_PROVENANCE_V1,
            $repo->saved[0][TraktSettings::TOKEN_PROVENANCE_KEY],
            'the adoption write carries the provenance stamp',
        );
    }

    /**
     * trakt-049 (S-trakt-045), PG-126 twin: a foreign-envelope row boots
     * SILENT at configure() — the cipher-less first pass is the normal shape
     * — and the alarm fires once cipher resolution has actually failed at
     * onEnable(), exactly like the sealed-pair law it mirrors.
     */
    public function testForeignEnvelopeBootIsSilentAtConfigureAndLoudAfterResolutionFails(): void
    {
        $stored = [
            'enabled' => true,
            'access_token' => 'v2:Zm9yZWlnbi1hY2Nlc3MtYmxvYg',
            'refresh_token' => 'v2:Zm9yZWlnbi1yZWZyZXNoLWJsb2',
            'expires_at' => time() + 3600,
            'username' => 'hana',
        ];
        $logger = new CapturingLogger();

        $plugin = new TraktPlugin(new TraktSettings(), $logger, new FakeTraktApi(), null, null);
        $plugin->configure($stored);

        $this->assertFalse(
            $logger->hasErrorContaining('no token cipher'),
            'the configure() pass is the normal boot shape: the drop is silent there',
        );

        $plugin->onEnable(new StubContainer([
            \Psr\Log\LoggerInterface::class => $logger,
        ]));

        $this->assertTrue(
            $logger->hasErrorContaining('no token cipher'),
            'a row claiming encryption with no cipher to honour it is loud once resolution has failed',
        );
    }
}

/**
 * API stand-in for the reachedEnd history push: the FIRST push answers 401
 * with the pre-refresh token and the rotated token succeeds; the refresh
 * itself is counted and can be made to fail. scrobbleStop stays benign so
 * the event leg does not interfere with the push accounting.
 *
 * @internal test seam
 */
final class PushRecoveryTraktApi extends TraktApi
{
    public int $refreshCalls = 0;
    public int $scrobbleStopCalls = 0;
    public int $addToHistoryCalls = 0;
    public string $lastPushToken = '';
    public bool $failRefresh = false;

    public function __construct()
    {
        parent::__construct(new NullHttpClient(), 'client-id', 'client-secret', new NullLogger());
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        $this->refreshCalls++;

        if ($this->failRefresh) {
            throw new TraktApiException('refresh boom', 500);
        }

        return [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 3600,
        ];
    }

    public function scrobbleStop(\Phlix\Media\Library\MediaItem $item, float $progress, string $accessToken): array
    {
        $this->scrobbleStopCalls++;

        return ['action' => 'stop', 'watched_at' => '2026-06-28T00:00:00Z'];
    }

    public function addToHistory(
        \Phlix\Media\Library\MediaItem $item,
        \DateTimeImmutable $watchedAt,
        string $accessToken
    ): array {
        $this->addToHistoryCalls++;
        $this->lastPushToken = $accessToken;

        if ($accessToken !== 'rotated-access') {
            throw new TraktAuthenticationException('Expired token', 401);
        }

        return ['added' => ['movies' => 1]];
    }
}

/**
 * WatchHistory double for the S-trakt-07 stop-path pin: counts every
 * getForMediaItem() read so a test can assert the stop gate and the sync
 * layer share ONE row read instead of re-SELECTing the same (profile, item)
 * row twice. Returns a completed (>= 90%) row with an external id so the
 * push passes both the caller's completion gate and the sync layer's own
 * re-judgement.
 *
 * @internal test seam
 */
final class CountingPushWatchHistory extends \Phlix\Auth\WatchHistory
{
    public int $reads = 0;

    public function getForMediaItem(string $profileId, string $mediaItemId): ?array
    {
        $this->reads++;

        return [
            'media_name' => 'Test Movie',
            'media_type' => 'movie',
            'metadata' => ['tmdb_id' => 42],
            'progress_percent' => 95.0,
            'last_watched_at' => '2024-06-15T12:00:00Z',
            'duration_ticks' => 1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
        ];
    }
}

/**
 * Fake TraktApi that records refresh/scrobble calls and can simulate a 401.
 */
final class FakeTraktApi extends TraktApi
{
    public int $refreshCalls = 0;
    public int $scrobbleStartCalls = 0;
    public int $scrobbleStopCalls = 0;
    public int $scrobblePauseCalls = 0;
    public bool $throwAuthOnFirstScrobble = false;
    public bool $throwOnFirstRefresh = false;
    public string $lastScrobbleToken = '';
    /** Number of revoke attempts (S-trakt-053). */
    public int $revokeCalls = 0;
    /** Token last handed to revokeToken() (S-trakt-053). */
    public ?string $lastRevokeToken = null;
    /** Make revokeToken() throw — the failure arm of the unlink leg. */
    public bool $throwOnRevoke = false;
    /** Progress value (percent) passed to the most recent scrobble call. */
    public float $lastProgress = -1.0;

    /** @var array<string, mixed> */
    public array $refreshResult = [
        'access_token' => 'rotated-access',
        'refresh_token' => 'rotated-refresh',
        'expires_in' => 3600,
    ];

    public function __construct()
    {
        parent::__construct(new NullHttpClient(), 'client-id', 'client-secret', new NullLogger());
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        $this->refreshCalls++;

        if ($this->throwOnFirstRefresh && $this->refreshCalls === 1) {
            throw new TraktApiException('refresh boom', 500);
        }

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

    public function scrobbleStart(\Phlix\Media\Library\MediaItem $item, float $progress, string $accessToken): array
    {
        $this->scrobbleStartCalls++;
        $this->lastScrobbleToken = $accessToken;
        $this->lastProgress = $progress;

        if ($this->throwAuthOnFirstScrobble && $this->scrobbleStartCalls === 1) {
            throw new TraktAuthenticationException('Unauthorized', 401);
        }

        return ['action' => 'start', 'watched_at' => '2026-06-28T00:00:00Z'];
    }

    public function scrobbleStop(\Phlix\Media\Library\MediaItem $item, float $progress, string $accessToken): array
    {
        $this->scrobbleStopCalls++;
        $this->lastScrobbleToken = $accessToken;
        $this->lastProgress = $progress;

        if ($this->throwAuthOnFirstScrobble && $this->scrobbleStopCalls === 1) {
            throw new TraktAuthenticationException('Unauthorized', 401);
        }

        return ['action' => 'stop', 'watched_at' => '2026-06-28T00:00:00Z'];
    }

    public function scrobblePause(\Phlix\Media\Library\MediaItem $item, float $progress, string $accessToken): array
    {
        $this->scrobblePauseCalls++;
        $this->lastScrobbleToken = $accessToken;
        $this->lastProgress = $progress;

        if ($this->throwAuthOnFirstScrobble && $this->scrobblePauseCalls === 1) {
            throw new TraktAuthenticationException('Unauthorized', 401);
        }

        return ['action' => 'pause', 'watched_at' => '2026-06-28T00:00:00Z'];
    }
}

/**
 * Fake whose refreshAccessToken() RE-ENTERS the plugin's ensureFreshToken()
 * once, while the single-flight gate is held, to simulate a second
 * near-simultaneous playback event arriving mid-refresh (no coroutine needed).
 * It records whether that re-entrant call performed a SECOND refresh.
 */
final class ReentrantRefreshApi extends TraktApi
{
    public int $refreshCalls = 0;
    public bool $reentrantRefreshedAgain = false;
    public ?TraktPlugin $plugin = null;
    private bool $reentered = false;

    /** @var array<string, mixed> */
    public array $refreshResult = [
        'access_token' => 'rotated-access',
        'refresh_token' => 'rotated-refresh',
        'expires_in' => 7200,
    ];

    public function __construct()
    {
        parent::__construct(new NullHttpClient(), 'client-id', 'client-secret', new NullLogger());
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        $this->refreshCalls++;

        // On the FIRST exchange (gate held by the owner), re-enter once to
        // simulate the concurrent second caller. If the gate is sound, this
        // re-entrant ensureFreshToken() must NOT cause another exchange.
        if (!$this->reentered && $this->plugin !== null) {
            $this->reentered = true;
            $callsBefore = $this->refreshCalls;
            $this->plugin->ensureFreshToken();
            if ($this->refreshCalls > $callsBefore) {
                $this->reentrantRefreshedAgain = true;
            }
        }

        return $this->refreshResult;
    }
}

/**
 * Fake whose refreshAccessToken() YIELDS (Coroutine::sleep) so a second
 * coroutine can reach ensureFreshToken() and block on the single-flight gate
 * while this exchange is in flight. Requires ext-swoole.
 */
final class YieldingRefreshApi extends TraktApi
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
        parent::__construct(new NullHttpClient(), 'client-id', 'client-secret', new NullLogger());
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        $this->refreshCalls++;

        // Yield so the sibling coroutine runs and parks on the gate before we
        // rotate. Cooperative — never a blocking sleep.
        if (\class_exists(\Swoole\Coroutine::class) && \Swoole\Coroutine::getCid() > 0) {
            \Swoole\Coroutine::sleep(0.02);
        }

        return $this->refreshResult;
    }
}

/**
 * Fake whose scrobbles reject any token but the rotated one (a true 401 until
 * rotation) and whose refreshAccessToken() re-enters the plugin with a second
 * PlaybackStopped while the exchange is in flight — the 401-recovery twin of
 * ReentrantRefreshApi. A sound gate refuses the re-entrant caller a second
 * exchange (review trakt__secaudit Major-1 / trakt__srphp M4).
 */
final class ReentrantAuth401Api extends TraktApi
{
    public int $refreshCalls = 0;
    public int $scrobbleStopCalls = 0;
    public bool $reentrantExchange = false;
    public ?TraktPlugin $plugin = null;
    private bool $reentered = false;

    /** @var array<string, mixed> */
    public array $refreshResult = [
        'access_token' => 'rotated-access',
        'refresh_token' => 'rotated-refresh',
        'expires_in' => 7200,
    ];

    public function __construct()
    {
        parent::__construct(new NullHttpClient(), 'client-id', 'client-secret', new NullLogger());
    }

    public function scrobbleStop(\Phlix\Media\Library\MediaItem $item, float $progress, string $accessToken): array
    {
        $this->scrobbleStopCalls++;

        if ($accessToken !== 'rotated-access') {
            throw new TraktAuthenticationException('Unauthorized', 401);
        }

        return ['action' => 'stop', 'watched_at' => '2026-10-30T00:00:00Z'];
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        $this->refreshCalls++;

        if (!$this->reentered && $this->plugin !== null) {
            $this->reentered = true;
            $callsBefore = $this->refreshCalls;
            // Second playback stops mid-exchange → its scrobble 401s → its
            // recovery must be refused by the single-flight gate.
            $this->plugin->onPlaybackStopped(new PlaybackStopped(
                'sess-2',
                'user-1',
                'mi-1',
                'dev-1',
                1000 * \Phlix\Auth\WatchHistory::TICKS_PER_SECOND,
                false,
            ));
            // S-trakt-051: the reentrant stop only ARMS under the queue-until-
            // tick stub. Drive its one-shot HERE so its scrobble/401/gate-
            // refusal runs while the owner's exchange is still in flight — the
            // exact mid-exchange interleaving the shipped inline stub gave for
            // free, and the single-flight gate law this test exists to pin.
            Timer::tick();
            if ($this->refreshCalls > $callsBefore) {
                $this->reentrantExchange = true;
            }
        }

        return $this->refreshResult;
    }
}

/**
 * Like ReentrantAuth401Api but yields (instead of re-entering) inside the
 * exchange, so two real coroutines can race the 401-recovery path. ext-swoole.
 */
final class YieldingAuth401Api extends TraktApi
{
    public int $refreshCalls = 0;
    public int $scrobbleStopCalls = 0;

    /** @var array<string, mixed> */
    public array $refreshResult = [
        'access_token' => 'rotated-access',
        'refresh_token' => 'rotated-refresh',
        'expires_in' => 7200,
    ];

    public function __construct()
    {
        parent::__construct(new NullHttpClient(), 'client-id', 'client-secret', new NullLogger());
    }

    public function scrobbleStop(\Phlix\Media\Library\MediaItem $item, float $progress, string $accessToken): array
    {
        $this->scrobbleStopCalls++;

        if ($accessToken !== 'rotated-access') {
            throw new TraktAuthenticationException('Unauthorized', 401);
        }

        return ['action' => 'stop', 'watched_at' => '2026-10-30T00:00:00Z'];
    }

    public function refreshAccessToken(string $refreshToken): array
    {
        $this->refreshCalls++;

        if (\class_exists(\Swoole\Coroutine::class) && \Swoole\Coroutine::getCid() > 0) {
            \Swoole\Coroutine::sleep(0.02);
        }

        return $this->refreshResult;
    }
}

/**
 * Captures every settings map passed to save().
 */
final class RecordingSettingsRepository implements TraktSettingsRepository
{
    /** @var array<int, array<string, mixed>> */
    public array $saved = [];

    /** S-trakt-04: make the NEXT save() throw (simulated write failure). */
    public bool $failNext = false;

    public function save(array $settings): void
    {
        if ($this->failNext) {
            $this->failNext = false;
            throw new \RuntimeException('simulated write failure');
        }
        $this->saved[] = $settings;
    }
}

/**
 * Whole-document recorder that ALSO answers the read seam (S-trakt-054): the
 * owner-binding validation compares the in-memory binding against the last
 * observed stored document, so those tests need a repository whose
 * `current()` is observable. Self-contained, like the doubles above.
 *
 * @internal test seam
 */
final class BindingStorageRepository implements TraktSettingsRepository, \Phlix\Plugins\Scrobbler\Trakt\TraktSettingsReader
{
    /** @var array<int, array<string, mixed>> */
    public array $saved = [];

    /** @var array<string, mixed>|null The observable stored row. */
    public ?array $stored = null;

    public function save(array $settings): void
    {
        $this->saved[] = $settings;
        $this->stored = $settings;
    }

    public function current(): array
    {
        return $this->stored ?? [];
    }
}

/**
 * Minimal PSR-11 container that returns pre-registered services.
 *
 * @internal test seam
 */
final class StubContainer implements \Psr\Container\ContainerInterface
{
    /** @param array<string, mixed> $services */
    public function __construct(private array $services = [])
    {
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
 * Reversible, recording fake cipher: wraps plaintext as ENC(<base64>) so a test
 * can prove the persisted value is ciphertext (transformed, not the raw token)
 * while still round-tripping. Records each plaintext it encrypts and passes
 * through any value not in its own wrapper format (legacy plaintext).
 *
 * @internal test seam
 */
final class RecordingCipher implements TokenCipher
{
    /** @var array<int, string> */
    public array $encrypted = [];

    public function encrypt(string $plain): string
    {
        $this->encrypted[] = $plain;

        return 'ENC(' . base64_encode($plain) . ')';
    }

    public function decrypt(string $cipher): string
    {
        if (!str_starts_with($cipher, 'ENC(') || !str_ends_with($cipher, ')')) {
            return $cipher;
        }

        $inner = substr($cipher, 4, -1);
        $decoded = base64_decode($inner, true);

        return $decoded === false ? $cipher : $decoded;
    }
}

/**
 * No-op HTTP client so the FakeTraktApi can satisfy the parent constructor.
 */
final class NullHttpClient implements HttpClientInterface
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

/**
 * Stub ItemRepository: findById() returns a fixed row so findMediaItem()
 * resolves to a MediaItem (via the canonical MediaItem stub's fromRow()).
 *
 * The row carries the host-hydrated shape (phlix-server ItemRepository
 * hydrateItem): BOTH the raw `metadata_json` string column and the decoded
 * `metadata` array. The faithful fromRow() reads only metadata_json, so the
 * external-id flow must survive through that key (review trakt__srphp
 * finding phlix-trakt-022).
 */
class FakeItemRepository
{
    /** @return array<string, mixed>|null */
    public function findById(string $id): ?array
    {
        $metadata = ['trakt_id' => 1, 'imdb_id' => 'tt0000001', 'tmdb_id' => 42];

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

if (!class_exists(\Phlix\Media\Library\ItemRepository::class)) {
    \class_alias(FakeItemRepository::class, \Phlix\Media\Library\ItemRepository::class);
}

// The canonical MediaItem stub lives once in tests/bootstrap.php; the
// duplicate MediaItemStub declaration that used to sit here (fabricating a
// 'movie' type default and reading the wrong row key) is removed.

/**
 * ItemRepository stub whose findById() carries a duration (seconds) in the
 * media metadata, so progress-percent computation has a real denominator.
 * Host-hydrated row shape: metadata_json is the key fromRow() consumes.
 */
final class DurationItemRepository extends FakeItemRepository
{
    public function __construct(private int $durationSeconds)
    {
    }

    /** @return array<string, mixed>|null */
    public function findById(string $id): ?array
    {
        $metadata = [
            'trakt_id' => 1,
            'imdb_id' => 'tt0000001',
            'tmdb_id' => 42,
            'duration_seconds' => $this->durationSeconds,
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
 * TraktPlugin subclass exposing a settable TraktHistorySync seam so the
 * on-demand pull entry point can be verified without a live DB/HTTP round-trip.
 */
final class SeamTraktPlugin extends TraktPlugin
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
 * TraktHistorySync stub recording the profile it was asked to reconcile and
 * returning a configurable written-count, so delegation can be asserted.
 * `throwAuthOnce` simulates a 401 surfacing from inside the real pull.
 */
final class RecordingHistorySync extends TraktHistorySync
{
    public string $lastProfileId = '';
    public int $returnValue = 0;
    public int $pullCalls = 0;
    public bool $throwAuthOnce = false;

    public function syncTraktToPhlix(string $profileId): int
    {
        $this->lastProfileId = $profileId;
        $this->pullCalls++;

        if ($this->throwAuthOnce && $this->pullCalls === 1) {
            throw new TraktAuthenticationException('Unauthorized', 401);
        }

        return $this->returnValue;
    }
}

/**
 * PSR-3 logger that records warning messages for assertions (PG-128).
 *
 * Signature mirrors NullLogger's loose parameter typing so it stays
 * compatible across psr/log majors.
 */
final class CapturingLogger extends NullLogger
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

    public function hasErrorContaining(string $needle): bool
    {
        foreach ($this->errors as $message) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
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
