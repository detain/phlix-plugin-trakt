---
description: How unit tests stub host-supplied Phlix and Workerman classes
paths:
  - "tests/**/*.php"
---

# Host-class stubs in unit tests

- Classes the Phlix server host supplies (`Phlix\Auth\WatchHistory`,
  `Phlix\Media\Library\MediaItem`, `Phlix\Admin\SettingsRepository`, the
  gate helpers `Phlix\Common\Runtime\WorkerContext` and
  `Phlix\Common\Http\EventLoopTls`, and the vestigial `Phlix\Common\Uuid`)
  and `Workerman\MySQL\Connection` are not in this plugin's dependency
  closure. Register minimal stubs from `tests/bootstrap.php` instead of
  adding runtime dependencies. `detain/phlix-shared` is NOT host-supplied:
  composer requires it and its `Phlix\Shared\*` classes load from `vendor/`.
- File-backed Workerman stubs live under `tests/stubs/Workerman/`:
  `MySQL/Connection.php` (required unconditionally — the closure can never
  carry it), plus `Http/Client.php`, `Http/Response.php` and `Timer.php`,
  each behind a `class_exists()` guard so a real host class always wins.
  There is NO `tests/stubs/Workerman/Worker.php` and no `Workerman\Worker`
  stub anywhere — the shipped transport gate never touches that class
  (the `$globalEvent` mechanism was retired by PG-125).
- Inline in `tests/bootstrap.php`: the flag-driven gate stubs
  `WorkerContextStub` (statics `$eventLoopRunning`, `$inCoroutine`) and
  `EventLoopTlsStub` (static `$swooleLoopActive`) published via
  `class_alias()` to the real FQCNs behind `class_exists()` guards — exactly
  the seam the async tests use to drive each gate branch deterministically —
  plus host-fidelity doubles: `WatchHistory` (mirrors the host status
  vocabulary and `TICKS_PER_SECOND = 10000`; the fabricated fifth constant
  and the wrong fixture tick base are retired), `MediaItem` (`final`,
  readonly promoted properties, `fromRow()` reads metadata only from the
  `metadata_json` string column), `SettingsRepository` (pre-seeded
  `getOverride()` map), and the vestigial `Uuid` (its last consumer,
  `DbTraktOAuthStateStore`, was retired by S-trakt-11; the stub is test-tree
  cleanup, deliberately kept until a funded step removes it).
- Guard every aliased stub with `if (!class_exists(...))` and publish it
  under the real FQCN via `class_alias()`, so a real host class always wins.
- `tests/Unit/HttpClientAsyncTest.php` forces the async branch by setting
  `WorkerContext::$eventLoopRunning`/`::$inCoroutine` true and
  `EventLoopTls::$swooleLoopActive` false in `setUp()`, and resets all the
  flags plus the stub statics via `Client::reset()` in `tearDown()`, so
  cURL-path tests elsewhere are unaffected by ordering. The stub `Response`
  lowercases header names and wraps values in arrays, matching the real PSR-7
  shape `HttpClient::extractRetryAfter()` sees. (The old prose — set
  `Worker::$globalEvent` in the test, reset it in `tearDown()` — describes a
  mechanism that no longer exists.)
- `tests/Unit/HostStubFidelityTest.php` pins stub-to-host parity (constants,
  signatures, return types, finalness) and its order-independent source scan
  enforces the single-definition law — each stub class is defined in exactly
  one file. Never re-derive a stub from memory: mirror the real host source
  and let the fidelity test convict drift.
- Stub classes that PHPUnit needs to mock must NOT be `final`
  (`WatchHistory`, `SettingsRepository`); fidelity doubles that mirror final
  host classes (`MediaItem`, `Uuid`) are `final`.
- For DB-backed code (`TraktHistorySync`) assert on the recorded `query()`
  calls of the testable connection stub rather than hitting a database. The
  plugin-side OAuth state-store family was retired by S-trakt-11 and stays
  deleted (guarded) — do not resurrect it to justify stubs.
- Seam subclasses of `TraktPlugin` reach its private properties
  (`watchHistory`, `db`) via `$ref->getParentClass()->getProperty(...)`;
  `getProperty()` on the child class throws `ReflectionException`.
- Run the suite with `vendor/bin/phpunit`; the bootstrap is wired via
  `bootstrap="tests/bootstrap.php"` in `phpunit.xml`. The default `Unit`
  suite touches neither network nor swoole (enabling coroutine hooks inside
  the Unit scan killed the PHP process outright on swoole+pcov hosts —
  phlix-trakt-001); run the live httpbin tests deliberately with
  `vendor/bin/phpunit --testsuite Network` — httpbin.org is a flaky third
  party (S250) and stays quarantined behind that suite/CI job.
