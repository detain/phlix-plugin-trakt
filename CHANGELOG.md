# Changelog — phlix-plugin-trakt

All notable changes to this plugin are documented here. Versions follow
SemVer. Released sections follow Keep a Changelog — `## [x.y.z]` headings
with `### Added` / `### Changed` / `### Fixed` / `### Removed` type
subsections — while `## [Unreleased]` is organized by landing batch: one
bold header per execution step or campaign fold, naming its introducing
SHAs and cited finding ids. A prose `##` section between versioned
sections carries a cross-cutting disclosure (see `## Semver-era
disclosure (1.6.0)`). Catalog release entries are built from git tags,
reading `plugin.json` at the tag; dates below are commit dates and SHAs
point at the introducing commits on `master`.

## [Unreleased]

**S-trakt-009** — 2026-12-24 (finding trakt-009)

- The scheduled sync tick can no longer freeze the worker event loop. One
  timer callback used to run the ENTIRE page walk (up to 10 pages x a 15 s
  blocking cURL leg) plus a full 100-entry journal drain inline — worst case
  ~27 minutes with every other plugin and host request in that worker parked
  behind it. The callback now carries one aggregate hrtime budget
  (`TraktPlugin::SCHEDULED_TICK_BUDGET_MS`, 5 s, monotonic, armed at entry
  and released in a `finally` arm so no deadline leaks into the next
  callback or into the unbudgeted on-demand pull entry): the page walk
  consults it at EVERY page boundary alongside the rate-limit window and
  stops with the pages kept, and the journal drain yields BETWEEN entries.
  Neither arm burns anything on the stop — a budget-truncated walk is the
  same truncated class the 429 cure defined (the watermark stays at its last
  trusted point, so the un-fetched tail re-walks on the next tick; the
  ledger is not stamped; un-drained journal entries simply stay queued and
  replay behind the next budget). The budget is checked at leg boundaries
  only, so the hard ceiling of one callback is now the budget plus a single
  in-flight leg (itself capped by the transport timeout) instead of the full
  walk. The scheduled arm's per-process jitter (S-trakt-017) is unchanged.
  `TraktHistoryPaginationTest` pins the walk legs (no request when the
  budget is already gone, stop at the boundary mid-walk with pages kept, no
  watermark advance over a budget-truncated walk, unbudgeted outside a
  tick); `TraktRateLimitAndPushJournalTest` pins the drain yield, the
  arm/release lifecycle of one callback and the on-demand entry's unbudgeted
  posture.

**S-trakt-007** — 2026-12-24 (finding trakt-007)

- The cold history import stops re-paying its own N+1. Three legs of the
  S-trakt-06 cure were left open by the finding's High rating: pass A of the
  Trakt→Phlix pull still called `getForMediaItem()` once per remote entry —
  up to 10,000 serial single-row SELECTs before the first write — the
  watermark lived only in a process-lifetime static so every worker restart
  re-pulled the entire history, and one playback stop read the same
  watch-history row twice. Pass A's existing-row read now rides ONE batched
  `SELECT * FROM watch_history WHERE profile_id = ? AND media_item_id IN
  (...)` prefetch per page-sized chunk (the shape the external-id resolver
  and the PG-127 metadata read already use), served through the same typed
  read boundaries as before. The frontier is additionally persisted to the
  host settings ledger under the new `trakt.history_watermarks` key (a JSON
  map keyed by Trakt username, written only by a walk that completed
  without truncating, read as the higher of ledger and cache so a laggard
  worker can never walk the frontier backwards): a cold process resumes
  from the last trusted point instead of a full re-pull, and an unreadable
  or unbound ledger degrades to the old memory-only posture — a lost write
  costs one re-walk, never a skipped history. The stop-path double-SELECT
  is collapsed: the gate row in `TraktPlugin::syncToTrakt()` now rides down
  through `pushCompletedHistory()` into `syncPhlixToTrakt()` as an optional
  pre-read parameter, while the journal replay arm keeps its fresh read per
  its CURRENT-row law. `TraktHistorySyncPublicMethodsTest` pins the
  two-queries-per-page bound, `TraktHistoryPaginationTest` the restart
  survival and per-username keying, and `TraktPluginTest` the one-read stop
  path.

Folded verbatim from the changelog bank
(`reviews/exec/changelog-bank/phlix-plugin-trakt/`) in sorted filename order;
sha tags name the introducing commits on `master`. S-trakt-09, S-trakt-11 and
S-trakt-16 are retired without duplication here: their rows already sit in the
`## [1.6.0]` section below (carried by the S-trakt-19 fold, `ff5a5c6`/`79d2af3`,
covering `4ada414`, `f1a2e8a` and `0a0bfef`). S-trakt-08b ships no entry
(honest-zero: no user-facing change).

