<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Plugins\Scrobbler\Trakt\TraktPlugin;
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
 *
 * S-trakt-13 (findings phlix-trakt-020/021/027/028) adds the copy pins: the
 * README and plugin.json are now checked against each other and against the
 * harness reality on disk — the settings-table mirror, the exact four-event
 * set, the scrobble verb list in both surfaces, the `class.notFound` baseline
 * sentence against phpstan.neon, and the host-supplied-names list against
 * tests/bootstrap.php + tests/stubs/. The prose had drifted (a stale "ten
 * broad ignoreErrors families" count, a stub list that named
 * Workerman\Worker — never stubbed — while omitting two classes that are, and
 * a resume verb missing from the scrobble copy); these guards re-derive from
 * disk, so drift reddens instead of shipping.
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

    /** Word-form counts the README prose may use in the baseline sentence. */
    private const EN_WORD_NUMBERS = [
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5,
        'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
        'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14,
        'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18,
        'nineteen' => 19, 'twenty' => 20,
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

    /**
     * S-trakt-056 (finding trakt-070): the public PLUGIN_TYPE const duplicates
     * the manifest's `type` value and the host reads only plugin.json, so it
     * earns its exported-surface keep exactly as long as it agrees with the
     * manifest. If this reddens, either the const drifted from plugin.json
     * `type` or the manifest moved under it — reconcile both surfaces, or
     * delete the const once a grep proves zero consumers estate-wide.
     */
    public function testPluginTypeConstEqualsManifestType(): void
    {
        $this->assertSame(
            $this->manifest()['type'],
            TraktPlugin::PLUGIN_TYPE,
            'TraktPlugin::PLUGIN_TYPE no longer equals plugin.json "type" — the host dispatches on'
            . ' the manifest, so the const is a lie to any consumer that reads it (S-trakt-056).'
        );
        $this->assertSame('scrobbler', TraktPlugin::PLUGIN_TYPE);
    }

    public function testEventListIsStringsAndCarriesThePlaybackCadenceHooks(): void
    {
        $events = $this->manifest()['events'] ?? null;
        $this->assertIsArray($events, 'plugin.json lost its events list.');

        foreach (['phlix.playback.started', 'phlix.playback.paused', 'phlix.playback.resumed', 'phlix.playback.stopped'] as $event) {
            $this->assertContains($event, $events, "The {$event} cadence hook left the manifest.");
        }
        // S-trakt-13 (phlix-trakt-028 discipline): inclusion plus the exact
        // count makes the set equality — subscribedEvents() maps exactly the
        // same four Playback* class hooks (TraktPlugin), so a stray fifth
        // advertised event with no handler reddens here.
        $this->assertCount(
            4,
            $events,
            'The events array is pinned to exactly the four playback cadence hooks.'
            . ' If a hook is genuinely added, mirror it in TraktPlugin::subscribedEvents(),'
            . ' the README subscription sentence and the loop above in the same commit.'
        );
        foreach ($events as $event) {
            $this->assertIsString($event, 'Every manifest event must be a string.');
        }

        // The README subscription sentence must name every advertised event
        // (phlix-trakt-027: operators could not see what the plugin listens to).
        $readme = (string) file_get_contents($this->repoPath('README.md'));
        foreach ($events as $event) {
            $this->assertStringContainsString(
                (string) $event,
                $readme,
                "The README no longer names the {$event} subscription the manifest advertises."
            );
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

    /**
     * S-trakt-13 (phlix-trakt-028): `enabled` is the master switch for BOTH
     * feature families, and the copy must say so — the label used to read
     * "Enable Trakt sync" while it also gated scrobbling.
     */
    public function testMasterToggleCopyNamesBothFeatureFamilies(): void
    {
        $enabled = $this->manifest()['settings']['enabled'];

        $this->assertSame(
            'Enable Trakt',
            $enabled['label'],
            'The master-toggle label drifted — it gates scrobbling AND sync, so it must not'
            . ' name only one family (phlix-trakt-028).'
        );
        $description = strtolower((string) $enabled['description']);
        $this->assertStringContainsString('scrobbl', $description);
        $this->assertStringContainsString('sync', $description);
    }

    /**
     * S-trakt-13 (phlix-trakt-028): the scrobble copy must name every playback
     * verb the plugin actually reports — resume was silently missing while the
     * events array advertised it. Both surfaces are pinned.
     */
    public function testScrobbleCopyNamesEveryPlaybackVerb(): void
    {
        $verbs = ['start', 'pause', 'resume', 'stop'];

        $description = strtolower((string) $this->manifest()['settings']['scrobble_enabled']['description']);
        foreach ($verbs as $verb) {
            $this->assertStringContainsString(
                $verb,
                $description,
                "The scrobble_enabled description dropped the {$verb} verb."
            );
        }

        $readme = (string) file_get_contents($this->repoPath('README.md'));
        $matched = preg_match('/\*\*Scrobbles\*\* playback \(([^)]*)\)/', $readme, $m);
        $this->assertSame(
            1,
            $matched,
            'The README overview no longer states the scrobble verbs in the pinned form'
            . ' "**Scrobbles** playback (...)"; keep it aligned with scrobble_enabled.'
        );
        $listed = strtolower($m[1]);
        foreach ($verbs as $verb) {
            $this->assertStringContainsString($verb, $listed);
        }
    }

    /**
     * S-trakt-13 (phlix-trakt-028): the README settings table and plugin.json
     * told different halves of the same story (sync cadence detail, self-host
     * token truth). The table is the manifest's echo — byte-exact descriptions,
     * same key set in the same order.
     *
     * S-trakt-030 (finding trakt-031) widens the mirror to the whole row: the
     * expires_at line claimed Secret=Yes while plugin.json carries no secret
     * flag there (only access_token/refresh_token are secret), and the old
     * description-only pin could not see it. Type, Required and Secret cells
     * are now derived from the manifest and reddened on any drift.
     */
    public function testReadmeSettingsTableMirrorsManifestDescriptions(): void
    {
        $settings = $this->manifest()['settings'];
        $readme = (string) file_get_contents($this->repoPath('README.md'));

        $rows = [];
        foreach (explode("\n", $readme) as $line) {
            if (!str_starts_with($line, '| `')) {
                continue;
            }
            $cells = array_map('trim', explode('|', $line));
            $rows[trim($cells[1], '`')] = $cells;
        }

        $this->assertSame(
            array_keys($settings),
            array_keys($rows),
            'The README settings table and plugin.json settings no longer cover the same keys'
            . ' in the same order — both surfaces ship together (S-trakt-13 mirror law).'
        );
        foreach ($settings as $key => $entry) {
            $this->assertSame(
                $entry['type'],
                $rows[$key][2],
                "README table row `{$key}` Type cell diverged from plugin.json.settings.{$key}.type"
                . ' — the manifest is the source the host renders (S-trakt-030).'
            );
            $this->assertSame(
                $entry['required'] ? 'Yes' : 'No',
                $rows[$key][3],
                "README table row `{$key}` Required cell diverged from plugin.json.settings.{$key}.required"
                . ' (S-trakt-030).'
            );
            $this->assertSame(
                ($entry['secret'] ?? false) ? 'Yes' : 'No',
                $rows[$key][4],
                "README table row `{$key}` Secret cell diverged from plugin.json.settings.{$key}.secret"
                . ' — only the token rows are secret; expires_at is a plain timestamp'
                . ' (finding trakt-031, S-trakt-030).'
            );
            $this->assertSame(
                $entry['description'],
                $rows[$key][7],
                "README table row `{$key}` diverged from plugin.json.settings.{$key}.description."
                . ' The manifest is the source the host renders; edit it first, then re-mirror'
                . ' the row (S-trakt-13).'
            );
        }
    }

    /**
     * S-trakt-061 (finding trakt-088): the admin SPA renders settings
     * descriptions as plain text, so a literal markdown backtick shipped as
     * a stray character in operator-facing copy. The two code-span uses
     * (the sync cadence stamp and the owner-binding key) now read in plain
     * single quotes; this string pin reddens if a future description
     * reintroduces one instead of relying on a screenshot check.
     */
    public function testSettingDescriptionsCarryNoLiteralBackticks(): void
    {
        foreach ($this->manifest()['settings'] as $key => $entry) {
            $this->assertStringNotContainsString(
                '`',
                (string) $entry['description'],
                "Manifest setting {$key} description carries a literal backtick — the admin SPA"
                . ' renders this surface without markdown, so it shows as a stray character.'
                . ' Use plain quotes for identifiers (S-trakt-061, finding trakt-088).'
            );
        }
    }

    /**
     * S-trakt-13 (phlix-trakt-021): the README harness list used to name
     * Workerman\Worker (never stubbed anywhere) and omit two classes that are.
     * The listed set must equal the census parsed from tests/bootstrap.php
     * (class_alias targets) plus the first class declared by each stub file it
     * requires.
     */
    public function testReadmeStubListMatchesTheHarnessCensus(): void
    {
        $bootstrap = (string) file_get_contents($this->repoPath('tests/bootstrap.php'));

        $census = [];
        $aliasHits = preg_match_all(
            '/class_alias\([A-Za-z0-9_]+::class,\s*\\\\?([\w\\\\]+)::class/',
            $bootstrap,
            $aliases
        );
        $this->assertIsInt($aliasHits);
        foreach ($aliases[1] as $target) {
            $census[] = ltrim($target, '\\');
        }

        $requireHits = preg_match_all(
            "#require_once __DIR__ \\. '/stubs/([^']+)';#",
            $bootstrap,
            $requires
        );
        $this->assertIsInt($requireHits);
        foreach ($requires[1] as $relative) {
            $stub = (string) file_get_contents($this->repoPath('tests/stubs/' . $relative));
            $this->assertSame(
                1,
                preg_match('/^namespace\s+([\w\\\\]+);/m', $stub, $ns),
                "Stub {$relative} must declare its namespace at the top level."
            );
            $this->assertSame(
                1,
                preg_match('/^(?:final\s+)?class\s+(\w+)/m', $stub, $cls),
                "Stub {$relative} must declare its class at the top level."
            );
            $census[] = $ns[1] . '\\' . $cls[1];
        }
        $this->assertNotEmpty($census, 'The harness census parsed empty — did the bootstrap shape change?');

        $readme = (string) file_get_contents($this->repoPath('README.md'));
        $this->assertSame(
            1,
            preg_match('/Host-supplied\s+names \(([^)]*)\)\s+are provided by the test harness/s', $readme, $m),
            'The README no longer states the harness-provided names in the pinned form'
            . ' "Host-supplied names (...) are provided by the test harness" (S-trakt-13).'
        );
        $listed = [];
        preg_match_all('/`([^`]+)`/', $m[1], $tokens);
        foreach ($tokens[1] as $token) {
            $listed[] = $token;
        }

        sort($census);
        sort($listed);
        $this->assertSame(
            $census,
            $listed,
            'The README harness list and the parsed bootstrap/stubs census disagree (phlix-trakt-021).'
            . ' Update the README sentence to name exactly what the harness provides —'
            . ' Workerman\\Worker and the test-local ItemRepository fake are NOT harness classes.'
        );
    }

    /**
     * S-trakt-13 (phlix-trakt-020): the README claimed "ten broad ignoreErrors
     * families" while phpstan.neon carries seven enumerated class.notFound
     * entries, one concrete class each (PG-138: never wildcards). Both the
     * count word and the class list are pinned against the config bytes.
     */
    public function testReadmePhpstanBaselineSentenceMatchesTheConfig(): void
    {
        $neon = (string) file_get_contents($this->repoPath('phpstan.neon'));
        $readme = (string) file_get_contents($this->repoPath('README.md'));

        $entries = substr_count($neon, 'identifier: class.notFound');
        $this->assertGreaterThan(0, $entries, 'phpstan.neon lost its class.notFound baseline entries.');

        $this->assertSame(
            1,
            preg_match('/carries (\w+) `class\.notFound` baseline entries/', $readme, $count),
            'The README no longer states the baseline size in the pinned form "carries <word>'
            . ' `class.notFound` baseline entries" (S-trakt-13).'
        );
        $claimed = self::EN_WORD_NUMBERS[strtolower($count[1])] ?? null;
        $this->assertIsInt(
            $claimed,
            "README baseline count word '{$count[1]}' is outside the pinned word map;"
            . ' extend EN_WORD_NUMBERS deliberately when prose legitimately grows past it.'
        );
        $this->assertSame(
            $claimed,
            $entries,
            'The README count and the actual phpstan.neon class.notFound entry count disagree'
            . ' (phlix-trakt-020 class of drift).'
        );

        $this->assertSame(
            $entries,
            preg_match_all("/message: '#([^#]+)#'/", $neon, $msgs),
            'Every class.notFound entry must carry a literal message — parse the baseline classes'
            . ' against the README list; a non-message shape changes this pin deliberately.'
        );
        $fromConfig = [];
        foreach ($msgs[1] as $raw) {
            $fromConfig[] = str_replace('\\\\', '\\', $raw);
        }

        $this->assertSame(
            1,
            preg_match('/dependency\s+closure: (.*?)\.\s+Per\s+the\s+PG-138\s+rule/s', $readme, $span),
            'The README no longer lists the baselined classes in the pinned form'
            . ' "dependency closure: ...). Per the PG-138 rule" (S-trakt-13).'
        );
        $fromReadme = [];
        preg_match_all('/`([^`]+)`/', $span[1], $tokens);
        foreach ($tokens[1] as $token) {
            $fromReadme[] = $token;
        }

        sort($fromConfig);
        sort($fromReadme);
        $this->assertSame(
            $fromConfig,
            $fromReadme,
            'The README enumerated-baseline sentence and phpstan.neon entries disagree.'
            . ' Per PG-138 add the new class to BOTH (and never a wildcard).'
        );
    }

    /**
     * S-trakt-035 (phlix-trakt-036): the agent docs shipped "eight settings"
     * / "8 settings entries" long after the manifest grew a ninth entry —
     * the same stale-count class this file already pins for the README
     * baseline sentence. Both count forms are re-derived from plugin.json,
     * so an entry add/remove reddens the prose guard instead of letting the
     * prose drift silently again.
     */
    public function testAgentDocSettingsCountsMatchTheManifest(): void
    {
        $entries = count($this->manifest()['settings']);

        $agents = (string) file_get_contents($this->repoPath('AGENTS.md'));
        $this->assertSame(
            1,
            preg_match('/the (\w+) settings\s+entries/i', $agents, $count),
            'AGENTS.md no longer states the settings-entry count in the pinned form'
            . ' "the <word> settings entries" (phlix-trakt-036).'
        );
        $claimed = self::EN_WORD_NUMBERS[strtolower($count[1])] ?? null;
        $this->assertIsInt(
            $claimed,
            "AGENTS.md settings count word '{$count[1]}' is outside the pinned word map;"
            . ' extend EN_WORD_NUMBERS deliberately when prose legitimately grows past it.'
        );
        $this->assertSame(
            $entries,
            $claimed,
            "AGENTS.md says {$count[1]} settings entries; plugin.json ships {$entries}."
            . ' Keep the prose honest against the manifest (phlix-trakt-036).'
        );

        $claude = (string) file_get_contents($this->repoPath('CLAUDE.md'));
        $this->assertSame(
            1,
            preg_match('/(\d+) settings entries/', $claude, $count),
            'CLAUDE.md no longer states the settings-entry count in the pinned form'
            . ' "<n> settings entries" (phlix-trakt-036).'
        );
        $this->assertSame(
            $entries,
            (int) $count[1],
            "CLAUDE.md says {$count[1]} settings entries; plugin.json ships {$entries}."
            . ' Keep the prose honest against the manifest (phlix-trakt-036).'
        );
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
