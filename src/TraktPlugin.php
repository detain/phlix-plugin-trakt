<?php

/**
 * TraktPlugin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Trakt;

use Phlix\Admin\SettingsRepository;
use Phlix\Auth\WatchHistory;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\MediaItem;
use Phlix\Shared\Plugin\ConfigurableInterface;
use Phlix\Shared\Plugin\LifecycleInterface;
use Phlix\Shared\Events\Playback\PlaybackPaused;
use Phlix\Shared\Events\Playback\PlaybackResumed;
use Phlix\Shared\Events\Playback\PlaybackStarted;
use Phlix\Shared\Events\Playback\PlaybackStopped;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Workerman\MySQL\Connection;

/**
 * Trakt.tv scrobbler plugin entry class.
 *
 * Subscribes to PlaybackStarted, PlaybackPaused, PlaybackResumed, and
 * PlaybackStopped events and submits scrobble data to Trakt.tv using the
 * 3-state scrobble protocol (start/pause/stop; resume re-sends "start").
 *
 * Also handles two-way watch history sync (both directions honor the
 * master `enabled` switch and the `sync_enabled` toggle; the event push
 * fires from inside the scrobble path, so it additionally requires
 * `scrobble_enabled` — see onPlaybackStopped()):
 * - Phlix→Trakt: On PlaybackStopped with ≥ 90% completion
 * - Trakt→Phlix: On scheduled sync (via TraktHistorySync)
 *
 * OAuth token lifecycle: before every scrobble the plugin calls
 * {@see TraktPlugin::ensureFreshToken()}, which refreshes an expired access
 * token, rotates the stored access/refresh tokens, recomputes `expires_at`,
 * and persists the new tokens through the optional {@see TraktSettingsRepository}.
 * A 401 raised mid-scrobble triggers a single refresh-then-retry. Because Trakt
 * rotates the refresh token on every exchange, the refresh is guarded by a
 * per-account single-flight gate so two concurrent playback events can never
 * both POST the same refresh token (which would invalidate the account); the
 * second caller awaits the first and reuses the freshly-rotated token.
 *
 * Token security (step S1): the OAuth access/refresh tokens are encrypted at
 * rest via an injected {@see TokenCipher} (libsodium by default) before they
 * are written through the {@see TraktSettingsRepository}, decrypted on load,
 * and NEVER returned to the admin SPA — {@see TraktPlugin::getSettingsForSpa()}
 * exposes only a redacted projection ({@see TraktSettings::toSpaArray()}). When
 * no cipher/key is configured the plugin degrades gracefully (logs a warning
 * and stores the tokens as-is) rather than failing.
 *
 * @package Phlix\Plugins\Scrobbler\Trakt
 * @since 1.1.0
 *
 * @phpstan-type PendingScrobble array{
 *     kind: 'scrobble'|'stop',
 *     action: 'start'|'pause'|'stop',
 *     mediaItem: MediaItem,
 *     mediaItemId: string,
 *     progressPercent: float,
 *     accessToken: string,
 *     api: TraktApi,
 *     reachedEnd: bool
 * }
 */
class TraktPlugin implements LifecycleInterface, ConfigurableInterface
{
    /**
     * Plugin type identifier used in the plugin manifest.
     */
    public const PLUGIN_TYPE = 'scrobbler';

    /**
     * Fallback profile reconciled by the two-way sync paths.
     *
     * Used whenever the link is UNBOUND (the disclosed single-account
     * posture, finding phlix-trakt-010) and as the pre-fix sentinel row.
     * When the link is BOUND, push and pull resolve the owner's real
     * profile row instead — {@see self::resolveSyncProfileId()} is the
     * inverse of `TraktHistorySync::findUserIdForProfile()` and is shared
     * by the push path ({@see self::syncToTrakt()}), the scheduled pull
     * tick ({@see self::runScheduledSync()}) and the on-demand pull entry
     * point ({@see self::syncHistoryFromTrakt()}) so the three cannot
     * drift (S-trakt-012, findings trakt-012/trakt-022).
     *
     * DISCLOSED LIMITATION (finding phlix-trakt-010): the server connects
     * exactly one Trakt account for the whole installation. The
     * `linked_user_id` owner binding now scopes BOTH sides of the sync to
     * the owner's profile row; an unbound link keeps the legacy shape
     * where every pulled write targets this one sentinel profile.
     * README.md "History and multi-user limitations" states the
     * user-visible consequences.
     */
    public const DEFAULT_PROFILE_ID = 'default';

    /**
     * Interval for periodic Trakt→Phlix history sync (30 minutes).
     */
    private const SYNC_INTERVAL_SEC = 1800;

    /**
     * phlix-trakt-012 (S-trakt-05): how long a failed token exchange stays
     * "known bad" before another exchange is attempted.
     *
     * Without this window every playback event against an expired token
     * re-attempted the multi-second synchronous OAuth exchange — play,
     * pause, resume and stop each paid the stall, forever, while the
     * refresh was doomed to fail. One attempt per window, monotonic time,
     * cleared on success.
     */
    private const REFRESH_COOLDOWN_MS = 60000;

    /**
     * Request budget (seconds) for the unlink revoke leg (S-trakt-053,
     * finding trakt-064).
     *
     * Revocation is best-effort cleanup that runs while the host is already
     * clearing the local credential, so it must fail fast: 5 s caps the
     * WHOLE exchange (connect + TLS + response) on a dedicated transport,
     * versus the 15 s every ordinary API leg may take. A stalled upstream
     * costs the unlink path at most this many seconds — and the local
     * unlink itself never waits on the outcome at all.
     */
    private const REVOKE_TIMEOUT_SEC = 5;

    /**
     * trakt-025 (S-trakt-024): how long a retained scrobble timer marker may
     * sit in {@see self::$scrobbleTimerMarkers} before the age-sweep drops it.
     *
     * A one-shot fires on the next event-loop tick; an entry still pending
     * this long after its arm describes a dead timer (the loop reaped it, or
     * the callback was never reached), whose only remaining consumer —
     * onDisable()'s cancel — is best-effort anyway. 60s matches the adjacent
     * refresh cooldown: comfortably beyond any legitimate scheduling delay,
     * short enough that abandoned arms cannot grow the resident array.
     */
    private const SCROBBLE_MARKER_MAX_AGE_MS = 60000;

    /**
     * Maximum time (milliseconds) a coroutine may wait on another caller's
     * in-flight token refresh before deferring (S-trakt-05b).
     *
     * The await primitive — a signalling channel closed by endRefresh() — was
     * UNBOUNDED: a refresh owner wedged between beginRefresh() and its
     * finally (process killed, loop stalled, a transport hang that outran the
     * socket deadlines) parked every concurrent awaiter forever, freezing the
     * worker's event loop for all later calls. A bounded wait turns that
     * wedge into the existing defer arm: when the budget elapses the awaiter
     * returns anyway, its double-check sees the gate still held, and the
     * caller reports false exactly like a synchronous re-entry.
     *
     * The budget must never preempt a HEALTHY owner: that exchange is bounded
     * by HttpClient's connect ceiling (CONNECT_TIMEOUT_SECONDS) plus its
     * transfer default, plus local lock/adopt/persist work. 30s covers the
     * worst legitimate case with margin while still bounding the freeze.
     */
    private const REFRESH_AWAIT_TIMEOUT_MS = 30000;

    /**
     * Swoole's SWOOLE_CHANNEL_TIMEOUT sentinel: {@see \Swoole\Coroutine\Channel}
     * reports it via its public `errCode` when a timed pop() returns false
     * because the budget elapsed (a close-wake leaves SWOOLE_CHANNEL_CLOSED).
     * Pinned literally so static analysis stays valid on hosts without the
     * extension — awaitInFlightRefresh() only reads it after the inCoroutine()
     * guard, where swoole is by definition loaded.
     */
    private const CHANNEL_POP_TIMEOUT = -1;

    /**
     * Upper bound for the admin-facing `sync_interval_minutes` setting (7 days).
     *
     * The setting reaches us as a raw admin int, and an unbounded value would
     * arm a Workerman timer for effectively forever (and, at PHP_INT_MAX, would
     * overflow the `* 60` seconds conversion into a float). Anything above this
     * ceiling is clamped — loudly — by {@see self::syncIntervalSeconds()}.
     */
    private const MAX_SYNC_INTERVAL_MINUTES = 10080;

    /**
     * trakt-019 (S-trakt-019): byte ceiling for an upstream token string at
     * ingest ({@see self::upstreamTokenIsUnsafe()}).
     *
     * A refresh reply is remote input, and its tokens ride the Authorization
     * header of every later call. HttpClient's outbound guard
     * (assertSafeRequestHeaders, phlix-trakt-037) rejects a value above
     * MAX_HEADER_VALUE_LENGTH (8192) or carrying control bytes — with a
     * TraktApiException that is NOT a 401, so the 401-driven recovery never
     * fires and a stored poisoned token wedges the account permanently.
     * 4096 keeps the "Bearer " framing far inside the outbound ceiling:
     * what passes here can never trip there.
     */
    private const MAX_UPSTREAM_TOKEN_BYTES = 4096;

    /**
     * Shared wire-contract key for the last COMPLETED scheduled pull (unix
     * timestamp, persisted in the host's server_settings by both the host
     * sweep and this plugin).
     *
     * The key name and int shape are the coordination contract with
     * phlix-server src/Server/Integrations/Trakt/TraktSyncBoot.php: the host
     * sweep stamps it after each completed pull; this plugin reads it before
     * arming and before pulling, and stamps it after its own completed pulls
     * (finding phlix-trakt-002).
     */
    public const SYNC_STATE_KEY = 'trakt.sync_last_run_at';

    /**
     * Ledger key for the persisted per-username history watermarks
     * (S-trakt-07, finding phlix-trakt-007): a JSON map of Trakt username =>
     * unix epoch, written by {@see TraktHistorySync::advanceHistoryWatermark()}
     * after a walk that completed without truncating and read back as the
     * `start_at` delta point of the next walk.
     *
     * Unlike {@see self::SYNC_STATE_KEY} this key has NO host-side
     * counterpart: the host sweep never reads or writes it, so it is the
     * plugin's own bookkeeping row living in the same shared store. The
     * point of persisting it is the cold-start half of phlix-trakt-007 —
     * before this, the frontier died with the process and every worker
     * restart re-paid a full history walk against the same remote entries.
     *
     * Forward-only and advisory: a missing or unreadable row degrades to a
     * full pull (the pre-S-trakt-07 shape), never to a wrong delta.
     */
    public const HISTORY_WATERMARK_KEY = 'trakt.history_watermarks';

    /**
     * S-trakt-017 (finding trakt-017): absolute cap on the per-process
     * initial-delay offset folded into the periodic pull arm.
     *
     * {@see self::scheduledPullStartJitter()} caps the offset at this many
     * seconds AND at a quarter of the cadence, so a short interval is never
     * stretched out of proportion while a long one still staggers its
     * co-booted workers.
     */
    public const SYNC_START_JITTER_MAX_SEC = 300;

    /**
     * S-trakt-009 (finding trakt-009): aggregate hrtime budget (milliseconds)
     * for ONE scheduled-sync tick callback.
     *
     * On the shipped host the sole production transport is blocking cURL, so
     * one callback used to run the ENTIRE pull (up to HISTORY_MAX_PAGES x a
     * 15 s leg) plus a full 100-entry journal drain inline — worst case ~27
     * minutes of frozen worker event loop, taking every other plugin and host
     * request in that worker with it. The tick now carries one deadline
     * (hrtime nanoseconds, monotonic) from callback entry: the page walk stops
     * at the next page boundary once it is gone, and the journal drain yields
     * between entries. Neither arm burns anything on the stop — the walk's
     * watermark law keeps its place (a truncated walk never advances the
     * frontier, and the ledger is not stamped, so the next tick resumes) and
     * un-drained journal entries simply stay queued. The budget is checked at
     * leg boundaries only: a blocking leg already in flight finishes within
     * its own {@see HttpClient::$timeout} cap, so the hard worst case of one
     * callback is this budget plus a single leg.
     */
    public const SCHEDULED_TICK_BUDGET_MS = 5000;

    /**
     * phlix-trakt-011: every consumed HTTP 429 hint opens a defer window of
     * Retry-After plus this floor. The floor keeps a sub-second (or absent)
     * hint from becoming a hammer, and gives a sustained limiter breathing
     * room even when Trakt advertises nothing meaningful.
     */
    public const RATE_LIMIT_BACKOFF_FLOOR_SEC = 60;

    /**
     * phlix-trakt-010 (S-trakt-010): saturating ceiling on the consumed
     * Retry-After hint. The header is remote-sourced and untrusted: a value
     * at or beyond PHP_INT_MAX saturates the int cast in
     * {@see HttpClient::extractRetryAfter()}, and the old arithmetic
     * `now + hint + floor` then overflowed into a float — assigning which to
     * the `?int` static {@see self::$rateLimitedUntil} raised a TypeError
     * under strict_types and killed the worker mid-tick. The defer window is
     * now min(hint, this cap) plus the floor: the worst a hostile or broken
     * limiter can do is park the process for one hour, not a century.
     */
    public const RATE_LIMIT_MAX_DEFER_SEC = 3600;

    /**
     * Always an instance: the constructor coerces a null argument to
     * NullLogger (PG-002, review trakt srphp #16 — the nullable declaration
     * forced 37 dead `?->` call sites onto a property that can never be null).
     */
    private LoggerInterface $logger;

    private ?ItemRepository $itemRepository = null;
    private ?WatchHistory $watchHistory = null;
    private ?TraktApi $api = null;
    private ?Connection $db = null;

    /**
     * Writer used to persist rotated tokens. Optional: the host may not
     * provide one, in which case persistence is a no-op (with a warning).
     */
    private ?TraktSettingsRepository $settingsRepository = null;

    /**
     * Cipher used to encrypt OAuth tokens at rest (step S1). Optional for a
     * link that already sits in storage (tokens are then stored as-is and a
     * warning is logged on persist), but a hard precondition of the FIRST
     * persist of a newly linked account (TRK-4, refused without it). Resolved from the container in
     * {@see TraktPlugin::onEnable()} (same optional-service pattern as the
     * settings repository) but may also be injected directly (test seam).
     */
    private ?TokenCipher $tokenCipher = null;

    /**
     * Whether the persisted settings already carry an OAuth token — i.e.
     * the account link predates the current persist (TRK-4).
     *
     * Seeded from the stored state (constructor settings, or the raw
     * configure() array on every hydration) and updated after each
     * successful write. {@see self::persistSettings()} uses it to tell a
     * pre-existing plaintext link (warn-and-continue, so an upgrade or a
     * lost key never strands a working account) from the FIRST persist of a
     * newly linked account, which is refused outright without a cipher.
     */
    private bool $storedLinked = false;

    /**
     * Id of the periodic Trakt→Phlix pull timer armed by onEnable().
     *
     * The plugin keeps exactly one live periodic timer; onDisable() cancels
     * it and a re-enable must not stack a second one (review trakt__srphp
     * m14: the id used to be discarded, so a disable/enable cycle doubled
     * the pull load and a disabled plugin kept pulling).
     */
    private ?int $periodicSyncTimerId = null;

    /**
     * Shared scheduled-pull state store (the host's settings repository),
     * resolved once per arm by {@see self::resolveSyncStateStore()}. Null
     * when no usable store resolves: the plugin then keeps pulling on its
     * own cadence ungated — the standalone-install posture it always had.
     */
    private ?SettingsRepository $syncStateStore = null;

    /**
     * Admin settings store used as the OVERLAY source for operator config
     * reads (phlix-trakt-003), resolved once by wireServices() via
     * {@see self::resolveAdminOverlay()}. Distinct from
     * {@see self::$syncStateStore}: the overlay leg needs only the read
     * (getOverride), not the write bookkeeping, so the two roles are resolved
     * separately even though a full host store satisfies both. Null when the
     * host binds no usable `Phlix\Admin\SettingsRepository` — the plugin then
     * resolves credentials from the file/env tiers alone.
     */
    private ?SettingsRepository $adminOverlay = null;

    /**
     * phlix-trakt-011: end-of-window epoch for the most recent consumed
     * HTTP 429 (Retry-After + {@see self::RATE_LIMIT_BACKOFF_FLOOR_SEC}).
     *
     * Process-lifetime static on purpose — the SAME law as
     * {@see TraktHistorySync::$historyWatermarks}: resident workers run
     * fresh plugin instances each tick, so a per-instance window could
     * never defer the request that follows it. A limiter refusal applies
     * to the whole process regardless of which instance reads the header,
     * and the clock here is an ordinary wall clock (time()); the monotonic
     * deadline law in {@see self::REFRESH_AWAIT_TIMEOUT_MS}'s regime guards
     * await budgets, not cadence gates like this one.
     */
    private static ?int $rateLimitedUntil = null;

    /**
     * S-trakt-009 (finding trakt-009): end of the aggregate hrtime budget
     * (monotonic nanoseconds) for the scheduled-sync tick callback currently
     * in flight; null while no tick runs.
     *
     * Process-lifetime static on purpose, the same shape as
     * {@see self::$rateLimitedUntil}: the page walk inside
     * {@see TraktHistorySync} and the journal drain consult it at every leg
     * boundary, and both layers are re-built per tick. The clock is hrtime,
     * never wall time: an NTP step must not lengthen or shorten the stall a
     * budgeted callback can cause.
     */
    private static ?int $tickDeadlineNs = null;

    /**
     * Host container cached by onEnable() so a live settings re-save can
     * re-arm the periodic timer without a process restart (S-trakt-14).
     *
     * Set ONLY on the host-lifecycle onEnable() path — never by the lazy
     * wireServices() self-wire (TRK-1). Null before onEnable(): the host
     * boot order is configure()-before-onEnable(), so the first configure()
     * must not (and structurally cannot) attempt a re-arm.
     */
    private ?ContainerInterface $armContainer = null;

    /**
     * Single-flight gate around the OAuth refresh (step B4).
     *
     * Trakt ROTATES the refresh token on every `/oauth/token` exchange, so two
     * concurrent playback events that both observe an expired token and both
     * POST the SAME refresh token would invalidate the account (the second
     * exchange is rejected and logs the user out). This guard ensures only ONE
     * refresh is ever in flight per plugin instance (= per account): the first
     * caller performs the refresh while concurrent callers AWAIT its result and
     * then re-check {@see TraktSettings::isTokenExpired()} (double-checked
     * locking), using the freshly-rotated token instead of refreshing again.
     *
     * Implemented coroutine-safely: when running inside a Swoole coroutine the
     * await is a {@see \Swoole\Coroutine\Channel} pop (it YIELDS — never a
     * blocking sleep or busy-wait); outside a coroutine (e.g. unit tests, CLI)
     * the same flag serialises the in-process call path. The guard is keyed by
     * this instance because each plugin instance is scoped to one account's
     * settings.
     *
     * S-trakt-04b extended the law across processes: resident workers and
     * fresh-per-tick instances hydrate the SAME stored pair, so the in-memory
     * flag alone left concurrent processes free to double-POST the one-time
     * refresh token. Every owner section now also holds an advisory flock on
     * a per-account lock file ({@see self::acquireProcessRefreshLock()});
     * contention refuses the exchange (deferred, never blocking) exactly as
     * the synchronous re-entry arm does.
     */
    private bool $refreshInProgress = false;

    /**
     * Channel used as the coroutine await primitive for the single-flight gate.
     * Lazily created only when actually running inside a coroutine; it carries
     * no payload (signalling only) and is recreated per refresh cycle so a
     * failed refresh never wedges the next one.
     *
     * Typed against the Swoole class (PG-003, review trakt srphp #17): class
     * types resolve lazily, so the declaration is legal even where ext-swoole
     * is absent, and PHP then enforces it at every assignment.
     */
    private ?\Swoole\Coroutine\Channel $refreshLock = null;

    /**
     * Last credential-bearing storage payload whose write FAILED.
     *
     * phlix-trakt-004: a dropped rotate-persist is not a cosmetic miss —
     * storage still holds the pair Trakt has already consumed, so the next
     * boot would resurrect a dead credential. The payload is parked here
     * and retried by the next persist path that reaches a writer; while it
     * is set the plugin knows its rotated tokens are NOT durably stored.
     *
     * @var array<string, mixed>|null
     */
    private ?array $pendingPersist = null;

    /**
     * Whether the STORED form of the tokens (as observed at hydrate, or
     * written by the last successful persist) is encrypted.
     *
     * phlix-trakt-015: kept separate from cipher availability — a
     * configured cipher says nothing about rows already at rest, and both
     * the SPA `token_encrypted` flag and the plaintext-downgrade gate in
     * persistSettings() need the storage truth, not the posture.
     */
    private bool $storedTokensEncrypted = false;

    /**
     * The three-way {@see TraktSettings::STORAGE_FORM_*} verdict behind
     * {@see $storedTokensEncrypted} (trakt-049, S-trakt-045). The boolean
     * answers "does the row claim encryption?" — enough for the refuse gate,
     * never enough for the SPA: a foreign envelope and a bare provenance
     * stamp both claim encryption the plugin cannot open, and the form is
     * what tells those apart from an ordinary v1: row.
     */
    private string $storedTokenForm = TraktSettings::STORAGE_FORM_PLAIN;

    /**
     * Explicit lock-file override (constructor seam, phlix-trakt-004
     * S-trakt-04b). Null on the production path — the real posture resolves
     * env tier then identity default in {@see self::resolveTokenLockPath()}.
     */
    private ?string $processLockPath = null;

    /**
     * Await budget (milliseconds) for the single-flight coroutine wait —
     * resolved by the constructor from {@see self::REFRESH_AWAIT_TIMEOUT_MS}
     * unless the test/operator seam overrides it (S-trakt-05b).
     */
    private int $refreshAwaitBudgetMs;

    /**
     * Open handle holding the cross-process token-exchange lock for the
     * duration of an owner section; null when this instance holds nothing.
     *
     * The lock (advisory flock, {@see self::acquireProcessRefreshLock()})
     * serializes the OAuth exchange across every process of the install that
     * hydrates the same stored credential — the cross-process half of the
     * phlix-trakt-004 single-flight law the in-memory gate cannot reach.
     *
     * @var resource|null
     */
    private $refreshProcessLock = null;

    /**
     * Whether the "writer binds no reader" degrade note has been logged.
     *
     * @see self::persistSettings() — S-trakt-04c stale-aware custody law.
     */
    private bool $readSeamNoted = false;

    /**
     * Monotonic millisecond instant until which token-refresh attempts are
     * deferred after a failure (phlix-trakt-012, S-trakt-05).
     *
     * Zero means unarmed. Arm on a failed exchange, clear on a successful
     * one; while armed, playback dispatch takes the fast-false path and
     * never pays the synchronous stall. Monotonic on purpose: wall-clock
     * jumps must not extend or skip the cooldown window.
     */
    private int $refreshCooldownUntilMs = 0;

    /**
     * One-shot scrobble timer ids => live fired-markers.
     *
     * phlix-trakt-036 (S-trakt-05): the ids used to be discarded, so
     * scrobbles armed in the same tick as a disable still fired AFTER
     * onDisable had torn the plugin down. Each entry is a by-ref slot the
     * timer callback flips true when it runs; onDisable cancels the ids
     * whose marker is still false.
     *
     * trakt-025 (S-trakt-024): the array is bounded by the age-sweep
     * {@see self::sweepScrobbleTimerMarkers()}, run on every arm from
     * {@see self::scheduleScrobbleTask()}: fired entries drop out at the
     * next arm, and abandoned entries (ids whose callback never ran) are
     * pruned once older than {@see self::SCROBBLE_MARKER_MAX_AGE_MS}.
     * Before that sweep existed the docblock promised a "next sweep" that
     * was never implemented, and a resident worker accumulated one slot
     * per scrobble for the life of the process.
     *
     * @var array<int, bool>
     */
    private array $scrobbleTimerMarkers = [];

    /**
     * Arm instants (monotonic milliseconds) for the ids retained in
     * {@see self::$scrobbleTimerMarkers} — the age the sweep prunes by.
     *
     * trakt-025 (S-trakt-024): kept in lockstep with the marker map; every
     * path that adds or removes an id touches both arrays.
     *
     * @var array<int, int>
     */
    private array $scrobbleTimerArmedAtMs = [];

    /**
     * trakt-063 (S-trakt-052): pending scrobble payloads coalesced per
     * (user, item) key.
     *
     * Every playback event used to arm its OWN one-shot, so a burst inside
     * one loop tick — a pause queued, then a stop — POSTed every captured
     * state in registration order: a scrobble whose position had already
     * been superseded still reached Trakt next to the newer state, and each
     * stale leg burned rate-limit budget for nothing. The queue now holds
     * ONE entry per {@see self::scrobbleCoalesceKey()} pair: a fresh event
     * REPLACES the pending payload (last-write-wins) and rides the
     * already-armed one-shot, which reads the CURRENT entry when it fires.
     * Presence of a key means an arm is pending for it — the fire consumes
     * the entry, and the inline (no-loop) fallback consumes it on the spot.
     * Distinct (user, item) keys never coalesce against each other.
     *
     * @var array<string, PendingScrobble>
     */
    private array $pendingScrobbles = [];

