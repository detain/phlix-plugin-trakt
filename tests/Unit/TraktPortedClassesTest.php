<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Plugins\Scrobbler\Trakt\TraktApiException;
use Phlix\Plugins\Scrobbler\Trakt\TraktOperatorConfig;
use Phlix\Plugins\Scrobbler\Trakt\TraktRateLimitException;
use PHPUnit\Framework\TestCase;

/**
 * Covers the ported-exception surface and the static-analysis / retired-surface
 * pins for this repo.
 *
 * History: this file also carried the DbTraktOAuthStateStore section from the
 * consolidation Phase A / task A1 port. S-trakt-11 (finding phlix-trakt-029)
 * removed it together with the dead OAuth state-store family — the live Trakt
 * ceremony runs entirely on the server-side copies
 * (Phlix\Server\Integrations\Trakt\*), and the plugin-family classes had zero
 * production callers.
 */
final class TraktPortedClassesTest extends TestCase
{
    /**
     * Same quarantine idiom as TraktLoadConfigRoutingTest / TraktPluginTest:
     * the env tier of TraktOperatorConfig::load() is process-global, so the
     * exact-shape pins below must run invisible to any TRAKT_* the host
     * exports (sweeps, developer boxes, CI matrix additions).
     */
    private const QUARANTINED_ENV_NAMES = [
        'TRAKT_CLIENT_ID',
        'TRAKT_CLIENT_SECRET',
        'TRAKT_REDIRECT_URI',
        'TRAKT_TOKEN_ENCRYPTION_KEY',
        'TRAKT_SYNC_INTERVAL',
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

    // --- TraktRateLimitException -------------------------------------------

    public function testRateLimitExceptionExtendsApiExceptionWith429AndRetryAfter(): void
    {
        $e = new TraktRateLimitException('slow down', 42);

        $this->assertInstanceOf(TraktApiException::class, $e);
        $this->assertSame(429, $e->getCode());
        $this->assertSame('slow down', $e->getMessage());
        $this->assertSame(42, $e->retryAfter);
    }

    public function testRateLimitExceptionDefaults(): void
    {
        $e = new TraktRateLimitException();

        $this->assertSame(429, $e->getCode());
        $this->assertSame('Rate limit exceeded', $e->getMessage());
        $this->assertSame(0, $e->retryAfter);
    }

    // --- phpstan baseline (PG-138) ------------------------------------------

    /**
     * PG-138 (review trakt__srphp m15): the static-analysis baseline used
     * to silence whole ERROR CATEGORIES with wildcards — any new invalid
     * type, any unverified `object::` method call, any bad instantiation
     * passed level 9 in total silence. It is now an enumerated per-class
     * baseline naming each host-supplied type individually. This pin
     * keeps the file from regressing to wildcards and from losing an
     * enumerated class on the way.
     */
    public function testThePhpstanBaselineEnumeratesHostClassesInsteadOfWildcards(): void
    {
        $neon = (string) file_get_contents(dirname(__DIR__, 2) . '/phpstan.neon');

        $this->assertStringContainsString('level: 9', $neon);
        $this->assertStringNotContainsString(
            '.*',
            $neon,
            'PG-138: the baseline must enumerate concrete classes — wildcards re-silence the category',
        );
        $this->assertStringNotContainsString(
            'object::',
            $neon,
            'PG-138: the object:: silencer stays retired; HttpClient narrows the response by type now',
        );

        $hostClasses = [
            'Phlix\\\\Auth\\\\WatchHistory',
            'Phlix\\\\Media\\\\Library\\\\MediaItem',
            'Phlix\\\\Media\\\\Library\\\\ItemRepository',
            'Phlix\\\\Admin\\\\SettingsRepository',
            'Workerman\\\\MySQL\\\\Connection',
            'Workerman\\\\Timer',
            'Workerman\\\\Http\\\\Client',
        ];
        foreach ($hostClasses as $hostClass) {
            $this->assertStringContainsString(
                $hostClass,
                $neon,
                "PG-138: enumerated baseline must name {$hostClass}",
            );
        }
    }

    // --- retired public surface (PG-141) -------------------------------------

    /**
     * PG-141 (review trakt__srphp m22 [Info]): TraktPluginInterface was an
     * empty, documentation-only marker — zero references in src, tests or
     * plugin.json, and the host never resolved it. It is deleted; this pin
     * keeps it gone (a re-add would resurrect a seam nothing wires to).
     *
     * S-trakt-11 (finding phlix-trakt-029) extends the same retirement law to
     * the dead OAuth state-store family and the never-raised
     * InvalidOAuthStateException: the ceremony lives on the server-side
     * copies, so a plugin-side re-add would resurrect a seam nothing wires
     * to either. The pins below keep those classes gone.
     */
    public function testTheDocumentationMarkerInterfaceIsRetired(): void
    {
        $this->assertFileDoesNotExist(
            dirname(__DIR__, 2) . '/src/TraktPluginInterface.php',
            'PG-141: the empty marker interface must stay deleted',
        );
        $this->assertFalse(
            class_exists('Phlix\Plugins\Scrobbler\Trakt\TraktPluginInterface', false),
            'PG-141: the retired marker class must not be loaded from anywhere',
        );
    }

    /**
     * Extinction pin (S-trakt-11 / phlix-trakt-029): the dead OAuth
     * state-store family must stay deleted. The live ceremony runs on the
     * server's Phlix\Server\Integrations\Trakt\* copies; these plugin-side
     * ports had zero production callers, and their tests were the only
     * consumers. A re-add would re-open the two-copies-of-one-law drift the
     * finding was filed for.
     */
    public function testTheDeadOAuthStateStoreFamilyStaysDeleted(): void
    {
        $retired = [
            'TraktOAuthStateStore',
            'DbTraktOAuthStateStore',
            'SessionTraktOAuthStateStore',
            'OAuthStateStoreUnavailableException',
            'InvalidOAuthStateException',
        ];
        foreach ($retired as $class) {
            $fqcn = 'Phlix\Plugins\Scrobbler\Trakt\\' . $class;
            $this->assertFileDoesNotExist(
                dirname(__DIR__, 2) . '/src/' . $class . '.php',
                'S-trakt-11: the dead state-store family member ' . $class . ' must stay deleted',
            );
            $loaded = class_exists($fqcn, false) || interface_exists($fqcn, false);
            $this->assertFalse(
                $loaded,
                'S-trakt-11: ' . $class . ' must not be loaded from anywhere',
            );
        }
    }

    // --- TraktOperatorConfig -----------------------------------------------

    public function testSettingKeyMapCoversTheThreeCredentialKeys(): void
    {
        $this->assertSame(
            [
                'trakt.client_id'     => 'client_id',
                'trakt.client_secret' => 'client_secret',
                'trakt.redirect_uri'  => 'redirect_uri',
            ],
            TraktOperatorConfig::SETTING_KEY_MAP,
        );
    }

    public function testApplyOverridesOverlaysAdminSavedCredentials(): void
    {
        $config = ['client_id' => 'file-id', 'client_secret' => 'file-secret'];

        $settings = new \Phlix\Admin\SettingsRepository([
            'trakt.client_id'    => ['value' => 'admin-id'],
            'trakt.redirect_uri' => ['value' => 'https://admin/callback'],
        ]);

        $result = TraktOperatorConfig::applyOverrides($config, $settings);

        // Saved override beats the file literal.
        $this->assertSame('admin-id', $result['client_id']);
        // A key with no override keeps the file literal.
        $this->assertSame('file-secret', $result['client_secret']);
        // A saved-only key is added.
        $this->assertSame('https://admin/callback', $result['redirect_uri']);
    }

    public function testApplyOverridesWithNullSettingsReturnsConfigUnchanged(): void
    {
        $config = ['client_id' => 'file-id'];

        $this->assertSame($config, TraktOperatorConfig::applyOverrides($config, null));
    }

    public function testApplyOverridesIgnoresEmptyStringOverride(): void
    {
        $config = ['client_id' => 'file-id'];

        // A cleared field (empty string) must NOT blank a real env/file credential.
        $settings = new \Phlix\Admin\SettingsRepository([
            'trakt.client_id' => ['value' => ''],
        ]);

        $result = TraktOperatorConfig::applyOverrides($config, $settings);

        $this->assertSame('file-id', $result['client_id']);
    }

    // --- TraktOperatorConfig::load() ---------------------------------------

    public function testLoadReturnsEmptyArrayWhenConfigFileNotFound(): void
    {
        $result = TraktOperatorConfig::load('/nonexistent/path/config.php', null);

        $this->assertSame([], $result);
    }

    public function testLoadReadsConfigFileAndAppliesOverrides(): void
    {
        // Create a temporary config file
        $tmpFile = sys_get_temp_dir() . '/trakt_test_config_' . uniqid() . '.php';
        file_put_contents($tmpFile, '<?php return [\'client_id\' => \'file-id\', \'client_secret\' => \'file-secret\'];');

        try {
            $settings = new \Phlix\Admin\SettingsRepository([
                'trakt.client_id' => ['value' => 'admin-id'],
            ]);

            $result = TraktOperatorConfig::load($tmpFile, $settings);

            // Override should be applied
            $this->assertSame('admin-id', $result['client_id']);
            // Non-overridden value should remain
            $this->assertSame('file-secret', $result['client_secret']);
        } finally {
            unlink($tmpFile);
        }
    }

    public function testLoadReturnsEmptyArrayForNonArrayConfigFile(): void
    {
        // Create a temporary config file that returns a non-array
        $tmpFile = sys_get_temp_dir() . '/trakt_test_config_' . uniqid() . '.php';
        file_put_contents($tmpFile, '<?php return "not an array";');

        try {
            $result = TraktOperatorConfig::load($tmpFile, null);

            $this->assertSame([], $result);
        } finally {
            unlink($tmpFile);
        }
    }
}
