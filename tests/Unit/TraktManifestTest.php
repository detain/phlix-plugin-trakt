<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use PHPUnit\Framework\TestCase;

/**
 * Manifest guard for the trakt plugin.
 *
 * [phlix-trakt-005] (S-trakt-10 evidence, measured 2026-12-01): the manifest
 * used to advertise phlix_min_server_version 1.2.0 while the plugin requires
 * three host-side pieces that all post-date it:
 *
 *  - per-user OAuth state: the authorization ceremony this plugin needs
 *    tokens from runs entirely host-side (the server's
 *    Phlix\Server\Integrations\Trakt\* state-store copies — the plugin's
 *    own state-store family was retired by S-trakt-11, finding
 *    phlix-trakt-029), and every state INSERT there writes the `user_id`
 *    column of `oauth_state_store`, added by phlix-server migration
 *    110_oauth_state_store_user_id.sql — present in NO released server tag
 *    (the newest tag, v1.2.3, carries migrations up to 076-era only;
 *    re-measured 2026-12-01);
 *  - settings metadata: the manifest's `link` / `link_text` keys validate
 *    only against the host manifest schema from the phlix-shared v0.19.0
 *    line, i.e. server tags >= v1.2.1 (server v1.2.0 pinned shared ^0.18.0,
 *    whose closed schema rejects those keys outright); the `tier` key needs
 *    the phlix-shared v0.43.0 line (commit ce6c60b), vendored by NO released
 *    server tag (v1.2.3 pins shared ^0.20.0), so its admission likewise
 *    rides on the first future release >= 1.2.4, as with migration 110;
 *  - host tick wiring: the playback-cadence hooks resolve the entry through
 *    PluginLoader::getEntryInstance, first shipped in server tag v1.2.3.
 *
 * The true floor is therefore 1.2.4: the first server release that can carry
 * all three (migration 110 has not shipped in any tag, so the floor sits
 * beyond the last release). The host enforces the floor with
 * version_compare(Version::STRING, min) and Version::STRING is currently
 * frozen at 1.2.3 — so this plugin is honestly uninstallable on every tagged
 * host until a >= 1.2.4 server ships. That ambiguity is recorded for the
 * PLUG versioning owner ruling; it is not a reason to understate the floor.
 *
 * Tripwire discipline: any floor change must move plugin.json, the README
 * "## Requirements" paragraph and this docblock in the same commit — the
 * parity test below reddens otherwise. From S-trakt-19 on, `version` is
 * pinned as well: the CHANGELOG head release section must carry the same
 * version as plugin.json (testChangelogHeadMatchesManifestVersion), so a
 * bump moves both surfaces in one commit. Cutting the matching git tag
 * stays an owner-only release ritual; nothing here creates or pushes tags.
 */
final class TraktManifestTest extends TestCase
{
    /** Metadata keys the host manifest schema requires on every settings entry. */
    private const REQUIRED_ENTRY_KEYS = ['type', 'default', 'required', 'tier', 'label', 'description'];

    /** Tier values the host settings UI renders. */
    private const KNOWN_TIERS = ['standard', 'advanced'];

    /**
     * Every key the host's closed settings-entry schema admits.
     *
     * The bundled manifest.schema.json declares `additionalProperties: false`
     * on the settings-entry subschema and admits exactly this set (measured in
     * the S-trakt-14 r1 review against both the vendored phlix-shared schema
     * and phlix-server's copy). Any other key makes Manifest::validate()
     * return [additionalProp] errors, and HttpInstaller throws
     * PluginInstallException on any non-empty error list — the plugin becomes
     * uninstallable/non-updatable on the host. Bounds documentation therefore
     * belongs in the `description` string, never in extra JSON keys.
     */
    private const ADMITTED_ENTRY_KEYS = [
        'type', 'required', 'secret', 'default', 'label',
        'description', 'link', 'link_text', 'tier',
    ];

    public function testMinimumServerVersionIsPinnedWithJustification(): void
    {
        $manifest = $this->manifest();

        $this->assertArrayHasKey('phlix_min_server_version', $manifest);
        $this->assertSame(
            '1.2.4',
            $manifest['phlix_min_server_version'],
            'phlix_min_server_version moved. Per [phlix-trakt-005]/S-trakt-10 this is the floor that '
            . 'carries the user_id OAuth-state column (migration 110 — measured 2026-12-01: absent '
            . 'from every released tag), the phlix-shared manifest schema that admits link/link_text '
            . '(v0.19.0 line, server tags >= 1.2.1) and tier (v0.43.0 line — vendored by no released '
            . 'server tag), and PluginLoader::getEntryInstance (server 1.2.3+). Raise it only to the '
            . 'first server tag that actually ships migration 110, updating this class docblock, the '
            . 'manifest and the README Requirements paragraph in the same commit.'
        );
    }

    public function testReadmeRequirementsParagraphAgreesWithTheManifestFloor(): void
    {
        $readme = file_get_contents($this->repoPath('README.md'));
        $this->assertIsString($readme, 'README.md must be readable from the repo root.');

        $matched = preg_match(
            '/Requires a Phlix server at version (\d+\.\d+\.\d+) or newer/',
            $readme,
            $floor
        );
        $this->assertSame(
            1,
            $matched,
            'The README no longer states the server floor in the pinned sentence form — this guard '
            . 'binds it to plugin.json.phlix_min_server_version; update both surfaces together.'
        );
        $this->assertSame(
            $this->manifest()['phlix_min_server_version'],
            $floor[1],
            'The README Requirements floor and plugin.json.phlix_min_server_version disagree — '
            . 'one of them moved without the other.'
        );
    }