    /** Disables all scrobbling and sync when false. */
    private bool $enabled = false;

    /** User-specific settings (tokens, username, prefs). */
    private TraktSettings $settings;

    /**
     * The verbatim array last passed to {@see self::configure()}, or null
     * when configure() has never run. Kept so {@see self::onEnable()} can
     * re-hydrate the settings once the token cipher is resolved: the host
     * loader delivers configure() first, while the cipher only arrives in
     * onEnable() (PG-126, review trakt__srphp #2 [Major]).
     *
     * @var array<string, mixed>|null
     */
    private ?array $configuredSettings = null;

    /**
     * @param TraktSettings|null $settings Initial settings (loaded from DB on enable)
     * @param LoggerInterface|null $logger Optional PSR-3 logger
     * @param TraktApi|null $api Pre-built API client (test seam; production builds it in onEnable())
     * @param TraktSettingsRepository|null $settingsRepository Persistence writer for rotated tokens
     *                                     (test seam; production resolves it from the container)
     * @param TokenCipher|null $tokenCipher Cipher used to encrypt tokens at rest
     *                                     (test seam; production resolves it from the container)
     * @param string|null $processLockPath Explicit cross-process exchange lock file
     *                                     (test/operator seam; null resolves env tier
     *                                     then the identity default — phlix-trakt-004)
     * @param int|null $refreshAwaitBudgetMs Await budget override in milliseconds for
     *                                     the single-flight coroutine wait (test seam;
     *                                     null uses {@see self::REFRESH_AWAIT_TIMEOUT_MS}
     *                                     — S-trakt-05b)
     */
    public function __construct(
        ?TraktSettings $settings = null,
        ?LoggerInterface $logger = null,
        ?TraktApi $api = null,
        ?TraktSettingsRepository $settingsRepository = null,
        ?TokenCipher $tokenCipher = null,
        ?string $processLockPath = null,
        ?int $refreshAwaitBudgetMs = null,
    ) {
        if ($refreshAwaitBudgetMs !== null && $refreshAwaitBudgetMs < 1) {
            throw new \InvalidArgumentException(
                'Trakt plugin: refresh await budget must be a positive number of milliseconds'
            );
        }

        $this->settings = $settings ?? new TraktSettings();
        $this->logger = $logger ?? new NullLogger();
        $this->api = $api;
        $this->settingsRepository = $settingsRepository;
        $this->tokenCipher = $tokenCipher;
        $this->processLockPath = $processLockPath;
        $this->refreshAwaitBudgetMs = $refreshAwaitBudgetMs ?? self::REFRESH_AWAIT_TIMEOUT_MS;
        // TRK-4: constructor settings are the stored state ("loaded from DB").
        $this->storedLinked = self::carriesToken($this->settings->accessToken, $this->settings->refreshToken);
    }

    /**
     * Configure the plugin from a settings array (persisted in the DB
     * by the plugin loader and passed back on enable).
     *
     * The verbatim array is retained for re-hydration once onEnable() has
     * resolved the token cipher (PG-126 — the host delivers configure()
     * BEFORE onEnable(), so this first pass may run cipher-less; see
     * {@see self::onEnable()}).
     *
     * When the host re-delivers settings to a resident (already-enabled)
     * plugin and the `sync_interval_minutes` cadence moved, the periodic
     * timer is cancelled and re-armed here so the new interval takes
     * effect live, without a restart (S-trakt-14). Before
     * onEnable() has run there is no cached container and nothing to
     * re-arm — the boot pass just stages settings for onEnable().
     *
     * @param array<string, mixed> $settings Key-value settings from plugins.settings_json
     *
     * @return void
     *
     * @since 1.1.0
     */
    public function configure(array $settings): void
    {
        // Capture the pre-hydration arming state — cadence AND the three-field
        // gate schedulePeriodicSync() checks — so a live re-save below can
        // detect what actually moved (S-trakt-14).
        $previousMinutes = $this->settings->syncIntervalMinutes;
        $previousGate = $this->enabled
            && $this->settings->isConfigured()
            && $this->settings->syncEnabled;

        $this->configuredSettings = $settings;
        $this->hydrateSettings($settings);
        $this->enabled = ($settings['enabled'] ?? false) === true;

        $gate = $this->enabled
            && $this->settings->isConfigured()
            && $this->settings->syncEnabled;

        // Local capture so the null-guard survives phpstan's property-
        // narrowing invalidation across the cancel/schedule calls below.
        $armContainer = $this->armContainer;

        // Live re-arm: a settings save while the plugin is resident must make
        // the new state real without waiting for a restart. Guarded on
        // armContainer (null before onEnable(), so the PG-126 boot-order pass
        // arms nothing early) and on the cadence or the arming gate actually
        // moving, so an unrelated field save never churns a live timer.
        // Cancel-first: a gate-off save tears the old timer down (fixing the
        // pre-existing "disabled keeps pulling" half that relied on per-tick
        // self-gating), a gate-on save can bring it back without a restart,
        // and a cadence change takes effect immediately.
        if (
            $armContainer !== null
            && ($this->settings->syncIntervalMinutes !== $previousMinutes || $gate !== $previousGate)
        ) {
            $this->cancelPeriodicSyncTimer();
            $this->schedulePeriodicSync($armContainer);
        }
    }

    /**
     * Hydrate {@see $settings} from a configure()-shaped array, decrypting
     * the token fields through the currently resolved cipher (if any).
     *
     * Split out of {@see self::configure()} so onEnable() can re-run the
     * SAME hydration after the cipher is resolved without re-applying the
     * master switch (PG-126, review trakt__srphp #2 [Major]).
     *
     * Decrypt tokens on the way in when a cipher is available (they are
     * written encrypted by persistSettings()). When no cipher is present
     * an ENVELOPE-MARKED token field is dropped to null with its expiry
     * (PG-131 one-unit law) — a sealed envelope is not a bearer token
     * (S-trakt-014, finding trakt-014); an unmarked value stays legacy
     * plaintext and passes through, so upgrades load correctly either
     * way — and a re-hydration is idempotent for plaintext either
     * direction.
     *
     * S-trakt-053 (finding trakt-064): when a re-delivered document carries
     * NO token while this instance still holds one, that is the unlink
     * signal and the dropped credential rides a best-effort upstream
     * revoke — see {@see self::revokeAfterUnlink()}. This delivery edge is
     * correct but NOT reachable on the shipped host, which stores settings
     * without re-delivering them to the resident plugin (finding
     * trakt-021); the production-reachable twin is the read-seam detection
     * in {@see self::revokeIfStorageCleared()}, consulted from every
     * credential-bearing path via {@see self::ensureFreshToken()}.
     *
     * @param array<string, mixed> $settings Key-value settings array
     *
     * @return void
     */
    private function hydrateSettings(array $settings): void
    {
        // TRK-4: judge "already linked" from the STORED fields themselves,
        // before (and independently of) decryption — an envelope that fails
        // to open is still a stored link, not a new one.
        $this->storedLinked = self::carriesToken($settings['access_token'] ?? null, $settings['refresh_token'] ?? null);

        // S-trakt-053: capture the credential this generation is about to
        // lose BEFORE the overwrite below — once hydration completes, the
        // only copy of the token bytes is this snapshot. The unlink test is
        // "we held a credential, the new stored document carries none"; a
        // decrypt-failure degrade does NOT qualify (its stored document
        // still carries the envelope — that is a custody failure, not an
        // unlink, and an unopenable envelope could not be revoked anyway).
        $wasHoldingCredential = self::carriesToken($this->settings->accessToken, $this->settings->refreshToken);
        $droppedCredential = $this->settings;
        $unlinkedNow = $wasHoldingCredential && !$this->storedLinked;

        // S-trakt-04 (phlix-trakt-015): the SPA's `token_encrypted` and the
        // plaintext-downgrade gate in persistSettings() both read the
        // STORED form — envelopes at rest stay envelopes regardless of
        // what the current cipher configuration can decrypt.
        // trakt-049 (S-trakt-045): the stored form is now a three-way verdict,
        // and a foreign envelope or a bare provenance stamp claims encryption
        // just as a v1: leg does — both keep the SPA honest and both trip the
        // refuse-re-persist gate, which used to go blind on exactly those rows.
        $storedForm = TraktSettings::storageFormOf($settings);
        $this->storedTokenForm = $storedForm;
        $this->storedTokensEncrypted = $storedForm !== TraktSettings::STORAGE_FORM_PLAIN;
        $this->reportEncryptedFormBlindSpot($settings, $storedForm);

        try {
            $this->settings = TraktSettings::fromArray($settings, $this->tokenCipher);
        } catch (TokenDecryptionFailedException $e) {
            // M-TRAKT-20 (srphp m12): a stored envelope we cannot open is a
            // custody failure, not a token. Degrade to UNCONNECTED — sync/
            // scrobble prefs survive, tokens are dropped so hasTokens() is
            // false and the reconnect gate asks for a fresh link — and be
            // loud about it (silent verbatim pass-through used to loop
            // 'v1:...' as a Bearer token through 400/401s forever).
            $this->logger->error(
                'Trakt plugin: stored tokens could not be decrypted (key rotation or corruption); re-link required',
                ['error' => $e->getMessage()]
            );
            $fallback = TraktSettings::fromArray($settings, null);
            // PG-131: the UNCONNECTED projection through the wither — the
            // three token fields drop as one unit (see withTokenPair(): it
            // carries the expiry alongside the pair), preferences ride
            // verbatim; the hand-rebuilt seven-field constructor this
            // replaces silently reset every field it forgot to copy.
            $this->settings = $fallback->withTokenPair(null, null, null);
        }

        // S-trakt-014 (finding trakt-014): the cipher-null twin of the
        // corruption arm above. Storage carries v1: envelopes but no cipher
        // resolved, so {@see TraktSettings::fromArray()} has already dropped
        // the pair — with no key to open it the envelope is a sealed
        // credential, never a bearer token. The silent pass-through used to
        // loop the literal 'v1:...' string through Authorization headers
        // forever, exactly the failure the decrypt law closes for a corrupt
        // envelope. The loud report does NOT live here: on the shipped host
        // the cipher resolves only inside onEnable() (PG-126), so a null
        // cipher at this point is the NORMAL boot shape, not a
        // misconfiguration — erroring here fired a false "re-link required"
        // alarm on every healthy start (review r1 major). The report lives in
        // {@see self::resolveTokenCipher()}, after resolution has actually
        // failed.

        // S-trakt-053: the local unlink is ALREADY done — hydration above
        // dropped the credential unconditionally — so this leg runs after
        // it and can never block or reverse it. Best-effort by law:
        // failure is logged, the unlink stands.
        if ($unlinkedNow) {
            $this->revokeAfterUnlink($droppedCredential);
        }
    }

    /**
     * Name, loudly, a stored document whose encrypted claim this plugin
     * cannot honour (trakt-049 + trakt-067, S-trakt-045).
     *
     * Two shapes reach here. A FOREIGN envelope (`v2:` — another version of
     * the scheme) is ciphertext no cipher bound in this package can open, and
     * the decrypt law has no branch for it: the pair simply is not usable
     * custody. A {@see TraktSettings::TOKEN_PROVENANCE_KEY} stamp whose token
     * fields now hold UNMARKED values is the substitution case: the row has
     * been through a cipher, so a legacy-shaped token sitting in it was
     * written by something else holding the shared settings column, and
     * {@see TraktSettings::fromArray()} refuses it. Both used to pass in
     * silence — the first because the form check only knew `v1:`, the second
     * because the pass-through arm had no provenance to consult.
     *
     * Runs only when a leg was actually refused, and never for the normal
     * cipher-less boot pass (the PG-126 shape, where the pair is dropped
     * quietly here and the alarm is raised by
     * {@see self::resolveTokenCipher()} once resolution has settled): an
     * envelope leg with no cipher is that case, not this one.
     *
     * @param array<string, mixed> $settings The raw stored settings document
     * @param string $storedForm The {@see TraktSettings::storageFormOf()} verdict
     *
     * @return void
     */
    private function reportEncryptedFormBlindSpot(array $settings, string $storedForm): void
    {
        if ($storedForm !== TraktSettings::STORAGE_FORM_ENCRYPTED_UNKNOWN) {
            return;
        }

        // PG-126 discipline: a cipher-null hydrate pass is the normal boot
        // shape, not a settled verdict — resolveTokenCipher() owns the
        // cipher-null report (its storageFormIsEncrypted check now sees the
        // stamped/foreign rows too). The re-hydration onEnable() runs after
        // resolution reaches here with the cipher bound; a row no cipher in
        // this package can honour is reported once, loudly, there.
        if ($this->tokenCipher === null) {
            return;
        }

        $access = $settings['access_token'] ?? null;
        $refresh = $settings['refresh_token'] ?? null;

        if (TraktSettings::isForeignEnvelope($access) || TraktSettings::isForeignEnvelope($refresh)) {
            $this->logger->error(
                'Trakt plugin: stored tokens carry an envelope shape this plugin cannot open (a foreign cipher'
                . ' version marker); the pair was dropped and re-link required (restore the cipher that wrote'
                . ' the row, or re-link to re-seal it under the current key)'
            );

            return;
        }

        $this->logger->error(
            'Trakt plugin: storage claims encrypted tokens but its token fields hold unmarked values; the'
            . ' substitution was refused and the pair dropped (the row has been through a cipher, so a'
            . ' legacy-shaped token written into it is not a pre-encryption credential — check what else'
            . ' writes plugins.settings_json, then re-link)'
        );
    }

    /**
     * Best-effort upstream revoke of a credential the plugin just lost on
     * unlink (S-trakt-053, finding trakt-064).
     *
     * Dropping local custody is not enough on a shared machine: Trakt keeps
     * a refresh token live until natural expiry (roughly 90 days), so an
     * unlinked install leaves a working grant upstream. This hands the
     * dropped credential to {@see TraktApi::revokeToken()} — which rides
     * the short-budget transport wired in {@see self::initApi()}
     * ({@see self::REVOKE_TIMEOUT_SEC}) — and swallows every outcome
     * except a log line: the local unlink has already happened and must
     * never be blocked, reversed, or re-raised by this leg. The token
     * itself is never echoed to the log.
     *
     * @param TraktSettings $dropped The settings generation that held the
     *                               credential, captured before hydration
     *                               overwrote it (decrypted in-memory form)
     *
     * @return void
     */
    private function revokeAfterUnlink(TraktSettings $dropped): void
    {
        // Trakt law: revoking the refresh token ends the whole grant (the
        // access token with it), so the refresh token is the preferred
        // subject; a half-link that only ever held an access token revokes
        // that instead.
        $token = $dropped->refreshToken;
        if ($token === null || $token === '') {
            $token = $dropped->accessToken;
        }
        if ($token === null || $token === '') {
            return;
        }

        if ($this->api === null) {
            $this->logger->warning(
                'Trakt plugin: unlink detected but no API client is available to revoke the grant;'
                . ' the credential stays live upstream until Trakt expiry (~90 days)'
            );
            return;
        }

        try {
            $this->api->revokeToken($token);
            $this->logger->info('Trakt plugin: unlink revoked the OAuth grant upstream');
        } catch (\Throwable $e) {
            // The whole point of best-effort: loud, bounded, non-blocking.
            // PG-144 is enforced at the client boundary (exception messages
            // carry bounded remote text only), and the message never names
            // the token.
            $this->logger->warning(
                'Trakt plugin: unlink revoke failed; the credential stays live upstream until Trakt expiry'
                . ' (~90 days) — revoking it from the Trakt account settings page is the manual remedy',
                ['error' => $e->getMessage()]
            );
        }
    }

    /**
     * Detect a host-side unlink through the READ SEAM (MAJOR-1 cure,
     * review d23oh r1 on S-trakt-053).
     *
     * The configure()-delivery edge in {@see self::hydrateSettings()} is
     * correct but unreachable on the shipped host: the host stores settings
     * without re-delivering them to the resident plugin (finding trakt-021;
     * README "Rate Limits and Scheduling"), so a Disconnect that clears the
     * stored token pair never re-enters configure() in the live process.
     * This method supplies the second edge: the plugin's own read seam,
     * which the custody paths already consult. It is production-reachable
     * only where a host has bound that seam: the shipped host binds neither
     * settings seam, so there the no-reader refusal below fails open and no
     * automated revoke runs after a Disconnect at all (README
     * "Unlinking, and what happens to the credential upstream").
     *
     * The edge is "this instance HOLDS a credential, and the CURRENT
     * observable stored document carries none while the baseline this
     * instance last observed DID". The byte-comparison discipline is the
     * same one {@see self::readAdvancedStoredDocument()} applies, and the
     * same refusals hold:
     *  - no reader bound / failed read (null) fails OPEN — a seam we cannot
     *    see through is not evidence of a clear;
     *  - an EMPTY observable document ([] = "no row") is NOT a clear
     *    (TraktSettingsReader contract): a fresh install or storage the
     *    plugin cannot see must never strand live credentials;
     *  - a tokenless BASELINE (this instance never observed a linked row)
     *    is not a clear either — our in-memory pair is a link whose write
     *    has not landed yet, not an orphan; revoking here would kill a
     *    credential the operator just minted because a persist flaked.
     *
     * When the edge fires: local custody drops INLINE (the operator's
     * Disconnect must stop scrobbling now, not on a timer — this is the
     * half MAJOR-1 names as the worst consequence), a parked credential
     * write is DISCARDED with an ERROR (the flush law mirrored: never
     * resurrect a credential storage has dropped), and the upstream revoke
     * rides the house one-shot deferral ({@see self::scheduleScrobbleTask()},
     * INFO-1 cure) so the bounded blocking-curl arm never stalls the caller
     * inline on the event loop.
     *
     * @return bool True when the clear was detected and handled — callers
     *              must treat the credential as gone (fail their leg loudly)
     *              rather than proceed with the pair hydration just dropped.
     */
    private function revokeIfStorageCleared(): bool
    {
        // Nothing held, nothing orphaned: the dominant case for every
        // unlinked or tokenless install, checked before any seam read.
        if (!self::carriesToken($this->settings->accessToken, $this->settings->refreshToken)) {
            return false;
        }

        // INFO-B (review d23oh r2): where the reader IS bound this costs one
        // storage read per credential use (playback event, sync tick), not
        // per rotation; an unbound install short-circuits to null below with
        // no I/O. Whoever funds the binding owns that trade.
        $stored = $this->readStoredDocument();
        if ($stored === null || $stored === []) {
            // Fail open: no reader, or "no observable row" — neither is a
            // clear (see docblock refusals).
            return false;
        }

        if (self::carriesToken($stored['access_token'] ?? null, $stored['refresh_token'] ?? null)) {
            // Storage still carries a credential — ours (no clear) or a
            // newer generation (adoption's job, not this method's).
            return false;
        }

        $baseline = is_array($this->configuredSettings) ? $this->configuredSettings : [];
        if (!self::carriesToken($baseline['access_token'] ?? null, $baseline['refresh_token'] ?? null)) {
            // This instance never observed a linked row; the in-memory pair
            // is an unlanded link, not an orphaned credential.
            return false;
        }

        // The clear is real. Drop local custody immediately and inline —
        // preferences ride along, the token triple goes as one unit
        // (PG-131 wither law).
        $dropped = $this->settings;
        $this->settings = $dropped->withTokenPair(null, null, null);
        $this->storedLinked = false;
        $this->storedTokenForm = TraktSettings::storageFormOf($stored);
        $this->storedTokensEncrypted = $this->storedTokenForm !== TraktSettings::STORAGE_FORM_PLAIN;
        $this->configuredSettings = $stored;

        if ($this->pendingPersist !== null) {
            $this->pendingPersist = null;
            $this->logger->error(
                'Trakt plugin: deferred credential write discarded; storage was cleared while the write was queued'
            );
        }

        $this->logger->warning(
            'Trakt plugin: storage no longer carries the credential this instance holds; local custody dropped'
            . ' (unlink detected through the read seam) — attempting upstream revoke'
        );

        // INFO-1 cure: the revoke is a bounded synchronous HTTP leg and the
        // detection runs on hot paths (playback credential gate, sync tick).
        // Arm it on the house one-shot so a black-holed upstream never
        // stalls the caller; inline when no loop exists (CLI, unit tests).
        $this->scheduleScrobbleTask(function () use ($dropped): void {
            $this->revokeAfterUnlink($dropped);
        });

        return true;
    }

    /**
     * Boot-safe "WIRE" step — MUST NOT perform blocking I/O.
     *
     * This is the safe half of the deliberate wire/connect split (plan_plugins
     * §2 F1(b)): onEnable only resolves host services from the container and
     * constructs cheap objects (the API client, the token cipher, the periodic
     * sync timer). It performs NO network calls, NO OAuth token exchange and NO
     * DB queries — the container resolves are object lookups, and the timer is
     * merely armed, not run. All actual network/token work ("CONNECT") is
     * deferred to first use inside the event handlers via
     * {@see TraktPlugin::ensureFreshToken()} (lazy refresh on the first scrobble)
     * and the timer tick. This is why the Trakt plugin is safe to activate at
     * worker boot where blocking-onEnable plugins (anidb/omdb/lastfm) are not.
     *
     * @param ContainerInterface $container Host PSR-11 container
     *
     * @return void
     *
     * @since 1.1.0
     */
    public function onEnable(ContainerInterface $container): void
    {
        $this->wireServices($container);

        // WIRE: arm the periodic Trakt→Phlix history sync timer. This only
        // schedules the tick; the CONNECT work (token refresh + HTTP pull) runs
        // later, inside runScheduledSync(), never here at boot. Arming is
        // host-lifecycle-only: the lazy self-wire in syncHistoryFromTrakt()
        // uses wireServices() and never reaches this line (TRK-1) — which is
        // also why armContainer is cached HERE and nowhere else (S-trakt-14).
        $this->armContainer = $container;
        $this->schedulePeriodicSync($container);
    }

    /**
     * Hydrate-only half of onEnable(): resolve host services, re-hydrate
     * settings with the cipher and build the API client. Arms NO timer, so a
     * transient per-tick instance can wire itself without leaking a
     * persistent periodic arm.
     *
     * @param ContainerInterface $container Host PSR-11 container
     *
     * @return void
     */
    private function wireServices(ContainerInterface $container): void
    {
        // --- WIRE: resolve host services (object lookups; no network/DB I/O) ---
        // TRK-18: every host-service lookup is guarded uniformly — a sparse
        // container degrades to a warning, onEnable never throws.
        if ($this->logger instanceof NullLogger) {
            try {
                $logger = $container->get(LoggerInterface::class);
                $this->logger = $logger instanceof LoggerInterface ? $logger : new NullLogger();
            } catch (\Throwable) {
                $this->logger = new NullLogger();
            }
        }

        try {
            $itemRepo = $container->get(ItemRepository::class);
            $this->itemRepository = $itemRepo instanceof ItemRepository ? $itemRepo : null;
        } catch (\Throwable $e) {
            $this->logger->warning('Trakt plugin: item repository unavailable; Trakt→Phlix sync will not function', [
                'error' => $e->getMessage(),
            ]);
            $this->itemRepository = null;
        }

        try {
            $watchHist = $container->get(WatchHistory::class);
            $this->watchHistory = $watchHist instanceof WatchHistory ? $watchHist : null;
        } catch (\Throwable $e) {
            $this->logger->warning('Trakt plugin: watch history unavailable; Trakt→Phlix sync will not function', [
                'error' => $e->getMessage(),
            ]);
            $this->watchHistory = null;
        }

        try {
            $db = $container->get(Connection::class);
            $this->db = $db instanceof Connection ? $db : null;
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Trakt plugin: database connection unavailable; Trakt→Phlix sync will not function',
                [
                    'error' => $e->getMessage(),
                ]
            );
            $this->db = null;
        }

        // phlix-trakt-003: resolve the admin overlay source BEFORE the cipher
        // fallback and initApi() below — both route through loadConfig(), and
        // the overlay must be in place for their reads to see admin-saved
        // credentials.
        $this->resolveAdminOverlay($container);

        $this->resolveSettingsRepository($container);
        $this->resolveTokenCipher($container);

