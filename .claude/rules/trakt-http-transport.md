---
description: HTTP transport conventions for Trakt API calls (async vs blocking, error mapping)
paths:
  - "src/HttpClient.php"
  - "src/TraktApi.php"
---

# Trakt HTTP transport

- `HttpClient` picks its transport per call in `request()`: the cooperative
  non-blocking `\Workerman\Http\Client` path when `asyncTransportUsable()`
  answers yes, blocking `ext-curl` (`requestCurl()`) everywhere else. Never
  reintroduce an unconditional `curl_init()` request, and never call the
  async transport ungated.
- The gate is the coroutine-aware PG-125 form (`asyncTransportUsable()` in
  `src/HttpClient.php`), NOT the retired
  `\Workerman\Worker::$globalEvent !== null` probe: that marker is set on
  every live server worker and says nothing about cooperativity — every
  scrobble and pull runs from a Timer callback that owns the worker thread,
  so an async spin there could only false-timeout while a healthy cURL
  fallback sat unreachable (review trakt__srphp #1 [Critical]). Async
  requires ALL of: `class_exists(\Workerman\Http\Client::class)`; both host
  helpers `Phlix\Common\Runtime\WorkerContext` and
  `Phlix\Common\Http\EventLoopTls` existing (absent — standalone CLI or an
  older host — means there is no trustworthy coroutine context, so the safe
  default is blocking: a slow request beats a permanently false-timed-out
  one); NOT `EventLoopTls::requiresBlockingCurl($url)`; and
  `WorkerContext::isEventLoopRunning() && WorkerContext::inCoroutine()`.
  Truth note (phlix-trakt-036): on production hosts the Swoole CURL hook is
  masked, so `requiresBlockingCurl` answers true for every https URL and all
  real Trakt traffic takes blocking curl there — the async laws below are
  conditionally live code, not dead code.
- The async wait (`requestAsync()`) fires the request on the loop, then
  cooperatively waits in 1 ms `usleep(1000)` steps bounded by a MONOTONIC
  deadline `hrtime(true) + $this->timeout * 1e9`; never a hard blocking read.
  The deadline is never wall-clock (the `microtime` successor was killed by
  phlix-trakt-031: an NTP step or DST correction could stretch or truncate
  it) and never an iteration tally (PG-125: a yield longer than the nominal
  1 ms made the reported timeout lie). The await budget is the constructor
  `$timeout` (default 15 s) — the same value the cURL transport receives as
  `CURLOPT_TIMEOUT`. The S-trakt-05b reflection test
  (`testDefaultAwaitBudgetBoundsTheOwnerWorstCaseExchange`) reads that
  constructor default only as an addend of a worst-case bound: the budget it
  actually pins is `TraktPlugin::REFRESH_AWAIT_TIMEOUT_MS` (the bounded
  refresh await recorded below), never the 15 s transport default as a value.
  Open owner row: the host "never spin" law vs
  this cooperative-stepping waiter — one of the two laws needs an owner
  amendment before either is "fixed" (as shipped the step is only reachable
  inside a coroutine, where the Swoole runtime hook turns `usleep` into a
  cooperative yield).
- Validate outbound headers BEFORE either transport serialises them:
  `assertSafeRequestHeaders()` (phlix-trakt-037) accepts only RFC 7230
  tchar names (max 256 bytes) and printable values (max 8192, tabs allowed)
  — token material from upstream JSON becomes header bytes verbatim, and a
  CR/LF/control-byte-carrying name or value is a request-splitting
  primitive, not a header. The refusal message names the offending header
  after sanitising and bounding and never echoes a value (S-trakt-15
  redaction law).
- `request()` forces `Accept-Encoding: identity` (phlix-trakt-036): the async
  transport receives the vendor's fully-buffered body, so a gzip transfer
  would let the wire exceed the 4 MiB ceiling long before the post-buffer
  length gate could see it. Identity keeps wire bytes equal to buffered
  bytes and makes the ceiling real on both transports; an overridden caller
  value is deliberate.
- Build headers as a `string => string` map (`User-Agent`, `Content-Type`,
  `Accept`, merged with caller headers), not a list of `Header: value`
  strings; the cURL path converts the map to header lines at the last step.
- Both transports are strict-TLS, HTTPS-only, and follow no redirects. The
  async path throws on a non-`https` scheme, constructs its client with the
  ssl context `verify_peer`, `verify_peer_name`, `allow_self_signed =>
  false`, `SNI_enabled` and a pinned `peer_name`, and sets
  `max_redirect => 0` at both client and request — mandatory because the
  vendored pool ships UNVERIFIED TLS by default and its shallow `array_merge`
  replaces the whole `ssl` section (M-TRAKT-11). The cURL path pins
  `CURLOPT_SSL_VERIFYPEER`, `CURLOPT_SSL_VERIFYHOST => 2`,
  `CURLOPT_PROTOCOLS`/`CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS` and sets
  no `CURLOPT_FOLLOWLOCATION`; a 3xx that still arrives fails loud in
  `parseResponse()`. The option set lives in `curlBaseOptions()` so unit
  tests capture the posture without opening a socket (S-trakt-05), and
  `CURLOPT_CONNECTTIMEOUT` is its own bound, `min(10 s, $timeout)`
  (phlix-trakt-006): a black-holed peer fails fast instead of burning the
  whole exchange budget before the first byte.
- Async clients are pooled lazily, one per TLS peer host (`asyncClient()`) —
  the strict context pins `peer_name` at construction, so an instance can
  only ever serve its own peer; production speaks to `api.trakt.tv` alone.
  Encode POST bodies BEFORE anything is built or sent (TRK-S7): an
  unencodable payload fails locally instead of going out as an empty body.
- Response bodies are ceiling-gated at `MAX_RESPONSE_BYTES` (4 MiB, PG-144)
  on both paths: async checks a declared `Content-Length` first and the
  buffered length after; cURL enforces a real streaming cap via the
  `CURLOPT_WRITEFUNCTION` sink (`curlBodySink()`) whose state is per-call and
  by-reference — swoole-hooked `curl_exec` can interleave coroutines inside
  one `HttpClient`, so never hoist it to an instance property. An overflow
  fails loud as a size law (`oversizedBodyMessage()`), not as the generic
  write error the transport layer would record.
- Map failures consistently on both paths in `parseResponse()`: `401` →
  `TraktAuthenticationException`, `429` → `TraktRateLimitException` (extends
  `TraktApiException` with code `429` and a readonly `retryAfter`), other
  `>= 400` → `TraktApiException`; only 2xx is success. Remote error text
  reaches every throw bounded through `RemoteText::bound()` (a 429 body
  chooses its own length, not our logs). The plugin DELIBERATELY does not
  auto-retry 429s — `retryAfter` is an informational hint for hosts (README
  "Rate Limits and Scheduling"; M-TRAKT-13 / M-TRAKT-19).
- Both transports hand response headers to `parseResponse()`: the cURL path
  collects them with `CURLOPT_HEADERFUNCTION` + `parseHeaderLine()`, the
  async path passes the response's `getHeaders()` through (duck-typed —
  an empty map is a valid answer). `extractRetryAfter()` matches the name
  case-insensitively, takes `$value[0]` for repeated headers, understands
  only the delay-seconds form (an HTTP-date maps to `0`) and clamps
  negatives to `0`.
