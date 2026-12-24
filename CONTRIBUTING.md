# Contributing to `phlix-plugin-trakt`

A human on-ramp: the gate ritual this repo runs, restated for people. The
binding authority is [`AGENTS.md`](AGENTS.md) in the git checkout — this
file mirrors its Commands / Conventions / Versioning sections rather than
competing with them.

## The charter in one breath

- A Phlix **scrobbler plugin**: it runs inside a Phlix server host, which
  supplies the playback/library services, the HTTP stack in coroutine
  context, the operator config (`TRAKT_*` env / `trakt.*` admin settings)
  and the OAuth ceremony at runtime.
- **PHP 8.3+** with `ext-curl`, `ext-mbstring` and `ext-sodium` (hard
  `require` entries in `composer.json`), `declare(strict_types=1);` in
  every PHP file, **PSR-12**, PSR-4 `Phlix\Plugins\Scrobbler\Trakt\` →
  `src/`.
- **Static-analysis bar:** PHPStan level 9 over `src/`, green, with only
  the enumerated per-host-class baseline in `phpstan.neon` — adding a
  wildcard or category silencer is a law violation (PG-138). The gate scans
  `src/` only; do not widen it casually (the test tree carries measured,
  documented pre-existing debt).
- **No live network in the default suite.** The deterministic Unit suite is
  what CI gates every push; the live-TLS Network suite is opt-in
  (`vendor/bin/phpunit --testsuite Network`) and runs in its own CI job
  against a flaky third party (httpbin.org) with bounded attempts.
- Tokens are secrets: they are encrypted at rest (libsodium secretbox, the
  host `token_encryption_key`) and never logged, never echoed into
  messages. Remote-sourced text is control-stripped and capped before it
  reaches any log line.

## Verify before committing

In a checkout, run the same gates CI runs:

```bash
composer install
vendor/bin/phpunit                              # Unit suite (the default)
vendor/bin/phpstan analyse src --level=9
vendor/bin/phpcs src --standard=PSR12
php scripts/security-audit-check.php            # full composer.lock audit
```

Run the suite once, redirected to a file you then read
(`< /dev/null > run.log 2>&1`), and delete the log afterwards.
If you changed transport/ceremony behaviour, also run the Network suite
once and report its outcome explicitly — it is not part of the default
gate.

CI ([`.github/workflows/test.yml`](.github/workflows/test.yml)) mirrors
these on PHP 8.3/8.4/8.5 plus the `network` job and the last-job
`composer-audit`; guard tests
(`tests/Unit/SecurityAuditCheckTest.php`,
`tests/Unit/HostStubFidelityTest.php`, `tests/Unit/LogPrefixTaxonomyTest.php`,
`tests/Unit/TraktManifestTest.php`) fail on attempts to weaken any of that.

## The manifest is load-bearing

`plugin.json` is parsed and validated by the host installer against a
**closed** settings-entry schema: the only admitted keys per setting are
`type`, `required`, `secret`, `default`, `label`, `description`, `link`,
`link_text`, `tier`. Bounds and behaviour notes belong in the `description`
string — adding arbitrary keys makes the plugin uninstallable on the host,
and `TraktManifestTest` reddens such edits locally first.

Any change to `phlix_min_server_version` must update `plugin.json`, the
README `## Requirements` paragraph and the `TraktManifestTest` class
docblock in the same commit; the current floor (1.2.4) is a measured,
evidence-backed number, not a preference.

## Versioning and releases

- `plugin.json.version` and the head release section of
  [`CHANGELOG.md`](CHANGELOG.md) are pinned equal by a test: a version bump
  and its CHANGELOG entry land together.
- **Tags are cut by the owner only**, in a dedicated release lane. Do not
  create or push git tags from ordinary contributions; between releases the
  new version is resolvable through the phlix-plugins catalog dev channel
  (HEAD pin) only.
- Bumps follow SemVer: fixes alone → patch; additive behaviour, settings
  metadata or new capabilities → minor; anything that breaks the host
  contract → major, with a plan.

## CHANGELOG entry style

New entries land under `## [Unreleased]` in a landing batch: a bold header
naming the execution step or campaign fold and its introducing SHAs, one
bullet per change, citing the finding or step id (e.g. `TRK-S6`,
`PG-136..141`, `S-trakt-14`) and the introducing commit SHA. When a
release is cut, the batches fold into the version's Keep a Changelog type
subsections (`### Added` / `### Changed` / `### Fixed` / `### Removed`).
Entries describe observable behavior for the operator, not diff mechanics;
past entries are history and are corrected by forward entries, never
rewritten.

## Pull requests

Branch off `master`, one concern per branch, and keep the guard tests green
— several CI steps are themselves pinned by tests that parse the workflow
file, so "small" CI edits are not small.