        // PG-126 (review trakt__srphp #2 [Major]): the host's PluginLoader
        // delivers configure() BEFORE onEnable(), so the boot hydration ran
        // while $this->tokenCipher was still null and the at-rest envelopes
        // came through verbatim into memory. Re-run the SAME token hydration
        // now that the cipher exists. decrypt() passes values it does not
        // recognise as its own ciphertext through unchanged, so re-hydrating
        // plaintext (or a constructor-injected cipher that already decrypted)
        // is idempotent. When configure() never ran (services injected
        // directly — test seams), there is nothing to re-read and the
        // injected settings stay untouched. This runs BEFORE initApi() and
        // the timer arm because both gate on settings->isConfigured().
        if ($this->configuredSettings !== null) {
            $this->hydrateSettings($this->configuredSettings);
        }

        // PG-139 (review trakt__srphp m19) announced the custody gap at BOOT
        // only for LINKED installs; phlix-trakt-003 (S-trakt-003) makes the
        // announcement unconditional. The shipped host binds neither settings
        // seam anywhere, so "writer unbound" is the DEFAULT posture, not a
        // rare misconfiguration — and it is already a future incident for an
        // unlinked install: with no writer, plugin-side credential changes
        // never reach storage, rotation is refused (PG-139) and any link made
        // here dies when its credential ages out — Trakt refresh tokens
        // expire roughly 90 days after last use, silently. ERROR at boot,
        // linked or not; the linked wording stays verbatim (PG-139 pin).
        if ($this->settingsRepository === null) {
            if ($this->settings->hasTokens()) {
                $this->logger->error(
                    'Trakt plugin: linked account but no settings writer is bound; token rotation is disabled to'
                    . ' protect the credential (bind ' . TraktSettingsRepository::class
                    . ' or re-link after restoring it)'
                );
            } else {
                $this->logger->error(
                    'Trakt plugin: no settings writer is bound; plugin-side credential changes cannot persist,'
                    . ' rotation will be refused, and any link made here dies when its credential ages out'
                    . ' (Trakt refresh tokens expire ~90 days after last use) — bind'
                    . ' ' . TraktSettingsRepository::class . ' (ideally also ' . TraktSettingsReader::class
                    . ') in the host container'
                );
            }
        } elseif (!$this->settingsRepository instanceof TraktSettingsReader) {
            // S-trakt-003: the reader half gets a boot voice too. Before this
            // the writer-only posture was named only at the first persist
            // through such a writer — an install that never triggers a
            // plugin-side write never saw the note. Shares the persist path's
            // one-shot flag, so boot + first persist log it once per instance.
            if (!$this->readSeamNoted) {
                $this->readSeamNoted = true;
                $this->logger->warning(
                    'Trakt plugin: no settings reader bound; stale-aware custody protections inactive'
                );
            }
        }