- 401 recovery is orchestrated by `TraktPlugin::refreshAfterAuthFailure()`
  behind a monotonic 60 s refresh cooldown (`REFRESH_COOLDOWN_MS`,
  phlix-trakt-012; NTP steps must not stretch or skip the window) — the
  client itself never silently re-sends a request. Deferred one-shot work
  (scrobble pushes) uses the house `Timer::add($seconds, $cb, [], false)`
  one-shot idiom with tracked, cancellable timer ids (B5); persistent 0 ms
  arms were a retired defect.
- The token-refresh await is bounded on the AWAITER side too (S-trakt-05b):
  `TraktPlugin::REFRESH_AWAIT_TIMEOUT_MS` (30 s, src/TraktPlugin.php:106-124)
  caps how long a second caller may wait on another coroutine's in-flight
  single-flight refresh — `awaitInFlightRefresh()`'s channel `pop()` carries
  the budget, so a wedged owner can never park awaiters and freeze the
  worker. A close-wake and a timeout both answer the pop with `false`; the
  channel errCode (`CHANNEL_POP_TIMEOUT`) is the discriminator and changes
  only the log line — after a timeout the caller's double-check sees the
  gate still held and defers through the existing `false` arm, identical to
  a synchronous re-entry (never a second exchange). The budget must never
  preempt a HEALTHY owner: that exchange is bounded by
  `CONNECT_TIMEOUT_SECONDS` plus the transport transfer default plus local
  lock/adopt/persist work, so
  `testDefaultAwaitBudgetBoundsTheOwnerWorstCaseExchange`
  (tests/Unit/TraktScrobbleTimerOneShotTest.php:599) pins
  `(connect + transfer) * 1000 <= budget < 120 * 1000` — reading the
  transport default from the CONSTRUCTOR PARAMETER, because a promoted
  readonly property answers `ReflectionProperty::getDefaultValue()` with
  NULL on PHP 8.3 — while
  `testAwaitTimesOutWhenOwnerHoldsGatePastBudget` (:462) convicts the defer
  arm (budget seam-shortened via the ctor's `$refreshAwaitBudgetMs`,
  validated positive; one exchange, deferred `false`, warning logged with
  integer context only — credential-free per the redacted-projection law).
- Rating payloads carry exactly one media type: `addRating()` puts `movie`
  **or** `episode` in the `ratings` item (single-type `buildMediaIds()`
  shape merged in), and `removeRating()` posts `movies` **or** `episodes`
  (key derived from that shape) to `/sync/ratings/remove` IN THE BODY — not
  a DELETE with query params. Never send both keys with one `null`.
