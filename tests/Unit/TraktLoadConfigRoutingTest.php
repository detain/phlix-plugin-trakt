<?php

/**
 * Phlix media server component: Trakt loadConfig routing pins.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Admin\SettingsRepository;
use Phlix\Plugins\Scrobbler\Trakt\TraktOperatorConfig;
use Phlix\Plugins\Scrobbler\Trakt\TraktPlugin;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Drift-prevention pins for TraktPlugin::loadConfig() → TraktOperatorConfig
 * (review trakt__docmaint M2).
 *
 * The class header used to narrate a completed "both callers route through
 * here" fix that this repo's production code never had: loadConfig() was a
 * raw include. These tests make the routing real and lock it:
 *
 *  1. the plugin's read and the shared class resolve the SAME normalized
 *     shape for any fixture file (the family idiom for "cannot drift again");
 *  2. the routing is behavior-neutral — an array-returning file resolves to
 *     exactly its own values (no overlay keys injected or dropped), a
 *     missing file and the untampered default path resolve to [];
 *  3. a non-array file normalizes to [] (teeth on the shared is_array
 *     guard; the raw include used to hand the caller whatever the file
 *     returned).
 *
 * phlix-trakt-003 added the env tier INSIDE the shared class so a vendored
 * install (where the host file path resolves above the server root and the
 * file tier never loads) resolves credentials and the token key from the
 * environment. Those pins live below, in the same file, because the
 * behavior-neutrality pins (1) above hold only under a cleared environment:
 * setUp/tearDown quarantine the TRAKT_* names on both the getenv channel
 * and the $_ENV/$_SERVER mirrors so no host-machine value can leak in.
 */
final class TraktLoadConfigRoutingTest extends TestCase
{
    /**
     * TRAKT_* names the plugin's env tier reads (plus siblings cleared for
     * hygiene so a developer shell can never influence any pin here).
     *
     * @var list<string>
     */
    private const QUARANTINED_ENV_NAMES = [
        'TRAKT_CLIENT_ID',
        'TRAKT_CLIENT_SECRET',
        'TRAKT_REDIRECT_URI',
        'TRAKT_TOKEN_ENCRYPTION_KEY',
        'TRAKT_SYNC_INTERVAL',
        // trakt-034 (S-trakt-033): now part of ENV_KEY_MAP, so the env tier
        // reads it — a host export must not leak into these pins either.
        'TRAKT_HTTP_PROXY',
    ];

    /**
     * Original values captured by setUp, replayed verbatim by tearDown
     * (unset stays unset; a real value — including an empty string — is
     * restored exactly as it was).
     *
     * @var array<string, string|false>
     */
    private array $envSnapshot = [];

    protected function setUp(): void
    {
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
    }

