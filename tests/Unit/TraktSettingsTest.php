<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Plugins\Scrobbler\Trakt\SodiumTokenCipher;
use Phlix\Plugins\Scrobbler\Trakt\TokenCipher;
use Phlix\Plugins\Scrobbler\Trakt\TokenDecryptionFailedException;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use PHPUnit\Framework\TestCase;

final class TraktSettingsTest extends TestCase
{
    public function testConstructorStoresAllValues(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access-token',
            refreshToken: 'test-refresh-token',
            expiresAt: 1699999999,
            syncEnabled: true,
            syncIntervalMinutes: 60,
            scrobbleEnabled: false,
            username: 'testuser'
        );

        $this->assertSame('test-access-token', $settings->accessToken);
        $this->assertSame('test-refresh-token', $settings->refreshToken);
        $this->assertSame(1699999999, $settings->expiresAt);
        $this->assertTrue($settings->syncEnabled);
        $this->assertSame(60, $settings->syncIntervalMinutes);
        $this->assertFalse($settings->scrobbleEnabled);
        $this->assertSame('testuser', $settings->username);
    }

    public function testDefaultValues(): void
    {
        $settings = new TraktSettings();

        $this->assertNull($settings->accessToken);
        $this->assertNull($settings->refreshToken);
        $this->assertNull($settings->expiresAt);
        $this->assertTrue($settings->syncEnabled);
        $this->assertSame(30, $settings->syncIntervalMinutes);
        $this->assertTrue($settings->scrobbleEnabled);
        $this->assertSame('', $settings->username);
        $this->assertNull($settings->linkedUserId);
    }

    public function testFromArray(): void
    {
        $data = [
            'access_token' => 'array-access',
            'refresh_token' => 'array-refresh',
            'expires_at' => 1700000000,
            'sync_enabled' => false,
            'sync_interval_minutes' => 45,
            'scrobble_enabled' => false,
            'username' => 'arrayuser',
            'linked_user_id' => 'arrayowner',
        ];

        $settings = TraktSettings::fromArray($data);

        $this->assertSame('array-access', $settings->accessToken);
        $this->assertSame('array-refresh', $settings->refreshToken);
        $this->assertSame(1700000000, $settings->expiresAt);
        $this->assertFalse($settings->syncEnabled);
        $this->assertSame(45, $settings->syncIntervalMinutes);
        $this->assertFalse($settings->scrobbleEnabled);
        $this->assertSame('arrayuser', $settings->username);
        $this->assertSame('arrayowner', $settings->linkedUserId);
    }

    /**
     * S-trakt-07b (phlix-trakt-010): the owner binding is only ever an
     * explicitly declared user id — empty strings, non-strings and absent
     * keys all parse to null (unbound legacy mode).
     */
    public function testLinkedUserIdCoercesToNullUnlessDeclared(): void
    {
        $this->assertNull(TraktSettings::fromArray([])->linkedUserId);
        $this->assertNull(TraktSettings::fromArray(['linked_user_id' => ''])->linkedUserId);
        $this->assertNull(TraktSettings::fromArray(['linked_user_id' => 42])->linkedUserId);
        $this->assertNull(TraktSettings::fromArray(['linked_user_id' => null])->linkedUserId);
        $this->assertSame('user-7', TraktSettings::fromArray(['linked_user_id' => 'user-7'])->linkedUserId);
    }

    public function testToArray(): void
    {
        $settings = new TraktSettings(
            accessToken: 'toarray-access',
            refreshToken: 'toarray-refresh',
            expiresAt: 1700000000,
            syncEnabled: true,
            syncIntervalMinutes: 30,
            scrobbleEnabled: true,
            username: 'toarrayuser',
            linkedUserId: 'toarrayowner',
        );

        $array = $settings->toArray();

        $this->assertSame('toarray-access', $array['access_token']);
        $this->assertSame('toarray-refresh', $array['refresh_token']);
        $this->assertSame(1700000000, $array['expires_at']);
        $this->assertTrue($array['sync_enabled']);
        $this->assertSame(30, $array['sync_interval_minutes']);
        $this->assertTrue($array['scrobble_enabled']);
        $this->assertSame('toarrayuser', $array['username']);
        $this->assertSame('toarrayowner', $array['linked_user_id']);
        // The unbound case still emits the key (null) so the stored document
        // round-trips its shape (merge-preserving persist, phlix-trakt-016).
        $this->assertNull((new TraktSettings())->toArray()['linked_user_id']);
    }

    public function testHasTokens(): void
    {
        $settingsWithTokens = new TraktSettings(
            accessToken: 'access',
            refreshToken: 'refresh'
        );
        $settingsWithoutAccess = new TraktSettings(
            accessToken: null,
            refreshToken: 'refresh'
        );
        $settingsWithoutRefresh = new TraktSettings(
            accessToken: 'access',
            refreshToken: null
        );
        $settingsWithoutTokens = new TraktSettings();

        $this->assertTrue($settingsWithTokens->hasTokens());
        $this->assertFalse($settingsWithoutAccess->hasTokens());
        $this->assertFalse($settingsWithoutRefresh->hasTokens());
        $this->assertFalse($settingsWithoutTokens->hasTokens());

        // M-TRAKT-16 (srphp m8): empty strings are NOT token custody. Before
        // the boundary fix a fieldless 2xx produced exactly these values and
        // hasTokens() said yes.
        $this->assertFalse(
            (new TraktSettings(accessToken: '', refreshToken: 'refresh'))->hasTokens(),
            'an empty access token must not read as configured'
        );
        $this->assertFalse(
            (new TraktSettings(accessToken: 'access', refreshToken: ''))->hasTokens(),
            'an empty refresh token must not read as configured'
        );
    }

    public function testIsConfigured(): void
    {
        $configured = new TraktSettings(
            accessToken: 'access',
            refreshToken: 'refresh',
            username: 'testuser'
        );
        $noUsername = new TraktSettings(
            accessToken: 'access',
            refreshToken: 'refresh',
            username: ''
        );
        $noTokens = new TraktSettings(username: 'testuser');

        $this->assertTrue($configured->isConfigured());
        $this->assertFalse($noUsername->isConfigured());
        $this->assertFalse($noTokens->isConfigured());
    }

    public function testIsTokenExpiredWhenNoToken(): void
    {
        $settings = new TraktSettings();
        $this->assertTrue($settings->isTokenExpired());
    }

    public function testIsTokenExpiredWhenExpired(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test',
            expiresAt: time() - 3600
        );
        $this->assertTrue($settings->isTokenExpired());
    }

    /**
     * trakt-044 (S-trakt-041) pin: a token with an UNKNOWN expiry is expired.
     * fromArray() coerces a missing/non-int `expires_at` to null, so legacy
     * rows written before expiry was stored — and corrupt ones — arrive with
     * a present access token and no expiry to check. "Cannot prove fresh"
     * must read as expired so those rows take the proactive refresh path in
     * TraktPlugin::ensureFreshToken() instead of leaning on reactive 401
     * recovery (which on the parent this shape skipped entirely).
     */
    public function testIsTokenExpiredWhenExpiryIsUnknownDespiteToken(): void
    {
        $legacyRow = TraktSettings::fromArray([
            'access_token' => 'legacy-access',
            'refresh_token' => 'legacy-refresh',
        ]);
        $this->assertTrue(
            $legacyRow->isTokenExpired(),
            'a stored row with no expires_at must read as expired, not as fresh forever'
        );

        $this->assertTrue(
            (new TraktSettings(accessToken: 'test', refreshToken: 'refresh'))->isTokenExpired(),
            'null expires_at is expired whether it came from storage or the constructor'
        );
    }

    public function testIsTokenValidWhenNotExpired(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test',
            expiresAt: time() + 3600
        );
        $this->assertFalse($settings->isTokenExpired());
    }

    // --- S1: encryption at rest + SPA redaction -----------------------------

    /**
     * toStorageArray() with a cipher must NOT contain the raw token strings;
     * fromArray() with the same cipher must round-trip back to the originals.
     */
    public function testStorageArrayEncryptsTokensAndRoundTrips(): void
    {
        $cipher = new FakeReversibleCipher();
        $settings = new TraktSettings(
            accessToken: 'plain-access-token',
            refreshToken: 'plain-refresh-token',
            expiresAt: 1700000000,
            username: 'alice',
        );

        $stored = $settings->toStorageArray($cipher);

        // The persisted payload carries ciphertext, NOT the raw tokens.
        $this->assertNotSame('plain-access-token', $stored['access_token']);
        $this->assertNotSame('plain-refresh-token', $stored['refresh_token']);
        $this->assertStringNotContainsString('plain-access-token', (string) $stored['access_token']);
        $this->assertStringNotContainsString('plain-refresh-token', (string) $stored['refresh_token']);

        // Round-trip: decrypting on load yields the originals.
        $restored = TraktSettings::fromArray($stored, $cipher);
        $this->assertSame('plain-access-token', $restored->accessToken);
        $this->assertSame('plain-refresh-token', $restored->refreshToken);
        $this->assertSame(1700000000, $restored->expiresAt);
        $this->assertSame('alice', $restored->username);
    }

    /**
     * The libsodium-backed cipher genuinely encrypts (ciphertext differs each
     * call due to the random nonce) and decrypts back to the plaintext.
     */
    public function testSodiumCipherRoundTripsThroughStorage(): void
    {
        $cipher = new SodiumTokenCipher(str_repeat("\x11", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $settings = new TraktSettings(
            accessToken: 'super-secret-access',
            refreshToken: 'super-secret-refresh',
        );

        $stored = $settings->toStorageArray($cipher);

        $this->assertStringStartsWith('v1:', (string) $stored['access_token']);
        $this->assertStringNotContainsString('super-secret-access', (string) $stored['access_token']);

        // Two encryptions of the same plaintext differ (random nonce).
        $again = $settings->toStorageArray($cipher);
        $this->assertNotSame($stored['access_token'], $again['access_token']);

        $restored = TraktSettings::fromArray($stored, $cipher);
        $this->assertSame('super-secret-access', $restored->accessToken);
        $this->assertSame('super-secret-refresh', $restored->refreshToken);
    }

    /**
     * Graceful degrade: with no cipher, toStorageArray() returns plaintext
     * (equal to toArray()) and does not crash. The host warns separately.
     */
    public function testStorageArrayWithoutCipherStoresAsIs(): void
    {
        $settings = new TraktSettings(
            accessToken: 'plain-access',
            refreshToken: 'plain-refresh',
        );

        $stored = $settings->toStorageArray(null);

        $this->assertSame('plain-access', $stored['access_token']);
        $this->assertSame('plain-refresh', $stored['refresh_token']);
        $this->assertSame($settings->toArray(), $stored);
    }

    /**
     * Legacy plaintext tokens (written before encryption was enabled) still
     * load: the sodium cipher passes through values lacking its version marker.
     */
    public function testFromArrayWithCipherPassesThroughLegacyPlaintext(): void
    {
        $cipher = new SodiumTokenCipher(str_repeat("\x22", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));

        $restored = TraktSettings::fromArray([
            'access_token' => 'legacy-plain-access',
            'refresh_token' => 'legacy-plain-refresh',
        ], $cipher);

        $this->assertSame('legacy-plain-access', $restored->accessToken);
        $this->assertSame('legacy-plain-refresh', $restored->refreshToken);
    }

    /**
     * S-trakt-014 (finding trakt-014): the no-cipher arm of fromArray() must
     * never launder a cipher envelope into a token. With no key to open it,
     * a `v1:`-marked value is not custody of a credential — it is the sealed
     * one — and the verbatim pass-through used to hand the literal envelope
     * string onward as the bearer token. Envelope-marked fields drop to
     * null; an unmarked value stays legacy plaintext and still passes
     * through the same as before.
     */
    public function testFromArrayWithoutCipherDropsEnvelopeMarkedTokens(): void
    {
        $cipher = new SodiumTokenCipher(str_repeat("\x11", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));

        $restored = TraktSettings::fromArray([
            'access_token' => $cipher->encrypt('sealed-access'),
            'refresh_token' => $cipher->encrypt('sealed-refresh'),
            'expires_at' => 1700000000,
        ]);

        $this->assertNull($restored->accessToken, 'an envelope with no cipher is not a token');
        $this->assertNull($restored->refreshToken);
        $this->assertFalse($restored->hasTokens());
        // PG-131 (review r1 minor): the triplet drops as one unit — the
        // corruption arm clears it through withTokenPair(null, null, null)
        // and so does this arm. A surviving expiry would project
        // token_expires_at next to has_tokens: false.
        $this->assertNull($restored->expiresAt, 'the expiry drops with the sealed pair (PG-131)');
        $this->assertNull($restored->toSpaArray()['token_expires_at'], 'the SPA must not show a live expiry');

        // Half-row: the envelope leg drops — and since S-trakt-045
        // (trakt-067) it takes the plaintext leg with it. A v1: leg is the
        // row's own encrypted claim, so an unmarked leg in the same row can
        // no longer be a pre-encryption legacy token: it is a substitution
        // written by whoever else can reach the shared settings column.
        $half = TraktSettings::fromArray([
            'access_token' => $cipher->encrypt('sealed-access'),
            'refresh_token' => 'legacy-plain-refresh',
            'expires_at' => 1700000000,
        ]);
        $this->assertNull($half->accessToken);
        $this->assertNull($half->refreshToken, 'a sealed sibling makes the plain leg a substitution');
        $this->assertNull($half->expiresAt, 'a sealed leg takes the expiry with it');

        // Plaintext storage (no marker) still loads verbatim — expiry included.
        $plain = TraktSettings::fromArray([
            'access_token' => 'legacy-plain-access',
            'refresh_token' => 'legacy-plain-refresh',
            'expires_at' => 1700000000,
        ]);
        $this->assertSame('legacy-plain-access', $plain->accessToken);
        $this->assertSame('legacy-plain-refresh', $plain->refreshToken);
        $this->assertSame(1700000000, $plain->expiresAt, 'an unmarked row keeps its expiry');
    }

    /**
     * The SPA projection NEVER contains the raw token strings; it exposes a
     * has_tokens flag and the editable preferences instead.
     */
    public function testSpaArrayRedactsRawTokens(): void
    {
        $settings = new TraktSettings(
            accessToken: 'secret-access-leak',
            refreshToken: 'secret-refresh-leak',
            expiresAt: 1700000000,
            syncEnabled: false,
            syncIntervalMinutes: 45,
            scrobbleEnabled: true,
            username: 'bob',
            linkedUserId: 'owner-9',
        );

        $spa = $settings->toSpaArray();

        // No raw token strings appear anywhere in the projection.
        $serialized = json_encode($spa);
        $this->assertIsString($serialized);
        $this->assertStringNotContainsString('secret-access-leak', $serialized);
        $this->assertStringNotContainsString('secret-refresh-leak', $serialized);
        $this->assertArrayNotHasKey('access_token', $spa);
        $this->assertArrayNotHasKey('refresh_token', $spa);

        // Connection status is exposed without the raw values.
        $this->assertTrue($spa['has_tokens']);
        $this->assertSame('bob', $spa['username']);
        // S-trakt-07b: the owner binding is non-secret operator metadata and
        // must be visible to the SPA (null when unbound).
        $this->assertSame('owner-9', $spa['linked_user_id']);
        $this->assertFalse($spa['sync_enabled']);
        $this->assertSame(45, $spa['sync_interval_minutes']);
        $this->assertSame(1700000000, $spa['token_expires_at']);
    }

    /**
     * trakt-041 (S-trakt-039): redact() is the log/display projection — same
     * keys as toArray(), but a PRESENT token becomes the marker and an
     * absent token stays null, so the raw credential never leaves the object.
     */
    public function testRedactReplacesPresentTokensWithMarker(): void
    {
        $settings = new TraktSettings(
            accessToken: 'redact-access-leak',
            refreshToken: 'redact-refresh-leak',
            expiresAt: 1700000000,
            syncEnabled: false,
            syncIntervalMinutes: 45,
            scrobbleEnabled: true,
            username: 'bob',
            linkedUserId: 'owner-9',
        );

        $redacted = $settings->redact();

        $serialized = json_encode($redacted);
        $this->assertIsString($serialized);
        $this->assertStringNotContainsString('redact-access-leak', $serialized);
        $this->assertStringNotContainsString('redact-refresh-leak', $serialized);

        $this->assertSame('[redacted]', $redacted['access_token']);
        $this->assertSame('[redacted]', $redacted['refresh_token']);

        // Everything else passes through untouched, and the key set is
        // identical to the raw shape (log consumers keep one schema).
        $this->assertSame(array_keys($settings->toArray()), array_keys($redacted));
        $this->assertSame(1700000000, $redacted['expires_at']);
        $this->assertFalse($redacted['sync_enabled']);
        $this->assertSame(45, $redacted['sync_interval_minutes']);
        $this->assertTrue($redacted['scrobble_enabled']);
        $this->assertSame('bob', $redacted['username']);
        $this->assertSame('owner-9', $redacted['linked_user_id']);
    }

    /**
     * "No token" and "token present but hidden" stay distinguishable:
     * absent tokens redact to null, not to the marker.
     */
    public function testRedactKeepsAbsentTokensNull(): void
    {
        $redacted = (new TraktSettings(accessToken: 'only-access'))->redact();

        $this->assertSame('[redacted]', $redacted['access_token']);
        $this->assertNull($redacted['refresh_token']);
    }

    /**
     * The redacted projection is stable across the fromArray round-trip of
     * its own non-token fields (it must not invent or drop keys).
     */
    public function testRedactEmitsFullRawKeySetForDefaultSettings(): void
    {
        $redacted = (new TraktSettings())->redact();

        $this->assertSame((new TraktSettings())->toArray(), $redacted);
    }

    /**
     * PG-143: the SPA projection advertises whether tokens are held
     * encrypted at rest. Default is the conservative false — the settings
     * object alone cannot know the deployment's cipher posture.
     */
    public function testSpaArrayAdvertisesUnencryptedTokenPostureByDefault(): void
    {
        $spa = (new TraktSettings(accessToken: 'a', refreshToken: 'b'))->toSpaArray();

        $this->assertArrayHasKey('token_encrypted', $spa);
        $this->assertFalse($spa['token_encrypted']);
    }

    public function testSpaArrayAdvertisesEncryptedTokenPostureWhenTold(): void
    {
        $spa = (new TraktSettings())->toSpaArray(true);

        $this->assertTrue($spa['token_encrypted']);
    }

    /**
     * has_tokens is false in the SPA projection when not connected.
     */
    public function testSpaArrayHasTokensFalseWhenNotConnected(): void
    {
        $spa = (new TraktSettings())->toSpaArray();

        $this->assertFalse($spa['has_tokens']);
        $this->assertArrayNotHasKey('access_token', $spa);
        $this->assertArrayNotHasKey('refresh_token', $spa);
    }

    /**
     * trakt-065 (S-trakt-054): the SPA projection pairs the raw
     * `linked_user_id` with a verdict, so a binding can never read as
     * healthy on the id alone. Unbound is a real healthy state and is
     * reported without any caller input.
     */
    public function testSpaArrayReportsAnUnboundLinkWithoutACallerVerdict(): void
    {
        $spa = (new TraktSettings())->toSpaArray();

        $this->assertNull($spa['linked_user_id']);
        $this->assertSame(TraktSettings::LINKED_USER_UNBOUND, $spa['linked_user_status']);
    }

    /**
     * A BOUND id the caller has not resolved reports 'unknown', never 'ok':
     * TraktSettings cannot see the users table, and the whole finding was a
     * dead id looking healthy. The plugin passes the real verdict when it has
     * one.
     */
    public function testSpaArrayDegradesABoundIdWithoutAVerdictToUnknown(): void
    {
        $spa = (new TraktSettings(linkedUserId: 'ghost-user'))->toSpaArray();

        $this->assertSame('ghost-user', $spa['linked_user_id']);
        $this->assertSame(TraktSettings::LINKED_USER_UNKNOWN, $spa['linked_user_status']);
    }

    /**
     * The caller-supplied verdict rides the projection verbatim — including
     * the negative one the SPA must stop dressing up as healthy.
     */
    public function testSpaArrayCarriesTheResolvedOwnerBindingVerdict(): void
    {
        $unresolved = (new TraktSettings(linkedUserId: 'ghost-user'))
            ->toSpaArray(false, TraktSettings::LINKED_USER_UNRESOLVED);
        $ok = (new TraktSettings(linkedUserId: 'user-1'))
            ->toSpaArray(false, TraktSettings::LINKED_USER_OK);

        $this->assertSame(TraktSettings::LINKED_USER_UNRESOLVED, $unresolved['linked_user_status']);
        $this->assertSame(TraktSettings::LINKED_USER_OK, $ok['linked_user_status']);
    }

    /**
     * Anti-vacuity for the default above: a supplied verdict must win over
     * the object's own degraded guess.
     */
    public function testSpaArrayPrefersTheCallerVerdictOverTheDegradedDefault(): void
    {
        $spa = (new TraktSettings())->toSpaArray(true, TraktSettings::LINKED_USER_OK);

        $this->assertSame(TraktSettings::LINKED_USER_OK, $spa['linked_user_status']);
    }

    /**
     * withLinkedUserId() is the custody-safe wither for the binding: one
     * field moves and every other (including the credential pair) rides
     * verbatim — the PG-131 law that governs the other withers.
     */
    public function testWithLinkedUserIdMovesOnlyTheBinding(): void
    {
        $base = new TraktSettings(
            accessToken: 'keep-access',
            refreshToken: 'keep-refresh',
            expiresAt: 1700000000,
            syncEnabled: false,
            syncIntervalMinutes: 45,
            scrobbleEnabled: false,
            username: 'bob',
            linkedUserId: 'ghost-user',
        );

        $rebound = $base->withLinkedUserId('user-2');
        $unbound = $base->withLinkedUserId(null);

        $this->assertSame('user-2', $rebound->linkedUserId);
        $this->assertNull($unbound->linkedUserId);

        foreach ([$rebound, $unbound] as $variant) {
            $this->assertSame('keep-access', $variant->accessToken);
            $this->assertSame('keep-refresh', $variant->refreshToken);
            $this->assertSame(1700000000, $variant->expiresAt);
            $this->assertFalse($variant->syncEnabled);
            $this->assertSame(45, $variant->syncIntervalMinutes);
            $this->assertFalse($variant->scrobbleEnabled);
            $this->assertSame('bob', $variant->username);
        }

        // The original object is never mutated.
        $this->assertSame('ghost-user', $base->linkedUserId);
    }

    /**
     * fromConfig() decodes raw/base64/hex 32-byte keys and rejects junk.
     */
    public function testSodiumCipherFromConfigKeyEncodings(): void
    {
        $raw = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);

        $this->assertInstanceOf(SodiumTokenCipher::class, SodiumTokenCipher::fromConfig($raw));
        $this->assertInstanceOf(SodiumTokenCipher::class, SodiumTokenCipher::fromConfig(base64_encode($raw)));
        $this->assertInstanceOf(SodiumTokenCipher::class, SodiumTokenCipher::fromConfig(bin2hex($raw)));

        // No / invalid key → null (caller degrades to store-as-is).
        $this->assertNull(SodiumTokenCipher::fromConfig(null));
        $this->assertNull(SodiumTokenCipher::fromConfig(''));
        $this->assertNull(SodiumTokenCipher::fromConfig('too-short'));
    }

    /**
     * Constructor rejects keys that are not exactly 32 bytes (SODIUM_CRYPTO_SECRETBOX_KEYBYTES).
     */
    public function testSodiumCipherConstructorRejectsInvalidKeyLength(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Trakt token encryption key must be exactly 32 bytes');
        new SodiumTokenCipher('too-short');
    }

    /**
     * Constructor rejects empty string.
     */
    public function testSodiumCipherConstructorRejectsEmptyKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SodiumTokenCipher('');
    }

    /**
     * Constructor rejects keys that are too long.
     */
    public function testSodiumCipherConstructorRejectsOversizedKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SodiumTokenCipher(str_repeat("\x00", 64));
    }

    /**
     * decrypt() with a payload shorter than the nonce length RAISES — the
     * value carries our own v1: marker, so passing it back verbatim let a
     * corrupt envelope ride as a "token" forever (M-TRAKT-20; this pin
     * formerly encoded the bug-legal pass-through behavior).
     */
    public function testSodiumCipherDecryptWithPayloadShorterThanNonceThrows(): void
    {
        $key = str_repeat("\x11", SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $cipher = new SodiumTokenCipher($key);

        // Create a ciphertext that decodes to fewer bytes than the nonce (24 bytes)
        $shortPayload = base64_encode('too-short');
        $tampered = 'v1:' . $shortPayload;

        $this->expectException(TokenDecryptionFailedException::class);
        $cipher->decrypt($tampered);
    }

    /**
     * decrypt() with an invalid base64 string under our marker RAISES
     * (M-TRAKT-20 flip of the former pass-through pin).
     */
    public function testSodiumCipherDecryptWithInvalidBase64Throws(): void
    {
        $key = str_repeat("\x11", SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $cipher = new SodiumTokenCipher($key);

        // Create a tampered ciphertext with invalid base64 after the prefix
        $tampered = 'v1:!!!not-valid-base64!!!';

        $this->expectException(TokenDecryptionFailedException::class);
        $cipher->decrypt($tampered);
    }

    /**
     * decrypt() with a valid-prefix envelope from ANOTHER key (rotation)
     * RAISES (M-TRAKT-20 flip of the former pass-through pin).
     */
    public function testSodiumCipherDecryptWithWrongKeyThrows(): void
    {
        $key1 = str_repeat("\x11", SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $key2 = str_repeat("\x22", SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $cipher1 = new SodiumTokenCipher($key1);
        $cipher2 = new SodiumTokenCipher($key2);

        // Encrypt with key1
        $plaintext = 'secret-message';
        $encrypted = $cipher1->encrypt($plaintext);

        // Decrypting with key2 is a custody failure, not a token.
        $this->expectException(TokenDecryptionFailedException::class);
        $cipher2->decrypt($encrypted);
    }

    /**
     * decrypt() with tampered ciphertext (wrong nonce/body) RAISES
     * (M-TRAKT-20 flip of the former pass-through pin).
     */
    public function testSodiumCipherDecryptWithTamperedCiphertextThrows(): void
    {
        $key = str_repeat("\x11", SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $cipher = new SodiumTokenCipher($key);

        // Encrypt a message
        $plaintext = 'secret-message';
        $encrypted = $cipher->encrypt($plaintext);

        // Tamper with the ciphertext bytes
        $parts = explode(':', $encrypted, 2);
        $tamperedPayload = base64_encode(str_repeat("\x00", SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + 1) . 'tampered');
        $tampered = 'v1:' . $tamperedPayload;

        $this->expectException(TokenDecryptionFailedException::class);
        $cipher->decrypt($tampered);
    }

    /**
     * M-TRAKT-20 belt: a value WITHOUT the v1 marker still passes through —
     * the throw law must never capture legacy plaintext, only envelopes we
     * issued and can no longer open.
     */
    public function testDecryptKeepsPassingThroughUnmarkedLegacyValues(): void
    {
        $key = str_repeat("\x11", SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $cipher = new SodiumTokenCipher($key);

        $this->assertSame('legacy-plain-token', $cipher->decrypt('legacy-plain-token'));
    }

    // --- withers (PG-131: one copy-from-base, not four field-by-field rebuilds) --

    public function testWithAccessTokenReplacesOnlyTheAccessToken(): void
    {
        $base = new TraktSettings(
            accessToken: 'old-access',
            refreshToken: 'keep-refresh',
            expiresAt: 123,
            syncEnabled: false,
            syncIntervalMinutes: 7,
            scrobbleEnabled: false,
            username: 'tester',
        );

        $next = $base->withAccessToken('new-access');

        $this->assertSame('new-access', $next->accessToken);
        $this->assertSame('keep-refresh', $next->refreshToken);
        $this->assertSame(123, $next->expiresAt);
        $this->assertFalse($next->syncEnabled);
        $this->assertSame(7, $next->syncIntervalMinutes);
        $this->assertFalse($next->scrobbleEnabled);
        $this->assertSame('tester', $next->username);

        // Immutable base: the original object never mutates.
        $this->assertSame('old-access', $base->accessToken);
    }

    public function testWithRefreshTokenReplacesOnlyTheRefreshToken(): void
    {
        $base = new TraktSettings(
            accessToken: 'keep-access',
            refreshToken: 'old-refresh',
            expiresAt: 456,
            syncEnabled: true,
            syncIntervalMinutes: 30,
            scrobbleEnabled: true,
            username: 'tester',
        );

        $next = $base->withRefreshToken('new-refresh');

        $this->assertSame('new-refresh', $next->refreshToken);
        $this->assertSame('keep-access', $next->accessToken);
        $this->assertSame(456, $next->expiresAt);
        $this->assertSame('tester', $next->username);
        $this->assertSame('old-refresh', $base->refreshToken);
    }

    public function testWithTokenPairReplacesTheWholeTripletAndKeepsPreferences(): void
    {
        $base = new TraktSettings(
            accessToken: 'old-access',
            refreshToken: 'old-refresh',
            expiresAt: 1,
            syncEnabled: false,
            syncIntervalMinutes: 11,
            scrobbleEnabled: false,
            username: 'tester',
        );

        $next = $base->withTokenPair('rot-access', 'rot-refresh', 9_999);

        $this->assertSame('rot-access', $next->accessToken);
        $this->assertSame('rot-refresh', $next->refreshToken);
        $this->assertSame(9_999, $next->expiresAt);
        $this->assertFalse($next->syncEnabled);
        $this->assertSame(11, $next->syncIntervalMinutes);
        $this->assertFalse($next->scrobbleEnabled);
        $this->assertSame('tester', $next->username);
    }

    /**
     * Custody-failure fallback law: a settings object whose tokens cannot be
     * decrypted degrades to UNCONNECTED (null triplet) while the sync and
     * scrobble preferences survive — the wither must express exactly that.
     */
    public function testWithTokenPairNullDropsAllTokensAndKeepsPreferences(): void
    {
        $base = new TraktSettings(
            accessToken: 'cipher-text',
            refreshToken: 'cipher-refresh',
            expiresAt: 1_700_000_000,
            syncEnabled: true,
            syncIntervalMinutes: 45,
            scrobbleEnabled: false,
            username: 'tester',
        );

        $next = $base->withTokenPair(null, null, null);

        $this->assertNull($next->accessToken);
        $this->assertNull($next->refreshToken);
        $this->assertNull($next->expiresAt);
        $this->assertFalse($next->hasTokens());
        $this->assertTrue($next->syncEnabled);
        $this->assertSame(45, $next->syncIntervalMinutes);
        $this->assertFalse($next->scrobbleEnabled);
        $this->assertSame('tester', $next->username);
    }

    // --- S-trakt-04: stored-form awareness + manifest truth -------------------

    /**
     * phlix-trakt-015: stored-form awareness needs a public predicate.
     * SodiumTokenCipher::isEnvelope names exactly the values this cipher
     * produced — legacy plaintext and foreign encoders are not envelopes.
     */
    public function testCipherIsEnvelopeRecognisesOnlyMarkedValues(): void
    {
        $cipher = new SodiumTokenCipher(str_repeat("\x2a", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));

        $this->assertTrue(SodiumTokenCipher::isEnvelope($cipher->encrypt('token')));
        $this->assertTrue(SodiumTokenCipher::isEnvelope('v1:anything'));
        $this->assertFalse(SodiumTokenCipher::isEnvelope('plain-legacy-token'));
        $this->assertFalse(SodiumTokenCipher::isEnvelope('ENC(not-a-v1-envelope)'));
        $this->assertFalse(SodiumTokenCipher::isEnvelope(null));
        $this->assertFalse(SodiumTokenCipher::isEnvelope(42));
    }

    /**
     * phlix-trakt-015: the settings model must answer "is the stored form
     * encrypted?" from the raw storage map alone — one marked field is enough,
     * because a plaintext re-persist would clobber the ciphertext that exists.
     */
    public function testStorageFormIsEncryptedReadsTheStoredFields(): void
    {
        $cipher = new SodiumTokenCipher(str_repeat("\x2a", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));

        $this->assertTrue(TraktSettings::storageFormIsEncrypted([
            'access_token' => $cipher->encrypt('access'),
            'refresh_token' => $cipher->encrypt('refresh'),
        ]));
        $this->assertTrue(
            TraktSettings::storageFormIsEncrypted([
                'access_token' => $cipher->encrypt('access'),
                'refresh_token' => 'legacy-plaintext-refresh',
            ]),
            'one marked field is enough — the write would still clobber ciphertext',
        );
        $this->assertFalse(TraktSettings::storageFormIsEncrypted([
            'access_token' => 'legacy-plaintext-access',
            'refresh_token' => 'legacy-plaintext-refresh',
        ]));
        $this->assertFalse(TraktSettings::storageFormIsEncrypted([]));
        $this->assertFalse(TraktSettings::storageFormIsEncrypted([
            'access_token' => null,
            'refresh_token' => null,
        ]));
    }

    /**
     * trakt-049 (S-trakt-045): a FOREIGN `vN:` envelope is an encrypted claim
     * this plugin cannot open — the boolean must still say encrypted (the SPA
     * flag must not lie and the refuse-re-persist gate must not go blind),
     * and the three-way verdict names the difference. Only the version-tag
     * family is inferred: another cipher's marker shape can be the honest
     * output of a TokenCipher the host legitimately binds, and real OAuth
     * tokens (base64url) never carry `vN:`.
     */
    public function testForeignEnvelopeReportsEncryptedUnknown(): void
    {
        $this->assertTrue(TraktSettings::isForeignEnvelope('v2:Zm9yZWlnbi1ibG9i'));
        $this->assertTrue(TraktSettings::isForeignEnvelope('v9:whatever'), 'any vN other than our v1');
        $this->assertFalse(TraktSettings::isForeignEnvelope('v1:ours'), 'our own envelope is not foreign');
        $this->assertFalse(TraktSettings::isForeignEnvelope('legacy-plaintext-access'));
        $this->assertFalse(TraktSettings::isForeignEnvelope('ENC(not-a-v1-envelope)'));
        $this->assertFalse(TraktSettings::isForeignEnvelope(null));
        $this->assertFalse(TraktSettings::isForeignEnvelope(42));
        $this->assertFalse(TraktSettings::isForeignEnvelope('v:colon-no-digit'));

        $this->assertSame(
            TraktSettings::STORAGE_FORM_ENCRYPTED_UNKNOWN,
            TraktSettings::storageFormOf(['access_token' => 'v2:Zm9yZWlnbi1ibG9i']),
        );
        $this->assertTrue(
            TraktSettings::storageFormIsEncrypted([
                'access_token' => 'v2:Zm9yZWlnbi1ibG9i',
                'refresh_token' => 'legacy-plaintext-refresh',
            ]),
            'the refuse gate must see a foreign envelope as an encrypted claim',
        );
        $this->assertSame(
            TraktSettings::STORAGE_FORM_ENCRYPTED,
            TraktSettings::storageFormOf(['access_token' => 'v1:our-envelope']),
            'our own shape stays distinguishable from the foreign one',
        );
    }

    /**
     * trakt-067 (S-trakt-045): the first write that puts a row through a
     * cipher stamps the adoption. The stamp is the claim that survives the
     * envelope bytes themselves — after a settings-column rewrite replaces
     * the ciphertext, only the provenance key still says this row was never
     * pre-encryption.
     */
    public function testFirstEncryptedAdoptionStampsProvenance(): void
    {
        $cipher = new SodiumTokenCipher(str_repeat("\x2a", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $settings = new TraktSettings(accessToken: 'a', refreshToken: 'r', username: 'u');

        $stored = $settings->toStorageArray($cipher);
        $this->assertSame(
            TraktSettings::TOKEN_PROVENANCE_V1,
            $stored[TraktSettings::TOKEN_PROVENANCE_KEY],
            'the encrypted write stamps the row',
        );

        // No cipher means no adoption: nothing was encrypted, so nothing is
        // claimed. The stamp must not leak onto plaintext rows, which would
        // refuse their own honest legacy legs.
        $this->assertArrayNotHasKey(
            TraktSettings::TOKEN_PROVENANCE_KEY,
            $settings->toStorageArray(null),
        );
    }

    /**
     * trakt-067 (S-trakt-045): once the row claims encrypted form — a provenance
     * stamp whose envelopes are gone — unmarked token fields are REFUSED, not
     * laundered through the legacy plaintext pass-through. A settings-column
     * writer can mint legacy-shaped values that look exactly like genuine
     * pre-encryption tokens; the stamp is what tells the two apart.
     */
    public function testUnmarkedTokensRefusedOnceStorageClaimsEncrypted(): void
    {
        $row = [
            TraktSettings::TOKEN_PROVENANCE_KEY => TraktSettings::TOKEN_PROVENANCE_V1,
            'access_token' => 'substituted-access',
            'refresh_token' => 'substituted-refresh',
            'expires_at' => 1700000000,
            'username' => 'kim',
        ];
        $this->assertSame(TraktSettings::STORAGE_FORM_ENCRYPTED_UNKNOWN, TraktSettings::storageFormOf($row));

        $restored = TraktSettings::fromArray($row);
        $this->assertNull($restored->accessToken, 'a plain-looking leg under an encrypted claim is a substitution');
        $this->assertNull($restored->refreshToken);
        $this->assertFalse($restored->hasTokens());
        $this->assertNull($restored->expiresAt, 'PG-131: the expiry drops with the refused pair');

        // A bound cipher refuses the row the same way — the stamp is a claim
        // about the row's history, not about which cipher is loaded.
        $cipher = new SodiumTokenCipher(str_repeat("\x2a", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $withCipher = TraktSettings::fromArray($row, $cipher);
        $this->assertFalse($withCipher->hasTokens());

        // A foreign envelope leg drops even with a cipher bound: decrypt()
        // would hand the literal envelope back verbatim as "legacy plaintext"
        // and every later Bearer call would loop it into 400/401s.
        $foreign = TraktSettings::fromArray([
            'access_token' => 'v2:Zm9yZWlnbi1hY2Nlc3M',
            'refresh_token' => 'v2:Zm9yZWlnbi1yZWZyZXNo',
            'expires_at' => 1700000000,
        ], $cipher);
        $this->assertNull($foreign->accessToken);
        $this->assertNull($foreign->refreshToken);
        $this->assertNull($foreign->expiresAt);

        // A never-stamped legacy row keeps the documented pass-through — the
        // upgrade path the law still leans on.
        $legacy = TraktSettings::fromArray([
            'access_token' => 'legacy-access',
            'refresh_token' => 'legacy-refresh',
            'expires_at' => 1700000000,
        ]);
        $this->assertSame('legacy-access', $legacy->accessToken);
        $this->assertSame('legacy-refresh', $legacy->refreshToken);
    }

    /**
     * trakt-049 (S-trakt-045): the SPA projection carries the three-way form
     * next to the boolean. A caller that passes only the boolean gets its
     * honest mirror; a caller that read storageFormOf() reports
     * encrypted-unknown instead of squeezing the foreign claim into "ours".
     */
    public function testSpaArrayCarriesStorageFormVerdict(): void
    {
        $settings = new TraktSettings();

        $this->assertSame(
            TraktSettings::STORAGE_FORM_PLAIN,
            $settings->toSpaArray()['token_storage_form'],
        );
        $this->assertSame(
            TraktSettings::STORAGE_FORM_ENCRYPTED,
            $settings->toSpaArray(true)['token_storage_form'],
        );
        $this->assertSame(
            TraktSettings::STORAGE_FORM_ENCRYPTED_UNKNOWN,
            $settings->toSpaArray(true, null, TraktSettings::STORAGE_FORM_ENCRYPTED_UNKNOWN)['token_storage_form'],
        );
    }

    /**
     * phlix-trakt-035: expires_at was labelled secret:true although
     * toStorageArray encrypts ONLY the access/refresh tokens and the SPA
     * projection carries token_expires_at. The label promised protection that
     * is not applied — it must not come back without the encryption.
     */
    public function testPluginJsonDoesNotLabelUnencryptedFieldsSecret(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/plugin.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertIsArray($manifest['settings']['expires_at']);
        $this->assertArrayNotHasKey(
            'secret',
            $manifest['settings']['expires_at'],
            'expires_at is stored plaintext and SPA-visible — secret:true was a lie',
        );
    }
}

/**
 * Deterministic, reversible fake cipher for unit tests: prefixes a marker so
 * the test can prove the stored value is transformed (not the raw token) while
 * still round-tripping.
 *
 * @internal test seam
 */
final class FakeReversibleCipher implements TokenCipher
{
    private const PREFIX = 'enc::';

    public function encrypt(string $plain): string
    {
        return self::PREFIX . base64_encode(strrev($plain));
    }

    public function decrypt(string $cipher): string
    {
        if (!str_starts_with($cipher, self::PREFIX)) {
            return $cipher;
        }

        $decoded = base64_decode(substr($cipher, strlen(self::PREFIX)), true);

        return $decoded === false ? $cipher : strrev($decoded);
    }
}
