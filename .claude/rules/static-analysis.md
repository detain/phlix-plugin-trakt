---
description: PHPStan level 9 and PHPCS conventions for src/ (enumerated host-class baseline, type narrowing, line length)
paths:
  - "src/**/*.php"
  - "phpstan.neon"
---

# Static analysis

- `phpstan.neon` runs level 9 over `src` with `treatPhpDocTypesAsCertain: false`.
  The level is stamped equal to the CI gate invocation
  (`analyse src --level=9` in `.github/workflows/test.yml`) — keep them moving
  together. Run locally with `vendor/bin/phpstan analyse` (the config carries
  level and paths).
- PG-138 law (review trakt__srphp m15): the `ignoreErrors` baseline is
  ENUMERATED — every entry names ONE concrete host-supplied class via
  `identifier: class.notFound` plus an exact message regex (currently
  `Phlix\Auth\WatchHistory`, `Phlix\Media\Library\MediaItem`,
  `Phlix\Media\Library\ItemRepository`, `Phlix\Admin\SettingsRepository`,
  `Workerman\MySQL\Connection`, `Workerman\Timer`, `Workerman\Http\Client`).
  When `src` references a new host type, add its exact message there —
  never a wildcard, never a category silencer. The previous nine wildcard
  patterns (`Class .* not found`, `Call to .* on an unknown class`, …)
  silenced whole error categories at level 9 and are retired; do not "extend
  those patterns". The blanket undefined-method-on-bare-object silencer is
  retired for good: `HttpClient::requestAsync()` narrows the async response
  structurally (`method_exists` on `getStatusCode`/`getBody`) and fails loud
  on anything else, so those calls are verified, not hidden.
- What is actually outside the plugin's dependency closure: the SERVER-side
  `Phlix\Auth\*`, `Phlix\Media\Library\*`, `Phlix\Admin\*` classes and the
  Workerman stack the host process supplies at runtime — stub them only via
  `tests/bootstrap.php` (see the unit-test-host-stubs rule). `detain/phlix-shared`
  is NOT outside the closure: composer requires `^0.59.0` and `vendor/` is
  installed, so `Phlix\Shared\*` types (the plugin lifecycle/configurable
  interfaces) resolve normally and must never appear in `ignoreErrors`.
- Narrow nullable array access before use: copy `$movie['ids'] ?? []` into a
  local (`$movieIds`, see `TraktApi::buildMediaIds()` usage around the
  watched-history rows) and chain the `??` lookups on the local; guard the
  null case with an explicit condition (there are no `assert()` sites in
  shipped `src/` — prove the branch in code, not in a phpdoc-only assertion).
- PHPCS caps line length: break long signatures one parameter per line (see
  `TraktApi::getWatchedHistory()`), put multi-line `if` conditions on their own
  lines, and expand long ternaries across lines. The gate scans `src/` only
  (`vendor/bin/phpcs src --standard=PSR12`); do not widen it without a plan
  step funding the test-tree debt (ceiling-silence law).