    /**
     * @param string $name    Environment variable name
     * @param string $value   Value to publish on every read channel
     */
    private function setEnv(string $name, string $value): void
    {
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    /**
     * @param string|null $configFile Test seam path; null exercises the
     *                                production default-path behavior.
     *
     * @return array<string, mixed>
     */
    private function invokeLoadConfig(?string $configFile): array
    {
        $plugin = new TraktPlugin();
        $method = new ReflectionMethod($plugin, 'loadConfig');
        $method->setAccessible(true);
        $result = $configFile === null
            ? $method->invoke($plugin)
            : $method->invoke($plugin, $configFile);

        $this->assertIsArray($result);

        return $result;
    }

    /**
     * @param string $phpFileContents Full PHP source for the fixture.
     */
    private function writeTempConfig(string $phpFileContents): string
    {
        $tmpFile = sys_get_temp_dir() . '/trakt_routing_test_' . uniqid() . '.php';
        file_put_contents($tmpFile, $phpFileContents);

        return $tmpFile;
    }

    public function testFixtureFileResolvesToExactlyItsOwnValues(): void
    {
        $tmpFile = $this->writeTempConfig(
            '<?php return [\'client_id\' => \'file-id\', \'client_secret\' => \'file-secret\','
            . ' \'redirect_uri\' => \'https://example.test/cb\', \'token_encryption_key\' => \'key-abc\'];'
        );

        try {
            $result = $this->invokeLoadConfig($tmpFile);

            // Behavior-neutrality pin (under the quarantined environment):
            // with no TRAKT_* values published and no admin handle, the
            // routed read returns this exact array — the env/overlay tiers
            // neither add, drop, nor rewrite any key.
            $this->assertSame([
                'client_id' => 'file-id',
                'client_secret' => 'file-secret',
                'redirect_uri' => 'https://example.test/cb',
                'token_encryption_key' => 'key-abc',
            ], $result);
        } finally {
            unlink($tmpFile);
        }
    }

    public function testPluginReadAndOperatorClassNeverDrift(): void
    {
        $tmpFile = $this->writeTempConfig(
            '<?php return [\'client_id\' => \'file-id\', \'extra\' => 1];'
        );

        try {
            // The drift law: whatever loadConfig() resolves MUST equal the
            // shared class's resolution of the same file. Reverting the
            // routing to a raw include reddens this against the non-array
            // sibling test; removing the is_array guard inside the shared
            // class reddens the sibling and this pair together.
            $this->assertSame(
                TraktOperatorConfig::load($tmpFile, null),
                $this->invokeLoadConfig($tmpFile)
            );
        } finally {
            unlink($tmpFile);
        }
    }

    public function testNonArrayConfigFileNormalizesToEmptyArray(): void
    {
        $tmpFile = $this->writeTempConfig('<?php return \'not-an-array\';');

        try {
            $this->assertSame([], $this->invokeLoadConfig($tmpFile));
        } finally {
            unlink($tmpFile);
        }
    }

    public function testMissingConfigFileResolvesToEmptyArray(): void
    {
        $this->assertSame([], $this->invokeLoadConfig('/nonexistent/trakt_config_test.php'));
    }

    public function testProductionDefaultPathResolvesToEmptyArrayAtThisVenue(): void
    {
        // Untampered default-path equality pin: both pre- and post-routing,
        // dirname(__DIR__, 5) . '/config/scrobblers/trakt.php' does not exist
        // in this checkout or in CI, so the production read resolves to [].
        // (The path depth itself is a reported host-defect: in a vendored
        // install it resolves ABOVE the server root — see the loadConfig()
        // method docblock; correcting the PATH is deliberately NOT this
        // lane's cure — the env tier below makes the dead path survivable.)
        $this->assertSame([], $this->invokeLoadConfig(null));
    }

    // ------------------------------------------------------------------
    // phlix-trakt-003: env tier — a vendored install must resolve
    // credentials and the token key WITHOUT any host config file.
    // ------------------------------------------------------------------

    public function testEnvTierResolvesCredentialsWithoutAnyFile(): void
    {
        $this->setEnv('TRAKT_CLIENT_ID', 'env-id');
        $this->setEnv('TRAKT_CLIENT_SECRET', 'env-secret');
        $this->setEnv('TRAKT_REDIRECT_URI', 'https://env.test/callback');
        $this->setEnv('TRAKT_TOKEN_ENCRYPTION_KEY', 'env-key');

        // No file tier: a missing path (the vendored-install shape — the
        // production default path resolves ABOVE the server root there).
        $result = $this->invokeLoadConfig('/nonexistent/trakt_config_test.php');

        $this->assertSame([
            'client_id' => 'env-id',
            'client_secret' => 'env-secret',
            'redirect_uri' => 'https://env.test/callback',
            'token_encryption_key' => 'env-key',
        ], $result);
    }

    public function testEnvValueBeatsFileLiteral(): void
    {
        $this->setEnv('TRAKT_CLIENT_ID', 'env-id');

        $tmpFile = $this->writeTempConfig('<?php return [\'client_id\' => \'file-id\'];');

        try {
            $result = $this->invokeLoadConfig($tmpFile);

            $this->assertSame('env-id', $result['client_id']);
        } finally {
            unlink($tmpFile);
        }
    }

    public function testEmptyEnvValueNeverOverridesTheFileLiteral(): void
    {
        // An EMPTY env var is "unset", not "override with blank": blanking
        // the environment must fall back to the file, never wipe a real
        // credential (same law the saved-override tier applies).
        $this->setEnv('TRAKT_CLIENT_ID', '');

        $tmpFile = $this->writeTempConfig('<?php return [\'client_id\' => \'file-id\'];');

        try {
            $result = $this->invokeLoadConfig($tmpFile);

            $this->assertSame('file-id', $result['client_id']);
        } finally {
            unlink($tmpFile);
        }
    }

    public function testSavedAdminSettingBeatsTheEnvTier(): void
    {
        $this->setEnv('TRAKT_CLIENT_ID', 'env-id');

        $settings = new SettingsRepository([
            'trakt.client_id' => ['value' => 'db-id', 'value_type' => 'string'],
        ]);

        // The full precedence law on the shared class, in one call:
        // saved setting > environment > file literal.
        $result = TraktOperatorConfig::load('/nonexistent/trakt_config_test.php', $settings);

        $this->assertSame('db-id', $result['client_id']);
    }
}
