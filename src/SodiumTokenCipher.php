<?php

/**
 * SodiumTokenCipher.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Trakt;

/**
 * libsodium-backed {@see TokenCipher} for encrypting OAuth tokens at rest
 * (step S1).
 *
 * Uses authenticated symmetric encryption ({@see \sodium_crypto_secretbox()},
 * XSalsa20-Poly1305) with a fresh random 24-byte nonce per call. The stored
 * value is `"v1:" . base64( nonce || ciphertext )` so:
 *  - the version tag lets {@see SodiumTokenCipher::decrypt()} distinguish its
 *    own ciphertext from a legacy plaintext token (written before encryption
 *    was enabled) and pass the latter through unchanged, and
 *  - the random nonce is recovered from the head of the payload on decrypt.
 *
 * The 32-byte secret key is supplied by the host (resolved from plugin config).
 * Construct via {@see SodiumTokenCipher::fromConfig()} which accepts the key as
 * base64, hex, or raw 32 bytes.
 *
 * DECRYPT LAW — THE corrupt-envelope contract (S-trakt-11 adjudication of
 * finding phlix-trakt-029, unified by S-trakt-026 for findings trakt-027/059):
 * a stored value that carries our own "v1:" marker but fails to decode or
 * open is a hard custody failure and MUST throw
 * {@see TokenDecryptionFailedException} — this cipher never returns a marked
 * envelope verbatim. A value WITHOUT the marker stays legacy plaintext and
 * passes through unchanged by design. This is THE contract for token custody
 * in this repo, pinned by the {@see TokenCipher} interface and consumed on
 * the throw branch at TraktPlugin::hydrateSettings(). The server-side copy
 * this docblock once pointed at as answering corrupt envelopes verbatim was
 * deleted (server 65c17f7e delegated Trakt token custody onto the shared
 * v0.60.0 SSOT), so no third contract exists any more. The shared package's
 * Phlix\Shared\Security\SodiumTokenCipher keeps its own documented null-on-
 * corrupt posture — the resident-worker no-throw law of that package, not a
 * verbatim leak — and the two ciphers stay byte-compatible on the envelope
 * SHAPE while differing on corrupt handling; the parity fixture
 * (tests/Unit/SodiumTokenCipherParityTest.php) pins both halves of that
 * relationship. Anything rewiring token custody in THIS repo follows the
 * throw branch.
 *
 * @package Phlix\Plugins\Scrobbler\Trakt
 * @since 1.1.0
 */
final class SodiumTokenCipher implements TokenCipher
{
    /**
     * Marker prefix identifying a value encrypted by this cipher. A stored
     * token lacking this prefix is treated as legacy plaintext on decrypt.
     */
    private const PREFIX = 'v1:';

    /**
     * Minimum base64 body length of a well-formed v1 envelope. The payload
     * is nonce || secretbox(plain), never shorter than
     * SODIUM_CRYPTO_SECRETBOX_NONCEBYTES (24) + SODIUM_CRYPTO_SECRETBOX_MACBYTES
     * (16) = 40 bytes, and 40 bytes base64-encode to at least 56 characters.
     * A shorter body is corrupt on its face: it is rejected BEFORE decoding
     * (trakt-059 check-first), and it would otherwise reach
     * sodium_crypto_secretbox_open() with a body shorter than the MAC and
     * leak a raw SodiumException instead of the documented
     * {@see TokenDecryptionFailedException}.
     */
    private const MIN_ENVELOPE_BODY_CHARS = 56;

    /**
     * Maximum base64 body length accepted for a v1 envelope — a check-first
     * ceiling (trakt-059): a hostile or corrupted megabyte-scale stored
     * value must be rejected BEFORE base64_decode() materialises it, not
     * after. 16 KiB of base64 is ~12 KiB of token, orders of magnitude
     * above any real Trakt OAuth credential.
     */
    private const MAX_ENVELOPE_BODY_CHARS = 16384;

