<?php

/**
 * SodiumTokenCipherParityTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Plugins\Scrobbler\Trakt\SodiumTokenCipher as PluginCipher;
use Phlix\Plugins\Scrobbler\Trakt\TokenDecryptionFailedException;
use Phlix\Shared\Security\SodiumTokenCipher as SharedCipher;
use Phlix\Shared\Version;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Cross-repo parity fixture for S-trakt-026 (findings trakt-027, trakt-059).
 *
 * The plugin's {@see PluginCipher} and the shared v0.60.0 SSOT
 * {@see SharedCipher} (detain/phlix-shared, the copy the server delegated
 * onto at server 65c17f7e) share ONE envelope SHAPE —
 * `"v1:" . base64( nonce || secretbox )` — but deliberately differ on ONE
 * point of the corrupt-envelope contract: the plugin throws
 * {@see TokenDecryptionFailedException}, the shared cipher returns null
 * under its resident-worker no-throw law. Neither ever hands a marked
 * envelope back verbatim. This test pins both halves so a future drift in
 * either direction reddens here instead of silently forking the contract.
 */
final class SodiumTokenCipherParityTest extends TestCase
{
    private const KEY = "\x2a\x2b\x2c\x2d\x2e\x2f\x30\x31\x32\x33\x34\x35\x36\x37\x38\x39"
        . "\x3a\x3b\x3c\x3d\x3e\x3f\x40\x41\x42\x43\x44\x45\x46\x47\x48\x49";

    /**
     * The fixture is pinned against the shared line composer.json admits
     * (`^0.60.0`); if the pin moves, this tripwire says so loudly.
     */
    public function testSharedPackageSitsOnThePinnedV060Line(): void
    {
        $this->assertMatchesRegularExpression(
            '/^0\.60\./',
            Version::VERSION,
            'phlix-shared moved off the 0.60 line — re-check this parity fixture against the new copy'
        );
    }

    public function testPluginEnvelopeDecryptsThroughSharedCipher(): void
    {
        $plain = 'trakt-access-token-∆-é';

        $envelope = (new PluginCipher(self::KEY))->encrypt($plain);
        $shared = new SharedCipher(self::KEY);

        $this->assertSame($plain, $shared->decrypt($envelope));
    }

    public function testSharedEnvelopeDecryptsThroughPluginCipher(): void
    {
        $plain = 'trakt-refresh-token';

        $envelope = (new SharedCipher(self::KEY))->encrypt($plain);

        $this->assertSame($plain, (new PluginCipher(self::KEY))->decrypt($envelope));
    }

    public function testBothCiphersEmitTheSameEnvelopeShape(): void
    {
        $pluginEnvelope = (new PluginCipher(self::KEY))->encrypt('parity');
        $sharedEnvelope = (new SharedCipher(self::KEY))->encrypt('parity');

        foreach ([$pluginEnvelope, $sharedEnvelope] as $envelope) {
            $this->assertStringStartsWith('v1:', $envelope);
            $payload = base64_decode(substr($envelope, 3), true);
            $this->assertIsString($payload, 'the envelope body must be strict base64');
            $this->assertGreaterThanOrEqual(
                SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES,
                strlen($payload),
                'the decoded payload must hold at least nonce || MAC'
            );
        }
    }

    /**
     * The documented divergence: ONE and the same unreadable-but-well-shaped
     * envelope (right length, wrong key) is rejected by BOTH ciphers and
     * neither returns the envelope string — here the plugin half (throw);
     * the shared half (null) is pinned by the next test.
     */
    public function testCorruptEnvelopeThrowsInPlugin(): void
    {
        $otherKey = str_repeat("\x77", SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $envelope = (new PluginCipher($otherKey))->encrypt('token-under-a-foreign-key');

        $this->expectException(TokenDecryptionFailedException::class);
        (new PluginCipher(self::KEY))->decrypt($envelope);
    }

    public function testSameCorruptEnvelopeYieldsNullFromShared(): void
    {
        $otherKey = str_repeat("\x77", SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $envelope = (new PluginCipher($otherKey))->encrypt('token-under-a-foreign-key');

        $shared = new SharedCipher(self::KEY);

        $this->assertNull($shared->decrypt($envelope));
    }

    public function testUntaggedLegacyValuePassesThroughBothCiphers(): void
    {
        $legacy = 'legacy-plaintext-token';

        $this->assertSame($legacy, (new PluginCipher(self::KEY))->decrypt($legacy));
        $this->assertSame($legacy, (new SharedCipher(self::KEY))->decrypt($legacy));
    }

    /**
     * trakt-059 check-first: bodies outside the v1 envelope length bounds
     * are rejected by the plugin cipher BEFORE base64 decoding, and the
     * rejection is the documented custody exception — never a raw
     * SodiumException leaking out of a sub-MAC secretbox_open().
     *
     * @return array<string, array{string, string}> label => [envelope, why]
     */
    public static function outOfBoundsEnvelopeBodies(): array
    {
        return [
            'truncated body (9 bytes)' => [
                'v1:' . base64_encode('too-short'),
                'payload shorter than the nonce',
            ],
            'sub-MAC body (33 bytes, 44 chars)' => [
                'v1:' . base64_encode(str_repeat("\x00", 33)),
                'decodes past the nonce but leaves a body shorter than the MAC',
            ],
            'one char under the floor (55 chars)' => [
                'v1:' . str_repeat('A', 55),
                'boundary: the floor is 56 chars',
            ],
            'invalid base64 body (in-range length)' => [
                'v1:' . str_repeat('!', 60),
                'passes the length guard, fails strict base64_decode',
            ],
            'oversized body (1 MB stored value)' => [
                'v1:' . base64_encode(str_repeat('A', 1024 * 1024)),
                'megabyte stored value must be rejected pre-decode',
            ],
        ];
    }

    #[DataProvider('outOfBoundsEnvelopeBodies')]
    public function testOutOfBoundsEnvelopeIsRejectedWithTheCustodyException(
        string $envelope,
        string $why,
    ): void {
        $cipher = new PluginCipher(self::KEY);

        $this->assertStringStartsWith('v1:', $envelope, $why);
        $this->expectException(TokenDecryptionFailedException::class);
        $cipher->decrypt($envelope);
    }

    /**
     * The floor must not clip legitimate envelopes: the shortest valid one
     * (empty plaintext => nonce + MAC = 40 bytes = exactly 56 chars) still
     * round-trips through both ciphers.
     */
    public function testShortestValidEnvelopeRoundTripsThroughBothCiphers(): void
    {
        $envelope = (new PluginCipher(self::KEY))->encrypt('');

        $this->assertSame(56, strlen($envelope) - 3, 'empty-plaintext body sits exactly on the floor');
        $this->assertSame('', (new PluginCipher(self::KEY))->decrypt($envelope));
        $this->assertSame('', (new SharedCipher(self::KEY))->decrypt($envelope));
    }
}