**S-trakt-045** — 2026-12-24 (findings trakt-049, trakt-067)

- Encrypted-form recognition is no longer `v1:`-only, and adoption now leaves
  a trace. A stored row whose token fields carry a FOREIGN version marker
  (`v2:` — another cipher generation's envelope) used to answer
  "not encrypted": the SPA's `token_encrypted` flag reported plaintext for a
  row holding ciphertext, and the phlix-trakt-015 refuse-re-persist gate went
  blind, so a later cipher-less save could rewrite credentials the plugin
  cannot open. `TraktSettings::storageFormOf()` now returns a three-way
  verdict — `encrypted`, `encrypted-unknown`, `plain` — with
  `storageFormIsEncrypted()` reading it as "makes an encrypted claim", so
  both blind spots close; the SPA carries the verdict as
  `token_storage_form`, and a foreign leg drops at hydrate instead of riding
  `decrypt()`'s legacy pass-through verbatim into an Authorization header.
  Second half (trakt-067): the first write that puts a row through a cipher
  stamps `token_provenance: v1` on it, and an unmarked token leg is honoured
  as legacy plaintext ONLY while the row makes no encrypted claim — so a
  settings-column writer can no longer swap ciphertext out for a
  legacy-SHAPED value and have the plugin accept the substitution. A refused
  substitution is reported at ERROR once the cipher posture is settled (the
  PG-126 silent-boot discipline is preserved). `TraktSettingsTest` and
  `TraktPluginTest` gain the encrypted-unknown, stamp-and-refuse and
  substitution pins; the S-trakt-014 half-row assertion is updated to the
  provenance law.

**S-trakt-043** — 2026-12-24 (finding trakt-047)

- The S-trakt-04c adoption drift predicate now compares the WHOLE credential
  triple — `access_token`, `refresh_token` AND `expires_at` — not just the
  token bytes. The token triple is one credential generation, so a stored
  row whose `expires_at` moved under identical token bytes was a newer
  generation the predicate read as no drift: the resident generation kept
  acting on a deadline storage no longer carries, rotating early for a pair
  the row calls live or trusting a validity the row has already revoked.
  Such an expiry-only advance is now adopted pair-preservingly (the bytes
  are identical, so re-hydration moves only the deadline — zero exchanges,
  zero write-back), and the `adoptAdvancedStorage()` docblock states the
  token-bytes law and the stale-pair consequence explicitly.
  `CrossProcessRefreshRaceTest` gains the expiry-only rotation pin.

**S-trakt-025** — 2026-12-24 (findings trakt-026, trakt-056)

- The UNWIRED ratings seam (PG-141) is hardened before any wiring wave can
  land a trigger. Item resolution on the ratings pull is now EXACT
  normalized title+year equality — whitespace-collapsed, trimmed,
  case-folded — replacing the `name LIKE '%title%' ... LIMIT 1` substring
  guess that let a remote account name a popular fragment and bind a rating
  to an unintended local item; a match against more than one distinct local
  item is REFUSED loudly instead of decided by storage order, and the year
  now compares in the JSON_UNQUOTE string domain (the old LIKE arm missed a
  numeric-stored `{"year":2024}` outright) (trakt-026). The pull
  batch-resolves every media item id and the profile owner BEFORE its first
  write — the per-entry loop cost ~8 serial statements and would have
  imported the trakt-007 N+1 failure mode the moment the seam got a trigger
  (trakt-056). A remote rating year is trusted only inside 1800–9999. The
  seam itself stays unwired, and `TraktRatingsSeamHardeningTest` pins all
  of it: zero production callers, the banned substring arm, the
  batch-before-write order, and the survival of the PG-141/hardening
  notes. Round-1 cure: the exact resolver dedupes candidates by VALUE, never
  by array key — PHP coerces a numeric-string key to int, so an int-typed
  id column used to hand `array_key_first()` an int and the `?string` return
  died with a `TypeError` instead of the promised fail-closed null.

**S-trakt-020** — 2026-12-24 (finding trakt-020)

- Settings persistence is now atomic against token rotation: the merge-base
  read and the whole-column `settings_json` save in
  `TraktPlugin::persistSettings()` run as ONE critical section under the
  same advisory flock that serializes the OAuth exchange (S-trakt-005's
  lock). Previously a host-side save could interleave between a rotation's
  read and its write and bury the consumed generation the rotation had just
  replaced. The rotation owner paths already hold the lock across
  exchange + persist, so the acquisition is re-entrant there; a persist that
  must take the lock itself and cannot (busy sibling or unusable file)
  defers fail-closed exactly like a refused exchange — no lock, no
  credential write — parking the newest known document for the
  pre-rotation flush, whose adoption guard discards it loudly once storage
  has advanced. A tokenless deferral is warning-named and simply retried.
  `CrossProcessRefreshRaceTest` gains the interleaved-save, re-entrancy and
  tokenless-deferral pins.

**S-trakt-012** — 2026-12-24 (findings trakt-012, trakt-022)

- Profile binding symmetry: on a BOUND install (`linked_user_id` set) both
  sides of the history sync now honor the linked owner's own watch-history
  row instead of the `default` sentinel. The completion push
  (`TraktPlugin::syncToTrakt()`, journaled replay included) judges the >=90%
  bar against the owner's profile row, and both pull entries
  (`syncHistoryFromTrakt()` and the scheduled tick) reconcile into it — the
  owner's active profile, else earliest-created, else lowest id, the host's
  deterministic tiebreak. Previously a bound install judged every event
  against the sentinel row (trakt-012) and wrote every import into it
  (trakt-022), so the owner's real row was neither read nor written. The
  sentinel answers only when the link is truly unbound (the disclosed
  single-account posture) or the owner's row cannot be resolved — and a
  bound-but-unresolvable fallback is logged loudly.

**PLATE2-TRAKT** — 2026-12-13 (S-trakt-08 r1 INFO-1 cure, owner-funded)

- The completion-push replay journal now only accepts work a replay could
  actually land. `TraktHistorySync::syncPhlixToTrakt()` reports a three-state
  outcome (`true` accepted / `false` transient failure / `null` locally-doomed
  skip), and `TraktPlugin::syncToTrakt()` validates that outcome before
  enqueueing: only the transient class earns a journal slot. Previously every
  `false` was journaled, including the `hasAnyId` skip (a media item with no
  external ID makes zero network attempts and can never be accepted by
  `/sync/history`) — doomed entries burned `TraktPushJournal::MAX_ATTEMPTS`
  cycles and evicted recoverable completions under `MAX_ENTRIES`. Locally-
  doomed completions are now counted in the log (sync-layer skip line plus a
  caller-side not-journaled note) and never queued; a journaled entry whose
  IDs vanish before its replay is dropped loudly without an attempt burn.
  (S-trakt-08 review INFO-1, deferred to the owner at r1; owner funded.)

**S-trakt-03** — `0181997`, `96d2466`, `45693a2` (phlix-trakt-003)

- Operator credential resolution now works in every install shape. The shared
  config class reads the environment tier itself (`TRAKT_CLIENT_ID`,
  `TRAKT_CLIENT_SECRET`, `TRAKT_REDIRECT_URI`, `TRAKT_TOKEN_ENCRYPTION_KEY`,
  checked via `getenv()` then `$_ENV` then `$_SERVER`; an empty value counts
  as unset), and the plugin applies the admin Settings overlay
  (`trakt.client_id` / `trakt.client_secret` / `trakt.redirect_uri`) when the
  host binds its `Phlix\Admin\SettingsRepository` in the plugin container.
  Effective precedence: saved admin setting beats environment variable beats
  config-file literal. Previously the plugin path read neither: standard
  vendored installs resolved an empty config from the dead server-root file
  path, so the Trakt API client was never initialized, the token-encryption
  key never reached the cipher fallback, and the documented env/admin tiers
  applied on the host path only (phlix-trakt-003).
- A vendored install with credentials supplied by env or admin Settings now
  constructs the Trakt API client and persists rotated OAuth tokens
  encrypted, once the host binds a `TraktSettingsRepository` writer (and a key
  via `TRAKT_TOKEN_ENCRYPTION_KEY`, the config entry, or a bound
  `TokenCipher`) — previously these tiers were inert-by-design on the plugin
  path.
- The boot warning when no token-encryption key resolves now names the fix:
  set `TRAKT_TOKEN_ENCRYPTION_KEY`, the `token_encryption_key` config entry,
  or bind a `TokenCipher` implementation.
- README documents the three credential tiers and what a plugin install must
  provide for token persistence/encryption; the settings-writer interface
  docblock records the expectation vs the host census truth (no bound
  implementation: rotation and first-link fail safe by design, PG-139/TRK-4).

**S-trakt-04** — `c04f7de` (phlix-trakt-004/015/016/035)

- persistSettings writes a full merged document — configured baseline + model keys + enabled — so the wholesale settings_json column UPDATE no longer wipes host keys (phlix-trakt-016).
- credential-bearing write failure = ERROR + pendingPersist queue, retried by the next ensureFreshToken flush, no Trakt exchange, no plaintext smuggling (phlix-trakt-004).
- token_encrypted reports the STORED form via SodiumTokenCipher::isEnvelope + TraktSettings::storageFormIsEncrypted; an encrypted-stored link refuses silent plaintext re-persist when the cipher is absent — ERROR 'refusing to re-persist a token stored encrypted...'; plaintext-stored links keep the TRK-4 degrade (phlix-trakt-015).
- expires_at loses its false secret:true label in plugin.json — the line is REMOVED, not flipped to false; value remains projected to the SPA as token_expires_at (phlix-trakt-035).
- CrossProcessRefreshRaceTest added as the multi-process custody regression.

**S-trakt-04b** — `bf5f5c2` (phlix-trakt-004, process-wide half)

- Token exchanges are now serialized ACROSS processes (phlix-trakt-004,
  S-trakt-04b): the refresh owner paths take an advisory flock on a
  per-account lock file (constructor seam / env TRAKT_TOKEN_REFRESH_LOCK /
  client-id-hashed default in the system temp dir); a sibling process
  mid-exchange refuses this process's POST — including on the 401-recovery
  path — deferring to the next call instead of burning the one-time refresh
  token, while an unavailable lock file degrades to the process-local gate.
  The deferred-write flush docblock now states the 401-path arm precisely
  (newest-document overwrite, no stale resurrection).

**S-trakt-04c** — `f74c2df` (phlix-trakt-004 part 3/3)

- NEW `src/TraktSettingsReader.php` — read seam companion to the repository
  contract; returns the CURRENT stored document in stored form (envelopes
  verbatim, never decrypted/normalized) so drift comparisons byte-compare
  like-for-like. Reads that throw fail OPEN (a settings-store flake must
  never become a credential-custody outage).
- `src/TraktPlugin.php` — four custody hooks built on the seam (phlix-trakt-004
  part 3/3):
  1. `adoptAdvancedStorage()` under both refresh owner sections (proactive
     `ensureFreshToken()` and 401-recovery `refreshAfterAuthFailure()`), after
     the cross-process lock and before the exchange: when storage's credential
     bytes differ from this generation's last-observed baseline, re-hydrate
     from the advanced row instead of POSTing an already-consumed refresh
     token — ZERO exchanges, and the existing re-checks then serve the caller.
  2. Park-vs-storage race: a queued credential write (failed persist) is
     DISCARDED with an ERROR when storage advanced to a newer generation while
     it sat queued; the flush adopts instead of clobbering, then boots from
     the row.
  3. Write-time merge base upgraded: when the reader is live, `persistSettings()`
     merges over the CURRENT stored document (not just the configure()-time
     snapshot), so host keys added after our last configure() ride the
     whole-column write rather than being silently reverted (phlix-trakt-016
     completion).
  4. Writer-only bindings (no reader) keep working exactly as before, but the
     inactive stale-aware posture is named ONCE per instance at the first
     persist (new `readSeamNoted` property) — loud, non-blocking.
  - Adoption clears any parked write; empty/token-less rows are NOT treated as
    clears (host clears re-enter via configure() delivery).
- `tests/Unit/CrossProcessRefreshRaceTest.php` — `RaceRecordingRepository`
  gains the reader role (`stored` mirror, tests overwrite it to simulate a
  sibling advancing storage); new fakes `RaceWriterOnlyRepository` and
  `RaceCapturingLogger`; five new red-first pins: proactive adopt (0 exchanges,
  no write-back), 401-recovery adopt (retry serves the adopted pair),
  park-discard ERROR + adoption serves the caller, late host key survives the
  whole-column write, writer-only degrade note fires once across two persists.
- `tests/Unit/TraktPluginTest.php` — two TRK-4 mock-logger pins re-pinned from
  MEASURED red at tip bf5f5c285 (the once/never warning expectations now
  account for the one-shot degrade note this step adds; assertions extended to
  prove BOTH the note and the legacy plaintext warning ride the stream).

**S-trakt-05** — `0d37ea5`

- `HttpClient::CONNECT_TIMEOUT_SECONDS` (10) — every blocking curl transport now bounds the
  connect phase separately from the transfer timeout (phlix-trakt-006); extracted into
  `curlBaseOptions()` so unit tests capture transport options without a socket.
- Outbound request-header sanitation (phlix-trakt-037): names must be RFC-7230 tokens
  (<=256 chars), values printable and <=8192 chars, CR/LF/NUL/control bytes refused before
  either transport — a compromised metadata value can no longer inject headers (or split the
  HTTP request) using the token the plugin itself sends. Rejection messages embed only the
  redacted name, never the value (token custody, S-trakt-15).
- Async transport now asks for `Accept-Encoding: identity` (both transports), so the 4 MiB
  response ceiling is enforced over the same bytes that cross the wire (phlix-trakt-036);
  async additionally refuses a declared `Content-Length` above the ceiling before the body
  is read.
- Refresh-failure cooldown (phlix-trakt-012): a failed token exchange arms a 60 s monotonic
  window; the four playback handlers gate through `playbackCredentialUsable()` and skip the
  multi-second synchronous exchange while it is active instead of paying it per event. The
  cooldown clears on any successful exchange; `ensureFreshToken()` itself stays ungated so
  the guard-release contract (and its existing test) holds.
- One-shot scrobble timers retain their ids (by-ref fired markers) and `onDisable()` cancels
  every unfired one (phlix-trakt-036): timers can no longer fire after the plugin is
  disabled.

- The async cooperative wait deadline is driven by monotonic `hrtime(true)` instead of
  wall-clock `microtime()` (phlix-trakt-031): an NTP step can no longer stretch or truncate
  the per-request budget; iteration-counting stays banned (PG-125).

Disclosed limitations (host-gated / vendor):

- True wire-level pre-buffer capping on the async path is vendor-unreachable: the
  Workerman\Http client hands back a fully-buffered response, so async enforces the declared
  length + post-buffer strlen gates and removes the gzip-amplification vector via identity
  encoding; the curl path keeps the real streaming cap. `asyncTransportUsable()` docblock now
  states plainly that the Swoole CURL-hook masking makes the async path effectively
  dead-in-prod (finding 006's stall lives in blocking curl until a loop-integrated rewrite —
  the async branch's ordering laws still bind if it is ever enabled).
- The scheduled per-tick pull path (`ensureFreshToken()` inside the sync worker) is
  intentionally NOT cooldown-gated — it is not the request-worker dispatch path; the card
  scope is event dispatch. `awaitInFlightRefresh` pop()-timeout is S-trakt-05b.
- Real-wire legs (live Trakt account against api.trakt.tv) remain CI/host-gated as before.

**S-trakt-05b** — `b95b327`, `615ead1`

- `TraktPlugin::awaitInFlightRefresh()` now pops the single-flight signalling
  channel with a budget instead of forever. `REFRESH_AWAIT_TIMEOUT_MS = 30000`
  bounds the wait; the wake discriminator is the Swoole channel error code
  (`SWOOLE_CHANNEL_TIMEOUT`, pinned as `CHANNEL_POP_TIMEOUT = -1` so static
  analysis stays valid without the extension) — a close-wake
  (`SWOOLE_CHANNEL_CLOSED`) remains warning-free while a budget expiry logs a
  redacted warning (integers only: `budget_ms`/`elapsed_ms`, no credential
  material — custody-arc law) and lets the caller fall into the existing
  "still in flight -> defer" arm. The defer return value is unchanged, so no
  caller contract moves: a wedged owner can no longer park awaiters forever,
  turning the freeze into the same bounded false a synchronous re-entry gets.
  Budget chosen >= connect ceiling (10 s) + transfer default (15 s) with
  margin, pinned by test.
- Constructor gains a final `?int $refreshAwaitBudgetMs = null` seam (positive
  int required, Fail-Fast `InvalidArgumentException` mirroring the
  `processLockPath` seam) so tests drive sub-second budgets deterministically.
- Both "still in flight -> return false" comments now name the second origin
  (budget elapsed), not only synchronous re-entry.

**S-trakt-06** — `cc6a44d`, `a350ebc`

- perf: the scheduled Trakt→Phlix history pull is now a delta walk — `TraktHistorySync` remembers the newest `watched_at` seen per username in-process and passes it as Trakt's `start_at` history filter via the new optional trailing `?int $startAt` on `TraktApi::getWatchedHistory()` (cold start and cap-truncated walks send nothing; the watermark never rides `parseWatchedAt`'s now-fallback; lost on restart, which safely re-pulls), and pages are requested at Trakt's maximum 1,000 entries with the walk cap lowered to 10 pages — the same bounded 10,000-entry worst case at a tenth of the HTTP requests (finding phlix-trakt-007)
- perf: completion entries that need a duration fallback are sized from ONE batched `SELECT id, metadata_json FROM media_items WHERE id IN (...)` read (de-duplicated by media item) instead of one metadata query per entry; skip/preserve-local-progress behavior and warning wording are byte-identical (finding phlix-trakt-007)
- fix: history entries that resolve to no local media item are no longer dropped silently — each is debug-logged, a tick with any drop logs one warning carrying `items_unresolved`, and the completion summary line gained `items_unresolved`, so `items_written: 0` is distinguishable from "nothing new" (finding phlix-trakt-013)
- fix: the batch and single external-id lookups now compare in the same JSON-quoted domain (`JSON_UNQUOTE(JSON_EXTRACT(...))` on both sides' WHERE with bound params unchanged), so numeric-typed and string-typed external ids resolve identically across both paths; the quoted-form LIKE fallbacks remain documented best-effort only (finding phlix-trakt-013)

Cure note (2026-12-04, r1 sole [Minor]): the bullet above "byte-identical skip / preserve-local-progress" claim was false-to-code for the duplicate-history-entry class (Trakt returns several rows per item on rewatches — the old single pass caught the second row via a post-write re-read hitting the 90%+ guard; the two-phase pass staged both and double-counted). Fixed in [S-trakt-06 fix1]: pass A now dedups media items already staged in the tick — a duplicate takes a logged intra-tick skip arm and exactly one write per item stands, matching the old counts and skip shape (the skip debug wording differs because no row has been written yet at stage time; disclosed). Also per the r1 infos: the watermark docblock states the username-only keying is sound only while every pull passes DEFAULT_PROFILE_ID, and README + class docblock now name the self-heal lag (entries that failed to resolve are retried at the next full pull after restart).

**S-trakt-07** — `2b4ac77`

- `plugin.json` — `sync_enabled.description` now discloses both limitations in the copy the
  admin UI renders: pulled completions are stamped at import time, not at their Trakt
  watched-at moment (finding phlix-trakt-009), so a bulk import can reorder Recently Watched
  / Continue Watching; and the server connects one Trakt account shared by every Phlix user
  (finding phlix-trakt-010). `scrobble_enabled.description` names the single-account half:
  every user's start/pause/resume/stop scrobbles report under the one connected account
  (phlix-trakt-010). Existing copy (verb set, master-switch note, sizing note) preserved.
- `README.md` — new section "History and multi-user limitations" (between the persistence
  subsection and "Rate Limits and Scheduling") stating both findings with their user-visible
  consequences and the host-side prerequisites for the real fixes; the two Settings-table rows
  byte-mirror the new manifest descriptions (TraktManifestTest mirror pin kept green).
- `src/TraktPlugin.php` — comment/docblock-only truth: `DEFAULT_PROFILE_ID` docblock gains the
  DISCLOSED LIMITATION paragraph (phlix-trakt-010, README pointer); `syncHistoryFromTrakt()`
  `$profileId` @param names the finding; the `runScheduledSync()` default-profile comment names
  it; `onPlaybackStarted()` docblock states `$event->userId` is not consulted for account
  selection (stop/pause/resume identical). No code changed.
- `src/TraktHistorySync.php` — comment/docblock-only truth: `syncTraktToPhlix()` gains a
  Chronology-disclosure paragraph (phlix-trakt-009: write-seam has no timestamp, pull rows are
  import-instant, bulk import reorders recents) beside the existing PG-004 policy; the
  `updateProgress()` stamp site carries the matching inline note. No code changed.
- `tests/Unit/TraktPluginTest.php` — three new pins + three readers:
  `testSyncHistoryCopyDisclosesImportTimeChronology` (manifest copy names import-time
  stamping + phlix-trakt-009; README row mirrors description byte-exact),
  `testPlaybackCopyDisclosesSingleAccountConflation` (both descriptions + README limitations
  section name phlix-trakt-010), and the characterization pin
  `testPlaybackEventUserIdDoesNotGateScrobbleUnderSingleAccount` (a `user-2` event still
  scrobbles once under the connected account — flips to an ownership-filter assertion when
  S-trakt-07b lands per-user linkage, per the card's acceptance line).

**S-trakt-07b** — `fd4d1f5`

- **Added** an optional `linked_user_id` owner binding to the Trakt scrobble
  link (`src/TraktSettings.php`, `plugin.json` tier `advanced`, README
  settings table). When set, playback start/pause/resume/stop events whose
  acting user differs are refused loudly — no scrobble, no completion push —
  and each refusal is logged as a warning naming the bound owner
  (`src/TraktPlugin.php`, gate `playbackEventAllowedForLink()` consulted in
  all four event handlers).
- **Addressed** finding phlix-trakt-010 on the scrobble leg: user B's event
  no longer scrobbles under user A's link while the binding is set. Unset
  preserves the disclosed single-account legacy mode; per-user linkage
  (one account per user) and the timestamped-import fix (phlix-trakt-009)
  remain host-gated and stay disclosed in README
  "History and multi-user limitations".
- Replaced the part-1 characterization pin
  (`testPlaybackEventUserIdDoesNotGateScrobbleUnderSingleAccount`) with six
  ownership-filter tests (bound reject/gate/stop-push legs, legacy-unbound
  pin, persist round-trip, SPA projection) plus coercion/emit pins in
  `tests/Unit/TraktSettingsTest.php` and a new
  `testLinkedUserIdCoercesToNullUnlessDeclared`.

**S-trakt-08** — `33f424a`, `db61dfe` (phlix-trakt-011/014/024)

phlix-trakt-011 (429 Retry-After parsed, never consumed; mid-pull discards fetched pages):

- `TraktPlugin::noteRateLimit(int $retryAfter, ?int $now=null)` opens a process-lifetime defer window = hint + 60s floor (`RATE_LIMIT_BACKOFF_FLOOR_SEC`); a later 429 can extend, never shorten. Gates: `runScheduledSync` (whole tick deferred, NOT stamped), `pullHistoryWithAuthRecovery` (returns 0 — covers the on-demand sync entry too), `syncToTrakt` (queues instead of attempting), `executeScrobble` arms (outer + post-refresh retry), `replayPushJournal` per-entry.
- `TraktHistorySync::fetchAllPages` catches `TraktRateLimitException` mid-walk: keeps + processes the fetched pages, warns with retry_after/pages_fetched/items_kept, and the truncated walk does NOT advance the history watermark (same law as the page-cap truncation; next tick re-walks from scratch). Ratings walk inherits pages-keep via the shared fetchAllPages.
- Push arm: `syncPhlixToTrakt` consumes the hint, notes the window, returns false so the journal keeps the completion.

phlix-trakt-014 (push fire-and-forget; transient failure loses credit):

- NEW `src/TraktPushJournal.php`: process-lifetime static replay queue keyed by media item (dedupe refreshes payload, MAX_ENTRIES=100 evict-oldest, MAX_ATTEMPTS=10 drop+error; no credentials in entries — custody law). `syncToTrakt` success forgets / failure (incl. defer-gate queue and the three auth-recovery arms) enqueues; `runScheduledSync` drains the journal once per tick after the pull via `pushCompletedHistory` (Trakt /sync/history is idempotent, replay is safe).

phlix-trakt-024 (executeScrobble catch arms too narrow; escaped \Error fatal in event-loop regimes):

- `executeScrobble` gains a final `catch (\Throwable)` arm: escaped engine errors (e.g. \Error) are logged (`exception` + `error` context) and dropped — non-fatal in both the Workerman timer and inline regimes — parity with `runScheduledSync`'s \Throwable arm. Scrobbles stay ephemeral (not journaled) by design.

README:

- "Rate Limits and Scheduling" section rewritten: the deliberate non-retry posture is replaced by window consumption (defer + page-keeping + journal replay), with the 2xx X-Ratelimit-* non-carriage rationale preserved. Troubleshooting HTTP 429 bullet updated to match.

r1 fix (docs): three sites restated to shipped truth — the defer window pre-gates scheduled ticks, on-demand/scheduled pulls, and history pushes (push gate + per-entry replay check); scrobbles deliberately have NO pre-gate, their 429 arms consume the hint (extending the window) and the scrobble itself drops by design. Fixed: README troubleshooting bullet, TraktPlugin::rateLimitActive() docblock, executeScrobble outer 429-arm comment. README main section (:259-261) was already accurate; left intact.

Deferred legs (disclosed):

- Journal is in-process static: does NOT survive a worker restart (docblock honest; durable persistence would need a phlix-shared settings schema key — out of this step's locked-file scope).
- Scrobbles intentionally not journaled (ephemeral by design; a scrobble lost to a 429 window is unreplayable value anyway — playback state re-arrives via position events).
- The failed first push of a just-stopped item is now journaled, but `syncToTrakt` still pushes via `pushCompletedHistory` once inline; the journal drain happens on the next scheduled tick cadence (Trakt-side history timestamps are replay-safe; no time-critical loss).

**S-trakt-12** — `e0cfa18`, `a35fc3a` (phlix-trakt-017/018/019)

- .claude/rules/static-analysis.md: level 9 (not 8); PG-138 enumerated-ignore law with the 7 class.notFound entries listed; corrected phlix-shared autoload-closure claim; bare-object silencer retirement recorded.
- .claude/rules/trakt-http-transport.md: async gate is the WorkerContext/EventLoopTls flag pair (the Worker::$globalEvent form is the rejected pre-PG-125 shape); monotonic hrtime waiter deadline; 10s connect cap; 4MiB response ceiling; identity encoding; header sanitation + redaction; refresh cooldown + one-shot sweep; 429 no auto-retry. Open owner row retained: usleep(1ms) waiter vs 1ms-spin ceiling law conflict.
- .claude/rules/unit-test-host-stubs.md: true stub inventory — tests/stubs/Workerman/Worker.php is NOT in the shipped state: a `$globalEvent`-era stub existed historically (added f9cbe48/S254, retired PG-125 at 1ad1c93, never resurrected) and the rules doc states exactly that; flag-stub seam + tearDown reset duties; HostStubFidelityTest anchors.
- Repo firsts: .claude/ was never tracked here; the three docs are new tracked files (force-added; .gitignore '.claude/' dir rule blocks normal adds — out-of-lock .gitignore fix ('.claude/*') recommended to owner).
- .claude/rules/trakt-http-transport.md +29/-2: corrected 05b attribution, added the REFRESH_AWAIT_TIMEOUT_MS law (30 s bounded awaiter, CHANNEL_POP_TIMEOUT discriminator, defer arm, (connect+transfer)*1000 <= budget < 120*1000 pin, ctor-parameter default read for promoted readonly).

**S-trakt-15** — `bef7488` (phlix-trakt-025)

- `src/TraktPlugin.php` — `getSettings(): TraktSettings` (the raw-token holder:
  plaintext `accessToken`/`refreshToken` props) is now **protected**, retiring
  the public hedge "visibility stays public only because the host seam has not
  been proven free." The proof is now on the record: the host's one raw
  consumer, `AuthProviderBootstrapper` (`json_encode($plugin->getSettings())`),
  is match-restricted to the OIDC/LDAP/GitHub plugin classes and never reaches
  a Trakt instance; neither shared contract (`ConfigurableInterface` — only
  `configure()` — nor `LifecycleInterface`) declares the method; and a grep of
  every other `getSettings` occurrence in server/hub lands in Github/Ldap/Oidc
  classes' own accessors. The redacted projection `getSettingsForSpa()` stays
  the sole public view of settings state (and was already asserted to leak
  neither token nor raw document). Docblock rewritten to state the law and
  evidence, with the 04-family pointer that custody plumbing (lock + read
  seam) is unchanged by this step.
- `src/TraktSettings.php` — class docblock now names the accessor as
  protected; `toArray()` gained the explicit exposure law (the shape is public
  only as the `configure()` round-trip form; the plugin never hands it out
  from a public method — pinned by the new reflection walk).
- NEW `tests/Unit/Support/RawSettingsSeam.php` — trait `RawSettingsSeam`
  (`rawSettings(TraktPlugin): TraktSettings`) centralising the white-box
  reflection read for tests, so the custody assertions keep their raw view
  without the production surface carrying it.
- `tests/Unit/TraktPluginTest.php` — 27 raw-read call sites migrated to the
  seam; TWO pin tests added: `testRawSettingsAccessorIsNotPublic` (reflection:
  `getSettings` must not be public) and
  `testNoPublicMethodReturnsRawSettingsObject` (walk of every public method's
  return type must never name `TraktSettings`; anti-vacuity arm asserts the
  projection itself is public).
- `tests/Unit/CrossProcessRefreshRaceTest.php` — 7 raw-read call sites
  migrated to the seam; 04b/04c custody arms otherwise untouched.

**S-trakt-20** — `9d013dd`, `5f2672d`, `fb221f7`

- README: broke the two-way-sync gate-matrix maze sentence into short
  sentences (decorative all-caps lowered), glossed "entry instance" at its
  first use, and added a "Documentation identifiers" section resolving every
  citation family used in docblocks (M-TRAKT-NN -> fixlog/, phlix-trakt-NNN /
  PG-NNN / TRK-* / S-trakt-NN -> git log).
- fixlog: seeded the four entries the census of src citations required
  (M-TRAKT-13, -16, -19, -20), each truthfully backfilled from the real
  landing commits 35c9344/2ebce85 (+ ccf5310) and marked as seeded
  backfills, not historical fixlogs. The compound cite `M-TRAKT-13/19` at
  the 429 throw site became `M-TRAKT-13 and M-TRAKT-19` so grep census
  resolves both ids.
- src (comments/docblocks only, zero behavior change): split the ~100-word
  transport-choice sentence in HttpClient; corrected the onDisable docblock
  that listed the container-resolved `$db` as constructor-injected; replaced
  "no-opping", "dying quiet", and the misplaced ONE-TIME/DOES/SURVIVE caps
  emphasis; harmonized the token-pair naming (withTokenPair carries the
  expiry; the "triplet" comments now say so); distinguished
  TraktPlugin::isConfigured() (run-readiness: enabled AND linked account AND
  client) from TraktSettings::isConfigured() (credential-only) in both
  docblocks; reworded the undefined "settings program" provenance in
  TraktOperatorConfig; gave the 13 src files that lacked the estate license
  banner one (16/16 now carry it, matching every sibling plugin repo).
- fix1 (2026-12-04 14:05 UTC, fb221f7b058fda18653ebd5c6babad43c88f6cef): resolved 7 bare TRK-N citations (10 sites) to TRK-S2/S5/S6/S7/S8 commit-id form; re-aimed phlix-trakt-030 -> (S-trakt-09) and phlix-trakt-033 x5 -> (S-trakt-14) per verdict route (a). Docs-only (token_get_all CODE-IDENTICAL x4); phpunit 443/1732 conserved; phpstan L9 + phpcs PSR12 RC=0.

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