    /**
     * @param string $key Raw 32-byte (SODIUM_CRYPTO_SECRETBOX_KEYBYTES) secret key
     *
     * @throws \InvalidArgumentException When the key is not exactly 32 bytes.
     */
    public function __construct(private readonly string $key)
    {
        if (strlen($this->key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException(sprintf(
                'Trakt token encryption key must be exactly %d bytes, got %d.',
                SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
                strlen($this->key),
            ));
        }
    }

    /**
     * Build a cipher from a host-config key string, or return null when no
     * usable key is configured. A null cipher is NOT a licence to store any
     * token as-is: the plugin degrades to plaintext only for a link that
     * already sits in storage, and refuses the first persist of a newly
     * linked account ({@see TraktPlugin::persistSettings()}, TRK-4).
     *
     * Accepts the key as:
     *  - raw 32 bytes,
     *  - base64 (standard) of 32 bytes, or
     *  - 64-char hex of 32 bytes.
     *
     * @param mixed $rawKey The `token_encryption_key` config value (any type)
     *
     * @return self|null A cipher when a valid 32-byte key was decoded, else null
     *
     * @since 1.1.0
     */
    public static function fromConfig(mixed $rawKey): ?self
    {
        if (!is_string($rawKey) || $rawKey === '') {
            return null;
        }

        $key = self::decodeKey($rawKey);
        if ($key === null) {
            return null;
        }

        return new self($key);
    }

    /**
     * Decode a config key string into raw 32 bytes.
     *
     * Key entropy is the operator's responsibility: the code below only checks
     * length and encoding, never randomness, so a 32-byte human passphrase
     * would be accepted exactly like a strong key. Generate the key with
     * `random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)` (or
     * `sodium_crypto_secretbox_keygen()`) and store it in any accepted form;
     * do not invent one by hand.
     *
     * @param string $rawKey The configured key (raw/base64/hex)
     *
     * @return string|null Raw 32-byte key, or null when it cannot be decoded
     */
    private static function decodeKey(string $rawKey): ?string
    {
        // Already raw 32 bytes. Accepted on length alone — see the entropy
        // note above before ever taking this branch with a hand-typed key.
        if (strlen($rawKey) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return $rawKey;
        }

        // 64-char hex.
        if (
            strlen($rawKey) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES * 2
            && ctype_xdigit($rawKey)
        ) {
            $bin = @hex2bin($rawKey);
            if (is_string($bin) && strlen($bin) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                return $bin;
            }
        }

        // Standard base64.
        $decoded = base64_decode($rawKey, true);
        if (is_string($decoded) && strlen($decoded) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return $decoded;
        }

        return null;
    }

    /**
     * Whether a stored value carries this cipher's envelope marker.
     *
     * S-trakt-04 (phlix-trakt-015): the persist/hydrate paths need to know
     * the STORED form of a token — whether it sits at rest inside a v1:
     * envelope or as legacy plaintext — without attempting decryption. The
     * marker is the only reliable signal: {@see self::decrypt()} passes
     * unmarked values through verbatim, so plaintext and ciphertext can
     * otherwise coexist silently in the same row.
     *
     * @param mixed $value A raw stored field value
     *
     * @return bool True when the value is a string carrying the v1: marker
     */
    public static function isEnvelope(mixed $value): bool
    {
        return is_string($value) && str_starts_with($value, self::PREFIX);
    }

    /**
     * @inheritDoc
     */
    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plain, $nonce, $this->key);

        return self::PREFIX . base64_encode($nonce . $cipher);
    }

    /**
     * @inheritDoc
     */
    public function decrypt(string $cipher): string
    {
        // Legacy plaintext (or anything not produced by this cipher): pass through
        // so an upgrade does not lock the user out of existing stored tokens.
        if (!str_starts_with($cipher, self::PREFIX)) {
            return $cipher;
        }

        $body = substr($cipher, strlen(self::PREFIX));

        // trakt-059 (check-first): length sanity BEFORE base64_decode. A
        // megabyte stored value must never be fully decoded just to discover
        // it is not an envelope, and an under-length body must never reach
        // sodium_crypto_secretbox_open() with a sub-MAC body. The post-decode
        // payload check below stays as the exact-byte second line: base64
        // character count alone does not fix the decoded byte count.
        $bodyLen = strlen($body);
        if ($bodyLen < self::MIN_ENVELOPE_BODY_CHARS || $bodyLen > self::MAX_ENVELOPE_BODY_CHARS) {
            throw new TokenDecryptionFailedException(
                'Stored token carries the v1 envelope marker but its payload length is outside v1 envelope bounds'
            );
        }

        $payload = base64_decode($body, true);
        if (!is_string($payload) || strlen($payload) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            // M-TRAKT-20 (srphp m12): a value WE marked (v1:) that is not a
            // decodable v1 envelope is a hard custody failure — returning it
            // verbatim handed callers a literal 'v1:...' string as the Bearer
            // token, looping 400/401 forever with no path back. Fail loud;
            // the caller degrades to unconfigured + a re-link gate.
            throw new TokenDecryptionFailedException(
                'Stored token carries the v1 envelope marker but is not a decodable v1 payload'
            );
        }

        $nonce = substr($payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $body = substr($payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $plain = sodium_crypto_secretbox_open($body, $nonce, $this->key);
        if ($plain === false) {
            // M-TRAKT-20: wrong key (rotation) or tampered ciphertext — same
            // law as the corrupt-envelope branch above. Never throw away
            // silently, never return the envelope as if it were plaintext.
            throw new TokenDecryptionFailedException(
                'Stored token failed to decrypt with the current key (wrong key or tampered ciphertext)'
            );
        }

        return $plain;
    }
}
