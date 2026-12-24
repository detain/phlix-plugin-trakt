# phlix-plugin-trakt

Trakt.tv scrobbler plugin for [Phlix](https://github.com/detain/phlix-server):
playback scrobbles (start/pause/resume/stop) plus two-way watch-history
sync over the Trakt OAuth API. PHP `>=8.3` + `ext-curl`, `ext-mbstring`,
`ext-sodium`; PSR-4 namespace `Phlix\Plugins\Scrobbler\Trakt\`.

## Commands

```bash
composer install                # install deps (detain/phlix-shared ^0.60.0)
vendor/bin/phpunit              # run the Unit suite (config in phpunit.xml)
vendor/bin/phpunit --testdox    # verbose output
vendor/bin/phpunit tests/Unit/TraktManifestTest.php                 # one file
vendor/bin/phpunit --filter testChangelogHeadMatchesManifestVersion # one method
vendor/bin/phpstan analyse src --level=9    # CI static gate (src only by design)
vendor/bin/phpcs src --standard=PSR12       # CI standards gate (src only)
php scripts/security-audit-check.php        # blocking full-lock composer audit
```

```bash
vendor/bin/phpunit --testsuite Network   # LIVE httpbin.org TLS — opt-in; flaky third
                                         # party, quarantined out of the default run (S250)
composer validate                         # manifest sanity
```

CI (`.github/workflows/test.yml`) runs the Unit matrix on PHP 8.3/8.4/8.5
with the two static gates, the `network` job with bounded attempts, and
`composer-audit` LAST (all steps SHA-pinned actions).

## Architecture

- **Entry**: `src/TraktPlugin.php` — `entry` in `plugin.json`; implements
  `Phlix\Shared\Plugin\LifecycleInterface` + `ConfigurableInterface`;
  subscribes the four `phlix.playback.*` cadence events.
- **API**: `src/TraktApi.php` over the `src/HttpClientInterface.php` seam;
  wire version 2, 3-state scrobble, PKCE; 401-retry orchestration lives in
  `TraktPlugin::refreshAfterAuthFailure()` — the client never re-sends.
- **Transports** (`src/HttpClient.php`): coroutine-aware async via the host
  Workerman HTTP client (real-coroutine gate, per-peer pool) and a blocking
  ext-curl fallback; both strict-TLS, `max_redirect=0`, streaming
  body-ceilinged. Rate limits surface as `TraktRateLimitException::$retryAfter`
  and are deliberately NOT auto-retried.
- **Sync**: `src/TraktHistorySync.php` (scheduled/on-demand pull; push of
  completions on stop >= 90%, gated by the settings matrix),
  `src/DurationSizing.php`, cadence `sync_interval_minutes` with
  floor/clamp logging; on the shipped host a saved interval change takes
  effect at the next enable (the host stores settings without re-delivering
  them — finding trakt-021), and the plugin re-arms the timer live whenever
  settings are re-delivered; arming/ticks gated on
  the shared `trakt.sync_last_run_at` ledger (S-trakt-02). Transiently
  failed completion pushes queue in `src/TraktPushJournal.php`
  (process-lifetime, drained one attempt per entry per tick).
- **Token custody**: `src/TokenCipher.php` + `src/SodiumTokenCipher.php`
  (`v1:` envelopes; corrupt marked value => `TokenDecryptionFailedException`,
  never verbatim; unmarked = legacy plaintext pass-through — decrypt law,
  S-trakt-11). OAuth ceremony itself is host-side
  (`Phlix\Server\Integrations\Trakt\*`); the plugin-side state-store family
  is retired and stays-deleted.
- **Operator config**: `src/TraktOperatorConfig.php` (`TRAKT_CLIENT_ID` /
  `TRAKT_CLIENT_SECRET` / `TRAKT_REDIRECT_URI` env or `trakt.*` admin
  settings; server `config/scrobblers/trakt.php` supplies
  `token_encryption_key`). `src/TraktSettingsRepository.php` is the
  settings writer seam and `src/TraktSettingsReader.php` its read
  companion — the current stored document in at-rest form, so custody
  paths see a concurrently rotated credential generation rather than the
  configure()-time snapshot (phlix-trakt-004).
- **Log hygiene**: `src/RemoteText.php` control-strip + UTF-8-safe caps on
  remote-sourced text; `LogPrefixTaxonomyTest` pins `Trakt <component>:`.
- **Manifest**: `plugin.json` (`type: scrobbler`, 9 settings entries). The
  host settings schema is CLOSED — admitted keys are exactly
  `type/required/secret/default/label/description/link/link_text/tier`;
  bounds belong in the `description` string, never extra keys.
- **Tests**: `tests/Unit/` default; `tests/bootstrap.php` registers the
  Workerman + host-class stubs (`HostStubFidelityTest` guards signature
  truth); `tests/Network/` opt-in live TLS.

## Conventions

- `declare(strict_types=1);` everywhere, PSR-12, PHPStan level 9 over `src/`
  with the enumerated per-class baseline only (PG-138 law: no wildcards).
  Static gates scan `src/` only — widening needs a funded plan step.
- Test namespaces `Phlix\Tests\Unit\Plugins\Scrobbler\Trakt\` /
  `Phlix\Tests\Network\Plugins\Scrobbler\Trakt\`; inject seams, reflect into
  privates, `static` providers; never enable swoole hooks in a Unit test
  (phlix-trakt-001).
- phpunit runs ONCE per decision, `> file 2>&1`, stdin `/dev/null`, inspect
  the file, delete it after.
- Floor law: `phlix_min_server_version` = **1.2.4**; a floor change moves
  `plugin.json`, the README `## Requirements` paragraph and the
  `TraktManifestTest` docblock in the same commit.
- Release law: `plugin.json.version` <-> CHANGELOG head are pinned equal
  (`testChangelogHeadMatchesManifestVersion`). Tags are the **owner's**
  release ritual — agents never create or push tags.
- Keep `composer-audit` last in CI, unneutered (guard test enforces); do
  not de-anonymize SHA-pinned actions or move CI constants to `secrets.*`
  unprompted.

See `AGENTS.md` for the fuller agent guide and `CONTRIBUTING.md` for the
human on-ramp.