    /**
     * S-trakt-19 release-ritual law: plugin.json.version and the CHANGELOG
     * head release section are one decision. The first `## [x.y.z]` release
     * heading in CHANGELOG.md must equal the manifest version, so a bump
     * that forgets the CHANGELOG (or the reverse) reddens here instead of
     * shipping a manifest whose history stops one release short. An
     * `## [Unreleased]` block may sit above the head release section — the
     * first-version-heading form ignores it.
     */
    public function testChangelogHeadMatchesManifestVersion(): void
    {
        $changelog = file_get_contents($this->repoPath('CHANGELOG.md'));
        $this->assertIsString($changelog, 'CHANGELOG.md must be readable from the repo root.');

        $matched = preg_match('/^## \[(\d+\.\d+\.\d+)\]/m', $changelog, $head);
        $this->assertSame(
            1,
            $matched,
            'CHANGELOG.md carries no "## [x.y.z]" release heading — the head release section is the '
            . 'pinned partner of plugin.json.version (S-trakt-19 release-ritual law).'
        );
        $this->assertSame(
            $this->manifest()['version'],
            $head[1],
            'The CHANGELOG head release version and plugin.json.version disagree — one moved without '
            . 'the other. Version bumps and their CHANGELOG section land in the same commit; cutting '
            . 'the matching git tag stays the owner\'s release ritual.'
        );
    }

    public function testManifestCarriesTheSchemaSurfaceThatForcesTheFloor(): void
    {
        $manifest = $this->manifest();

        $this->assertSame('phlix-plugin-trakt', $manifest['name']);
        $this->assertSame('scrobbler', $manifest['type']);
        $this->assertSame(
            'Phlix\\Plugins\\Scrobbler\\Trakt\\TraktPlugin',
            $manifest['entry'],
            'The entry class moved — the host resolves it through PluginLoader::getEntryInstance, '
            . 'one of the pieces the minimum-server floor is derived from.'
        );
        $this->assertTrue(
            class_exists($manifest['entry']),
            'The manifest entry class is not autoloadable from the plugin package.'
        );
    }

    public function testEventListIsStringsAndCarriesThePlaybackCadenceHooks(): void
    {
        $events = $this->manifest()['events'] ?? null;
        $this->assertIsArray($events, 'plugin.json lost its events list.');

        foreach (['phlix.playback.started', 'phlix.playback.paused', 'phlix.playback.resumed', 'phlix.playback.stopped'] as $event) {
            $this->assertContains($event, $events, "The {$event} cadence hook left the manifest.");
        }
        foreach ($events as $event) {
            $this->assertIsString($event, 'Every manifest event must be a string.');
        }
    }

    public function testEverySettingEntryCarriesTheTieredSchemaMetadata(): void
    {
        $settings = $this->manifest()['settings'] ?? null;
        $this->assertIsArray($settings, 'plugin.json lost its settings table.');

        foreach ($settings as $key => $entry) {
            $this->assertIsArray($entry, "Manifest setting {$key} must be an object.");
            foreach (self::REQUIRED_ENTRY_KEYS as $meta) {
                $this->assertArrayHasKey($meta, $entry, "Manifest setting {$key} lost its {$meta} metadata.");
            }
            $this->assertIsBool($entry['required'], "Manifest setting {$key} required flag must be a real boolean.");
            if (array_key_exists('secret', $entry)) {
                $this->assertIsBool($entry['secret'], "Manifest setting {$key} secret flag must be a real boolean.");
            }
            $this->assertContains(
                $entry['tier'],
                self::KNOWN_TIERS,
                "Manifest setting {$key} carries an unknown tier — extend this guard deliberately when the vocabulary grows."
            );
            foreach (array_keys($entry) as $entryKey) {
                $this->assertContains(
                    $entryKey,
                    self::ADMITTED_ENTRY_KEYS,
                    "Manifest setting {$key} carries '{$entryKey}' — a key the host's closed"
                    . ' settings-entry schema does not admit (additionalProperties:false).'
                    . ' The plugin would hard-fail host install validation; document bounds'
                    . ' and behavior in the description string instead (S-trakt-14 r1 lesson:'
                    . ' minimum/maximum are NOT schema-admitted).'
                );
            }
        }

        // link/link_text on the token field are exactly the keys a pre-1.2.1
        // host schema rejects — the reason the floor cannot claim 1.2.0.
        $accessToken = $settings['access_token'];
        $this->assertIsString(($accessToken['link'] ?? null), 'access_token lost its link URL.');
        $this->assertNotEmpty($accessToken['link']);
        $this->assertIsString(($accessToken['link_text'] ?? null), 'access_token lost its link_text label.');
        $this->assertNotEmpty($accessToken['link_text']);
    }

    // ------------------------------------------------------------------
    // Manifest-reading helpers
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function manifest(): array
    {
        $raw = file_get_contents($this->repoPath('plugin.json'));
        $this->assertIsString($raw, 'plugin.json must be readable from the repo root.');

        $manifest = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest, 'plugin.json must decode to an object.');

        return $manifest;
    }

    private function repoPath(string $relative): string
    {
        return dirname(__DIR__, 2) . '/' . $relative;
    }
}
