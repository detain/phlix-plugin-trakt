# phlix-plugin-trakt — agent guide

Trakt.tv **scrobbler plugin** for [Phlix](https://github.com/detain/phlix-server):
scrobbles playback (start/pause/resume/stop) and syncs watch history both
ways over the Trakt OAuth API. PHP `>=8.3` plus `ext-curl`, `ext-mbstring`
and `ext-sodium`, PSR-4 namespace `Phlix\Plugins\Scrobbler\Trakt\`.

## Commands

```bash
composer install                                   # deps incl. detain/phlix-shared ^0.60.0
vendor/bin/phpunit                                 # default suite: deterministic Unit (no network, no swoole)
vendor/bin/phpunit --testdox                       # verbose output
vendor/bin/phpunit --testsuite Network             # live httpbin.org TLS round trips — opt-in, flaky third party
vendor/bin/phpstan analyse src --level=9           # CI static-analysis gate (phpstan.neon mirrors it)
vendor/bin/phpcs src --standard=PSR12              # CI coding-standards gate
php scripts/security-audit-check.php               # blocking security gate: composer audit over the WHOLE lock
```

CI mirrors these via `.github/workflows/test.yml`: a `phpunit` job on PHP
8.3/8.4/8.5 (suite + `phpstan analyse src --level=9` + `phpcs src
--standard=PSR12`), a `network` job (up to three attempts, no
`continue-on-error`), and a `composer-audit` job kept LAST.

## Architecture

- **Entry**: `src/TraktPlugin.php` — FQCN `Phlix\Plugins\Scrobbler\Trakt\TraktPlugin`,
  declared as `entry` in `plugin.json`. Implements
  `Phlix\Shared\Plugin\LifecycleInterface` + `ConfigurableInterface`
  (`detain/phlix-shared`); `subscribedEvents()` returns the four playback
  cadence events (`phlix.playback.started|paused|resumed|stopped`).
- **API layer**: `src/TraktApi.php` (wire version `trakt-api-version: 2`;
  3-state scrobble protocol, PKCE token exchange, `refreshAccessToken()` —
  the 401 retry orchestration lives in `TraktPlugin::refreshAfterAuthFailure`,
  the client never silently re-sends), over the `src/HttpClientInterface.php`
  seam with `src/HttpClient.php` as production transport. Exchanges are
  serialized across processes by an advisory flock resolved
  seam → env `TRAKT_TOKEN_REFRESH_LOCK` → a 0700 per-account default under
  the plugin's `data/` dir (never the temp dir: the shipped unit's
  PrivateTmp=true would dissolve it); an unopenable lock FAILS CLOSED — no
  lock, no exchange (S-trakt-005).
- **Transports** (both strict-TLS, `max_redirect=0`, body-ceilinged):
  in-coroutine async via the host's Workerman HTTP client (gated on a real
  coroutine context, clients pooled per peer) and a blocking `ext-curl`
  fallback whose `CURLOPT_WRITEFUNCTION` sink enforces the ceiling while
  streaming. Exceptions: `TraktApiException`, `TraktAuthenticationException`,
  `TraktRateLimitException` (carries an informational `retryAfter`; the
  plugin **deliberately does not auto-retry** 429s).
- **Sync**: `src/TraktHistorySync.php` — scheduled/on-demand Trakt→Phlix
  pull and event-driven Phlix→Trakt completion push (on stop at >= 90%,
  only while both `sync_enabled` and `scrobble_enabled` allow it). Cadence:
  `sync_interval_minutes` (< 1 falls back to 30, > 10080 clamps, both
  logged; the shipped host stores a saved change without re-delivering it,
  so a new cadence takes effect at the next enable — restart or re-toggle;
  the plugin re-arms the timer live whenever the host does re-deliver
  settings, finding trakt-021). Arming and ticks are
  gated on the shared `trakt.sync_last_run_at` completion ledger so the
  host's many resident processes do not multiply full pulls.
  `src/DurationSizing.php` sizes completed rows (Trakt runtime as minutes,
  else local duration). A completion push lost to a transient failure is
  queued in `src/TraktPushJournal.php` (process-lifetime static store,
  `MAX_ENTRIES` 100 / `MAX_ATTEMPTS` 10, oldest-first eviction) and
  drained one attempt per entry per scheduled tick via
  `TraktPlugin::replayPushJournal()` (phlix-trakt-014).
- **Token custody**: `src/TokenCipher.php` interface + `src/SodiumTokenCipher.php`
  (`crypto_secretbox` XSalsa20-Poly1305, `v1:`-marked envelopes, fresh
  nonce). DECRYPT LAW: a `v1:`-marked value that fails to decode/open
  throws `TokenDecryptionFailedException` — never returned verbatim;
  unmarked values are legacy plaintext and pass through.
- **Host contract**: `src/TraktOperatorConfig.php` reads host-side operator
  config (`TRAKT_CLIENT_ID`/`TRAKT_CLIENT_SECRET`/`TRAKT_REDIRECT_URI` env
  or `trakt.*` admin settings via the server's `getOverride`; the server's
  `config/scrobblers/trakt.php` layer supplies `token_encryption_key`).
  `src/TraktSettings.php` + `src/TraktSettingsRepository.php` own the
  plugin's own settings rows; `src/TraktSettingsReader.php` is the writer's
  read companion — the CURRENT stored settings document in at-rest form,
  so the credential-custody paths see a concurrently rotated generation
  instead of trusting the configure()-time snapshot (phlix-trakt-004). The OAuth ceremony itself runs **host-side**
  (server `Phlix\Server\Integrations\Trakt\*` copies) — the plugin-side
  state-store family was retired by S-trakt-11 and stays-deleted (guarded).
- **Log hygiene**: `src/RemoteText.php` strips ASCII control characters and
  UTF-8-safe-caps (mbstring) any remote-sourced text before it reaches
  exception messages/logs; `LogPrefixTaxonomyTest` pins the
  `Trakt <component>:` prefix families.
- **Manifest**: `plugin.json` — `type: scrobbler`, version,
  `phlix_min_server_version` (see Versioning below), the nine settings
  entries. **Settings-entry law**: the host schema is closed
  (`additionalProperties:false`) and admits exactly
  `type/required/secret/default/label/description/link/link_text/tier` —
  never add keys like `minimum`/`maximum`; document bounds in the
  `description` string (`TraktManifestTest` rejects strays).
- **Security gate**: `scripts/security-audit-check.php` audits the whole
  `composer.lock` (`require` + `require-dev`), pinned by
  `tests/Unit/SecurityAuditCheckTest.php`, which parses the workflow.
- **Tests**: `tests/Unit/` (default, deterministic) and `tests/Network/`
  (live TLS, opt-in). Bootstrap `tests/bootstrap.php` registers host-class
  stubs so the suite runs standalone: `tests/stubs/Workerman/...` (MySQL
  Connection, Http Client/Response, Timer) plus host-fidelity doubles for
  `Phlix\Auth\WatchHistory`, `Phlix\Media\Library\MediaItem`,
  `Phlix\Admin\SettingsRepository`, `Phlix\Common\Uuid` and the
  runtime/TLS flags. `HostStubFidelityTest` + the single-stub-definition
  source-scan guard keep stubs honest against the real host signatures.

## Conventions

- `declare(strict_types=1);` in every PHP file; PSR-12 (`phpcs src
  --standard=PSR12` is the CI gate). The gate scans `src/` only — do not
  widen it without a plan step funding the test-tree debt (217 pre-existing
  level-9 findings there; ceiling-silence law).
- PHPStan level 9 over `src/`; host-supplied classes are baseline-enumerated
  one concrete message at a time (PG-138 law: **never** a wildcard or a
  category silencer).
- Test namespaces `Phlix\Tests\Unit\Plugins\Scrobbler\Trakt\` and
  `Phlix\Tests\Network\Plugins\Scrobbler\Trakt\`; reach private state with
  `ReflectionClass`, use `static` data providers, inject the
  `HttpClientInterface`/cipher/seams instead of touching the network, and
  never let a Unit test enable swoole coroutine hooks (phlix-trakt-001:
  that pattern killed the suite mid-run on swoole+pcov hosts).
- Run the phpunit battery ONCE per decision, redirected to a file, stdin
  from `/dev/null`; inspect the saved file (never re-run to view output a
  different way); delete the log when done.
- The default Unit suite touches neither network nor swoole; httpbin.org is
  a flaky third party (S250) and stays quarantined behind the Network
  suite/CI job.

## Versioning & releases

- `phlix_min_server_version` is **1.2.4** (S-trakt-10): the first server
  release that can carry the `oauth_state_store.user_id` column (migration
  110), the manifest schema admitting `link`/`link_text`/`tier`, and
  `PluginLoader::getEntryInstance`. Tripwire: a floor change must move
  `plugin.json`, the README `## Requirements` paragraph and the
  `TraktManifestTest` class docblock in the same commit.
- `plugin.json.version` and the CHANGELOG head release section are pinned
  equal by `TraktManifestTest` — bump both in one commit (S-trakt-19 law).
- Tagging is an **owner-only release ritual** (estate rule). Never create
  or push git tags from an agent lane; until `v1.6.0` is cut, the v1.6.0
  line is resolvable only through the catalog dev channel.

## CI guard laws

- Keep `composer-audit` LAST in `.github/workflows/test.yml` with no
  `--no-dev`, no `continue-on-error` and no `if:` — the guard test parses
  the workflow and fails on each of those edits.
- Workflow actions stay SHA-pinned (checkout `3d3c42e5` v7.0.1,
  setup-php `4424c9aa` v2.40.0); do not move hardcoded CI items to
  `secrets.*` unprompted.
- The `network` job keeps exactly its bounded-attempt loop shape; a
  deterministic assertion must fail every attempt and still redden.

## Known drift

Open rows from the trakt-031/036-era doc-drift family, listed here until
their cure steps land (trakt-031 README secret column and trakt-036/037
prose counts are cured — S-trakt-030 and this step):

- trakt-033 (Medium): the Trakt app-registration URL still disagrees
  across README, `plugin.json` and the estate Services screen; the
  canonical URL awaits the owner dial (S-trakt-032, status `owner`).
- trakt-034 (Medium): neither transport honours an operator HTTP proxy
  and the no-proxy egress assumption stays undisclosed (S-trakt-033,
  pending).
- trakt-035 (Medium): `start_at` ships as a raw unix epoch while docs
  lean on an ISO-8601-tolerant phrasing; the wire form awaits the owner
  dial (S-trakt-034, status `owner`).

The vestigial `Phlix\Common\Uuid` bootstrap stub (its last src consumer
was the retired DB state store) is test-tree cleanup, deliberately out of
scope here.

## Git

- Direct commits to `master` (estate convention), one concern per commit.
  Remote: `git@github.com:detain/phlix-plugin-trakt.git`.
