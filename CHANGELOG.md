# Changelog — phlix-plugin-trakt

All notable changes to this plugin are documented here. The format follows
Keep a Changelog; versions follow SemVer. Catalog release entries are built
from git tags, reading `plugin.json` at the tag; dates below are commit
dates and SHAs point at the introducing commits on `master`.

## Semver-era disclosure (1.6.0)

`plugin.json` declares version **1.6.0**. The newest published git tag is
`v1.5.0` (2026-10-30, `35c9344`); **1.6.0 is not tagged yet**, so it is only
ever resolvable through the phlix-plugins dev channel (default-branch HEAD
pin, version `"dev"`, verified:false) until the owner cuts `v1.6.0` in a
release lane — the estate rule keeps the tag ritual owner-gated.
`tests/Unit/TraktManifestTest.php` pins the CHANGELOG head release version
equal to `plugin.json.version`, so the two surfaces move in one commit.

## [1.6.0] — prepared 2026-12-03, not yet tagged

Folds the 52 commits after `v1.5.0`: the estate review-campaign fix waves
(PG-*/TRK-S* ids) and the plan-review execution steps (S-trakt-NN).

### Added

- Settings copy refinement for the host settings UI: plain labels
  (`4788f2f`), guidance stating plainly that self-hosted API credentials
  are configured host-side (`TRAKT_*` env / `trakt.*` admin settings),
  never in the token fields (`af55efa` TRK-S12, `9ffdce0` TRK-S11),
  expanded `sync_enabled`/`sync_interval_minutes` descriptions, and the
  redirect_uri install docs + PKCE attestation notes (`3dbf59b` TRK-S14,
  `7cd2698` TRK-S13). The structural UI metadata itself —
  `label`/`description` on every entry, `tier`, and `link`/`link_text` on
  `access_token` — was carried in from the v1.5.0 line (introduced
  pre-tag by `6dc5225` and `7dee544`), not added by this release.
- PHP-extension contract declared and documented for operators:
  `ext-curl` and `ext-sodium` became hard `require` entries in `f745185`
  (PG-005) and `ext-mbstring` joined them in `e4a67b1` (PG-142..144);
  the README Requirements section explains what each one backs (curl: the
  blocking HTTP fallback; mbstring: UTF-8-safe bounding of remote-sourced
  log text; sodium: the at-rest OAuth token cipher).
- OAuth hardening: PKCE pinned end to end, the authorize host is
  `trakt.tv`, the ceremony base URL is a seam, the redirect URI has exactly
  one normalized source, and OAuth state rows bind to their requesting
  identity (`4ada414` S-trakt-09, `45daee0` PG-128, `e4a67b1` PG-142..144).
- Saving a `sync_interval_minutes` change while the plugin is enabled
  re-arms the periodic timer live — no restart (`4833b51` S-trakt-14; the
  boot pass arms nothing early and the lazy self-wire never reaches the
  arm path, TRK-S1).
- A dedicated CI `network` job selects the quarantined Network suite over
  real HTTPS with bounded attempts and no `continue-on-error` (`99aabc1`
  S-trakt-01; phlix-trakt-023 static half deliberately deferred).

### Changed

- `phlix_min_server_version` raised 1.2.0 → **1.2.4**, the honest floor:
  server migration `110_oauth_state_store_user_id.sql`, the `phlix-shared`
  manifest-schema generations admitting `link`/`link_text` (v0.19.0 line)
  and `tier` (v0.43.0 line — vendored by no released server tag), and
  `PluginLoader::getEntryInstance` all post-date older servers (`39a5c05`
  S-trakt-10; attribution split `1aea5e1`). Because the host still reports
  `Version::STRING` frozen at `1.2.3`, installs from this line are refused
  on every tagged host until a >= 1.2.4 server ships — the honest state of
  the dependency set, recorded for the PLUG versioning owner row, not a bug
  in the version check.
- The scheduled Trakt→Phlix pull is gated on the shared
  `trakt.sync_last_run_at` completion ledger: across the host's resident
  processes the first scheduled pull of an interval wins and the rest
  self-silence; with no resolvable store or no write leg the plugin falls
  back to arming ungated as before (`ccf5310` S-trakt-02).
- `sync_interval_minutes` is bounded: values below 1 fall back to the
  default 30 and values above 10080 (7 days) are clamped to it, both
  substitutions logged (`4833b51` S-trakt-14). The bounds live in the
  description strings because the host's closed settings-entry schema
  (`additionalProperties:false`) admits no `minimum`/`maximum` keys — a
  first cut that added them would hard-fail host install validation, so the
  cure `74c69a6` dropped the keys and `TraktManifestTest` now rejects any
  key outside the admitted set.
- Completed pull rows are sized from the Trakt entry runtime — read as
  minutes — when present, else from the local media item duration; the old
  marker-based sizing was inert (`c5c871f` TRK-S9, `9f4f3be` + `da167c4`
  PG-127).
- Log-prefix taxonomy standardized to `Trakt <component>:` across plugin,
  API, history-sync and state paths and pinned by `LogPrefixTaxonomyTest`
  (`e47dba3` TRK-S19, `ca2b2fb` pins, brand casing `94e9dcd` TRK-S17).
- Dependencies: `detain/phlix-shared` ^0.52.0 → ^0.54.0 (`4cc4086` PG-229)
  → ^0.59.0 (`9cdc0bb`), resolved from packagist (`f745185`); dev toolchain
  PHPUnit ^10 → 12.5 and PHPStan 2.3.5, PHP 8.5 added to the CI matrix
  (`5e69b1d`, `064f848`).
