<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Plugins\Scrobbler\Trakt\HttpClientInterface;
use Phlix\Plugins\Scrobbler\Trakt\SodiumTokenCipher;
use Phlix\Plugins\Scrobbler\Trakt\TraktApi;
use Phlix\Plugins\Scrobbler\Trakt\TraktPlugin;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettingsRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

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
 */
final class CrossProcessRefreshRaceTest extends TestCase
{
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
        $this->assertNull($genB->getSettings()->accessToken, 'fail closed in memory on refusal');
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
        $this->assertSame('rotated-access', $genB->getSettings()->accessToken);
        $this->assertFalse(
            $genB->getSettingsForSpa()['token_encrypted'],
            'plaintext-stored row reports its true form',
        );
    }
}

/**
 * @internal test seam — whole-document recorder with a one-shot failure arm,
 * self-contained so this file never depends on class order across test files.
 */
final class RaceRecordingRepository implements TraktSettingsRepository
{
    /** @var array<int, array<string, mixed>> */
    public array $saved = [];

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