        // WIRE: construct the API client only (no auth exchange, no request).
        $this->initApi();
    }

    /**
     * Resolve the optional admin settings store used for the operator-config
     * OVERLAY tier (phlix-trakt-003).
     *
     * Mirrors the plugin's existing optional-service pattern (sparse
     * container → degrade to null with a warning, onEnable never throws).
     * Unlike {@see self::resolveSyncStateStore()} — which demands the full
     * read/write contract for scheduler bookkeeping — this leg is read-only:
     * config resolution needs getOverride() alone, so a store missing the
     * write leg still supplies admin-saved credentials rather than silently
     * reverting the plugin to the inert file-only path.
     *
     * @param ContainerInterface $container Host PSR-11 container
     *
     * @return void
     */
    private function resolveAdminOverlay(ContainerInterface $container): void
    {
        if ($this->adminOverlay !== null) {
            return;
        }

        try {
            if ($container->has(SettingsRepository::class) !== true) {
                return;
            }

            $store = $container->get(SettingsRepository::class);

            if ($store instanceof SettingsRepository && method_exists($store, 'getOverride')) {
                $this->adminOverlay = $store;
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Trakt plugin: admin settings store unavailable; operator config resolves from file/env tiers only',
                ['error' => $e->getMessage()]
            );
            $this->adminOverlay = null;
        }
    }

    /**
     * Resolve the optional settings-persistence writer from the container.
     *
     * Mirrors the plugin's existing optional-service pattern: the host is not
     * required to bind a {@see TraktSettingsRepository}. When it is missing we
     * leave the writer null rather than hard-failing — but it is no longer a
     * silent degradation for a LINKED account: PG-139 made the absent writer
     * a hard precondition of token rotation (the exchange is refused before
     * it can strand a one-time credential), announced at boot and at persist
     * time with ERROR-level lines.
     *
     * @param ContainerInterface $container Host PSR-11 container
     *
     * @return void
     */
    private function resolveSettingsRepository(ContainerInterface $container): void
    {
        if ($this->settingsRepository !== null) {
            return;
        }

        try {
            if ($container->has(TraktSettingsRepository::class) === true) {
                $repo = $container->get(TraktSettingsRepository::class);
                $this->settingsRepository = $repo instanceof TraktSettingsRepository ? $repo : null;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Trakt plugin: settings repository unavailable; rotated tokens will not persist', [
                'error' => $e->getMessage(),
            ]);
            $this->settingsRepository = null;
        }
    }

    /**
     * Resolve the optional token cipher used to encrypt OAuth tokens at rest.
     *
     * Mirrors the optional-service pattern used for the settings repository:
     * the host is not required to bind a {@see TokenCipher}. Resolution order:
     *  1. A {@see TokenCipher} bound in the container (host override), else
     *  2. a {@see SodiumTokenCipher} built from the `token_encryption_key`
     *     entry of the plugin config.
     * When neither yields a cipher we leave it null rather than hard-failing
     * the enable: {@see TraktPlugin::persistSettings()} then keeps storing a
     * PRE-EXISTING link as-is (with a warning) but refuses the first persist
     * of a newly linked account (TRK-4).
     *
     * @param ContainerInterface $container Host PSR-11 container
     *
     * @return void
     */
    private function resolveTokenCipher(ContainerInterface $container): void
    {
        if ($this->tokenCipher !== null) {
            return;
        }

        try {
            if ($container->has(TokenCipher::class) === true) {
                $cipher = $container->get(TokenCipher::class);
                if ($cipher instanceof TokenCipher) {
                    $this->tokenCipher = $cipher;
                    return;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Trakt plugin: token cipher unavailable; tokens may be stored unencrypted',
                ['error' => $e->getMessage()]
            );
        }

        // Fall back to a libsodium cipher built from the host config key.
        $config = $this->loadConfig();
        $this->tokenCipher = SodiumTokenCipher::fromConfig($config['token_encryption_key'] ?? null);

        if ($this->tokenCipher === null) {
            // S-trakt-014 (finding trakt-014, review r1 major): the cipher-null
            // drop consequence lives HERE, not in hydrateSettings() — this is
            // the first point at which "no cipher" is a settled verdict rather
            // than the normal pre-resolution boot shape. Storage carrying v1:
            // envelopes with no key to open them means hydration has dropped
            // the pair: a sealed credential, never a bearer token. Loud, and
            // naming the real remedy.
            if (
                $this->configuredSettings !== null
                && TraktSettings::storageFormIsEncrypted($this->configuredSettings)
            ) {
                $this->logger->error(
                    'Trakt plugin: stored tokens are encrypted but no token cipher is available; the pair was'
                    . ' dropped and re-link required (configure token_encryption_key or bind '
                    . TokenCipher::class . ' to read the stored ciphertext)'
                );
                return;
            }

            $this->logger->warning(
                'Trakt plugin: no token encryption key; an existing link keeps storing OAuth tokens unencrypted'
                . ' and a NEW link will be refused until a key is configured'
                . ' (set TRAKT_TOKEN_ENCRYPTION_KEY, the token_encryption_key config entry,'
                . ' or bind a TokenCipher implementation)'
            );
        }
    }

    /**
     * Stop background work on disable.
     *
     * Cancels the periodic-sync Workerman timer (the one resource this plugin
     * arms) and drops the lazily-built repository collaborators. The cached
     * arm container is dropped too: re-arming from configure() is only ever
     * legitimate after a fresh onEnable(), never against a stale disabled
     * lifecycle (S-trakt-14). The
     * constructor-injected services ({@see self::$api}, {@see self::$settings},
     * the token cipher and the settings repository) and the container-resolved
     * {@see self::$db} intentionally survive: they are stateless per call and hold no
     * per-enable resources, and the host may re-enable this instance without
     * rebuilding it — dropping them would make re-enable fail.
     *
     * @return void
     *
     * @since 1.1.0
     */
    public function onDisable(): void
    {
        $this->cancelPeriodicSyncTimer();
        // phlix-trakt-036 (S-trakt-05): one-shot scrobbles armed in this
        // tick must die with the plugin, not fire against torn-down state.
        $this->cancelPendingScrobbleTimers();
        $this->armContainer = null;
        $this->itemRepository = null;
        $this->watchHistory = null;
    }

    /**
     * Run a Trakt→Phlix watched-history pull for the given profile.
     *
     * On-demand entry point for the resident-worker pull-sync Timer armed in
     * the host's `start.php`. It mirrors the push path {@see self::syncToTrakt()}:
     * it builds a {@see TraktHistorySync} from the plugin's current
     * (DB-persisted) settings + collaborators and delegates the actual
     * reconciliation to {@see TraktHistorySync::syncTraktToPhlix()} — this method
     * adds no reconciliation logic of its own (resume positions and pagination
     * live inside the sync). It owns the credential lifecycle: the pull
     * proactively rotates an expired token through the single-flight gate and
     * treats a server-side 401 as "one gated refresh then one re-pull"
     * ({@see self::pullHistoryWithAuthRecovery()}). After the pull it drains
     * the replay journal (phlix-trakt-006): in a coordinated install the
     * shared ledger can suppress this process' timer arm entirely, so this
     * on-demand entry is the only cadence that ever runs inside it.
     *
     * Each tick the resident server resolves a fresh entry instance — a new
     * TraktPlugin object — which applies the persisted settings but does not
     * call {@see self::onEnable()}. This method therefore wires its runtime
     * collaborators itself (idempotently) when they are missing, via the
     * hydrate-only wireServices() (no timer arm). That method only resolves
     * container services and builds the (boot-safe, no-I/O) API client, so
     * it is safe to call here on the sync cadence — it performs no blocking
     * network or token work.
     *
     * @param \Psr\Container\ContainerInterface $container Host container for
     *     collaborator lookup.
     * @param string|null $profileId Profile to reconcile history into. Null
     *     (the default) resolves the sync row from the link binding via
     *     {@see self::resolveSyncProfileId()} — the owner's own profile when
     *     the link is BOUND, {@see self::DEFAULT_PROFILE_ID} only when truly
     *     unbound (S-trakt-012, finding trakt-022); an explicit caller-
     *     supplied profile is still honored verbatim.
     *
     * @return int Number of local history entries written (0 when not
     *     configured/enabled, two-way sync is disabled, or the credential
     *     could not be made usable).
     *
     * @since 1.5.0
     */
    public function syncHistoryFromTrakt(
        \Psr\Container\ContainerInterface $container,
        ?string $profileId = null,
    ): int {
        if ($this->api === null || $this->watchHistory === null || $this->db === null) {
            $this->wireServices($container);
        }

        if (!$this->isConfigured() || !$this->settings->syncEnabled) {
            return 0;
        }

        // Defensive: onEnable() leaves these null when operator credentials are
        // absent (initApi() no-ops) or a container binding is missing. Without
        // them a TraktHistorySync cannot be built, so skip this cycle.
        if ($this->api === null || $this->watchHistory === null || $this->db === null) {
            return 0;
        }

        $synced = $this->pullHistoryWithAuthRecovery(
            $profileId ?? $this->resolveSyncProfileId()
        );

        // phlix-trakt-006: drain the replay journal here too. In a
        // coordinated install the shared ledger can suppress this process'
        // timer arm entirely (schedulePeriodicSync), so the host's
        // resident-worker on-demand pull is the only cadence that ever runs
        // inside it — without this drain, completions journaled by this
        // process' own stop events would never replay until the next enable.
        $this->replayPushJournal();

        // S-trakt-015 (finding trakt-015): null is the skip signal (limiter
        // window, dead credential, failed or insufficient refresh). The
        // public int contract of this entry reports "nothing synced" for a
        // skip, so the null folds back to 0 here — only the scheduled tick
        // distinguishes skip from a zero-row completion (for the ledger).
        return $synced ?? 0;
    }

    /**
     * Return the event subscriptions for this plugin.
     *
     * @return array<class-string, string|callable>
     *
     * @since 1.1.0
     */
    public function subscribedEvents(): array
    {
        return [
            PlaybackStarted::class => 'onPlaybackStarted',
            PlaybackStopped::class => 'onPlaybackStopped',
            PlaybackPaused::class => 'onPlaybackPaused',
            PlaybackResumed::class => 'onPlaybackResumed',
        ];
    }

    /**
     * Handle playback start — submit scrobble start to Trakt.
     *
     * The scrobble goes to the installation's single connected Trakt
     * account. The optional `linked_user_id` owner binding (shipped
     * mitigation for finding phlix-trakt-010) is consulted here: when the
     * link is bound, a playback event raised by any other Phlix user is
     * refused loudly — no scrobble is scheduled, and on stop no completion
     * is pushed to Phlix history. When the binding is unset the disclosed
     * legacy mode stands: every user's playback reports under that one
     * account (README.md "History and multi-user limitations"). The
     * stop/pause/resume handlers apply the same gate.
     *
     * @param PlaybackStarted $event The playback started event
     *
     * @return void
     *
     * @since 1.1.0
     */
    public function onPlaybackStarted(PlaybackStarted $event): void
    {
        if ($this->isConfigured() === false) {
            return;
        }

        if (!$this->settings->scrobbleEnabled) {
            $this->logger->debug('Trakt plugin: scrobble disabled, skipping start');
            return;
        }

        if (!$this->playbackEventAllowedForLink($event->userId)) {
            return;
        }

        $mediaItem = $this->findMediaItem($event->mediaItemId);
        if ($mediaItem === null) {
            $this->logger->debug('Trakt plugin: media item not found', [
                'media_item_id' => $event->mediaItemId,
            ]);
            return;
        }

        $progressPercent = $this->computeProgressPercent($mediaItem, $event->positionTicks);

        // B5: Ensure token is fresh BEFORE scheduling async call.
        // Token refresh is synchronous but fast (single HTTP round-trip to Trakt).
        // The actual scrobble HTTP call is deferred to avoid blocking the worker.
        //
        // PG-132: the bool IS the answer. When the token is expired and the
        // refresh fails, a scrobble now is a doomed round-trip on a
        // credential we just PROVED dead — skip the leg loudly, the same law
        // pullHistoryWithAuthRecovery() has always applied to the scheduled
        // sync. (The parent discarded this result at all four handlers.)
        if (!$this->playbackCredentialUsable()) {
            $this->logger->warning(
                'Trakt plugin: scrobble start skipped; expired access token and refresh failed'
                . ' (manual re-authorization required)'
            );

            return;
        }

        $accessToken = $this->settings->accessToken ?? '';

        /** @var TraktApi $api */
        $api = $this->api;

        // B5: Non-blocking async scrobble via a ONE-SHOT Workerman timer arm
        // (see scheduleScrobbleTask()). Scheduled on the next event-loop tick so
        // the worker returns to its loop immediately; runs synchronously when no
        // Workerman timer environment is available (e.g. CLI, unit tests).
        $this->scheduleScrobble(
            'start',
            $mediaItem,
            $progressPercent,
            $accessToken,
            $api,
            $event->userId,
            $event->mediaItemId
        );
    }

    /**
     * Handle playback stop — submit scrobble stop to Trakt.
     *
     * Also triggers Phlix→Trakt sync if the item reached ≥ 90% completion.
     * The `linked_user_id` owner gate (see
     * {@see self::onPlaybackStarted()}) covers both legs: a refused event
     * neither scrobbles nor pushes a completion.
     *
     * phlix-trakt-011 (S-trakt-011): dispatch itself performs NO HTTP. The
     * credential leg, the stop scrobble and the ≥90% completion push all ride
     * ONE one-shot timer arm (the house scrobble deferral, see
     * {@see self::scheduleScrobbleTask()}), so the worker returns to its event
     * loop on the local work alone. Before this, a refresh due at the worst
     * moment stalled the request worker ~16s inside the handler, and a
     * reachedEnd push stacked another ~15s on top of it.
     *
     * @param PlaybackStopped $event The playback stopped event
     *
     * @return void
     *
     * @since 1.1.0
     */
    public function onPlaybackStopped(PlaybackStopped $event): void
    {
        if (!$this->isConfigured()) {
            return;
        }

        if (!$this->settings->scrobbleEnabled) {
            return;
        }

        if (!$this->playbackEventAllowedForLink($event->userId)) {
            return;
        }

        $mediaItem = $this->findMediaItem($event->mediaItemId);
        if ($mediaItem === null) {
            $this->logger->debug('Trakt plugin: media item not found on stop', [
                'media_item_id' => $event->mediaItemId,
            ]);
            return;
        }

        $progressPercent = $this->computeProgressPercent($mediaItem, $event->finalPositionTicks);

        /** @var TraktApi $api */
        $api = $this->api;

        // B5 + trakt-011: every network leg of a stop rides the one-shot arm.
        $this->scheduleStopDispatch(
            $mediaItem,
            $event->mediaItemId,
            $progressPercent,
            $api,
            $event->reachedEnd,
            $event->userId
        );
    }

    /**
     * Arm the stop legs — credential check, scrobble, completion push — ONCE.
     *
     * Same one-shot contract as {@see self::scheduleScrobble()} (see
     * {@see self::scheduleScrobbleTask()}), but the stop path cannot reuse
     * that helper's executor: its credential leg must gate the scrobble AND
     * the push from inside the timer, and the access token the scrobble
     * POSTs must be read AFTER a deferred refresh rotated it rather than
     * being captured at dispatch time. trakt-063 (S-trakt-052): the stop
     * rides the same per-(user, item) coalescing queue — a stop replacing a
     * pending pause takes over the armed one-shot, and at fire time the
     * stop kind runs the full stop ceremony, not the bare scrobble.
     *
     * @param MediaItem $mediaItem Media item being played
     * @param string $mediaItemId Media item ID carried by the event
     * @param float $progressPercent Playback progress as a percentage (0-100)
     * @param TraktApi $api Trakt API client
     * @param bool $reachedEnd Whether playback ran to the end of the item
     * @param string $userId Phlix user id the event carries (queue key)
     *
     * @return void
     */
    private function scheduleStopDispatch(
        MediaItem $mediaItem,
        string $mediaItemId,
        float $progressPercent,
        TraktApi $api,
        bool $reachedEnd,
        string $userId
    ): void {
        $this->enqueueScrobble([
            'kind' => 'stop',
            'action' => 'stop',
            'mediaItem' => $mediaItem,
            'mediaItemId' => $mediaItemId,
            'progressPercent' => $progressPercent,
            // Deliberately unused by the stop executor: the token is read
            // from the live settings inside the arm (see the docblock).
            'accessToken' => '',
            'api' => $api,
            'reachedEnd' => $reachedEnd,
        ], self::scrobbleCoalesceKey($userId, $mediaItemId));
    }

    /**
     * trakt-011: Execute the stop legs (called inside the timer callback).
     *
     * B5: Ensure token is fresh BEFORE the scrobble leg. PG-132: a credential
     * just PROVED dead must not be grinded — the legs are skipped loudly when
     * the refresh cannot recover it. The early return foregoes the reachedEnd
     * history push as well: that push would meet the very same 401 from
     * Trakt, so the law covers both legs of a stopped playback. The phlix-
     * trakt-012 refresh cooldown still answers a fast false here, so a dead-
     * credential storm cannot multiply blocked exchanges on the loop.
     *
     * The push rides the SAME arm and runs after the scrobble, so the two
     * legs of one stop can never interleave (trakt-016 chains on that
     * ordering).
     *
     * @param MediaItem $mediaItem Media item being played
     * @param string $mediaItemId Media item ID carried by the event
     * @param float $progressPercent Playback progress as a percentage (0-100)
     * @param TraktApi $api Trakt API client
     * @param bool $reachedEnd Whether playback ran to the end of the item
     *
     * @return void
     */
    private function executeStopDispatch(
        MediaItem $mediaItem,
        string $mediaItemId,
        float $progressPercent,
        TraktApi $api,
        bool $reachedEnd
    ): void {
        if (!$this->playbackCredentialUsable()) {
            $this->logger->warning(
                'Trakt plugin: scrobble stop skipped; expired access token and refresh failed'
                . ' (manual re-authorization required)'
            );

            return;
        }

        $accessToken = $this->settings->accessToken ?? '';

        $this->executeScrobble('stop', $mediaItem, $progressPercent, $accessToken, $api);

        if ($reachedEnd && $this->watchHistory !== null) {
            $this->syncToTrakt($mediaItemId);
        }
    }

    /**
     * Handle playback pause — submit scrobble pause to Trakt.
     *
     * B6: Trakt's 3-state scrobble model supports pause; this mirrors the
     * start handler but calls scrobblePause() instead.
     *
     * @param PlaybackPaused $event The playback paused event
     *
     * @return void
     *
     * @since 1.1.0
     */
    public function onPlaybackPaused(PlaybackPaused $event): void
    {
        if (!$this->isConfigured() || !$this->settings->scrobbleEnabled) {
            return;
        }

        if (!$this->playbackEventAllowedForLink($event->userId)) {
            return;
        }

        $mediaItem = $this->findMediaItem($event->mediaItemId);
        if ($mediaItem === null) {
            $this->logger->debug('Trakt plugin: media item not found on pause', [
                'media_item_id' => $event->mediaItemId,
            ]);
            return;
        }

        $progressPercent = $this->computeProgressPercent($mediaItem, $event->positionTicks);

        // PG-132: dead credential = doomed round-trip; skip the leg loudly.
        if (!$this->playbackCredentialUsable()) {
            $this->logger->warning(
                'Trakt plugin: scrobble pause skipped; expired access token and refresh failed'
                . ' (manual re-authorization required)'
            );

            return;
        }

        $accessToken = $this->settings->accessToken ?? '';

        /** @var TraktApi $api */
        $api = $this->api;

        $this->scheduleScrobble(
            'pause',
            $mediaItem,
            $progressPercent,
            $accessToken,
            $api,
            $event->userId,
            $event->mediaItemId
        );
    }

    /**
     * Handle playback resume — submit scrobble start to Trakt.
     *
     * B6: Trakt's 3-state scrobble model uses "start" to resume after a pause.
     * This mirrors the start handler exactly.
     *
     * @param PlaybackResumed $event The playback resumed event
     *
     * @return void
     *
     * @since 1.1.0
     */
    public function onPlaybackResumed(PlaybackResumed $event): void
    {
        if (!$this->isConfigured() || !$this->settings->scrobbleEnabled) {
            return;
        }

        if (!$this->playbackEventAllowedForLink($event->userId)) {
            return;
        }

        $mediaItem = $this->findMediaItem($event->mediaItemId);
        if ($mediaItem === null) {
            $this->logger->debug('Trakt plugin: media item not found on resume', [
                'media_item_id' => $event->mediaItemId,
            ]);
            return;
        }

        $progressPercent = $this->computeProgressPercent($mediaItem, $event->positionTicks);

        // PG-132: dead credential = doomed round-trip; skip the leg loudly.
        // Resume rides the start action (Trakt's 3-state model) — same skip
        // message the start handler carries.
        if (!$this->playbackCredentialUsable()) {
            $this->logger->warning(
                'Trakt plugin: scrobble start skipped; expired access token and refresh failed'
                . ' (manual re-authorization required)'
            );

            return;
        }

        $accessToken = $this->settings->accessToken ?? '';

        /** @var TraktApi $api */
        $api = $this->api;

        $this->scheduleScrobble(
            'start',
            $mediaItem,
            $progressPercent,
            $accessToken,
            $api,
            $event->userId,
            $event->mediaItemId
        );
    }

    /**
     * Owner gate for playback-driven scrobbles (finding phlix-trakt-010).
     *
     * The installation connects exactly one Trakt account, so scrobbles are
     * attributed to that account no matter who watched. The optional
     * `linked_user_id` binding lets the operator restrict whose playback may
     * report through the link: when bound, events raised by any other Phlix
     * user are refused here — loudly, so a mis-set binding is diagnosable
     * from logs alone — and nothing is scrobbled or pushed for them. When
     * unbound, every user's playback reports under the one connected account
     * (the disclosed single-account mode).
     *
     * @param string $eventUserId The Phlix user id the playback event carries.
     *
     * @return bool True when this event may scrobble under the current link.
     */
    private function playbackEventAllowedForLink(string $eventUserId): bool
    {
        $owner = $this->settings->linkedUserId;
        if ($owner === null || $owner === $eventUserId) {
            return true;
        }

        $this->logger->warning(
            'Trakt plugin: playback event from another user ignored; scrobble link is'
            . ' bound to the linked account owner',
            [
                'event_user_id' => $eventUserId,
                'linked_user_id' => $owner,
            ]
        );

        return false;
    }

    /**
     * Resolve the profile row the sync paths read and write (S-trakt-012).
     *
     * The inverse of `TraktHistorySync::findUserIdForProfile()`: when the
     * link is BOUND to a Phlix user, push and pull must honor that user's
     * own watch-history row, not the `default` sentinel — findings
     * trakt-012 (the completion push judged every user against the
     * sentinel) and trakt-022 (the pull wrote into it). The row is the
     * owner's active profile, else earliest-created, else lowest id — the
     * same deterministic tiebreak the host's UserProfileManager uses.
     *
     * FALLBACK LAW: {@see self::DEFAULT_PROFILE_ID} answers only when the
     * link is truly unbound (the disclosed single-account posture) or the
     * owner's row cannot be resolved — and a bound-but-unresolvable link
     * says so LOUD, because silently writing the owner's history into the
     * sentinel is the drift this method exists to stop.
     *
     * @return string Profile id the current link binding scopes the sync to.
     */
    private function resolveSyncProfileId(): string
    {
        $owner = $this->settings->linkedUserId;
        if ($owner === null) {
            return self::DEFAULT_PROFILE_ID;
        }

        if ($this->db === null) {
            $this->logger->warning(
                'Trakt plugin: linked_user_id is set but no database seam is wired;'
                . ' sync targets the default profile row',
                ['linked_user_id' => $owner]
            );

            return self::DEFAULT_PROFILE_ID;
        }

        try {
            $rows = $this->db->query(
                'SELECT id FROM user_profiles
                 WHERE user_id = ?
                 ORDER BY is_active DESC, created_at ASC, id ASC
                 LIMIT 1',
                [$owner]
            );
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Trakt plugin: linked owner profile lookup failed; sync targets the default profile row',
                ['linked_user_id' => $owner, 'error' => $e->getMessage()],
            );

            return self::DEFAULT_PROFILE_ID;
        }

        $row = is_array($rows) ? ($rows[0] ?? null) : null;
        $profileId = is_array($row) ? ($row['id'] ?? null) : null;

        if (is_string($profileId) && $profileId !== '') {
            return $profileId;
        }

        $this->logger->warning(
            'Trakt plugin: the linked owner has no profile row; sync targets the default profile row',
            ['linked_user_id' => $owner]
        );

        return self::DEFAULT_PROFILE_ID;
    }

    /**
     * B5: Arm a scrobble to run ONCE on the next event-loop tick.
     *
     * Workerman's `Timer::add(float $interval, callable $cb, ?array $args = [],
     * bool $persistent = true)` REPEATS unless the 4th argument is `false`, and
     * an interval of 0 is legal (`$interval < 0` is what throws). On the event
     * loop a persistent 0 timer routes to `Select::repeat(0, ...)`, which
     * re-inserts the task at `now + 0` on every tick. The scrobble schedulers
     * originally passed only `(0, $cb)`, so every playback start/pause/resume/
     * stop installed an IMMORTAL timer POSTing the same scrobble once per loop
     * iteration: the select timeout collapses to 0 (worker pins a core and
     * starves every other connection) while the captured MediaItem/token pair is
     * replayed at loop rate against Trakt's /scrobble/* endpoints — a resident
     * worker DoS plus the rate-limit/app-BAN posture this plugin exists to avoid.
     *
     * The house one-shot idiom is `Timer::add($seconds, $cb, [], false)`, which
     * routes to the adapter's `delay()`: fires once, then is gone (same shape as
     * phlix-server's `Application` / `CoreUpdateCheckWorker` boot-catchup arms).
     *
     * Outside a Workerman running environment `Timer::add()` THROWS a
     * RuntimeException rather than silently doing nothing (unit tests, CLI,
     * and any process where the server vendor merely happens to be
     * autoloadable), so the arm is
     * guarded and the task runs inline on that path — which is what the previous
     * `class_exists()` check claimed to do but could not deliver.
     *
     * phlix-trakt-036 (S-trakt-05): when the arm succeeds the timer id is
     * RETAINED alongside a by-ref fired-marker, so {@see self::onDisable()}
     * can cancel scrobbles that have not yet run. trakt-025 (S-trakt-024):
     * that promised sweep now exists — every successful arm calls
     * {@see self::sweepScrobbleTimerMarkers()}, which retires fired entries
     * and prunes ids abandoned past {@see self::SCROBBLE_MARKER_MAX_AGE_MS},
     * bounding the map across the resident worker's lifetime.
     *
     * @param callable $task The scrobble work to defer
     *
     * @return void
     */
    private function scheduleScrobbleTask(callable $task): void
    {
        if (class_exists(\Workerman\Timer::class)) {
            try {
                $fired = false;
                $timerId = (int) \Workerman\Timer::add(0, function () use ($task, &$fired): void {
                    $fired = true;
                    $task();
                }, [], false);
                $this->scrobbleTimerMarkers[$timerId] = &$fired;
                $this->scrobbleTimerArmedAtMs[$timerId] = self::monotonicNowMs();
                $this->sweepScrobbleTimerMarkers();

                return;
            } catch (\Throwable) {
                // Not inside a Workerman worker — fall through and run inline.
            }
        }

        $task();
    }

    /**
     * Cancel one-shot scrobble timers that have not fired yet.
     *
     * phlix-trakt-036 (S-trakt-05): called from onDisable(). Already-fired
     * markers are skipped, so the cancel set on the wire stays exactly the
     * pending ids; del failures (id already reaped by the loop) are
     * tolerated — the work we are refusing has by definition run or died.
     */
    private function cancelPendingScrobbleTimers(): void
    {
        foreach ($this->scrobbleTimerMarkers as $timerId => $fired) {
            if ($fired) {
                continue;
            }

            try {
                \Workerman\Timer::del((int) $timerId);
            } catch (\Throwable) {
                // A timer we cannot delete has no pending work to trust.
            }
        }

        $this->scrobbleTimerMarkers = [];
        $this->scrobbleTimerArmedAtMs = [];
        // trakt-063 (S-trakt-052): the coalescing queue dies with the timers
        // that carry it — a retained entry would tell the next arm (after a
        // re-enable on this instance) a one-shot is still pending when its
        // id was just cancelled, and that state would never fire.
        $this->pendingScrobbles = [];
    }

    /**
     * Retire fired and abandoned scrobble timer markers.
     *
     * trakt-025 (S-trakt-024): phlix-trakt-036's docblock promised fired
     * entries would retire on a later sweep, but no sweep ever ran — every
     * scrobble armed by a resident worker left a slot
     * behind forever, and abandoned/failed ids (callbacks the loop never
     * reached) were never pruned. This is the promised sweep: fired entries
     * retire at once (onDisable needs no cancel for them), and pending
     * entries are pruned by age once they exceed
     * {@see self::SCROBBLE_MARKER_MAX_AGE_MS}. It runs from
     * {@see self::scheduleScrobbleTask()} on every successful arm, so the
     * array stays bounded without owning a timer of its own.
     */
    private function sweepScrobbleTimerMarkers(): void
    {
        if ($this->scrobbleTimerMarkers === []) {
            return;
        }

        $cutoffMs = self::monotonicNowMs() - self::SCROBBLE_MARKER_MAX_AGE_MS;

        foreach ($this->scrobbleTimerMarkers as $timerId => $fired) {
            $armedAtMs = $this->scrobbleTimerArmedAtMs[$timerId] ?? null;

            if ($fired || ($armedAtMs !== null && $armedAtMs <= $cutoffMs)) {
                unset($this->scrobbleTimerMarkers[$timerId]);
                unset($this->scrobbleTimerArmedAtMs[$timerId]);
            }
        }
    }

    /**
     * B5: Queue a scrobble for the next event-loop tick (PG-130).
     *
     * The start/pause/stop schedulers were three byte-identical wrappers
     * around the same arm call, differing only in which executor they
     * named — collapsed to one with the action as data. Defers the
     * blocking HTTP call to the next event-loop tick as a ONE-SHOT (see
     * {@see self::scheduleScrobbleTask()}) so the Workerman worker returns
     * to its loop immediately, running inline when no timer loop is available.
     *
     * trakt-063 (S-trakt-052): the payload is COALESCED per (user, item) —
     * see {@see self::enqueueScrobble()}.
     *
     * @param 'start'|'pause'|'stop' $action Scrobble action
     * @param MediaItem $mediaItem Media item being played
     * @param float $progressPercent Playback progress as a percentage (0-100)
     * @param string $accessToken OAuth access token
     * @param TraktApi $api Trakt API client
     * @param string $userId Phlix user id the playback event carries (queue key)
     * @param string $mediaItemId Media item id the event carries (queue key)
     *
     * @return void
     */
    private function scheduleScrobble(
        string $action,
        MediaItem $mediaItem,
        float $progressPercent,
        string $accessToken,
        TraktApi $api,
        string $userId,
        string $mediaItemId
    ): void {
        $this->enqueueScrobble([
            'kind' => 'scrobble',
            'action' => $action,
            'mediaItem' => $mediaItem,
            'mediaItemId' => $mediaItemId,
            'progressPercent' => $progressPercent,
            'accessToken' => $accessToken,
            'api' => $api,
            'reachedEnd' => false,
        ], self::scrobbleCoalesceKey($userId, $mediaItemId));
    }

    /**
     * trakt-063 (S-trakt-052): coalesce key — one pending scrobble per
     * (user, item) pair.
     *
     * The playback event is the only trustworthy source of both halves (the
     * owner gate already keys on userId, and the item lookup keys on
     * mediaItemId), so the handlers pass them through rather than the queue
     * guessing from the resolved MediaItem.
     *
     * @param string $userId Phlix user id the event carries
     * @param string $mediaItemId Media item id the event carries
     *
     * @return string
     */
    private static function scrobbleCoalesceKey(string $userId, string $mediaItemId): string
    {
        return $userId . '|' . $mediaItemId;
    }

    /**
     * trakt-063 (S-trakt-052): last-write-wins queue plus one one-shot arm.
     *
     * Every playback event used to arm its OWN one-shot, so a burst landing
     * inside one loop tick — a pause queued, then a stop — POSTed every
     * captured state in registration order: the superseded pause reached
     * Trakt next to the stop, and each stale leg burned rate-limit budget
     * for nothing. Now a fresh event for a key that already has a pending
     * entry REPLACES the payload in place and rides the already-armed
     * one-shot: presence of the key in {@see self::$pendingScrobbles} means
     * the arm has not been reached yet, so exactly one submission per key
     * per tick fires — with the newest state. The callback consumes the
     * CURRENT entry (unset before executing, so a re-entrant event during
     * the leg re-arms cleanly instead of stacking on a consumed key).
     * Distinct (user, item) keys never coalesce against each other.
     *
     * @param PendingScrobble $entry The state this event contributes
     * @param string $key Coalesce key from {@see self::scrobbleCoalesceKey()}
     *
     * @return void
     */
    private function enqueueScrobble(array $entry, string $key): void
    {
        $armPending = isset($this->pendingScrobbles[$key]);
        $this->pendingScrobbles[$key] = $entry;

        if ($armPending) {
            return;
        }

        $this->scheduleScrobbleTask(function () use ($key): void {
            $pending = $this->pendingScrobbles[$key] ?? null;
            unset($this->pendingScrobbles[$key]);

            if ($pending === null) {
                return;
            }

            $this->runPendingScrobble($pending);
        });
    }

    /**
     * trakt-063 (S-trakt-052): run the entry that survived coalescing.
     *
     * The stop kind keeps its own executor (the credential leg must gate
     * scrobble AND push from inside the arm, and the token is read AFTER a
     * deferred refresh rotated it — hence the entry's empty accessToken is
     * deliberately unused there); the plain kind rides the shared funnel.
     *
     * @param PendingScrobble $entry
     *
     * @return void
     */
    private function runPendingScrobble(array $entry): void
    {
        if ($entry['kind'] === 'stop') {
            $this->executeStopDispatch(
                $entry['mediaItem'],
                $entry['mediaItemId'],
                $entry['progressPercent'],
                $entry['api'],
                $entry['reachedEnd']
            );

            return;
        }

        $this->executeScrobble(
            $entry['action'],
            $entry['mediaItem'],
            $entry['progressPercent'],
            $entry['accessToken'],
            $entry['api']
        );
    }

    /**
     * B5: Execute a scrobble call (called inside timer callback).
     *
     * The full error-handling path — initial call, 401-triggered refresh-
     * then-retry, final error logging — shared by all three actions (the
     * three per-action copies lived and died together; this is the one).
     * Every message composes to the exact string the verb-specific twins
     * logged: 'Trakt plugin: scrobble {action} submitted' / '... failed' /
     * '... submitted after refresh' / '... failed after refresh retry',
     * and the refresh context 'scrobble {action}'.
     *
     * @param 'start'|'pause'|'stop' $action Scrobble action
     * @param MediaItem $mediaItem Media item being played
     * @param float $progressPercent Playback progress as a percentage (0-100)
     * @param string $accessToken OAuth access token
     * @param TraktApi $api Trakt API client
     *
     * @return void
     */
    private function executeScrobble(
        string $action,
        MediaItem $mediaItem,
        float $progressPercent,
        string $accessToken,
        TraktApi $api
    ): void {
        $post = match ($action) {
            'pause' => static fn (string $token): array => $api->scrobblePause($mediaItem, $progressPercent, $token),
            'stop' => static fn (string $token): array => $api->scrobbleStop($mediaItem, $progressPercent, $token),
            default => static fn (string $token): array => $api->scrobbleStart($mediaItem, $progressPercent, $token),
        };

        try {
            // trakt-030: the reply is consumed, not discarded. `action` is
            // whatever Trakt actually answered with, so an ignore (already
            // playing etc.) or an unrecognized shape can no longer ride the
            // 'submitted' line as an unqualified success.
            $reply = $post($accessToken);

            $this->logger->info('Trakt plugin: scrobble ' . $action . ' submitted', [
                // trakt-040 (SEC-005): the name is LOCAL text, but a
                // pathologically long title bloats every log line that
                // carries it, so it crosses the same RemoteText bound
                // remote titles do. Short titles pass byte-identical.
                'title' => RemoteText::bound($mediaItem->name),
                'progress' => $progressPercent,
                'status' => $reply['action'] ?? null,
            ]);

            $this->noteScrobbleReply($action, $reply);
        } catch (TraktAuthenticationException $e) {
            if ($this->refreshAfterAuthFailure($e, 'scrobble ' . $action)) {
                try {
                    $reply = $post($this->settings->accessToken ?? '');

                    $this->logger->info('Trakt plugin: scrobble ' . $action . ' submitted after refresh', [
                        // trakt-040 (SEC-005): same bound as the first-attempt
                        // log line above.
                        'title' => RemoteText::bound($mediaItem->name),
                        'progress' => $progressPercent,
                        'status' => $reply['action'] ?? null,
                    ]);

                    $this->noteScrobbleReply($action, $reply);
                } catch (TraktRateLimitException $retry) {
                    TraktPlugin::noteRateLimit($retry->retryAfter);

                    $this->logger->warning(
                        'Trakt plugin: scrobble ' . $action . ' failed after refresh retry (rate limited)',
                        ['retry_after' => $retry->retryAfter]
                    );
                } catch (TraktApiException $retry) {
                    $this->logger->warning('Trakt plugin: scrobble ' . $action . ' failed after refresh retry', [
                        'error' => $retry->getMessage(),
                    ]);
                }
            }
        } catch (TraktRateLimitException $e) {
            // phlix-trakt-011: the hint is consumed here — the defer window
            // keeps the next pull/push/tick from re-hitting the limiter.
            // This scrobble itself is ephemeral and drops by design: the
            // scrobble path deliberately has no pre-gate.
            self::noteRateLimit($e->retryAfter);

            $this->logger->warning('Trakt plugin: scrobble ' . $action . ' rate limited; defer window noted', [
                'retry_after' => $e->retryAfter,
            ]);
        } catch (TraktApiException $e) {
            $this->logger->warning('Trakt plugin: scrobble ' . $action . ' failed', [
                'error' => $e->getMessage(),
            ]);
        } catch (\Throwable $e) {
            // phlix-trakt-024: parity with runScheduledSync()'s \Throwable
            // arm. Engine errors escaping the API surface (host-side \Error
            // across a seam, TypeError from a shimmed payload) used to be
            // fatal in the event-loop regime — one-shot under a Workerman
            // timer callback, worker-kill under Swoole. Logged and dropped:
            // a scrobble is ephemeral, there is nothing to journal.
            $this->logger->warning('Trakt plugin: scrobble ' . $action . ' failed unexpectedly', [
                'exception' => get_class($e),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Surface the two answers a scrobble reply can carry that are NOT a
     * plain acceptance (finding trakt-030).
     *
     * `ignored` is Trakt declining to record the scrobble — already playing,
     * too high a percent already seen, paused at the wrong moment — and
     * `ignore_type` says which. A reply whose action is outside the
     * enumerated set arrives marked `drift`: the wire shape changed under us
     * and the historic `?? $action` fallback used to report that as the
     * success we asked for. Both are logged here, so the 'submitted' INFO
     * line above is never the last word on a scrobble Trakt did not take.
     *
     * The locally-skipped path (no external ID) needs no note: the API layer
     * already logged it and never sent a request.
     *
     * @param 'start'|'pause'|'stop' $action Scrobble action we sent
     * @param array<string, mixed> $reply Parsed reply from the API layer
     *
     * @return void
     */
    private function noteScrobbleReply(string $action, array $reply): void
    {
        if (($reply['skipped'] ?? false) === true) {
            return;
        }

        if (($reply['action'] ?? null) === 'ignored') {
            $this->logger->warning('Trakt plugin: scrobble ' . $action . ' ignored by Trakt', [
                'ignore_type' => $reply['ignore_type'] ?? null,
            ]);

            return;
        }

        // The raw reply body (bounded) is already on the wire at the API
        // layer's 'Trakt API: scrobble response' debug line, so this warning
        // names the break without re-echoing remote bytes.
        if (isset($reply['drift'])) {
            $this->logger->warning('Trakt plugin: scrobble ' . $action . ' reply shape unrecognized');
        }
    }

    /**
     * Get the current settings — RAW, including the OAuth token strings.
     *
     * The returned {@see TraktSettings} carries the live `accessToken` /
     * `refreshToken` values (the decrypted plaintext whenever a TokenCipher is
     * wired; a cipher-less hydration of an encrypted store carries the stored
     * value verbatim). It is an in-process accessor for this
     * plugin's own collaborators and tests only: it MUST NOT be serialized,
     * logged, or returned over any HTTP/admin surface. Anything leaving the
     * process uses {@see TraktPlugin::getSettingsForSpa()} (redacted
     * projection) instead.
     *
     * phlix-trakt-025 (S-trakt-15): the accessor is `protected`, not public.
     * The host seam was proven free of a public expectation — the only
     * host-side `$plugin->getSettings()` call site (phlix-server
     * AuthProviderBootstrapper's settings fingerprint) is match-limited to
     * the OIDC/LDAP/GitHub auth plugins, neither shared plugin interface
     * (ConfigurableInterface, LifecycleInterface) declares the method, and
     * no host consumer ever passes a TraktPlugin through it. The raw form
     * therefore sits off the public surface entirely; the redacted
     * {@see TraktPlugin::getSettingsForSpa()} projection is the only
     * settings view the plugin exposes publicly (pinned by the
     * TraktPluginTest reflection walk).
     *
     * @internal Raw token-bearing settings; never expose outside the plugin.
     *           Use {@see TraktPlugin::getSettingsForSpa()} for any
     *           serialized/admin-facing view.
     *
     * @return TraktSettings
     *
     * @since 1.1.0
     */
    protected function getSettings(): TraktSettings
    {
        return $this->settings;
    }

    /**
     * Get a REDACTED settings projection safe to return to the admin SPA.
     *
     * Never includes the raw OAuth token strings — only the editable
     * preferences plus a `has_tokens` connection flag and `token_expires_at`
     * status. `token_encrypted` reports the STORED FORM of the tokens at
     * rest (phlix-trakt-015): true only when the row actually holds cipher
     * envelopes — never merely because a cipher is configured, since a
     * cipher can come and go while the stored bytes stay the same.
     * trakt-049 (S-trakt-045): `token_storage_form` carries the three-way
     * verdict behind that boolean, so a row holding a foreign envelope or a
     * bare provenance stamp reports encrypted-unknown instead of being
     * squeezed into a claim this plugin cannot honour. Use this
     * (NOT {@see TraktPlugin::getSettings()}) anywhere settings are
     * serialized for the admin Plugins page.
     *
     * @return array<string, mixed>
     *
     * @since 1.1.0
     */
    public function getSettingsForSpa(): array
    {
        // trakt-065 (S-trakt-054): the raw `linked_user_id` next to a verdict
        // on whether it still names a real user — a deleted or typo'd id used
        // to sit in this projection looking healthy while every per-user
        // scrobble was silently refused by the owner gate.
        return $this->settings->toSpaArray(
            $this->storedTokensEncrypted,
            $this->resolveLinkedUserStatus($this->settings->linkedUserId),
            $this->storedTokenForm,
        );
    }

    /**
     * Resolve whether a Phlix user id still names a real user (trakt-065).
     *
     * The `linked_user_id` owner binding is operator-copied metadata and the
     * host deletes user rows when an account goes, so a stored id can stop
     * meaning anything at any time; when it does, {@see
     * self::playbackEventAllowedForLink()} refuses every playback event and
     * the scrobble link goes dark without anything in the settings document
     * changing. This is the validation seam that answers "is this binding
     * live?" against the host `users` table, and the seam S-trakt-022's
     * ceremony capture calls BEFORE it writes a fresh binding, so a typo'd
     * authorizer id never lands in storage at all.
     *
     * Verdicts (see {@see TraktSettings::LINKED_USER_*}): an unbound link is
     * always {@see TraktSettings::LINKED_USER_UNBOUND} (nothing to check, no
     * query); an id with a matching user row is {@see
     * TraktSettings::LINKED_USER_OK} — including a pending/disabled account,
     * which still EXISTS and may be re-enabled, so the binding stays valid
     * rather than being rewritten; no matching row is {@see
     * TraktSettings::LINKED_USER_UNRESOLVED}; and {@see
     * TraktSettings::LINKED_USER_UNKNOWN} means "no DB seam, or the lookup
     * failed" — never folded into unresolved, because a transient read
     * failure must not be reported as a dead user.
     *
     * Values travel as bound parameters only (the C1 db-seam law: the
     * upstream connection exposes no escaping primitive).
     *
     * @param string|null $userId The Phlix user id to check, or null for "no binding".
     *
     * @return string One of the {@see TraktSettings::LINKED_USER_*} verdicts.
     *
     * @since 1.6.0
     */
    public function resolveLinkedUserStatus(?string $userId): string
    {
        if ($userId === null) {
            return TraktSettings::LINKED_USER_UNBOUND;
        }

        if ($this->db === null) {
            // No host DB seam in this process: the binding cannot be
            // checked, which is NOT the same as it being dead.
            return TraktSettings::LINKED_USER_UNKNOWN;
        }

        try {
            $rows = $this->db->query('SELECT 1 FROM users WHERE id = ? LIMIT 1', [$userId]);
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Trakt plugin: linked_user_id lookup failed; owner-binding status unknown',
                ['error' => $e->getMessage()],
            );

            return TraktSettings::LINKED_USER_UNKNOWN;
        }

        if ($rows === false) {
            // Upstream contract: query() signals statement failure with
            // false. Again "cannot tell", not "dead".
            return TraktSettings::LINKED_USER_UNKNOWN;
        }

        return $rows === [] ? TraktSettings::LINKED_USER_UNRESOLVED : TraktSettings::LINKED_USER_OK;
    }

    /**
     * Update the access token and persist it.
     *
     * The rebuilt settings are routed through the same persistence path as a
     * token refresh, so a manually-set access token is no longer dropped.
     *
     * @param string $token New access token
     *
     * @return void
     *
     * @since 1.1.0
     */
    public function setAccessToken(string $token): void
    {
        // PG-131: wither over the shared copy-from-base — one field moves.
        $this->settings = $this->settings->withAccessToken($token);

        $this->persistSettings();
    }

    /**
     * Update the refresh token and persist it.
     *
     * The rebuilt settings are routed through the same persistence path as a
     * token refresh, so a manually-set refresh token is no longer dropped.
     *
     * @param string $token New refresh token
     *
     * @return void
     *
     * @since 1.1.0
     */
    public function setRefreshToken(string $token): void
    {
        // PG-131: wither over the shared copy-from-base — one field moves.
        $this->settings = $this->settings->withRefreshToken($token);

        $this->persistSettings();
    }

    /**
     * Ensure the access token is fresh before an authenticated call.
     *
     * Single entrypoint for the OAuth refresh, wrapped by the per-account
     * single-flight gate (step B4). When the access token is expired
     * (per {@see TraktSettings::isTokenExpired()}) it requests a new token pair
     * from Trakt, rebuilds {@see TraktSettings} with the rotated
     * access/refresh tokens and a recomputed `expires_at` (= time() + expires_in),
     * assigns it, and persists it via {@see TraktPlugin::persistSettings()}.
     *
     * Concurrency: Trakt rotates the refresh token on every exchange, so two
     * concurrent callers must NOT both refresh with the same refresh token.
     * The FIRST caller acquires the single-flight gate and performs the
     * refresh; concurrent callers AWAIT it (yielding inside a coroutine) and
     * then re-evaluate expiry (double-checked locking) so they reuse the
     * freshly-rotated token instead of issuing a second, account-invalidating
     * refresh. The gate is process-wide as well as in-memory: the owner
     * section takes a shared advisory lock before any POST, and a sibling
     * process that cannot take it defers the exchange to its next call.
     * The gate is always released (try/finally) — including when the
     * refresh throws — so a failed refresh never wedges future refreshes.
     *
     * @return bool True when a valid (fresh or freshly-refreshed) token is
     *              available; false when a refresh was needed but failed.
     *
     * @since 1.1.0
     */
    public function ensureFreshToken(): bool
    {
        // MAJOR-1 cure (review d23oh r1): the production-reachable unlink
        // signal is the read seam, not configure() delivery (the shipped
        // host stores settings without re-delivering them — trakt-021), and
        // this is the one entry every credential-bearing path funnels
        // through: the playback gate (playbackCredentialUsable), both pull
        // entries (pullHistoryWithAuthRecovery), and the refresh owner
        // section. Checked BEFORE the park flush below: a queued credential
        // write must never resurrect a pair the operator just cleared, and
        // flushPendingPersist's adoption guard cannot see a tokenless row by
        // design. Returns true when the clear landed: custody is already
        // dropped and the caller's leg must fail loudly, not POST with an
        // orphaned pair.
        if ($this->revokeIfStorageCleared()) {
            return false;
        }

        // phlix-trakt-004: before anything else rotates or reuses a token,
        // give a previously failed credential write its retry — storage
        // must never be asked to hold a newer pair than one it has not yet
        // received at all.
        $this->flushPendingPersist();

        if ($this->api === null) {
            return false;
        }

        // Fast path: token already valid — no refresh, no lock needed.
        if (!$this->settings->isTokenExpired()) {
            return true;
        }

        // S-trakt-050 (finding trakt-060): the refresh consults the 429 defer
        // window like every other network arm. Inside it the limiter is
        // known-active, so the rotation defers one-shot — exactly the
        // sibling-process lock refusal below — instead of POSTing an
        // exchange that only buys a second 429. A still-valid token took
        // the fast path above; only a refresh that would touch the network
        // defers, and the next call retries by cadence once the window ends.
        if (self::rateLimitActive()) {
            $this->logger->debug(
                'Trakt plugin: token refresh deferred — Trakt rate-limit window is active',
                ['until' => self::rateLimitedUntil()]
            );

            return false;
        }

        // Another caller is already refreshing: await it, then re-check.
        if ($this->refreshInProgress) {
            $this->awaitInFlightRefresh();

            // Double-checked locking: the in-flight refresh may have already
            // rotated the token. If so, reuse it instead of refreshing again —
            // this is the path that prevents a second account-invalidating
            // exchange of the same (now-stale) refresh token.
            if (!$this->settings->isTokenExpired()) {
                return true;
            }

            // Still expired. If a refresh is STILL in flight here, either we
            // were re-entered synchronously (no coroutine to yield to) or the
            // await budget elapsed while the owner is mid-exchange (bounded
            // wait, S-trakt-05b) — in both cases do NOT start a nested refresh
            // (that would be the very double-refresh this gate exists to
            // prevent). Report failure; the owner will rotate the token or
            // its own failure path will arm the cooldown.
            if ($this->refreshInProgress) {
                return false;
            }
            // The in-flight refresh has completed but failed (token still
            // expired, gate released). Fall through and attempt our own refresh.
        }

        // We are the single-flight owner for this refresh cycle — in THIS
        // process. phlix-trakt-004 (S-trakt-04b): the owner section first
        // takes the cross-process exchange lock; a sibling process already
        // mid-exchange makes the POST below the exact double-rotation the
        // gate exists to prevent, so the cycle is deferred to the next call.
        $this->beginRefresh();
        try {
            if (!$this->acquireProcessRefreshLock()) {
                return false;
            }

            // S-trakt-04c (phlix-trakt-004, read-seam half): a sibling
            // process may have rotated AND persisted a newer credential
            // generation since this one hydrated. Trakt consumes refresh
            // tokens once, so the pair the POST below would spend may
            // already be dead inventory — adopting what storage holds now
            // both avoids the doomed exchange and heals the deferred
            // contention path S-trakt-04b left behind.
            $this->adoptAdvancedStorage();

            // Re-check under the gate in case a refresh completed between our
            // initial expiry check and acquiring ownership.
            if (!$this->settings->isTokenExpired()) {
                return true;
            }

            return $this->performTokenRefresh();
        } finally {
            $this->releaseProcessRefreshLock();
            $this->endRefresh();
        }
    }

    /**
     * Whether the credential is usable for IMMEDIATE playback dispatch.
     *
     * phlix-trakt-012 (S-trakt-05): the refresh-cooldown gate. While a
     * failed exchange is cooling down the answer is a fast false — the
     * request worker never pays a second synchronous multi-second attempt
     * for the same dead credential. Outside the window this is exactly
     * {@see self::ensureFreshToken()}: first failures still run, and the
     * guard-release law is untouched (ensureFreshToken itself stays
     * cooldown-blind for direct owner callers).
     */
    private function playbackCredentialUsable(): bool
    {
        if ($this->inRefreshCooldown()) {
            return false;
        }

        return $this->ensureFreshToken();
    }

    /** Whether a failed exchange is inside its cooldown window. */
    private function inRefreshCooldown(): bool
    {
        return $this->monotonicNowMs() < $this->refreshCooldownUntilMs;
    }

    /** Defer further refresh attempts for REFRESH_COOLDOWN_MS. */
    private function armRefreshCooldown(): void
    {
        $this->refreshCooldownUntilMs = $this->monotonicNowMs() + self::REFRESH_COOLDOWN_MS;
    }

    /** End any cooldown — a rotation just succeeded. */
    private function clearRefreshCooldown(): void
    {
        $this->refreshCooldownUntilMs = 0;
    }

    /**
     * Monotonic milliseconds since an arbitrary origin (phlix-trakt-012/031
     * family: NTP steps and DST must not stretch or skip cooldown windows).
     */
    private static function monotonicNowMs(): int
    {
        return intdiv((int) hrtime(true), 1000000);
    }

    /**
     * Perform the actual OAuth refresh (no concurrency control of its own).
     *
     * This is the single refresh implementation wrapped by
     * {@see TraktPlugin::ensureFreshToken()}'s single-flight gate. It assumes
     * the caller has already confirmed the token is expired.
     *
     * @return bool True when the tokens were rotated; false when no refresh
     *              token is available or the exchange failed.
     */
    private function performTokenRefresh(): bool
    {
        if ($this->api === null) {
            return false;
        }

        $refreshToken = $this->settings->refreshToken;
        if ($refreshToken === null || $refreshToken === '') {
            $this->logger->warning('Trakt plugin: access token expired but no refresh token available');
            return false;
        }

        // PG-139 (review trakt__srphp m19): HARD PRECONDITION once linked.
        // Trakt refresh tokens are single-use: every exchange rotates the
        // pair. Without a settings writer the rotated pair lives only in
        // this process's memory, the next boot resurrects the now-dead pair
        // from storage,
        // and the link dies silently — strictly worse than never rotating.
        // Preserve the still-valid credential and name the gap loudly; the
        // expiry then degrades through the PG-132 skip-arms everywhere.
        if ($this->settingsRepository === null) {
            $this->logger->error(
                'Trakt plugin: cannot rotate tokens without a settings writer; refresh aborted to preserve the'
                . ' credential (bind ' . TraktSettingsRepository::class . ' or re-link after restoring it)'
            );
            return false;
        }

        try {
            $tokens = $this->api->refreshAccessToken($refreshToken);
        } catch (TraktApiException $e) {
            $this->logger->warning('Trakt plugin: token refresh failed', [
                'error' => $e->getMessage(),
            ]);
            // phlix-trakt-012 (S-trakt-05): the exchange is known-doomed for
            // the cooldown window; playback dispatch stops paying its stall.
            $this->armRefreshCooldown();
            return false;
        }

        if (!$this->applyRefreshedTokens($tokens)) {
            // trakt-019 (S-trakt-019): no usable rotation — treat the reply
            // like a failed exchange so playback dispatch stops re-paying a
            // fresh exchange per event against a poison-speaking upstream.
            $this->armRefreshCooldown();

            return false;
        }
        $this->clearRefreshCooldown();

        $this->logger->info('Trakt plugin: access token refreshed');

        return true;
    }

    /**
     * Mark a refresh as in flight and arm the coroutine await primitive.
     *
     * Inside a Swoole coroutine a fresh, payload-free {@see \Swoole\Coroutine\Channel}
     * is created so concurrent coroutines can block (yield) on it until this
     * refresh completes. Outside a coroutine (unit tests, CLI) only the boolean
     * flag is set — there is no concurrency to await.
     *
     * @return void
     */
    private function beginRefresh(): void
    {
        $this->refreshInProgress = true;
        $this->refreshLock = $this->inCoroutine() ? new \Swoole\Coroutine\Channel(1) : null;
    }

    /**
     * Clear the in-flight flag and wake any awaiting coroutines.
     *
     * Always invoked from a `finally`, so a refresh that throws still releases
     * the gate. Closing the channel pushes EOF to every blocked `pop()` so each
     * awaiting coroutine resumes and re-checks expiry. The channel is then
     * dropped so the next refresh cycle starts from a clean primitive.
     *
     * @return void
     */
    private function endRefresh(): void
    {
        $this->refreshInProgress = false;

        $lock = $this->refreshLock;
        $this->refreshLock = null;
        if ($lock !== null) {
            // close() wakes all blocked pop()s with `false` (channel closed).
            $lock->close();
        }
    }

    /**
     * Await the currently in-flight refresh without busy-waiting.
     *
     * Inside a coroutine this pops the signalling channel, which YIELDS until
     * {@see TraktPlugin::endRefresh()} closes it (cooperative; never a blocking
     * sleep). The pop returns `false` on close — we only need the wake, not a
     * payload. Outside a coroutine (or if the owner already finished and
     * dropped the channel) there is nothing to await and we return immediately;
     * the caller's double-check then observes the rotated token.
     *
     * S-trakt-05b: the pop carries the REFRESH_AWAIT_TIMEOUT_MS budget so a
     * wedged owner can never park awaiters forever. A close-wake and a
     * timeout are indistinguishable in the pop result (both are `false`), so
     * the channel's error code ({@see self::CHANNEL_POP_TIMEOUT}) is the
     * discriminator — and it changes nothing but the log line: after a
     * timeout the caller's double-check sees the gate still held and takes
     * the existing "still in flight -> defer" arm, identical to a synchronous
     * re-entry.
     *
     * @return void
     */
    private function awaitInFlightRefresh(): void
    {
        $lock = $this->refreshLock;
        if ($lock === null || !$this->inCoroutine()) {
            return;
        }

        $budgetMs = $this->refreshAwaitBudgetMs;
        $startedAt = $this->monotonicNowMs();

        // Yields until the owner closes the channel, the budget elapses, or
        // the process scheduler wakes us — the pop result is intentionally
        // ignored; closing is the wake signal either way.
        $lock->pop($budgetMs / 1000.0);

        $elapsedMs = $this->monotonicNowMs() - $startedAt;
        if ($lock->errCode === self::CHANNEL_POP_TIMEOUT) {
            // The extension reports SWOOLE_CHANNEL_TIMEOUT when the budget
            // elapsed (a close-wake instead leaves SWOOLE_CHANNEL_CLOSED), so
            // the two wakes stay distinguishable without clock arithmetic.
            // Context carries integers only: no credential material (custody
            // arc, redacted-projection law).
            $this->logger->warning('Trakt plugin: in-flight token refresh await exceeded its budget; caller defers', [
                'budget_ms' => $budgetMs,
                'elapsed_ms' => $elapsedMs,
            ]);
        }
    }

    /**
     * Whether the current execution context is a Swoole coroutine.
     *
     * Guards every use of the coroutine await primitive so the gate degrades to
     * a plain in-process flag under PHPUnit/CLI (where Channel pop/push would
     * fatal outside a coroutine).
     *
     * @return bool
     */
    private function inCoroutine(): bool
    {
        return class_exists(\Swoole\Coroutine::class)
            && \Swoole\Coroutine::getCid() > 0;
    }

    /**
     * Resolve the shared token-exchange lock file for an install (S-trakt-04b,
     * rehomed by S-trakt-005 / finding trakt-005).
     *
     * Precedence: explicit override (constructor seam) → operator env
     * TRAKT_TOKEN_REFRESH_LOCK (read through the same three-channel helper
     * as every other operator value, empty string meaning unset) → a default
     * under the plugin's own data dir keyed by the OAuth client_id.
     *
     * The default deliberately does NOT live in the system temp dir: the
     * shipped server unit runs with PrivateTmp=true, so every worker sees a
     * private /tmp and a temp-dir lock never crosses processes there — the
     * silent no-op trakt-005 measured. `<plugin-home>/data` sits outside that
     * namespace (and inside the unit's `ReadWritePaths` grant for a standard
     * host install); {@see self::ensureTokenLockDir()} creates it 0700, so
     * the directory permission — not the digest name alone — is the squat
     * defense, and the gate FAILS CLOSED when the dir is unusable (e.g. a
     * vendored install under ProtectSystem=strict): operators point
     * TRAKT_TOKEN_REFRESH_LOCK at a writable path shared by every worker —
     * documented in README.md.
     *
     * The identity makes the lock per-account: two processes hydrating the
     * same stored row compute the same path (and serialize), while distinct
     * accounts on one box never queue behind each other. The raw id is hashed
     * (32 hex) so no credential material names a filesystem path.
     *
     * @param string|null $clientId Configured OAuth client_id (identity tier)
     * @param string|null $override Explicit path (seam tier)
     *
     * @return string Absolute lock-file path
     */
    public static function resolveTokenLockPath(?string $clientId = null, ?string $override = null): string
    {
        $override ??= TraktOperatorConfig::envValue('TRAKT_TOKEN_REFRESH_LOCK');
        if ($override !== null && $override !== '') {
            return $override;
        }

        $identity = $clientId !== null && $clientId !== '' ? $clientId : 'trakt';

        return self::tokenLockDataDir() . '/phlix-trakt-refresh-'
            . substr(hash('sha256', $identity), 0, 32) . '.lock';
    }

    /**
     * The plugin's data directory: a `data/` sibling of `src/` in the plugin
     * home. Pure path computation — creation and its privacy guards live in
     * {@see self::ensureTokenLockDir()}.
     */
    private static function tokenLockDataDir(): string
    {
        return dirname(__DIR__) . '/data';
    }

    /**
     * Create (if needed) and validate the private data directory backing the
     * default lock tier.
     *
     * Returns false when the directory is unusable — missing and
     * uncreatable, a symlink, or a leaf this process does not own — so the
     * caller fails closed instead of handing credential serialization to a
     * squat-able path. The 0700 mode is the primary defense trakt-005 asked
     * for: inside a directory only our UID can enter, no other local user
     * can pre-create, replace or open the lock, whatever the digest name is.
     *
     * @return bool True when the directory exists (or was created) private
     *              and writable by this process.
     */
    private static function ensureTokenLockDir(): bool
    {
        $dir = self::tokenLockDataDir();

        if (is_link($dir)) {
            return false;
        }

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return false;
        }

        // Enforce (not merely request) the private mode: chmod fails when we
        // do not own the leaf, which is exactly the squatted-directory case.
        if (!@chmod($dir, 0700)) {
            return false;
        }

        return is_writable($dir);
    }

    /**
     * The lock path for this instance: seam override, then env tier, then the
     * identity default derived from the configured client_id.
     */
    private function tokenLockPath(): string
    {
        $clientId = is_string($this->configuredSettings['client_id'] ?? null)
            ? $this->configuredSettings['client_id']
            : null;

        return self::resolveTokenLockPath($clientId, $this->processLockPath);
    }

    /**
     * Take the cross-process token-exchange lock at owner-section entry.
     *
     * LOCK_EX|LOCK_NB: the refuse arm must never block a Workerman event
     * loop, so contention reports failure and the next playback event
     * retries — the same posture the in-process synchronous re-entry arm
     * has always had. S-trakt-005 (finding trakt-005): when the lock file
     * itself cannot be opened the gate now FAILS CLOSED — it used to degrade
     * to the process-local single-flight, which silently dissolved the
     * cross-process serialization the lock exists to provide (a missing or
     * squatted path was indistinguishable from "no sibling"). Trakt
     * one-time-rotates the refresh token, so an unserialized POST can burn
     * the account: no lock, no exchange.
     *
     * @return bool True when the caller may proceed with the exchange (lock
     *              held); false when a sibling process owns it or the lock
     *              is unusable (fail closed).
     */
    private function acquireProcessRefreshLock(): bool
    {
        if ($this->refreshProcessLock !== null) {
            return true;
        }

        $path = $this->tokenLockPath();

        // The default tier owns its data dir: create it private (0700) or
        // refuse. An env/seam path is the operator's to provision — a
        // missing parent there fails the fopen below and the gate refuses.
        if (dirname($path) === self::tokenLockDataDir() && !self::ensureTokenLockDir()) {
            $this->logger->error(
                'Trakt plugin: token refresh lock directory is unusable; refusing the exchange (fail closed)',
                ['path' => $path]
            );

            return false;
        }

        $handle = @fopen($path, 'c');
        if ($handle === false) {
            $this->logger->error(
                'Trakt plugin: token refresh lock file cannot be opened; refusing the exchange (fail closed)',
                ['path' => $path]
            );

            return false;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            $this->logger->warning(
                'Trakt plugin: another process is exchanging Trakt tokens; refresh deferred to the next call',
                ['path' => $path]
            );

            return false;
        }

        $this->refreshProcessLock = $handle;

        return true;
    }

    /**
     * Release the cross-process exchange lock (owner-section `finally`).
     *
     * No-op when nothing is held (a refusal, which closed its own probe
     * handle, or a fail-closed arm that never opened one). Closing the
     * descriptor also drops the advisory lock at process exit, so a crashed
     * owner cannot wedge the box.
     *
     * @return void
     */
    private function releaseProcessRefreshLock(): void
    {
        $handle = $this->refreshProcessLock;
        $this->refreshProcessLock = null;
        if ($handle === null) {
            return;
        }

        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * Recover from a 401 raised mid-scrobble by forcing a single token refresh.
     *
     * Unlike {@see TraktPlugin::ensureFreshToken()} this does not consult the
     * local expiry — a 401 means Trakt rejected the token regardless of what
     * the locally-cached `expires_at` says, so we attempt exactly one refresh
     * (rotating + persisting the tokens) and report whether the caller may
     * retry. The exchange runs THROUGH the same single-flight gate (B4) the
     * proactive path uses: a concurrent caller either observes a completed
     * rotation (reused, no second POST) or finds an exchange still in flight
     * (refused), because Trakt rotates the refresh token on every exchange and
     * a second POST of the same one invalidates the account. The "another
     * refresh already produced a new pair" test is the rotation of the
     * refresh token itself — an expired/invalidated pair is replaced exactly
     * when a new refresh token appears.
     *
     * @param TraktAuthenticationException $e The auth failure that was caught
     * @param string $context Human label for log context (e.g. "scrobble stop")
     *
     * @return bool True when a refresh succeeded and the caller should retry once.
     */
    private function refreshAfterAuthFailure(TraktAuthenticationException $e, string $context): bool
    {
        // phlix-trakt-012 (S-trakt-05): a 401 whose exchange already failed
        // inside the cooldown window defers instead of re-burning seconds.
        if ($this->inRefreshCooldown()) {
            $this->logger->warning('Trakt plugin: token refresh after auth failure deferred; cooldown active', [
                'context' => $context,
            ]);

            return false;
        }

        // S-trakt-050 (finding trakt-060): the reactive half of the same law.
        // A 401 that lands while a 429 defer window is open must not POST its
        // exchange into the known-active limiter either — it defers one-shot
        // and the caller skips its retry, exactly as the cooldown arm does.
        if (self::rateLimitActive()) {
            $this->logger->warning(
                'Trakt plugin: token refresh deferred; Trakt rate-limit window is active',
                ['context' => $context, 'until' => self::rateLimitedUntil()]
            );

            return false;
        }

        $this->logger->warning('Trakt plugin: ' . $context . ' failed (auth); attempting token refresh', [
            'error' => $e->getMessage(),
        ]);

        $api = $this->api;
        if ($api === null) {
            return false;
        }

        $refreshToken = $this->settings->refreshToken;
        if ($refreshToken === null || $refreshToken === '') {
            $this->logger->warning('Trakt plugin: cannot refresh after auth failure; no refresh token available');
            return false;
        }

        // Single-flight gate (B4), same protocol as ensureFreshToken() with a
        // rotation check swapped for the expiry check: the 401 says the CURRENT
        // pair is dead, so "usable without another exchange" means another
        // caller already replaced the pair, not that a clock agrees.
        if ($this->refreshInProgress) {
            $this->awaitInFlightRefresh();

            if ($this->settings->refreshToken !== $refreshToken) {
                // The owner rotated the pair; its fresh token serves our retry.
                return true;
            }

            if ($this->refreshInProgress) {
                // Re-entered synchronously while the owner is mid-exchange
                // (no coroutine to yield to), or the bounded await elapsed
                // (S-trakt-05b). Starting a second exchange here is the very
                // double-POST this gate exists to prevent.
                return false;
            }

            // The in-flight refresh completed but failed to rotate (gate
            // released, pair unchanged). Fall through and try our own.
        }

        $this->beginRefresh();
        try {
            // Same cross-process exchange lock as the proactive owner path
            // (phlix-trakt-004, S-trakt-04b): a sibling process mid-exchange
            // means this 401's pair may already be rotating elsewhere, so the
            // recovery is refused and the caller skips its retry.
            if (!$this->acquireProcessRefreshLock()) {
                return false;
            }

            // S-trakt-04c: the 401 may have killed a pair a sibling has
            // ALREADY replaced on disk — adopt the advanced storage rather
            // than POSTing the dead generation's refresh token. After a
            // real adoption the pair-unchanged re-check below answers true,
            // so recovery completes without an exchange.
            $this->adoptAdvancedStorage();

            // Re-check under the gate: a rotation may have completed between
            // the checks above and acquiring ownership.
            if ($this->settings->refreshToken !== $refreshToken) {
                return true;
            }

            try {
                $tokens = $api->refreshAccessToken($refreshToken);
            } catch (TraktApiException $refreshError) {
                $this->logger->warning('Trakt plugin: token refresh after auth failure failed', [
                    'error' => $refreshError->getMessage(),
                ]);
                // phlix-trakt-012 (S-trakt-05): failed reactive exchange
                // arms the same cooldown the proactive path does.
                $this->armRefreshCooldown();
                return false;
            }

            if (!$this->applyRefreshedTokens($tokens)) {
                // trakt-019 (S-trakt-019): the 401's exchange answered with an
                // unusable token field — the old pair stands, the cooldown is
                // armed and the caller skips its retry (no doomed second
                // request rides a dead token).
                $this->armRefreshCooldown();

                return false;
            }
            $this->clearRefreshCooldown();
            $this->logger->info('Trakt plugin: token refreshed after auth failure');

            return true;
        } finally {
            $this->releaseProcessRefreshLock();
            $this->endRefresh();
        }
    }

    /**
     * Apply a refreshed token pair to the current settings and persist them.
     *
     * @param array<string, mixed> $tokens Token response with access_token,
     *                                     refresh_token, expires_in
     *
     * @return bool True when the rotation was applied; false when the reply
     *              carried an unusable token field and the previous pair was
     *              kept (trakt-019 / S-trakt-019).
     */
    private function applyRefreshedTokens(array $tokens): bool
    {
        // trakt-019 (S-trakt-019): the triplet moves as ONE unit (PG-131), so
        // a reply carrying an UNSAFE token field — longer than
        // MAX_UPSTREAM_TOKEN_BYTES or carrying control bytes — is rejected
        // whole: the previous pair is kept and the rejection is logged.
        // Storing the poison would put it in the Authorization header of
        // every later call, where HttpClient::assertSafeRequestHeaders()
        // (phlix-trakt-037) rejects it with a TraktApiException that is NOT a
        // 401 — the 401-driven recovery never fires and the account is
        // permanently wedged. Rejecting at ingest is what makes that guard
        // never fire as a wedge: no stored token can be unsafe.
        $offenders = [];
        if (self::upstreamTokenIsUnsafe($tokens['access_token'] ?? null)) {
            $offenders[] = 'access_token';
        }
        if (self::upstreamTokenIsUnsafe($tokens['refresh_token'] ?? null)) {
            $offenders[] = 'refresh_token';
        }
        if ($offenders !== []) {
            // Field names only: the rejected material is the credential.
            $this->logger->warning(
                'Trakt plugin: token refresh response carried an unusable ' . implode('/', $offenders)
                . ' (overlong or control bytes); keeping the previous token pair'
            );

            return false;
        }

        $accessToken = is_string($tokens['access_token'] ?? null) && $tokens['access_token'] !== ''
            ? $tokens['access_token']
            : $this->settings->accessToken;
        $refreshToken = is_string($tokens['refresh_token'] ?? null) && $tokens['refresh_token'] !== ''
            ? $tokens['refresh_token']
            : $this->settings->refreshToken;
        $expiresIn = is_int($tokens['expires_in'] ?? null) ? $tokens['expires_in'] : 0;
        if ($expiresIn <= 0) {
            // M-TRAKT-16 (srphp m8): keep the previous expiry rather than mint
            // a bogus one, but never silently — a refresh that can say nothing
            // about validity is worth a loud line (the next call re-checks
            // expiry against the old value and refreshes again).
            $this->logger->warning(
                'Trakt plugin: token refresh response carried no usable expires_in; keeping previous expiry'
            );
        }
        $expiresAt = $expiresIn > 0 ? time() + $expiresIn : $this->settings->expiresAt;

        // PG-131: the rotated triplet moves as ONE unit through the wither;
        // preferences ride verbatim from the shared copy-from-base.
        $this->settings = $this->settings->withTokenPair($accessToken, $refreshToken, $expiresAt);

        $this->persistSettings();

        return true;
    }

    /**
     * trakt-019 (S-trakt-019): is this token field present but unable to be
     * a legal outbound header value?
     *
     * The law mirrors {@see HttpClient::assertSafeRequestHeaders()}
     * (phlix-trakt-037) one layer earlier: a value above
     * {@see self::MAX_UPSTREAM_TOKEN_BYTES} bytes, or carrying any byte in
     * the [\x00-\x1F\x7F] family RemoteText defines, is not a token — it is
     * request-splitting or memory pressure arriving from a hostile or
     * proxy-swollen answer. Absent, empty and non-string candidates are NOT
     * unsafe here: the M-TRAKT-16 empty-check arms already keep the previous
     * value for those, silently, and Trakt may legitimately omit a rotating
     * refresh_token.
     */
    private static function upstreamTokenIsUnsafe(mixed $candidate): bool
    {
        if (!is_string($candidate) || $candidate === '') {
            return false;
        }

        return strlen($candidate) > self::MAX_UPSTREAM_TOKEN_BYTES
            || preg_match('/[\x00-\x1F\x7F]/', $candidate) === 1;
    }

    /**
     * Persist the current settings via the host-provided writer.
     *
     * phlix-trakt-016: the host rewrites the WHOLE `plugins.settings_json`
     * column on save, and its own admin paths merge over the previous
     * document before writing — so a plugin-side write must carry that
     * merged document too. The payload is built over the last settings
     * document configure() observed (plus the live `enabled` gate): a
     * plugin-initiated save can never re-persist a row that dropped
     * `enabled` or unrelated host keys, which would silently disarm the
     * sync timer on the next boot.
     *
     * Tolerates the absence of a {@see TraktSettingsRepository} for an
     * UNLINKED plugin (nothing to custody — a warning-level no-op). Once
     * the settings carry a token pair, a dropped write is credential
     * custody loss, not a cosmetic persistence miss: PG-139 escalated the
     * no-writer log to ERROR there, and the actual rotation is refused
     * before it can strand a credential ({@see self::performTokenRefresh}).
     *
     * TRK-4: a token cipher is a HARD PRECONDITION of the first persist of a
     * newly linked account — without one the write is refused (ERROR, nothing
     * stored) rather than minting a fresh plaintext credential at rest. A
     * link that already sits in storage keeps the legacy degrade ONLY while
     * its stored form is already plaintext (phlix-trakt-015): a row stored
     * as cipher envelopes is never silently rewritten as plaintext when the
     * cipher disappears — that write is refused, because a working account
     * relinking behind a restored key beats credentials that quietly change
     * protection form at rest (and beat the SPA's `token_encrypted` flag
     * lying about it).
     *
     * phlix-trakt-004: a FAILED write of a credential-bearing payload is
     * logged at ERROR and parked in {@see self::$pendingPersist} for retry
     * ({@see self::flushPendingPersist()}) — never a bare warning that lets
     * the next boot resurrect a refresh token Trakt has already consumed.
     *
     * trakt-065 (S-trakt-054): the `linked_user_id` owner binding is
     * validated against the host users table before the write below, through
     * {@see self::resolveLinkedUserStatus()}. A binding NEWER than the last
     * observed stored document that names no user is REFUSED (reverted in
     * memory to the stored value, ERROR); a binding storage ALREADY holds is
     * never allowed to block a credential write — PG-139 custody outranks it —
     * so that arm warns and the SPA carries the live verdict instead.
     *
     * trakt-020 (S-trakt-020): the merge-base read and the whole-column
     * write form ONE read-modify-write, and it now runs under the same
     * cross-process flock that serializes token exchange — a host-side save
     * can no longer interleave between a rotation's read and write and bury
     * the consumed generation it just replaced. The rotation owner paths
     * already hold that lock across exchange + persist, so the acquisition
     * is re-entrant there; a persist that must take the lock itself and
     * cannot defers exactly like a refused exchange (no lock, no credential
     * write), parking the newest known document for the pre-rotation flush.
     *
     * @return void
     */
    private function persistSettings(): void
    {
        if ($this->settingsRepository === null) {
            if ($this->settings->hasTokens()) {
                $this->logger->error(
                    'Trakt plugin: no settings writer available; token changes not persisted (credential custody'
                    . ' at risk — bind ' . TraktSettingsRepository::class . ' or re-link after restoring it)'
                );
                return;
            }
            $this->logger->warning('Trakt plugin: no settings writer available; token changes not persisted');
            return;
        }

        $carriesToken = self::carriesToken($this->settings->accessToken, $this->settings->refreshToken);

        // S-trakt-04c: a writer-only binding gives this generation nothing to
        // compare its in-memory snapshot against, so every stale-aware
        // protection below is structurally inactive. Name that posture once
        // per instance (loud, non-blocking) rather than letting operators
        // believe the custody guards are live.
        if (!$this->settingsRepository instanceof TraktSettingsReader) {
            if (!$this->readSeamNoted) {
                $this->readSeamNoted = true;
                $this->logger->warning(
                    'Trakt plugin: no settings reader bound; stale-aware custody protections inactive'
                );
            }
        }

        if ($this->tokenCipher === null && $carriesToken) {
            if (!$this->storedLinked) {
                // TRK-4: hard precondition — mirrors the PG-139 refusal in
                // performTokenRefresh(). Storage holds no link yet, so there
                // is nothing to strand: refuse to write the brand-new
                // credential in plaintext and name the fix. TRK-S4: fail
                // closed in memory too — the refused tokens are dropped
                // (preferences kept) so the caller and the SPA never see a
                // linked account that silently unlinks on restart.
                $this->logger->error(
                    'Trakt plugin: refusing to persist a newly linked account unencrypted; no token cipher'
                    . ' (configure token_encryption_key or bind ' . TokenCipher::class . ', then re-link)'
                );
                $this->settings = $this->settings->withTokenPair(null, null, null);
                return;
            }
            if ($this->storedTokensEncrypted) {
                // phlix-trakt-015: the row at rest holds cipher envelopes.
                // Writing now (cipher gone) would silently DOWNGRADE that
                // ciphertext to plaintext and leave `token_encrypted`
                // reporting a form storage no longer has. Refuse it with
                // the same TRK-S4 in-memory fail-closed as first-persist —
                // restoring the key revives the link; a half-rewritten row
                // would strand it mid-flight.
                $this->logger->error(
                    'Trakt plugin: refusing to re-persist a token stored encrypted while no token cipher is'
                    . ' available (restore token_encryption_key or re-bind ' . TokenCipher::class
                    . ' to keep the stored ciphertext, then re-link)'
                );
                $this->settings = $this->settings->withTokenPair(null, null, null);
                return;
            }
            // Graceful degrade (S1) for a PRE-EXISTING link whose stored
            // form is already plaintext: the tokens already sit in storage
            // unencrypted, so re-writing them as-is is not a downgrade, and
            // refusing would strand a working account behind a missing key.
            // Warn so the operator can configure a key.
            $this->logger->warning('Trakt plugin: no token cipher available; storing OAuth tokens unencrypted');
        }

        // trakt-020 (S-trakt-020): the read-modify-write below is atomic
        // against rotation only while the exchange flock is held — the
        // shipped host rewrites the whole settings_json column, so a save
        // that interleaves between a rotation's merge-base read and its
        // write buries the newer generation with a consumed one. Take the
        // same lock the owner sections use; it is re-entrant (the rotation
        // paths hold it across exchange + persist, and the release stays
        // with the owner's finally). A persist that cannot take the lock —
        // busy sibling or unusable file — defers fail-closed, the exchange
        // law mirrored: no lock, no credential write.
        $lockHeldByCaller = $this->refreshProcessLock !== null;
        if (!$lockHeldByCaller && !$this->acquireProcessRefreshLock()) {
            $this->deferPersistWrite($carriesToken);

            return;
        }

        try {
            $this->runPersistLocked($this->settingsRepository, $carriesToken);
        } finally {
            if (!$lockHeldByCaller) {
                $this->releaseProcessRefreshLock();
            }
        }
    }

    /**
     * The settings read-modify-write, run with the rotation flock held.
     *
     * Split out of {@see self::persistSettings()} by trakt-020 (S-trakt-020)
     * so the lock boundary is one try/finally; every guard that may refuse
     * the write outright (no writer, TRK-4, the plaintext-downgrade gate) is
     * upstream of the lock, and the owner-binding law runs inside it so its
     * verdict cannot be stale by save time.
     *
     * @param TraktSettingsRepository $repository The writer the caller's null
     *                                            guard already resolved
     * @param bool $carriesToken Whether the payload holds credential bytes
     *
     * @return void
     */
    private function runPersistLocked(TraktSettingsRepository $repository, bool $carriesToken): void
    {
        // phlix-trakt-016: merge over the last observed stored document so
        // the whole-column write below preserves `enabled`, host-added
        // keys, and any field this plugin does not model; the model's
        // 8 keys (including the `linked_user_id` owner binding) and the live
        // gate win where they overlap.
        // S-trakt-04c: when the read seam is live, the merge base is the
        // CURRENT document, not just the configure()-time copy — host keys
        // that arrived after our last snapshot ride the write instead of
        // being silently reverted by it.
        $base = is_array($this->configuredSettings) ? $this->configuredSettings : [];
        $stored = $this->readStoredDocument();
        if ($stored !== null) {
            $base = array_merge($base, $stored);
        }

        // trakt-065 (S-trakt-054): the owner-binding law, inside the
        // trakt-020 lock so the storage verdict it reads cannot go stale
        // before the write lands.
        $this->enforceOwnerBinding($base);

        $payload = array_merge(
            $base,
            $this->settings->toStorageArray($this->tokenCipher),
            ['enabled' => $this->enabled]
        );

        try {
            // Encrypt tokens at rest (S1): the storage payload carries ciphertext
            // for access/refresh tokens, never the raw long-lived credentials.
            $repository->save($payload);
            $this->storedLinked = $carriesToken;
            $this->storedTokenForm = TraktSettings::storageFormOf($payload);
            $this->storedTokensEncrypted = $carriesToken
                && $this->storedTokenForm !== TraktSettings::STORAGE_FORM_PLAIN;
            $this->pendingPersist = null;
            // The document we just wrote becomes the merge baseline.
            $this->configuredSettings = $payload;
        } catch (\Throwable $e) {
            if ($carriesToken) {
                // phlix-trakt-004: a dropped credential write must not fade
                // into a warning — park the payload and retry it before the
                // next rotation reaches Trakt.
                $this->logger->error(
                    'Trakt plugin: failed to persist settings; the rotated credential is not durably stored'
                    . ' (kept for retry; Trakt may already have consumed it)',
                    ['error' => $e->getMessage()]
                );
                $this->pendingPersist = $payload;
                return;
            }
            $this->logger->warning('Trakt plugin: failed to persist settings', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * trakt-065 (S-trakt-054): validate the owner binding before it rides a
     * whole-column settings write. A typo'd or since-deleted user id turns
     * the gate in playbackEventAllowedForLink() into a permanent silent
     * refusal (no live user can ever match it), and until this check existed
     * the SPA showed the raw dead id looking healthy.
     *
     * Two arms, because "don't persist a dead binding" must not strand a
     * credential rotation:
     *  - A binding NEWER than the last observed stored document is REFUSED
     *    outright: the write would mint the dead binding at rest, so it is
     *    reverted in memory to exactly what the merge base holds and the
     *    ERROR names the fix. This is the seam S-trakt-022's ceremony capture
     *    consults, so a mistyped authorizer id never lands.
     *  - A binding that storage ALREADY holds (the user was deleted after the
     *    link) must not block the credential write — PG-139 custody law
     *    outranks it — so the write proceeds unchanged and the situation is
     *    surfaced as a warning; the SPA projection reports the live verdict
     *    on every read, so the id never reads healthy.
     * UNKNOWN (no db seam / failed lookup) is deliberately NOT refused: a
     * transient read failure must not silently unbind a working link.
     *
     * Shared by the locked read-modify-write ({@see self::runPersistLocked()})
     * and the trakt-020 deferral arm, so a parked document never mints a
     * dead binding on its eventual flush either.
     *
     * @param array<string, mixed> $base The merge base the write rides over
     *
     * @return void
     */
    private function enforceOwnerBinding(array $base): void
    {
        $binding = $this->settings->linkedUserId;
        if (
            $binding !== null
            && $this->resolveLinkedUserStatus($binding) === TraktSettings::LINKED_USER_UNRESOLVED
        ) {
            $storedBinding = is_string($base['linked_user_id'] ?? null) && $base['linked_user_id'] !== ''
                ? $base['linked_user_id']
                : null;
            if ($storedBinding === $binding) {
                $this->logger->warning(
                    'Trakt plugin: linked_user_id owner binding no longer resolves to a user; playback events'
                    . ' are being refused by the gate (re-bind to a live user id or clear the binding to return'
                    . ' to the disclosed single-account mode)',
                    ['linked_user_id' => $binding],
                );
            } else {
                $this->logger->error(
                    'Trakt plugin: refusing to persist an owner binding to a user id that does not exist;'
                    . ' the binding is reverted to the stored value (copy a live id from user administration,'
                    . ' or clear the binding for the disclosed single-account mode)',
                    ['linked_user_id' => $binding, 'kept_binding' => $storedBinding],
                );
                $this->settings = $this->settings->withLinkedUserId($storedBinding);
            }
        }
    }

    /**
     * trakt-020 (S-trakt-020): deferral arm of persistSettings() when the
     * rotation lock is busy (a sibling process mid-exchange) or unusable —
     * the exchange's own fail-closed law mirrored onto the settings write:
     * no lock, no whole-column save. Proceeding now would merge over a base
     * the rotation is about to advance and bury the newer generation, which
     * is exactly the resurrection trakt-020 names.
     *
     * A credential-bearing document is parked over the last observed
     * baseline for {@see self::flushPendingPersist()} — whose adoption guard
     * discards it loudly once storage has advanced, so the deferred write
     * can never resurrect the generation the sibling consumed. Host keys
     * added after that baseline are the parked document's known cost,
     * identical to the existing failed-write park. A tokenless deferral has
     * nothing in custody: it is named once at warning level and the caller's
     * next persist retries it.
     *
     * @param bool $carriesToken Whether the refused write held credential bytes
     *
     * @return void
     */
    private function deferPersistWrite(bool $carriesToken): void
    {
        if (!$carriesToken) {
            $this->logger->warning(
                'Trakt plugin: token exchange lock busy; settings write deferred to the next persist'
            );

            return;
        }

        $base = is_array($this->configuredSettings) ? $this->configuredSettings : [];
        $this->enforceOwnerBinding($base);

        $this->logger->error(
            'Trakt plugin: token exchange lock busy; refusing to write settings over a base a rotation may be'
            . ' advancing (credential parked; retried before the next exchange)'
        );

        $this->pendingPersist = array_merge(
            $base,
            $this->settings->toStorageArray($this->tokenCipher),
            ['enabled' => $this->enabled]
        );
    }

    /**
     * Retry a credential payload whose last write failed (phlix-trakt-004).
     *
     * Called from {@see self::ensureFreshToken()} at entry, so the proactive
     * path never rotates on top of a generation storage has not received.
     * The 401-recovery path ({@see self::refreshAfterAuthFailure()}) may
     * rotate without a preceding flush, and that is safe by construction:
     * its persistSettings() either lands and clears the park, or fails and
     * OVERWRITES {@see self::$pendingPersist} with the newest document — a
     * later flush therefore always writes the latest known generation and
     * can never resurrect a consumed older one. A successful flush clears
     * the dirty flag; another failure keeps it queued — at most one
     * credential generation is ever at risk instead of a silently
     * resurrected older one on every boot.
     *
     * @return void
     */
    private function flushPendingPersist(): void
    {
        if ($this->pendingPersist === null || $this->settingsRepository === null) {
            return;
        }

        $pending = $this->pendingPersist;

        // S-trakt-04c: a newer credential generation may have landed in
        // storage while ours sat queued — the flush must not bury it with
        // an already-consumed pair. adoptAdvancedStorage() sees the drift,
        // discards the park with an ERROR, and boots us from the row.
        if ($this->adoptAdvancedStorage()) {
            return;
        }

        try {
            $this->settingsRepository->save($pending);
        } catch (\Throwable $e) {
            $this->logger->error(
                'Trakt plugin: deferred credential write still failing; keeping it queued for retry',
                ['error' => $e->getMessage()]
            );
            return;
        }

        $this->pendingPersist = null;
        $this->storedLinked = self::carriesToken($pending['access_token'] ?? null, $pending['refresh_token'] ?? null);
        $this->storedTokenForm = TraktSettings::storageFormOf($pending);
        $this->storedTokensEncrypted = $this->storedTokenForm !== TraktSettings::STORAGE_FORM_PLAIN;
        $this->configuredSettings = $pending;
        $this->logger->info('Trakt plugin: deferred credential write flushed to storage');
    }

    /**
     * Whether either OAuth token field holds a non-empty string.
     *
     * Deliberately "any token", not {@see TraktSettings::hasTokens()} (which
     * needs the full pair): a lone access token is still a credential at
     * rest, so the TRK-4 cipher precondition must see a half-linked write.
     *
     * @param mixed $accessToken  Stored or in-memory access token
     * @param mixed $refreshToken Stored or in-memory refresh token
     *
     * @return bool
     */
    private static function carriesToken(mixed $accessToken, mixed $refreshToken): bool
    {
        return (is_string($accessToken) && $accessToken !== '')
            || (is_string($refreshToken) && $refreshToken !== '');
    }

    /**
     * Adopt the stored credential generation when storage has advanced past
     * this instance's snapshot (S-trakt-04c, phlix-trakt-004 read-seam half).
     *
     * Trakt refresh tokens are single-use, so a document written by another
     * process means OUR pair is already spent inventory: exchanging it again
     * is the account-invalidating double-rotation the whole custody law
     * exists to prevent. Re-hydrating from the advanced row instead restores
     * a live pair with zero exchanges, and a queued write of our older pair
     * loses the race — discarded loudly, never flushed over the newer row.
     *
     * @return bool True when storage advanced and this generation now boots
     *              from it; false when there is nothing to adopt.
     */
    private function adoptAdvancedStorage(): bool
    {
        $saved = $this->readAdvancedStoredDocument();
        if ($saved === null) {
            return false;
        }

        if ($this->pendingPersist !== null) {
            $this->pendingPersist = null;
            $this->logger->error(
                'Trakt plugin: deferred credential write discarded; storage holds a newer credential generation'
            );
        }

        $this->hydrateSettings($saved);
        $this->configuredSettings = $saved;
        $this->logger->warning(
            'Trakt plugin: adopted credential state from storage; the in-memory credential was stale'
        );

        return true;
    }

    /**
     * The current stored document IFF its credential fields differ from this
     * generation's last-observed baseline (drift): the token pair AND its
     * expiry.
     *
     * Expiry participates in the predicate (S-trakt-043, finding trakt-047):
     * the token triple is one credential generation, so a stored row whose
     * `expires_at` moved under identical token bytes is still newer than
     * this snapshot. Comparing only the token bytes left such an advance
     * unadopted, and the resident generation kept acting on a deadline
     * storage no longer carries — rotating early for a pair the row calls
     * live, or trusting a validity the row has already revoked. Adopting an
     * expiry-only advance is pair-preserving: the token bytes are identical,
     * so re-hydration moves only the deadline.
     *
     * A row without tokens carries no adoption signal — a clear is not a
     * newer credential generation, and treating a transient empty read as a
     * clear would strand live credentials. The clear itself is a custody
     * event, not an adoption event: the shipped host does NOT re-deliver
     * settings to the resident plugin (finding trakt-021), so it is caught
     * through the read seam by {@see self::revokeIfStorageCleared()}, which
     * keeps the same transient-empty refusal. Byte comparison is sound
     * because both sides are stored-form: the baseline is exactly the
     * document this instance last wrote or read.
     *
     * @return array<string, mixed>|null The advanced document, or null when
     *                                   there is no drift signal.
     */
    private function readAdvancedStoredDocument(): ?array
    {
        $saved = $this->readStoredDocument();
        if ($saved === null) {
            return null;
        }

        if (!self::carriesToken($saved['access_token'] ?? null, $saved['refresh_token'] ?? null)) {
            return null;
        }

        $baseline = is_array($this->configuredSettings) ? $this->configuredSettings : [];
        if (
            ($saved['access_token'] ?? null) === ($baseline['access_token'] ?? null)
            && ($saved['refresh_token'] ?? null) === ($baseline['refresh_token'] ?? null)
            && ($saved['expires_at'] ?? null) === ($baseline['expires_at'] ?? null)
        ) {
            return null;
        }

        return $saved;
    }

    /**
     * Read the CURRENT stored document through the read seam.
     *
     * Fails OPEN to null when no reader is bound or the read itself throws:
     * a settings-store flake must never become a credential-custody outage —
     * the plugin keeps operating on its last-observed document (and the
     * ordinary rotation guards still hold), with the failure named.
     *
     * @return array<string, mixed>|null
     */
    private function readStoredDocument(): ?array
    {
        if (!$this->settingsRepository instanceof TraktSettingsReader) {
            return null;
        }

        try {
            return $this->settingsRepository->current();
        } catch (\Throwable $e) {
            $this->logger->warning('Trakt plugin: settings read seam failed; custody checks degraded', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Build the TraktApi from the operator config — the composition root and
     * the single normalized source of OAuth client credentials (PG-128).
     *
     * TraktApi used to re-read the server's `config/scrobblers/trakt.php`
     * through its own private include chain, so the redirect URI existed in
     * two readers with two normalization rules (the shadow copy even
     * accepted an empty string). One reader now normalizes and injects.
     * Missing credentials used to decline in total silence — that ends here
     * too: the log names the missing keys.
     *
     * @param array<string, mixed>|null $operatorConfig Config overlay seam for
     *                                                  tests; null loads the
     *                                                  operator config file
     *
     * @return void
     */
    private function initApi(?array $operatorConfig = null): void
    {
        if ($this->api !== null) {
            return;
        }

        $config = $operatorConfig ?? $this->loadConfig();

        $clientId = is_string($config['client_id'] ?? null) ? $config['client_id'] : '';
        $clientSecret = is_string($config['client_secret'] ?? null) ? $config['client_secret'] : '';

        $missing = [];
        if ($clientId === '') {
            $missing[] = 'client_id';
        }
        if ($clientSecret === '') {
            $missing[] = 'client_secret';
        }

        if ($missing !== []) {
            $this->logger->warning(
                'Trakt plugin: operator config is missing ' . implode(', ', $missing)
                . '; Trakt OAuth API client was not initialized'
            );
            return;
        }

        // Empty string is normalized to "absent": it is not a URI, and the
        // shadow loader used to hand it to Trakt verbatim. Absent is no
        // longer substituted with a placeholder (finding trakt-042) — it is
        // reported, and the API client refuses the ceremony legs that need it.
        $configuredRedirect = $config['redirect_uri'] ?? null;
        $redirectUri = is_string($configuredRedirect) && $configuredRedirect !== ''
            ? $configuredRedirect
            : null;

        if ($redirectUri === null) {
            $this->logger->warning(
                'Trakt plugin: operator config has no redirect_uri; the OAuth authorize and'
                . ' code-exchange legs stay refused until one is configured'
                . ' (set TRAKT_REDIRECT_URI or trakt.redirect_uri to the callback'
                . ' registered with Trakt; there is no built-in default)'
            );
        }

        // S-trakt-053 (finding trakt-064): the unlink revoke rides its own
        // short-budget transport — best-effort cleanup must not be able to
        // stall the unlink path for the 15 s an ordinary API leg may take.
        //
        // S-trakt-040 (findings trakt-042/043/066): admission lives in the
        // client constructor, and a rejected value must not take the whole
        // plugin down at onEnable. The construction is wrapped so a malformed
        // or off-allowlist URL lands the same way missing credentials already
        // do: one warning naming what was wrong, and a null api — which
        // isConfigured() reads as "not run-ready", so every Trakt leg stays
        // inert instead of dialing a host the operator never meant.
        try {
            $this->api = new TraktApi(
                new HttpClient(),
                $clientId,
                $clientSecret,
                $this->logger,
                $redirectUri,
                null,
                new HttpClient(timeout: self::REVOKE_TIMEOUT_SEC)
            );
        } catch (TraktApiException $e) {
            $this->logger->warning(
                'Trakt plugin: operator config was rejected by URL admission; Trakt OAuth API'
                . ' client was not initialized (' . $e->getMessage() . ')'
            );
        }
    }

    /**
     * Whether the plugin may act: the `enabled` master switch AND a linked
     * account ({@see TraktSettings::isConfigured()} — tokens plus username)
     * AND a built API client. This is the run-readiness sense of
     * "configured"; for the credential-only meaning see
     * {@see TraktSettings::isConfigured()}.
     *
     * @return bool
     */
    private function isConfigured(): bool
    {
        return $this->enabled
            && $this->settings->isConfigured()
            && $this->api !== null;
    }

    /**
     * Look up a media item by ID.
     *
     * @param string $mediaItemId Media item UUID
     *
     * @return MediaItem|null
     */
    private function findMediaItem(string $mediaItemId): ?MediaItem
    {
        if ($this->itemRepository === null) {
            return null;
        }

        $row = $this->itemRepository->findById($mediaItemId);
        if ($row === null) {
            return null;
        }

        return MediaItem::fromRow($row);
    }

    /**
     * Compute the scrobble progress as a percentage (0-100) of the media's
     * total duration.
     *
     * Trakt's `/scrobble/{start|pause|stop}` endpoints require `progress` to be
     * a PERCENTAGE, not a raw position — sending seconds (the historic bug)
     * makes Trakt treat any multi-minute position as ≥100% and mark items
     * watched far too early. The playback events only carry a position in ticks,
     * so the duration is resolved from the {@see MediaItem} metadata:
     *  1. `duration_seconds` — the precise container length probed at scan/
     *     transcode time (preferred), else
     *  2. `runtime` — the TMDB runtime in MINUTES (converted to seconds).
     * When no duration is available the percent cannot be derived, so we return
     * 0.0 (a safe, in-range value) rather than a bogus seconds figure.
     *
     * @param MediaItem $item Media item being scrobbled.
     * @param int $positionTicks Playback position in the host's tick domain
     *     (seconds x {@see WatchHistory::TICKS_PER_SECOND} — the same constant
     *     every other tick computation in this plugin reads, review
     *     trakt__srphp M7: the historic 10_000_000 literal disagreed with the
     *     host's arithmetic scale and only matched because the test fixture
     *     fabricated the 100-ns value).
     *
     * @return float Progress percentage clamped to [0, 100], rounded to 2dp.
     */
    private function computeProgressPercent(MediaItem $item, int $positionTicks): float
    {
        $durationSeconds = $this->resolveDurationSeconds($item);
        if ($durationSeconds <= 0.0) {
            return 0.0;
        }

        $positionSeconds = $positionTicks / WatchHistory::TICKS_PER_SECOND;
        $percent = $positionSeconds / $durationSeconds * 100;

        if ($percent < 0.0) {
            return 0.0;
        }
        if ($percent > 100.0) {
            return 100.0;
        }

        return round($percent, 2);
    }

    /**
     * Resolve the media item's total duration, in seconds, from its metadata.
     *
     * Prefers the precise probed `duration_seconds` and falls back to the TMDB
     * `runtime` (minutes → seconds). Returns 0.0 when neither is a usable
     * positive number, signalling "duration unknown" to
     * {@see self::computeProgressPercent()}. The rule itself lives in
     * {@see DurationSizing} since PG-127 — the history pull reads the same
     * metadata pair and must not grow a second copy that can drift.
     *
     * @param MediaItem $item Media item being scrobbled.
     *
     * @return float Duration in seconds, or 0.0 when unknown.
     */
    private function resolveDurationSeconds(MediaItem $item): float
    {
        return DurationSizing::secondsFromMetadata($item->metadata);
    }

    /**
     * Sync completed playback to Trakt history.
     *
     * Credential law (PG-135, review trakt__secaudit #1 / trakt__srphp #12):
     * the push now mirrors the scheduled pull's recovery exactly — a 401
     * surfacing from {@see TraktHistorySync::syncPhlixToTrakt()} gets ONE
     * gated {@see self::refreshAfterAuthFailure()} followed by ONE re-push
     * through a freshly built sync (the re-push must carry the rotated
     * token); an unrecoverable or still-dead credential degrades LOUDLY.
     * On the parent the sync swallowed the auth error into a silent false,
     * so a stop-time revocation lost the completion credit with no recovery
     * ever attempted — and never told anyone.
     *
     * phlix-trakt-014 (+011): a push that transiently fails — or that is
     * skipped because an HTTP 429 defer window is open — is journaled via
     * {@see self::queuePushForReplay()} and replayed on a later scheduled
     * tick; Trakt's /sync/history endpoint is idempotent, so replay is
     * safe. WatchHistory's local row is already persisted by the time this
     * runs, so nothing Phlix-side is lost either way.
     *
     * PLATE2-TRAKT (S-trakt-08 r1 INFO-1 cure, owner-funded): the sync
     * layer's null result marks a push that LOCAL validation doomed (the
     * hasAnyId skip — the item carries no external ID, so no replay could
     * ever land it). Such completions are counted in the log but never
     * journaled: they must not burn MAX_ATTEMPTS cycles or evict
     * recoverable entries from the bounded journal. Only the transient
     * (false) class is worth a replay slot.
     *
     * @param string $mediaItemId Media item ID
     *
     * @return void
     */
    private function syncToTrakt(string $mediaItemId): void
    {
        if ($this->watchHistory === null || $this->api === null || $this->db === null) {
            return;
        }

        // S-trakt-012 (finding trakt-012): judge completion against the
        // linked owner's own row, not the sentinel — the gate above already
        // refused every other user's event when bound, so the binding IS
        // the event user here. Unbound installs keep the disclosed
        // single-row posture.
        $profileId = $this->resolveSyncProfileId();

        $entry = $this->watchHistory->getForMediaItem($profileId, $mediaItemId);
        $progress = $entry['progress_percent'] ?? 0;
        if ($entry === null || !is_numeric($progress) || (float) $progress < 90.0) {
            return;
        }

        $lastWatchedAt = $entry['last_watched_at'] ?? 'now';
        $durationTicks = $entry['duration_ticks'] ?? null;
        $watchedAt = is_string($lastWatchedAt) ? $lastWatchedAt : 'now';
        $duration = is_numeric($durationTicks) ? (int) $durationTicks : null;

        // phlix-trakt-011/014: inside an open 429 defer window, skip the
        // attempt entirely and queue the completion for the next tick's
        // replay instead of handing it to a known-active limiter.
        if (self::rateLimitActive()) {
            $this->queuePushForReplay($mediaItemId, $watchedAt, $duration);

            $this->logger->debug(
                'Trakt plugin: history push queued for replay — Trakt rate-limit window is active',
                ['media_item_id' => $mediaItemId]
            );

            return;
        }

        try {
            // S-trakt-07 (phlix-trakt-007): the gate above already read this
            // row; hand it down instead of paying a second identical SELECT
            // inside the sync layer.
            $outcome = $this->pushCompletedHistory($profileId, $mediaItemId, $watchedAt, $duration, $entry);

            if ($outcome === null) {
                $this->noteLocallyDoomedPush($mediaItemId);

                return;
            }

            if ($outcome === true) {
                // trakt-061: guard by the watched_at this send carried — a
                // fresher completion re-queued mid-flight is newer work and
                // must survive the stale send's cleanup.
                TraktPushJournal::forget($this->settings->username, $mediaItemId, $watchedAt);

                return;
            }

            // phlix-trakt-014: false = the push transiently failed (a 429
            // inside the sync layer surfaces this way). On the old code that
            // was the end of the item's story; now it is journaled for
            // replay. PLATE2-TRAKT: only this transient class reaches the
            // journal — the locally-doomed null class is classified above,
            // never journaled, because no replay of it can ever land.
            $this->queuePushForReplay($mediaItemId, $watchedAt, $duration);

            return;
        } catch (TraktAuthenticationException $e) {
            // One gated refresh, then exactly one re-push (see docblock).
            if (!$this->refreshAfterAuthFailure($e, 'history push')) {
                $this->logger->warning(
                    'Trakt plugin: history push dropped; expired access token and refresh failed'
                    . ' (manual re-authorization required)',
                    ['media_item_id' => $mediaItemId]
                );

                $this->queuePushForReplay($mediaItemId, $watchedAt, $duration);

                return;
            }

            try {
                // Fresh sync on CURRENT settings — the rotated token lives
                // in $this->settings now; a cached sync would replay the
                // dead credential the refresh just replaced. This arm keeps
                // its own row read (no $entry hand-down, unlike the first
                // push): a credential refresh sits between the gate and the
                // re-push, so the row is re-judged against CURRENT state.
                $outcome = $this->pushCompletedHistory($profileId, $mediaItemId, $watchedAt, $duration);

                if ($outcome === null) {
                    $this->noteLocallyDoomedPush($mediaItemId);

                    return;
                }

                if ($outcome === true) {
                    // trakt-061: same guard as the first success arm.
                    TraktPushJournal::forget($this->settings->username, $mediaItemId, $watchedAt);
                } else {
                    $this->queuePushForReplay($mediaItemId, $watchedAt, $duration);
                }
            } catch (TraktAuthenticationException $retryAuth) {
                $this->logger->error(
                    'Trakt plugin: history push still unauthorized after refresh; manual re-authorization required',
                    ['error' => $retryAuth->getMessage()],
                );

                // Keep it queued: the next scheduled tick runs credential
                // recovery first, and the entry replays behind it.
                $this->queuePushForReplay($mediaItemId, $watchedAt, $duration);
            }
        }
    }

    /**
     * Push ONE completion through a freshly built sync.
     *
     * Rebuilt per call via {@see self::makeHistorySync()} (asserting the
     * null-gate above) so every attempt — including the post-refresh
     * re-push — carries the plugin's CURRENT settings, the same reason the
     * pull re-mints its sync after recovery.
     *
     * @param string $profileId Row the sync layer re-reads the completion
     *     bar against — the caller's {@see self::resolveSyncProfileId()}
     *     verdict, threaded so push and pull honor one binding (S-trakt-012).
     * @param string $mediaItemId Media item that completed
     * @param string $watchedAt Last-watched timestamp (string form)
     * @param int|null $durationTicks Total duration when known
     * @param array<mixed, mixed>|null $existingRow The row the caller already
     *     read to gate the completion. S-trakt-07 (phlix-trakt-007): the stop
     *     path used to pay TWO identical watch-history SELECTs per event —
     *     one here, one inside the sync layer; handing the first read down
     *     collapses them. The journal replay arm passes null and keeps its
     *     fresh read: its law is to judge every attempt against the CURRENT
     *     row.
     *
     * @return bool|null Three-state outcome straight from the sync layer:
     *                   true = Trakt accepted the push; false = transient
     *                   failure, replay can help; null = local validation
     *                   doomed the push, replay can never succeed
     *                   (PLATE2-TRAKT).
     *
     * @throws TraktAuthenticationException Propagated for the caller's
     *                                      recovery law (PG-135).
     */
    private function pushCompletedHistory(
        string $profileId,
        string $mediaItemId,
        string $watchedAt,
        ?int $durationTicks,
        ?array $existingRow = null
    ): ?bool {
        return $this->makeHistorySync()->syncPhlixToTrakt(
            $profileId,
            $mediaItemId,
            $watchedAt,
            $durationTicks,
            $existingRow
        );
    }

    /**
     * PLATE2-TRAKT (S-trakt-08 r1 INFO-1 cure): the count arm for a
     * locally-doomed completion push. The sync layer already logged the
     * skip at its own classification point; this is the caller-side record
     * that the replay journal was deliberately NOT charged — a media item
     * with no external ID can never be accepted by /sync/history, so a
     * journal slot spent on it is a slot stolen from a completion that a
     * later tick could genuinely land.
     */
    private function noteLocallyDoomedPush(string $mediaItemId): void
    {
        $this->logger->debug(
            'Trakt plugin: history push not journaled — the item has no external ID,'
            . ' so a replay could never succeed',
            ['media_item_id' => $mediaItemId]
        );
    }

    /**
     * phlix-trakt-014: journal a completion push for replay on a later
     * tick. Queueing is gated on sync actually being usable (configured +
     * enabled) so a disabled plugin never accumulates entries; a journal
     * overflow eviction is logged LOUD — dropping a queued completion is
     * always worth hearing about.
     *
     * trakt-024 (S-trakt-023): the entry is stamped with the CURRENT
     * linked-account identity (the settings username as at enqueue), so
     * the drain can tell an entry queued for this account from one a
     * previous link left behind in the process-lifetime static store.
     *
     * PLATE2-TRAKT (r1 INFO-1 cure): callers classify before reaching this
     * door, so only transiently-failed pushes (the false class) are ever
     * queued. A locally-doomed completion (null class) is counted by
     * {@see self::noteLocallyDoomedPush()} instead — validate before
     * enqueue, so doomed entries can neither burn MAX_ATTEMPTS cycles nor
     * evict recoverable slots under MAX_ENTRIES.
     */
    private function queuePushForReplay(string $mediaItemId, string $watchedAt, ?int $durationTicks): void
    {
        if (!$this->settings->isConfigured() || !$this->settings->syncEnabled) {
            return;
        }

        $evicted = TraktPushJournal::enqueue($this->settings->username, $mediaItemId, $watchedAt, $durationTicks);
        if ($evicted !== null) {
            $this->logger->warning('Trakt plugin: push journal full; dropped oldest queued completion', [
                'dropped_media_item_id' => $evicted['mediaItemId'],
                'dropped_queued_at' => $evicted['queuedAt'],
            ]);
        }
    }

    /**
     * phlix-trakt-014: drain the replay journal — at most ONE attempt per
     * entry per tick, and the drain stops the moment a fresh 429 re-opens
     * the defer window (a failed entry simply stays queued until then).
     *
     * Trakt's /sync/history endpoint is idempotent, so a replay whose
     * original push actually landed is a no-op rather than a double count.
     * Entries that keep failing are dropped at
     * {@see TraktPushJournal::MAX_ATTEMPTS} with an error log. Dead
     * credentials are NOT a drop reason AND cost no attempt
     * (trakt-045/S-trakt-042): an auth-class failure on replay is a pure
     * defer — the next tick's {@see self::ensureFreshToken()} recovery
     * runs before the drain, so those entries stay queued with their
     * budget intact through an outage of any length. Before the cure every
     * 401 burned one MAX_ATTEMPTS charge and a linked-outage window
     * dropped queued completions outright.
     * PLATE2-TRAKT adds a second terminal arm with no attempt cost: an
     * entry that reports the locally-doomed null class on replay (its
     * external IDs vanished after it was legitimately queued) is dropped
     * LOUD — the journal only ever holds work that can still land.
     * trakt-024 (S-trakt-023) adds a third, checked before any attempt:
     * an entry whose queued identity is not the currently linked account
     * (unlink→relink inside one worker lifetime) is dropped LOUD without
     * a push — a completion of the old account must never land on the
     * new one. trakt-061 (S-trakt-042) guards the success/cap drops by
     * watched_at: the loop acts on a snapshot, so a stale send's forget
     * must not delete a completion that was re-queued fresher mid-flight.
     * S-trakt-009 (finding trakt-009) adds the time law: the drain yields
     * between entries once the tick's hrtime budget is exhausted, so the
     * replay leg of one callback is bounded by the same budget as the pull.
     * Never throws out into the scheduled tick.
     */
    private function replayPushJournal(): void
    {
        if (TraktPushJournal::count() === 0) {
            return;
        }

        // S-trakt-012: replay re-reads the completion bar through the SAME
        // profile resolution as a live push. The identity guard below
        // already drops entries queued under a different Trakt account; a
        // binding change within one account now scopes the replay to the
        // current owner's row rather than the sentinel.
        $profileId = $this->resolveSyncProfileId();

        foreach (TraktPushJournal::entries() as $entry) {
            if (self::rateLimitActive()) {
                return;
            }

            // S-trakt-009 (finding trakt-009): the drain yields BETWEEN
            // entries once the tick's aggregate hrtime budget is gone — a
            // full 100-entry journal must never hold the event loop past
            // the budget. Nothing is burned by the yield: entries are
            // process-lifetime and the endpoint idempotent, so the rest
            // replays on the next tick exactly as if this one had not run.
            if (self::tickBudgetExhausted()) {
                $this->logger->debug(
                    'Trakt plugin: push journal drain yielded — the tick time budget is exhausted;'
                    . ' the remaining entries replay on the next tick',
                    ['queued' => TraktPushJournal::count()]
                );

                return;
            }

            if ($entry['identity'] !== $this->settings->username) {
                // trakt-024: the linked account changed since this entry
                // was queued. Replaying it would push the old account's
                // completion into the new one — the static store outlives
                // the link, the authorization does not. Drop it LOUD.
                // Payload-independent by design: no watched_at guard.
                TraktPushJournal::forget($entry['identity'], $entry['mediaItemId']);

                $this->logger->warning(
                    'Trakt plugin: queued history completion dropped — the linked Trakt account changed'
                    . ' since it was queued; it will never be pushed to a different account',
                    ['media_item_id' => $entry['mediaItemId']]
                );

                continue;
            }

            try {
                $pushed = $this->pushCompletedHistory(
                    $profileId,
                    $entry['mediaItemId'],
                    $entry['watchedAt'],
                    $entry['durationTicks']
                );
            } catch (TraktAuthenticationException $e) {
                // trakt-045: dead credentials defer, they are not an
                // attempt. The next tick's ensureFreshToken() recovery
                // runs before this drain, so the entry waits out the
                // outage with its budget intact — no registerAttempt,
                // no cap drop.
                $this->logger->warning('Trakt plugin: queued history push deferred — credentials are dead;'
                    . ' the next tick recovers them first and the completion replays behind it', [
                    'media_item_id' => $entry['mediaItemId'],
                    'error' => $e->getMessage(),
                ]);

                continue;
            } catch (\Throwable $e) {
                $this->logger->warning('Trakt plugin: push replay attempt failed unexpectedly', [
                    'exception' => get_class($e),
                    'error' => $e->getMessage(),
                ]);

                $pushed = false;
            }

            if ($pushed === null) {
                // PLATE2-TRAKT: an entry legitimately journaled earlier
                // (transient class at enqueue time) can turn locally-doomed
                // on a later replay if the item's external IDs are gone.
                // It can never land on any future tick either, so forget it
                // LOUD right here — no slot, no attempt burn. trakt-061:
                // guarded by the snapshot's watched_at — a fresher
                // completion re-queued during this send is different work
                // and survives; it is retried next tick.
                if (TraktPushJournal::forget($entry['identity'], $entry['mediaItemId'], $entry['watchedAt'])) {
                    $this->logger->warning(
                        'Trakt plugin: queued history completion dropped — the item no longer has an external ID;'
                        . ' replay can never succeed',
                        ['media_item_id' => $entry['mediaItemId']]
                    );
                }

                continue;
            }

            if ($pushed) {
                // trakt-061: the send that landed carried the snapshot's
                // watched_at; if a fresher completion re-queued the same
                // item mid-flight, this forget is stale by construction and
                // the newer entry stays for the next tick (the endpoint is
                // idempotent, so replaying a landed completion is a no-op).
                if (TraktPushJournal::forget($entry['identity'], $entry['mediaItemId'], $entry['watchedAt'])) {
                    $this->logger->info('Trakt plugin: queued history completion replayed', [
                        'media_item_id' => $entry['mediaItemId'],
                    ]);
                }

                continue;
            }

            $attempts = TraktPushJournal::registerAttempt($entry['identity'], $entry['mediaItemId']);
            if ($attempts >= TraktPushJournal::MAX_ATTEMPTS) {
                // The cap counts failures of the CURRENT payload — a
                // fresher re-queue mid-flight reset the counter (trakt-046)
                // and this arm cannot fire against it; the watched_at guard
                // pins that belt-and-braces so the drop log can never
                // describe an entry that is not actually deleted.
                if (TraktPushJournal::forget($entry['identity'], $entry['mediaItemId'], $entry['watchedAt'])) {
                    $this->logger->error(
                        'Trakt plugin: queued history completion dropped after repeated push failures',
                        [
                            'media_item_id' => $entry['mediaItemId'],
                            'attempts' => $attempts,
                        ]
                    );
                }
            } else {
                $this->logger->warning('Trakt plugin: queued history push failed again; it stays journaled', [
                    'media_item_id' => $entry['mediaItemId'],
                    'attempts' => $attempts,
                ]);
            }
        }
    }

    /**
     * Resolve the configured sync interval, in seconds.
     *
     * The `sync_interval_minutes` setting was parsed into
     * {@see TraktSettings::$syncIntervalMinutes} and then IGNORED — the timer used
     * the hardcoded {@see self::SYNC_INTERVAL_SEC} constant, so changing the
     * setting in the admin UI did nothing. This makes it real.
     *
     * Guarded on BOTH ends against runaway admin input:
     *
     * - Floor: a zero, negative (or otherwise sub-one-minute) interval is NOT
     *   clamped to one minute — it is substituted with the default
     *   {@see self::SYNC_INTERVAL_SEC} and logged, because a resident Workerman
     *   worker must never arm a near-zero tick.
     * - Ceiling: anything above {@see self::MAX_SYNC_INTERVAL_MINUTES} is
     *   clamped there and logged. Without the ceiling an admin-sized int
     *   arms a timer for effectively forever, and PHP_INT_MAX would overflow
     *   the `* 60` conversion into a float — a TypeError against this
     *   int-typed method under strict_types.
     *
     * Both arms log on every read (arm path and the per-tick due gate): an
     * out-of-range setting is meant to be LOUD in the host log until fixed,
     * and a quiet substitution would hide a persisted bad value forever.
     */
    private function syncIntervalSeconds(): int
    {
        $minutes = $this->settings->syncIntervalMinutes;

        if ($minutes < 1) {
            $this->logger->warning(
                'Trakt plugin: sync_interval_minutes=' . $minutes . ' is below 1;'
                . ' falling back to the default 30-minute interval'
            );

            return self::SYNC_INTERVAL_SEC;
        }

        if ($minutes > self::MAX_SYNC_INTERVAL_MINUTES) {
            $this->logger->warning(
                'Trakt plugin: sync_interval_minutes=' . $minutes . ' is above the '
                . self::MAX_SYNC_INTERVAL_MINUTES . '-minute (7 day) ceiling; clamped'
            );

            return self::MAX_SYNC_INTERVAL_MINUTES * 60;
        }

        return $minutes * 60;
    }

    /**
     * Pure due decision for scheduled pulls.
     *
     * Deliberately mirrors the host sweep's decision function in phlix-server
     * src/Server/Integrations/Trakt/TraktSyncBoot.php::isDue() — the packages
     * share the persisted wire contract ({@see self::SYNC_STATE_KEY}: key name
     * plus int unix-timestamp shape), not a code dependency. A pull is due
     * when nothing has ever completed, when the recorded stamp sits in the
     * future (clock moved backwards — trust the pull, never suppress sync on
     * a broken stamp), or when a full interval has elapsed.
     *
     * @param int|null $lastRunAt Last completed pull (unix seconds; null = never).
     * @param int $intervalSeconds Sync cadence the decision is gated against.
     * @param int $now Reference unix seconds.
     *
     * @return bool True when a scheduled pull should run.
     */
    public static function scheduledPullDue(?int $lastRunAt, int $intervalSeconds, int $now): bool
    {
        if ($lastRunAt === null) {
            return true;
        }

        if ($lastRunAt > $now) {
            return true;
        }

        return ($now - $lastRunAt) >= max(0, $intervalSeconds);
    }

    /**
     * S-trakt-017 (finding trakt-017): deterministic per-process offset folded
     * into the periodic pull arm, in seconds.
     *
     * Every resident worker of one boot armed the sync timer at the identical
     * interval, so at every cadence boundary all N workers started a full walk
     * simultaneously — the completion ledger only stamps AFTER a pull
     * finishes, so nothing suppressed the simultaneous first starters.
     * Staggering the arm by a hash of the worker pid spreads those boundaries
     * so the ledger check has a completed stamp to act on before the siblings
     * fire.
     *
     * Pure and pid-keyed (not random): two processes get distinct offsets, a
     * process re-arming with the same cadence gets the same offset, and tests
     * can pin the bounds without seeding anything. The offset is capped at
     * {@see self::SYNC_START_JITTER_MAX_SEC} absolute AND at a quarter of the
     * cadence, so a 1-minute interval is never stretched out of proportion
     * while a 7-day one still staggers. A non-positive interval (or an
     * unresolvable pid — getmypid() fails on some SAPIs) yields 0: jitter is
     * an optimisation, never a reason to arm differently than before.
     *
     * @param int      $intervalSeconds The resolved cadence being armed.
     * @param int|false|null $pid Worker pid; null resolves the current process.
     */
    public static function scheduledPullStartJitter(int $intervalSeconds, int|false|null $pid = null): int
    {
        $pid ??= getmypid();

        $cap = (int) min(self::SYNC_START_JITTER_MAX_SEC, intdiv(max(0, $intervalSeconds), 4));

        if ($cap <= 0 || $pid === false || $pid <= 0) {
            return 0;
        }

        // crc32 is stable across processes and PHP builds (no per-boot hash
        // seed), and non-negative on 64-bit — the offset must never be a
        // surprise float or a negative pull-forward.
        return crc32('trakt-sync-' . $pid) % ($cap + 1);
    }

    /**
     * S-trakt-009 (finding trakt-009): arm the aggregate hrtime budget for
     * one scheduled-sync tick callback.
     *
     * Called by {@see self::runScheduledSync()} at callback entry and
     * released by {@see self::endTickBudget()} in its finally arm, so a
     * deadline never leaks into the next callback or into the on-demand
     * pull entry (which runs unbudgeted: it is host-requested, not a timer
     * callback). The walk ({@see TraktHistorySync::fetchAllPages()}) and the
     * journal drain ({@see self::replayPushJournal()}) stop at their next leg
     * boundary once {@see self::tickBudgetExhausted()} is true — work
     * resumes on the next tick, it never overruns inline.
     *
     * @param int $budgetMs Aggregate monotonic time the callback may spend.
     *                      A zero budget is already exhausted on the next
     *                      check — the deterministic seam for tests to stand
     *                      the budget down mid-walk without sleeping.
     */
    public static function beginTickBudget(int $budgetMs): void
    {
        self::$tickDeadlineNs = (int) hrtime(true) + max(0, $budgetMs) * 1000000;
    }

    /**
     * S-trakt-009: disarm the tick budget (see {@see self::beginTickBudget()}).
     */
    public static function endTickBudget(): void
    {
        self::$tickDeadlineNs = null;
    }

    /**
     * S-trakt-009: true while a tick callback holds its budget (armed and
     * not yet elapsed).
     */
    public static function tickBudgetActive(): bool
    {
        return self::$tickDeadlineNs !== null;
    }

    /**
     * S-trakt-009: true when the tick callback currently in flight has used
     * its aggregate time. Outside a tick (no deadline armed) this is always
     * false — the on-demand entries run unbudgeted, exactly as before.
     */
    public static function tickBudgetExhausted(): bool
    {
        return self::$tickDeadlineNs !== null && (int) hrtime(true) >= self::$tickDeadlineNs;
    }

    /**
     * phlix-trakt-011: consume a 429 hint by opening (or extending) the
     * process-wide defer window: now + min(max(0, retryAfter), the cap)
     * + the floor, saturating at PHP_INT_MAX (S-trakt-010). Called from
     * every arm that sees a {@see TraktRateLimitException}, which is where
     * the parsed hint used to die unconsumed.
     */
    public static function noteRateLimit(int $retryAfter, ?int $now = null): void
    {
        $now ??= time();
        $hint = min(max(0, $retryAfter), self::RATE_LIMIT_MAX_DEFER_SEC);
        $window = $hint + self::RATE_LIMIT_BACKOFF_FLOOR_SEC;
        // Saturate, never overflow: the raw sum of two sane ints is still an
        // int, but a hostile $now (or a future widening of the cap) must not
        // silently promote to float and TypeError on the ?int static.
        $until = $now > PHP_INT_MAX - $window ? PHP_INT_MAX : $now + $window;

        if ($until > (self::$rateLimitedUntil ?? 0)) {
            self::$rateLimitedUntil = $until;
        }
    }

    /**
     * phlix-trakt-011: true while an HTTP 429 defer window is open. Pulls,
     * scheduled ticks and history pushes consult this before touching the
     * network; scrobbles have no pre-gate — they consume the hint through
     * their own 429 arms and drop by design (ephemeral).
     */
    public static function rateLimitActive(?int $now = null): bool
    {
        return self::$rateLimitedUntil !== null
            && (int) ($now ?? time()) < self::$rateLimitedUntil;
    }

    /**
     * The defer window's end (epoch), or null when no window was ever opened.
     */
    public static function rateLimitedUntil(): ?int
    {
        return self::$rateLimitedUntil;
    }

    /**
     * @internal test seam — the process-lifetime window outlives any case.
     */
    public static function resetRateLimit(): void
    {
        self::$rateLimitedUntil = null;
    }

    /**
     * Resolve the optional shared-sync-state store from the container.
     *
     * Same optional-service posture as the settings repository and token
     * cipher: a missing, foreign-typed, half-conformed (read-only) or
     * throwing binding degrades to null — ungated legacy behavior — and never
     * fails the enable. A store counts as usable only when it carries BOTH
     * legs of the shared contract, getOverride (read) and set (write):
     * gating on reads alone could suppress every scheduler while nobody ever
     * stamps — bookkeeping trouble must never starve the sync.
     *
     * @param ContainerInterface $container Host PSR-11 container
     *
     * @return SettingsRepository|null The shared settings store, if usable.
     */
    private function resolveSyncStateStore(ContainerInterface $container): ?SettingsRepository
    {
        try {
            if (!$container->has(SettingsRepository::class)) {
                return null;
            }

            $repo = $container->get(SettingsRepository::class);

            if (!$repo instanceof SettingsRepository) {
                return null;
            }

            if (!method_exists($repo, 'getOverride') || !method_exists($repo, 'set')) {
                return null;
            }

            return $repo;
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Trakt plugin: shared sync state store unavailable; periodic pulls run ungated',
                ['error' => $e->getMessage()]
            );

            return null;
        }
    }

    /**
     * Read the shared last-COMPLETED-pull stamp.
     *
     * Every unusable shape — no store, no row, missing/non-int/non-positive
     * value, throwing read — is null, which the due decision reads as
     * "due". The stale-row posture mirrors the host's own ledger reader.
     *
     * @return int|null Unix seconds of the last completed pull, if recorded.
     */
    private function sharedLastRunAt(): ?int
    {
        if ($this->syncStateStore === null) {
            return null;
        }

        try {
            $row = $this->syncStateStore->getOverride(self::SYNC_STATE_KEY);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($row)) {
            return null;
        }

        $value = $row['value'] ?? null;

        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * Stamp the shared ledger after this process' scheduled pull completed.
     *
     * Host-law mirror (TraktSyncBoot::runIfDue): persist the completion time
     * only when the pull returned normally — a failed pull is never recorded
     * as done, so the next tick retries. A write failure warns and is
     * swallowed: the pull already happened, and a lost stamp merely lets one
     * more scheduler run inside the interval (the safe direction).
     *
     * @return void
     */
    private function recordScheduledPullCompletion(): void
    {
        if ($this->syncStateStore === null) {
            return;
        }

        try {
            $this->syncStateStore->set(self::SYNC_STATE_KEY, time(), 'int');
        } catch (\Throwable $e) {
            $this->logger->warning('Trakt plugin: could not persist scheduled-sync bookkeeping', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * B8: Schedule periodic Trakt→Phlix history sync.
     *
     * Uses Workerman\Timer::add() to run the sync every
     * {@see self::syncIntervalSeconds()}. Gracefully no-ops when
     * Workerman\Timer is unavailable (unit tests, CLI), when the plugin's
     * master `enabled` switch is off, or when two-way sync is disabled.
     *
     * The master switch must be honored HERE at arm time and again per tick
     * ({@see self::runScheduledSync()}): the host boots this plugin from its
     * own plugin-registry enabled column and never consults the plugin's
     * `enabled` SETTING, so the plugin is the sole enforcer of what
     * plugin.json/README document as the "Turns Trakt scrobbling
     * and sync on or off". A master-off boot arms nothing.
     *
     * Shared-state coordination (finding phlix-trakt-002): the plugin now
     * honors the host-persisted pull ledger {@see self::SYNC_STATE_KEY} —
     * the same stamp the host server's own worker-0 sweep reads and writes.
     * A store that resolves and reports a completed pull inside the last
     * interval suppresses arming here entirely: an active scheduler already
     * owns the cadence, and arming in every resident process (×14 HTTP
     * workers plus the library-scan and metadata-write siblings) is exactly
     * what used to multiply full pulls alongside the sweep. When no store
     * resolves — standalone installs, half-conformed bindings — the timer
     * arms as before, and every tick re-checks the shared stamp before
     * pulling. The suppression is after-the-fact, not atomic: the stamp is
     * written only when a pull COMPLETES, so processes firing in the same
     * second used to all start a full walk before the first one stamped
     * (finding trakt-017). The arm now folds
     * {@see self::scheduledPullStartJitter()} into its delay, so co-booted
     * workers reach each boundary staggered and the first completed pull
     * inside an interval wins while the staggered siblings self-silence. A
     * process that skipped arming re-checks at the next enable; while the
     * store stays readable the host sweep keeps the cadence.
     *
     * @param ContainerInterface $container Host PSR-11 container
     *
     * @return void
     */
    private function schedulePeriodicSync(ContainerInterface $container): void
    {
        if (!$this->enabled || !$this->settings->isConfigured() || !$this->settings->syncEnabled) {
            return;
        }

        $this->cancelPeriodicSyncTimer();
        $this->syncStateStore = $this->resolveSyncStateStore($container);

        if (
            $this->syncStateStore !== null
            && !self::scheduledPullDue($this->sharedLastRunAt(), $this->syncIntervalSeconds(), time())
        ) {
            $this->logger->info(
                'Trakt plugin: periodic timer not armed — a scheduled pull completed within the last'
                . ' interval (shared ' . self::SYNC_STATE_KEY . '); the active scheduler keeps the cadence'
            );

            return;
        }

        try {
            // syncIntervalSeconds() is deterministic over the readonly
            // settings (its out-of-range logging never changes the value),
            // so the due-gate read above and this arm read yield the same
            // cadence; this call shape is pinned by the source census tests.
            // S-trakt-017 (finding trakt-017): the cadence rides the arm plus
            // the per-process pid jitter, so the host's co-booted workers no
            // longer reach every cadence boundary in the same second — the
            // ledger stamp written after the first completion then has a real
            // chance to suppress the siblings before they pull.
            $intervalSeconds = $this->syncIntervalSeconds();
            $this->periodicSyncTimerId = \Workerman\Timer::add(
                $intervalSeconds + self::scheduledPullStartJitter($intervalSeconds),
                function (): void {
                    $this->runScheduledSync();
                }
            );
        } catch (\Throwable) {
            // Timer not available outside Workerman process (unit tests, CLI)
            $this->periodicSyncTimerId = null;
        }
    }

    /**
     * Cancel the periodic pull timer if one is live, clearing its id.
     *
     * Shared by re-arm (onEnable→schedulePeriodicSync must never stack a
     * second timer on top of a live one) and onDisable (a disabled plugin
     * must stop pulling entirely). Best-effort loud-free: outside a
     * Workerman environment there is no timer registry to cancel.
     *
     * @return void
     */
    private function cancelPeriodicSyncTimer(): void
    {
        if ($this->periodicSyncTimerId === null) {
            return;
        }

        try {
            \Workerman\Timer::del($this->periodicSyncTimerId);
        } catch (\Throwable) {
            // Nothing to cancel outside a Workerman process.
        }

        $this->periodicSyncTimerId = null;
    }

    /**
     * B8: Execute the periodic Trakt→Phlix sync.
     *
     * Called by the Workerman timer on each tick. Re-checks the master
     * `enabled` switch and the per-feature gates per decision (same law as
     * the scrobble handlers and {@see self::syncHistoryFromTrakt()}), so
     * turning the master off stops every subsequent tick even when the timer
     * was armed while it was on. Catches all exceptions so a failed sync
     * does not crash the worker. The pull runs through
     * {@see self::pullHistoryWithAuthRecovery()}, so a tick rotates an expired
     * token before hitting the API — historically the tick never refreshed at
     * all and a dead credential meant silent sync death (review
     * trakt__secaudit Major-2 / trakt__srphp M6).
     *
     * A tick whose due re-check ({@see self::scheduledPullDue()} against the
     * shared ledger) finds a completed pull inside the interval skips the
     * pull entirely but still drains the replay journal (phlix-trakt-006 —
     * suppression may cost the pull, never the journaled completions); a
     * normally returned pull stamps the ledger via
     * {@see self::recordScheduledPullCompletion()} — the host
     * TraktSyncBoot::runIfDue() law: record completion, never failure.
     * S-trakt-015 (finding trakt-015) sharpens it: a pull that SKIPPED
     * (auth-dead credential, failed refresh, still-401 after refresh —
     * the null arms of {@see self::pullHistoryWithAuthRecovery()}) never
     * stamps either, so the next tick retries on cadence instead of
     * waiting out a full interval behind a false completion.
     *
     * S-trakt-009 (finding trakt-009): the WHOLE callback rides one
     * aggregate hrtime budget ({@see self::SCHEDULED_TICK_BUDGET_MS}). The
     * page walk stops at its next page boundary and the journal drain stops
     * at its next entry once the budget is gone — a multi-page pull plus a
     * full 100-entry replay can no longer freeze the worker's event loop
     * inline for the worst-case ~27 minutes; the unfinished work simply
     * resumes on the next tick (the truncated walk never advances the
     * watermark, the un-drained entries never leave the journal). The
     * budget is checked at leg boundaries only, so the hard ceiling of one
     * callback is the budget plus a single in-flight blocking leg (capped by
     * the transport's own timeout).
     *
     * @return void
     */
    private function runScheduledSync(): void
    {
        // S-trakt-009: arm the per-callback budget at entry and release it
        // in the finally arm, so a deadline can never leak into the next
        // callback or into the unbudgeted on-demand pull entry.
        self::beginTickBudget(self::SCHEDULED_TICK_BUDGET_MS);

        try {
            $this->scheduledSyncTick();
        } finally {
            self::endTickBudget();
        }
    }

    /**
     * The scheduled tick body, running inside the per-callback time budget
     * armed by {@see self::runScheduledSync()} (see there for the laws).
     *
     * @return void
     */
    private function scheduledSyncTick(): void
    {
        if ($this->watchHistory === null || $this->api === null || $this->db === null) {
            return;
        }

        if (!$this->enabled) {
            $this->logger->debug('Trakt plugin: master switch disabled, skipping scheduled sync');

            return;
        }

        if (!$this->settings->isConfigured() || !$this->settings->syncEnabled) {
            return;
        }

        // phlix-trakt-011: an open 429 window defers the whole tick —
        // pulling now would only hit the limiter again. The tick is NOT
        // stamped, so the next one retries by cadence rather than waiting
        // out a full interval.
        if (self::rateLimitActive()) {
            $this->logger->debug(
                'Trakt plugin: scheduled sync tick deferred — Trakt rate-limit window is active',
                ['until' => self::rateLimitedUntil()]
            );

            return;
        }

        // Shared-ledger due gate (finding phlix-trakt-002): consult the same
        // persisted completion stamp the host sweep maintains before doing
        // pull work. Unresolved store => ungated legacy tick (standalone).
        if (
            $this->syncStateStore !== null
            && !self::scheduledPullDue($this->sharedLastRunAt(), $this->syncIntervalSeconds(), time())
        ) {
            $this->logger->debug(
                'Trakt plugin: scheduled sync tick skipped — a pull completed within the last interval (shared '
                . self::SYNC_STATE_KEY . ')'
            );

            // phlix-trakt-006: the suppression may skip the PULL only — it
            // must never strand journaled completions. The drain is local
            // work with its own per-entry rate-limit re-check, and skipping
            // the pull is precisely the coordinated-install case where this
            // process' journal would otherwise sit until the next due tick
            // (or, with the arm suppressed at enable, until the next
            // enable) — the README's replay promise stays live either way.
            $this->replayPushJournal();

            return;
        }

        try {
            // S-trakt-012 (finding trakt-022): the tick pulls into the
            // linked owner's profile row — the same resolution the push
            // path applies — and into the sentinel only while the link is
            // truly unbound (the posture README.md discloses).
            // S-trakt-015 (finding trakt-015): the shared ledger is stamped
            // only on a real completion. A null return means the pull never
            // reached Trakt (rate-limit window, credential-dead, refresh
            // failed, still-401 after refresh) — stamping it would claim this
            // interval as done and silence every sibling process' retry until
            // the next full cadence. An int, including 0, means the pull ran
            // and finished: zero rows written is still a completion.
            if ($this->pullHistoryWithAuthRecovery($this->resolveSyncProfileId()) !== null) {
                $this->recordScheduledPullCompletion();
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Trakt plugin: periodic sync failed', [
                'error' => $e->getMessage(),
            ]);
        }

        // phlix-trakt-014: drain any journaled completions once per tick
        // after the pull — each entry gets one attempt, replayed through
        // pushCompletedHistory (fresh sync per attempt, current token).
        $this->replayPushJournal();
    }

    /**
     * Execute one Trakt→Phlix pull with the full credential lifecycle.
     *
     * Single source for BOTH pull entries ({@see self::syncHistoryFromTrakt()}
     * and the timer tick {@see self::runScheduledSync()}), following the same
     * cannot-drift law as {@see self::makeHistorySync()}. Historically neither
     * entry refreshed the access token at all: once Trakt's long-lived token
     * expired, pulls kept dialing with the dead credential while the 401 fell
     * into the sync layer's blanket TraktApiException catch — one generic
     * warning per tick, permanent silent sync death until manual re-auth
     * (review trakt__secaudit Major-2 / trakt__srphp M6).
     *
     *  1. Proactive: {@see self::ensureFreshToken()} rotates an expired pair
     *     through the B4 single-flight gate (cheap no-op while fresh). If it
     *     cannot, the tick is skipped rather than grinding the API with a
     *     credential already known dead.
     *  2. Reactive: a 401 raised INSIDE the pull (server-side revocation the
     *     local clock cannot know) triggers exactly one gated
     *     {@see self::refreshAfterAuthFailure()} followed by exactly one
     *     re-pull — never a retry loop; a still-dead credential skips and
     *     the next tick re-tries on cadence.
     *
     * S-trakt-015 (finding trakt-015): the arms above never reached Trakt, so
     * they are NOT completions. The return is nullable so the scheduled tick
     * can tell "skipped" (null — do NOT stamp the shared completion ledger)
     * from "the pull ran and wrote zero rows" (int 0 — a genuine completion
     * that stamps and silences sibling ticks). The on-demand entry folds null
     * back to 0 for its int contract.
     *
     * @param string $profileId Profile to reconcile history into.
     *
     * @return int|null Number of local history entries written, or null when
     *                  the pull was skipped (rate-limit window, dead or
     *                  unrefreshable credential).
     */
    private function pullHistoryWithAuthRecovery(string $profileId): ?int
    {
        // phlix-trakt-011: the defer window is process-wide, so this gate
        // covers BOTH pull entries — the scheduled tick and the on-demand
        // syncHistoryFromTrakt(). Returning null here means "skipped, nothing
        // synced", the same contract the token-expiry skip already uses; the
        // journal is drained by both entries after the pull attempt
        // (phlix-trakt-006), and by a ledger-suppressed tick too.
        if (self::rateLimitActive()) {
            $this->logger->debug(
                'Trakt plugin: history pull deferred — Trakt rate-limit window is active',
                ['until' => self::rateLimitedUntil()]
            );

            return null;
        }

        if (!$this->ensureFreshToken()) {
            $this->logger->warning(
                'Trakt plugin: history pull skipped; expired access token and refresh failed'
                . ' (manual re-authorization required)'
            );

            return null;
        }

        try {
            return $this->makeHistorySync()->syncTraktToPhlix($profileId);
        } catch (TraktAuthenticationException $e) {
            // One gated refresh, then exactly one re-pull (see docblock).
            if (!$this->refreshAfterAuthFailure($e, 'history pull')) {
                return null;
            }

            try {
                return $this->makeHistorySync()->syncTraktToPhlix($profileId);
            } catch (TraktAuthenticationException $retryAuth) {
                $this->logger->error(
                    'Trakt plugin: history pull still unauthorized after refresh; manual re-authorization required',
                    ['error' => $retryAuth->getMessage()],
                );

                return null;
            }
        }
    }

    /**
     * Build a {@see TraktHistorySync} from the plugin's current collaborators.
     *
     * Single construction path shared by the scheduled pull tick
     * ({@see self::runScheduledSync()}), the on-demand pull entry point
     * ({@see self::syncHistoryFromTrakt()}) and the stop-event completion
     * push ({@see self::pushCompletedHistory()}) so the three cannot drift
     * — and so every post-refresh retry re-mints from CURRENT settings,
     * carrying the rotated token. Callers MUST have already asserted that
     * {@see $api}, {@see $watchHistory} and {@see $db} are non-null (all
     * three callers do). Overridable as a test seam.
     *
     * @return TraktHistorySync
     */
    protected function makeHistorySync(): TraktHistorySync
    {
        /** @var TraktApi $api */
        $api = $this->api;
        /** @var WatchHistory $watchHistory */
        $watchHistory = $this->watchHistory;
        /** @var Connection $db */
        $db = $this->db;

        return new TraktHistorySync(
            $api,
            $watchHistory,
            $this->settings,
            $db,
            $this->logger,
            // S-trakt-07 (phlix-trakt-007): the same shared store that
            // carries the pull-completion stamp also persists the history
            // watermark, so a cold worker resumes from the last trusted
            // frontier instead of re-paying the full walk. Null when no
            // usable store resolved — the memory-only S-trakt-06 posture.
            $this->syncStateStore
        );
    }

    /**
     * Load the operator's Trakt file/env configuration, with the admin
     * Settings overlay applied when the host binds a usable store.
     *
     * The include, the environment tier and the overlay all run through the
     * shared {@see TraktOperatorConfig::load()} — the single normalizing
     * source, so the plugin's config read cannot drift from it again. The
     * overlay handle comes from {@see self::resolveAdminOverlay()} (wire-time
     * container resolution): null when the host binds no
     * `Phlix\Admin\SettingsRepository`, which leaves file/env as the live
     * tiers — the same deliberate config/env-only call shape the host uses
     * for its token-key wiring.
     *
     * phlix-trakt-003 closed the split brain this method used to confess
     * (overlay never applied on the plugin path, env only visible through a
     * host file): admin-saved credentials now reach initApi() and the cipher
     * fallback here too, and a vendored install where the file path below is
     * dead still resolves its credentials and token_encryption_key from the
     * environment.
     *
     * Path law (verbatim current behavior, deliberately unchanged):
     * dirname(__DIR__, 5) . '/config/scrobblers/trakt.php'. In a vendored
     * install (<srv>/vendor/detain/phlix-plugin-trakt/src) that resolves
     * ABOVE the server root, so the file tier typically never loads — which
     * is survivable now precisely because the env/overlay tiers do not depend
     * on it. The host's own controller documents the same off-by-one class of
     * bug (TraktOAuthController::configPath()); any future depth correction
     * changes credential resolution and must be driven as a behavior change,
     * not a drive-by.
     *
     * @param string|null $configFile Test seam; null keeps the production
     *                                default path above.
     *
     * @return array<string, mixed>
     */
    private function loadConfig(?string $configFile = null): array
    {
        return TraktOperatorConfig::load(
            $configFile ?? dirname(__DIR__, 5) . '/config/scrobblers/trakt.php',
            $this->adminOverlay
        );
    }
}