- Transports: the async client is gated on a real coroutine context and
  clients pool per peer (`1ad1c93` PG-125); the blocking stream fallback
  pins `max_redirect=0` and an explicit strict TLS context (`c9f62ba`
  TRK-S2); requests carry a self-identifying User-Agent (`fa0709c` PG-012).
- CI workflows are least-privilege and SHA-pinned with an explicit
  push-gate matrix (`823251d` PG-006..011); the audit-gate script
  pluralises its advisory/repository messages (`9f32a88`, MAL-17 family
  wave).

### Fixed

- OAuth token custody: boot tokens decrypt through the cipher resolved in
  `onEnable()` (`c56e4bc` PG-126); the cipher is a hard precondition before
  the first token persist (`d80565f` TRK-S4); a refused link attempt drops
  its tokens from memory so a refused link never reads as linked
  (`2e0dc57` TRK-S4).
- Decrypt law adjudicated one-way (`f1a2e8a` S-trakt-11, finding
  phlix-trakt-029): a stored value carrying the cipher's own `v1:` marker
  that fails to decode or open throws `TokenDecryptionFailedException` and
  is never returned verbatim; unmarked values stay legacy plaintext pass-
  through by design.
- Response parsing: a non-empty 2xx body that does not decode fails loud
  (`ac08f4f` TRK-S6); `json_encode` failure before send throws instead of
  shipping `false` (`91f3f42` TRK-S7); the MiB body-ceiling and 401 clause
  wording are truthful (`d809e0e` TRK-S18); response bodies are capped in
  both transports, the curl sink enforcing the ceiling while streaming
  (`e4a67b1` PG-142..144, `ca2b2fb` pins).
- Remote text lifted out of the wire (`error`, `message`,
  `error_description`) has ASCII control characters stripped and is
  UTF-8-safe capped before it reaches exception messages and logs
  (`0337b9c` TRK-S5; bounded remote-text logs `4ada414`).
- History sync correctness: untrusted duration shapes are rejected and the
  deprecated `VALUES()` upsert spelling retired in favour of the row-alias
  form (`0a0bfef`); external-id lookups batch with LIKE escaping pinned
  (`e368a5f` TRK-S10, `ca2b2fb`); empty-string ids no longer pass the
  resolvability gate (`0fa30e5` TRK-S8); `addToHistory` on the pull side
  gates on external ids — the siblings' law, one shape (`2af823b` PG-129);
  season keys are honest (`4ada414`).
- Wiring: the lazy self-wire splits wiring from timer-arming (`e3374c0`
  TRK-S1); `onEnable()` container lookups are uniformly guarded (`52fc568`
  TRK-S16); the raw-token accessor `TraktPlugin::getSettings()` is marked
  `@internal` (`6a89ed2` TRK-S3).
- Static analysis: the phpstan config moved from nine wildcard silencers to
  an enumerated per-host-class baseline (`ba57eff` PG-136..141) — new
  unknown-class or invalid-type shapes now fail the level-9 gate instead of
  disappearing into a category.
- Test truth: the `WatchHistory`/`MediaItem` stubs converged on the host
  signatures (`5231598`, phlix-trakt-022) and the single-stub-definition
  guard became an order-independent source scan (`10c5627` S-trakt-17).

### Removed

- The plugin-side OAuth state-store family (`TraktOAuthStateStore`,
  `DbTraktOAuthStateStore`, `SessionTraktOAuthStateStore`,
  `OAuthStateStoreUnavailableException`, `InvalidOAuthStateException`) —
  zero production callers: the live ceremony runs entirely on the server's
  `Phlix\Server\Integrations\Trakt\*` copies, and a stays-deleted guard
  pins the retirement (`f1a2e8a` S-trakt-11).
- Crash-prone in-process real-wire unit tests: they enabled swoole
  coroutine hooks in the default run (premature PHP-process death on
  swoole+pcov hosts silently truncated the suite) and were structurally
  unpassable against the HTTPS-only transports; the live-transport laws
  moved to the Network suite over real TLS (`99aabc1` S-trakt-01,
  phlix-trakt-001/S250).
- Dead media-ids/scrobble legs and the credential-law gaps
  (`28e15b8` PG-130..135; profile constant, non-nullable logger, typed
  refreshLock and the orphaned sync contract fold in `ea29de7` PG-001..004).

### Release hygiene (`S-trakt-19`)

- `plugin.json` version 1.5.0 → **1.6.0** (this file is its head release
  entry); AGENTS.md, CLAUDE.md and CONTRIBUTING.md join the repo in the
  sibling shape; the README Requirements section gained the operator-facing
  PHP-extension subsection and the truthful host-side OAuth-state
  attribution (the plugin-side state-store file it used to cite was retired
  by S-trakt-11); `plugin.json.version` ↔ CHANGELOG head equality is pinned
  by `tests/Unit/TraktManifestTest.php` (findings phlix-trakt-026,
  phlix-trakt-042). Tag ritual stays owner-gated.

## [1.5.0] — 2026-10-30 (tag `v1.5.0`, `35c9344`)

Pre-history: the 1.5.0 line and everything before it are documented in the
git history (`git log v1.5.0`); this file starts at the first release that
carried the review-campaign content.
