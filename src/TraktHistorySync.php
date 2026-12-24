<?php

/**
 * TraktHistorySync.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Trakt;

use Phlix\Admin\SettingsRepository;
use Phlix\Auth\WatchHistory;
use Phlix\Media\Library\MediaItem;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Handles two-way watch history sync between Trakt and Phlix.
 *
 * - Trakt→Phlix: Pulls Trakt watched history on schedule and writes local
 *   WatchHistory rows: new items, plus existing sub-threshold items, which
 *   are overwritten with a completed row (existing ≥ 90% rows and items
 *   with a live in-progress session are kept).
 *   Completed rows are sized from the Trakt entry runtime when present,
 *   else from local history/metadata duration (PG-127); only when neither
 *   side has one is the entry skipped to preserve local state.
 * - Phlix→Trakt: Pushes local WatchHistory entries (≥ 90%) to Trakt
 *   after PlaybackStopped events where completion threshold was met.
 *
 * Seam status (PG-141): the ratings surface on this class
 * ({@see self::syncRatingsTraktToPhlix()} and
 * {@see self::syncRatingsPhlixToTrakt()}) is implemented but
 * DELIBERATELY UNWIRED — it has zero production callers. The watch
 * history pair above is the only wired two-way flow; the ratings
 * entries await a future wiring wave that gives them a trigger.
 *
 * Pre-wiring hardening (S-trakt-025, findings trakt-026 + trakt-056): the
 * seam stays unwired, and the two things that would have made wiring it
 * unsafe are cured here first, before PG-141 ever lands a trigger.
 * Title/year resolution is now EXACT normalized title+year equality that
 * REFUSES an ambiguous bind instead of a `name LIKE '%title%' LIMIT 1`
 * substring guess, so a remote account can no longer name a popular
 * fragment and steer a rating onto an unintended local item (trakt-026);
 * and the ratings pull batch-resolves every media item id plus the one
 * profile owner BEFORE its first write instead of ~8 statements per entry,
 * so wiring it cannot import the trakt-007 N+1 failure mode (trakt-056).
 * The seam-unchanged guard test pins that no production caller appeared
 * while this hardening sat here.
 *
 * Pull efficiency (S-trakt-06 + S-trakt-07 / findings phlix-trakt-007 +
 * phlix-trakt-013): history walks request Trakt's maximum page size, a
 * per-username watermark turns a steady-state tick into a `start_at`
 * delta query instead of a full re-pull, unresolved entries are counted
 * and surfaced in the tick summary instead of dropped in silence, and
 * BOTH local reads of the walk are batched — the PG-127 metadata-duration
 * fallback (S-trakt-06) and the existing-row read pass A runs for every
 * entry (S-trakt-07, phlix-trakt-007) each ride one bound `IN (...)` query
 * per page-sized chunk instead of one SELECT per remote entry.
 * External-id resolution runs through the batch path only — the former
 * single-row lookup is retired (S-trakt-025), and the batch compares in
 * the JSON_UNQUOTE'd string domain, so numeric-stored and string-stored
 * metadata ids resolve identically. The
 * watermark advances past entries that failed to resolve, so an entry for
 * media added to the library later is retried only at the next full pull —
 * the documented trade of the delta walk. S-trakt-07 moved the watermark
 * itself from process memory to the host settings ledger
 * ({@see TraktPlugin::HISTORY_WATERMARK_KEY}), so a full pull now happens
 * when no ledger has ever been written (or the store is unbound), not on
 * every worker restart; a truncated walk still re-walks next tick.
 *
 * @package Phlix\Plugins\Scrobbler\Trakt
 * @since 1.1.0
 */
class TraktHistorySync
{
    private readonly LoggerInterface $logger;

    /**
     * Process-lifetime history watermarks keyed by Trakt username: the
     * newest strictly-parseable watched_at (unix epoch) reached by a
     * completed, non-truncated walk, sent as `start_at` on later walks so
     * steady-state ticks fetch only the delta (S-trakt-06 / phlix-trakt-007).
     *
     * Static on purpose: {@see TraktPlugin::makeHistorySync()} hands out a
     * NEW instance for every scheduled pull, so an instance property would
     * reset each tick and the watermark would never apply.
     *
     * S-trakt-07 (phlix-trakt-007, cold-restart half): this map is no
     * longer the whole store. When the host binds a usable settings ledger
     * ({@see self::$watermarkStore}) the frontier ALSO rides
     * {@see TraktPlugin::HISTORY_WATERMARK_KEY}, so a worker restart resumes
     * from the last trusted point instead of re-paying the full walk; this
     * map stays as the in-process cache and as the entire store for a
     * standalone install with no ledger (the S-trakt-06 posture). Reads take
     * the higher of the two, writes move both — the frontier is
     * forward-only, so a lost write costs one re-walk and never skips
     * history.
     *
     * Keyed by username only: the watermark tracks the ONE connected Trakt
     * account's history, whichever Phlix profile row the pull writes.
     * Sound for today's single-account sync; a future multi-account pull
     * must key by (account, username) instead.
     *
     * @var array<string, int>
     */
    private static array $historyWatermarks = [];

    /**
     * phlix-trakt-011: set when a page-walk was cut short by an HTTP 429.
     * S-trakt-009 (finding trakt-009): also set when the tick's aggregate
     * hrtime budget ran out mid-walk. The walk's fetched pages are still
     * processed, but any truncated walk must not advance the watermark —
     * the next tick re-walks from the last trusted point. Per-instance (a
     * fresh sync instance runs every tick), unlike the process-lifetime
     * watermark map above.
     */
    private bool $truncatedWalk = false;

    /**
     * S-trakt-07 (phlix-trakt-007): the host settings ledger the history
     * watermark is persisted to, resolved by {@see TraktPlugin} from the
     * same shared store that carries the pull-completion stamp. Null when
     * no usable store is bound (a standalone install, or a direct test
     * construction): the watermark then stays process-lifetime only — the
     * S-trakt-06 shape — and a restart re-pays the full walk.
     */
    private ?SettingsRepository $watermarkStore;

    /**
     * @param TraktApi $api Trakt API client
     * @param WatchHistory $watchHistory Local watch history repository
     * @param TraktSettings $settings User settings
     * @param \Workerman\MySQL\Connection $db Database connection for media item lookups
     * @param LoggerInterface|null $logger Optional PSR-3 logger
     * @param SettingsRepository|null $watermarkStore Optional host settings
     *        ledger used to persist the history watermark across restarts
     *        (S-trakt-07). Only the two legs the ledger contract needs —
     *        getOverride (read) and set (write) — are ever called; a store
     *        missing either degrades to the memory-only posture.
     */
    public function __construct(
        private readonly TraktApi $api,
        private readonly WatchHistory $watchHistory,
        private readonly TraktSettings $settings,
        private readonly \Workerman\MySQL\Connection $db,
        ?LoggerInterface $logger = null,
        ?SettingsRepository $watermarkStore = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->watermarkStore = $watermarkStore;
    }

    /**
     * Items requested per Trakt history/ratings page.
     *
     * S-trakt-06 (phlix-trakt-007): both endpoints accept up to 1,000
     * items per call (TraktApi clamps at that maximum); asking for only
     * 100 multiplied every full walk by ten.
     */
    private const HISTORY_PAGE_SIZE = 1000;

    /**
     * Hard ceiling on pages fetched in one sync.
     *
     * 10 pages x 1,000 items = 10,000 watched entries — the same worst-case
     * walk capacity the old 100 x 100 shape carried, reached with ten times
     * fewer requests, comfortably above any real library. This exists so a
     * malformed API response that never returns a short page cannot spin
     * forever inside a resident Workerman worker.
     */
    private const HISTORY_MAX_PAGES = 10;

    /**
     * trakt-048 (S-trakt-044): a local watch-history row in playing/paused
     * status whose `last_watched_at` heartbeat falls inside this window is
     * a LIVE session and is skipped by the Trakt→Phlix pull. The host
     * stamps that column with the row's write instant (ON UPDATE
     * CURRENT_TIMESTAMP), so the freshest progress write is the heartbeat
     * this seam can see. 15 minutes sits comfortably above any real
     * progress-report cadence: a false "live" costs at most that row's
     * import until the next full pull (the watermark walks past it in the
     * meantime), while a false "not live" is the clobber this guard exists
     * to stop — so the read is deliberately generous.
     */
    private const LIVE_SESSION_WINDOW_SECONDS = 900;

    /**
     * Walk ONE paginated Trakt list endpoint to completion (PG-133).
     *
     * Single pager shared by the history pull and the ratings pull. Both
     * endpoints page the same way (a limit parameter, honoured up to the
     * Trakt maximum {@see self::HISTORY_PAGE_SIZE}) and both signal the end
     * of results the same way (a short or empty page), so they get ONE loop
     * — the history pager's stop laws generalized rather than a second
     * near-copy grown beside it (the PG-130 lesson applied before the drift
     * can happen: the ratings surface used to fetch page 1 only, silently
     * dropping everything past the first page of ratings).
     *
     * Stops at the first short page (fewer items than requested) and is
     * bounded by {@see self::HISTORY_MAX_PAGES}. Endpoint errors —
     * transient or credential — propagate verbatim; each caller decides
     * its own degradation law.
     *
     * Pacing (phlix-trakt-008): the process-wide rate-limit window is
     * consulted at EVERY page boundary, before the request goes out. A
     * walk that starts inside an open window fires no request at all, and
     * a mid-walk 429 — whose Retry-After opens the window the same tick —
     * stops the walk at that page instead of bursting the remaining
     * pages into a known-limited endpoint. Both arms mark the walk
     * truncated, so the watermark is kept and a later tick re-walks.
     *
     * Time budget (S-trakt-009 / finding trakt-009): the tick's aggregate
     * hrtime deadline ({@see TraktPlugin::tickBudgetExhausted()}) is
     * consulted at the SAME boundary. A walk that runs out of time stops
     * with the pages kept and marks itself truncated — the budget is what
     * chunks the walk across ticks, so a long history resumes page by page
     * instead of freezing the worker event loop inline. Outside a scheduled
     * tick no deadline is armed and the walk runs to its page cap as before.
     *
     * @param callable(int): array<mixed> $fetchPage Receives the 1-based
     *        page number, returns that page's items.
     * @param string $what Label woven into the cap warning ("history",
     *        "ratings") — for "history" the line is byte-ident to the
     *        pager's original.
     *
     * @return array<mixed> Every item across all pages.
     *
     * @throws TraktApiException|TraktAuthenticationException whatever the
     *         endpoint raises (see sync-entry docblocks for the law).
     */
    private function fetchAllPages(callable $fetchPage, string $what): array
    {
        $all = [];

        for ($page = 1; $page <= self::HISTORY_MAX_PAGES; $page++) {
            // S-trakt-009 (finding trakt-009): the tick's aggregate hrtime
            // budget is consulted at EVERY page boundary alongside the
            // limiter. A walk that runs out of time stops with the pages
            // kept and marks itself truncated, so the watermark is kept and
            // the un-fetched tail re-walks on the next tick — the chunked
            // walk resumes by cadence, it never overruns inline. Checked
            // only while a tick holds a deadline: the on-demand entries run
            // unbudgeted exactly as before.
            if (TraktPlugin::tickBudgetExhausted()) {
                $this->truncatedWalk = true;

                $this->logger->warning(
                    'Trakt history sync: tick time budget exhausted mid-'
                    . $what . ' walk; stopping before page ' . $page,
                    [
                        'budget_ms' => TraktPlugin::SCHEDULED_TICK_BUDGET_MS,
                        'pages_fetched' => $page - 1,
                        'items_kept' => count($all),
                    ]
                );

                break;
            }

            // phlix-trakt-008: honour Retry-After before page N+1 — the
            // limiter is consulted mid-walk, not only at the tick entry.
            // An open window stops the walk with the pages kept; marking
            // it truncated keeps the watermark at its last trusted point
            // so a later tick re-walks the un-fetched tail.
            if (TraktPlugin::rateLimitActive()) {
                $this->truncatedWalk = true;

                $this->logger->warning(
                    'Trakt history sync: rate-limit window active mid-'
                    . $what . ' walk; stopping before page ' . $page,
                    [
                        'until' => TraktPlugin::rateLimitedUntil(),
                        'pages_fetched' => $page - 1,
                        'items_kept' => count($all),
                    ]
                );

                break;
            }

            try {
                $batch = $fetchPage($page);
            } catch (TraktRateLimitException $e) {
                // phlix-trakt-011: a mid-walk 429 no longer discards the walk.
                // The window is noted for the whole process, the pages fetched
                // so far are kept and processed normally, and the truncated
                // walk below must not advance the watermark (re-walk next tick).
                // phlix-trakt-008: the noted window is what paces the walk —
                // the loop-top check above stops before page N+1, so the
                // remaining pages are never burst into the limiter.
                TraktPlugin::noteRateLimit($e->retryAfter);
                $this->truncatedWalk = true;

                $this->logger->warning(
                    'Trakt history sync: rate limited mid-' . $what . ' walk; keeping the fetched pages',
                    [
                        'retry_after' => $e->retryAfter,
                        'pages_fetched' => $page - 1,
                        'items_kept' => count($all),
                    ]
                );

                break;
            }

            $count = count($batch);
            if ($count === 0) {
                break;
            }

            foreach ($batch as $item) {
                $all[] = $item;
            }

            // A short page means there is no next one.
            if ($count < self::HISTORY_PAGE_SIZE) {
                return $all;
            }
        }

        // Only reachable by hitting the page cap, which means the stream is
        // larger than we are willing to pull in one pass. Say so — a silently
        // truncated import is the defect this pager exists to fix.
        $this->logger->warning('Trakt history sync: hit the page cap; ' . $what . ' may be incomplete', [
            'pages_fetched' => self::HISTORY_MAX_PAGES,
            'items_fetched' => count($all),
        ]);

        return $all;
    }

    /**
     * Fetch the user's COMPLETE watched history, following pagination.
     *
     * Previously this took only page 1 with a limit of 100, so any user with more
     * than 100 watched items had the remainder silently dropped — the sync
     * reported success having imported a truncated history. The walk itself is
     * the shared {@see self::fetchAllPages()} law.
     *
     * S-trakt-06 (phlix-trakt-007): when this process already walked the
     * history for this username, the walk resumes from the stored watermark
     * (`start_at`) and pulls only the delta.
     *
     * S-trakt-07 (phlix-trakt-007, cold-restart half): the frontier is now
     * read from the persisted ledger first (falling back to the
     * process-lifetime cache), so a cold process resumes where the last
     * completed walk stopped. Only a first-ever walk — or a store that
     * cannot be read, or a walk the last tick truncated — still performs
     * the full pull.
     *
     * @return array<mixed> Every watched item across all pages.
     *
     * @throws TraktApiException On API error.
     */
    private function fetchAllWatchedHistory(): array
    {
        $username = $this->settings->username;
        $startAt = $this->historyWatermarkFor($username);

        return $this->fetchAllPages(
            fn (int $page): array => $this->api->getWatchedHistory(
                $username,
                $this->settings->accessToken ?? '',
                $page,
                self::HISTORY_PAGE_SIZE,
                $startAt
            ),
            'history'
        );
    }

    /**
     * Fetch the user's COMPLETE ratings list, following pagination (PG-133).
     *
     * The ratings pull carried the history pull's original truncation
     * defect in full: one unparameterized getRatings() call, so every user
     * with more than 100 ratings silently synced a page-1 slice while the
     * sync logged success. Same walk, same stop laws, 'all' type filter.
     *
     * @return array<mixed> Every rated item across all pages.
     *
     * @throws TraktApiException On API error.
     */
    private function fetchAllRatings(): array
    {
        return $this->fetchAllPages(
            fn (int $page): array => $this->api->getRatings(
                $this->settings->username,
                $this->settings->accessToken ?? '',
                'all',
                $page,
                self::HISTORY_PAGE_SIZE
            ),
            'ratings'
        );
    }

    /**
     * Pull watched history from Trakt into Phlix local history for one profile.
     *
     * Transient API failures are logged and yield a 0-count return WITHOUT
     * touching local state; an {@see TraktAuthenticationException} is
     * rethrown — credential recovery (one gated refresh then one re-pull) is
     * the pull entries' job in {@see TraktPlugin}, not this layer's.
     *
     * Conflict policy (PG-004: folded here from an orphaned block that used
     * to float above HISTORY_PAGE_SIZE — one method, one contract): there is
     * no timestamp comparison. A local entry already at ≥ 90% completion
     * always wins (skipped), and so does an entry with a LIVE in-progress
     * session — a playing/paused row whose last_watched_at heartbeat is
     * inside {@see self::LIVE_SESSION_WINDOW_SECONDS} (trakt-048 /
     * S-trakt-044): "below threshold" used to include the resume position
     * of a session being watched right now, and the write-instant
     * completion stamped below both clobbered that position and promoted
     * the still-playing item into Recently Watched. A local entry below the
     * threshold WITHOUT a fresh heartbeat is overwritten unconditionally
     * with a completed Trakt row regardless of when either side was
     * watched. The parsed `watchedAt` is log context only. (A true
     * "last-write-wins by watchedAt" merge is NOT implemented; shipping one
     * would be a behavior change, not a correction of prose.)
     *
     * Chronology disclosure (finding phlix-trakt-009): the host watch-history
     * write seam {@see WatchHistory::updateProgress()} accepts no event
     * timestamp, so a completion written by this pull is recorded as watched
     * at the moment the import runs, not at its Trakt `watched_at` instant.
     * A bulk import can therefore reorder Recently Watched / Continue
     * Watching listings. README.md "History and multi-user limitations"
     * states this to operators; restoring per-event chronology needs the
     * host seam to gain a timestamp parameter.
     *
     * @param string $profileId Profile ID to sync history for
     *
     * @return int Number of entries written (0 on transient fetch failure)
     *
     * @throws TraktAuthenticationException When Trakt rejects the credential
     */
    public function syncTraktToPhlix(string $profileId): int
    {
        if (!$this->settings->isConfigured()) {
            $this->logger->debug('Trakt history sync: plugin not configured, skipping Trakt→Phlix');
            return 0;
        }

        if (!$this->settings->syncEnabled) {
            $this->logger->debug('Trakt history sync: sync disabled, skipping Trakt→Phlix');
            return 0;
        }

        try {
            $history = $this->fetchAllWatchedHistory();
        } catch (TraktAuthenticationException $e) {
            // An authz failure is NOT a transient blip. Rethrow so the pull
            // entries in TraktPlugin can run their recovery ("one gated
            // refresh then one re-pull"); the historic blanket parent-catch
            // downgraded permanent silent sync death to one warning line
            // (review trakt__secaudit Major-2 / trakt__srphp M6).
            throw $e;
        } catch (TraktApiException $e) {
            $this->logger->warning('Trakt history sync: failed to fetch Trakt history', [
                'error' => $e->getMessage(),
            ]);
            return 0;
        }

        $written = 0;

        // S-trakt-06 (phlix-trakt-013): entries that cannot be matched to a
        // local media item are COUNTED and surfaced (per-entry debug line,
        // one tick-level warning, items_unresolved in the summary) instead
        // of vanishing — items_written:0 after a drop-heavy tick is now
        // distinguishable from a nothing-new tick.
        $unresolved = 0;

        // TRK-10: resolve external ids one page-sized chunk at a time — a
        // fixed number of queries per id-type per page instead of up to six
        // single-row lookups per history entry (N+1).
        $resolved = [];
        foreach (array_chunk($history, self::HISTORY_PAGE_SIZE, true) as $chunk) {
            foreach ($this->resolveMediaItemIdsBatch($chunk) as $k => $v) {
                $resolved[$k] = $v;
            }
        }

        // S-trakt-07 (phlix-trakt-007): pass A used to ask the host
        // repository for the local row of EVERY remote entry — up to 10,000
        // serial `WHERE profile_id = ? AND media_item_id = ?` SELECTs
        // before the first write, re-paid on each cold walk. All ids are
        // known here, so the rows the read-side decisions need ride ONE
        // bound IN (...) query per page-sized chunk, exactly like the
        // metadata prefetch below. Items with no local row are simply
        // absent from the map — the same null the per-entry read returned.
        $wantedRowIds = [];
        foreach ($resolved as $mediaItemId) {
            if ($mediaItemId !== null) {
                $wantedRowIds[$mediaItemId] = true;
            }
        }
        $existingByItemId = [];
        foreach (array_chunk(array_keys($wantedRowIds), self::HISTORY_PAGE_SIZE) as $chunk) {
            foreach ($this->prefetchWatchHistoryRows($profileId, $chunk) as $id => $row) {
                $existingByItemId[$id] = $row;
            }
        }

        // Pass A (S-trakt-06 / phlix-trakt-007): read-side decisions for every
        // entry, staging the writes. The PG-127 metadata-duration read that
        // used to run one SELECT per entry is queued here and served by ONE
        // batched prefetch in pass B — the ids are all known before any write.
        $candidates = [];
        $needMetadata = [];
        // Intra-tick dedup (r1): media items already staged for this tick.
        // Trakt returns several history rows per item (rewatches); the old
        // single pass caught the second row via a fresh re-read hitting the
        // 90%+ guard AFTER the first row's write. Pass A stages everything
        // before any write, so the staged id set replaces that re-read: a
        // duplicate takes the same one-skip, no-second-write shape.
        $stagedIds = [];

        foreach ($history as $itemKey => $item) {
            if (!is_array($item)) {
                $unresolved++;
                $this->logger->debug('Trakt history sync: malformed history entry (not an array), dropped', [
                    'entry_key' => $itemKey,
                ]);
                continue;
            }
            $mediaItemId = $resolved[$itemKey] ?? null;
            if ($mediaItemId === null) {
                $unresolved++;
                $this->logger->debug('Trakt history sync: history entry resolved to no local media item, dropped', [
                    'entry_key' => $itemKey,
                ]);
                continue;
            }
            if (isset($stagedIds[$mediaItemId])) {
                $this->logger->debug(
                    'Trakt history sync: duplicate history entry already staged in this tick, skipping',
                    ['media_item_id' => $mediaItemId]
                );
                continue;
            }

            $itemMap = [];
            foreach ($item as $iKey => $iValue) {
                if (is_string($iKey)) {
                    $itemMap[$iKey] = $iValue;
                }
            }

            // S-trakt-07: served from the batched prefetch above — one
            // IN (...) query per chunk replaced the per-entry SELECT. The
            // row is the raw watch_history record; every read below goes
            // through a typed boundary (parseProgressPercent,
            // hasLiveWatchSession, existingRowDurationTicks) that already
            // tolerates the driver's mixed column shapes, so the hydrated
            // getForMediaItem() shape and this one decide identically.
            $existing = $existingByItemId[$mediaItemId] ?? null;

            // PG-136: typed read boundary. The parent compared the raw mixed
            // value — under PHP 8's both-to-string rule a corrupt non-numeric
            // progress like 'n/a' compares GREATER than 90.0, so a broken row
            // silently protected itself from repair while the pull discarded
            // real Trakt history. A non-numeric value now parses to null —
            // "not known complete" — and the pull overwrites (repairs) it.
            $existingProgress = $existing === null
                ? null
                : $this->parseProgressPercent($existing['progress_percent'] ?? null);

            if ($existingProgress !== null && $existingProgress >= WatchHistory::COMPLETED_THRESHOLD) {
                $this->logger->debug('Trakt history sync: item already at 90%+, skipping', [
                    'media_item_id' => $mediaItemId,
                    'progress' => $existingProgress,
                ]);
                continue;
            }

            // trakt-048 (S-trakt-044): a live in-progress session outranks
            // the remote completion. Writing over it would clobber the
            // resume position the viewer is using right now and stamp the
            // row at the import instant, promoting a still-playing item
            // into Recently Watched.
            if ($this->hasLiveWatchSession($existing)) {
                $this->logger->debug(
                    'Trakt history sync: item has a live in-progress session, skipping',
                    ['media_item_id' => $mediaItemId]
                );
                continue;
            }

            $watchedAt = $this->parseWatchedAt($itemMap);
            $durationTicks = $this->extractDurationTicks($itemMap);

            if ($durationTicks <= 0) {
                // PG-127: the /users/{id}/history wire shape carries no
                // `runtime` on its embedded movie/episode objects, so this
                // branch is the NORM for a real pull — and until now every
                // such entry hit the preserve-skip below and the entire
                // imported history was silently discarded. Size the row
                // from local truth first: the existing sub-threshold row's
                // own duration_ticks, else the media item's metadata
                // duration (the same pair the scrobble path reads). The
                // first arm reads the row already in hand; the second is
                // deferred to the prefetched map in pass B.
                $durationTicks = $this->existingRowDurationTicks($existing);
                if ($durationTicks <= 0) {
                    $needMetadata[$mediaItemId] = true;
                }
            }

            $candidates[] = [$mediaItemId, $watchedAt, $durationTicks];
            $stagedIds[$mediaItemId] = true;
        }

        $metadataById = $needMetadata === []
            ? []
            : $this->prefetchMetadataJson(array_keys($needMetadata));

        // Pass B: the writes, in the original entry order, sized from the
        // staged values — one write per media item per tick, the shape the
        // old single pass reached via its post-write re-read.
        foreach ($candidates as [$mediaItemId, $watchedAt, $durationTicks]) {
            if ($durationTicks <= 0) {
                $durationTicks = $this->metadataDurationTicks($metadataById[$mediaItemId] ?? null);
            }

            if ($durationTicks <= 0) {
                // Neither Trakt nor Phlix could supply a duration for this
                // entry. Writing 0/0 into updateProgress has no "leave
                // unchanged" encoding (0 is not null), so it would zero an
                // existing row's position, duration and progress while
                // marking it completed — the same destructive class as the
                // rating-pull defect (review trakt__srphp C2). Preserving
                // local state is the only non-destructive option.
                $this->logger->warning(
                    'Trakt history sync: no Trakt or local duration; skipping write to preserve local progress',
                    ['media_item_id' => $mediaItemId]
                );
                continue;
            }

            // phlix-trakt-009: updateProgress() has no timestamp parameter,
            // so the completed row is stamped with the write instant and
            // $watchedAt above stays log context only — the chronology
            // limitation disclosed in README.md.
            $this->watchHistory->updateProgress(
                $profileId,
                $mediaItemId,
                $durationTicks,
                $durationTicks,
                WatchHistory::STATUS_COMPLETED
            );

            $written++;
            $this->logger->debug('Trakt history sync: wrote entry from Trakt', [
                'media_item_id' => $mediaItemId,
                'watched_at' => $watchedAt->format('c'),
            ]);
        }

        if ($unresolved > 0) {
            $this->logger->warning(
                'Trakt history sync: some Trakt history entries could not be resolved to local media items',
                ['profile_id' => $profileId, 'items_unresolved' => $unresolved]
            );
        }

        // phlix-trakt-007: only a walk that completed without truncating may
        // move the watermark; the delta start point is computed strictly.
        // phlix-trakt-011: a walk cut short by an HTTP 429 is a truncated
        // walk — the kept pages are processed, but next tick re-walks from
        // the last trusted point instead of skipping the un-fetched tail.
        // S-trakt-009: a walk stopped by the tick's time budget is the same
        // truncated class — the budget is what chunks the walk across ticks.
        if (!$this->truncatedWalk) {
            $this->advanceHistoryWatermark($this->settings->username, $history);
        }

        $this->logger->info('Trakt history sync: completed Trakt→Phlix sync', [
            'profile_id' => $profileId,
            'items_written' => $written,
            'items_unresolved' => $unresolved,
        ]);

        return $written;
    }

    /**
     * Sync Phlix local history → Trakt.
     *
     * Pushes local WatchHistory entries that have reached ≥ 90%
     * completion to Trakt so the user gets credit for the watch.
     *
     * Credential law (PG-135, mirroring the pull entries): a 401 is NOT a
     * transient blip and is not swallowed here — it rethrows so the calling
     * TraktPlugin::syncToTrakt() can run its one gated refresh and one
     * re-push. Only transient API failures degrade to a logged false.
     *
     * PLATE2-TRAKT (S-trakt-08 r1 INFO-1 cure, owner-funded): the result is
     * three-state so the caller can validate before it enqueues a replay.
     * A push refused by LOCAL validation — the hasAnyId skip, zero network
     * attempts made — is terminal for replay purposes and reports null; a
     * push that failed transiently (limiter window, API error) reports
     * false and remains worth journaling. The config/disabled/below-90%
     * guard arms keep reporting false: the plugin's own gate already refuses
     * to journal those, and the progress arm re-reads fresh data on every
     * attempt, so a later tick could legitimately land.
     *
     * @param string $profileId Profile row the completion bar is judged
     *                          against — resolved by the caller from the
     *                          link binding ({@see TraktPlugin::syncToTrakt()},
     *                          S-trakt-012 finding trakt-012), mirroring the
     *                          profile parameter of {@see self::syncTraktToPhlix()}
     *                          so push and pull cannot drift onto the
     *                          sentinel row independently.
     * @param string $mediaItemId Media item that reached 90%+ completion
     * @param string $lastWatchedAt When the item was last watched
     * @param int|null $durationTicks Total duration
     * @param array<mixed, mixed>|null $existingRow The caller's already-read
     *        local row for this (profile, item), when it holds one.
     *        S-trakt-07 (phlix-trakt-007): the stop path used to read this
     *        row twice — once to gate the push and again here — for one
     *        SELECT microseconds apart. A caller that just read it hands it
     *        over; the replay path, which must see the CURRENT row on every
     *        attempt (PLATE2 law above), passes null and keeps its own read.
     *
     * @return bool|null True when successfully pushed to Trakt; false when
     *                   the failure is transient (replay can help); null
     *                   when local validation doomed the push (no external
     *                   ID — replay can never succeed).
     *
     * @throws TraktAuthenticationException When the credential is rejected
     *                                      (401) — caller owns recovery.
     *
     * @since 1.1.0
     */
    public function syncPhlixToTrakt(
        string $profileId,
        string $mediaItemId,
        string $lastWatchedAt,
        ?int $durationTicks,
        ?array $existingRow = null
    ): ?bool {
        if (!$this->settings->isConfigured()) {
            $this->logger->debug('Trakt history sync: plugin not configured, skipping Phlix→Trakt');
            return false;
        }

        if (!$this->settings->syncEnabled) {
            $this->logger->debug('Trakt history sync: sync disabled, skipping Phlix→Trakt');
            return false;
        }

        // S-trakt-07: one read per stop event. The caller that already
        // loaded this row to gate the push hands it over instead of paying
        // a second identical SELECT; the journal replay path passes null
        // and re-reads, because its law is to judge each attempt against
        // the CURRENT row.
        $existing = $existingRow ?? $this->watchHistory->getForMediaItem($profileId, $mediaItemId);
        // PG-136: same typed read boundary as the pull arm (see there).
        // Non-numeric progress parses to null and the CONSERVATIVE arm
        // applies: an unknown row is not credited complete, no push.
        $existingProgress = $existing === null
            ? null
            : $this->parseProgressPercent($existing['progress_percent'] ?? null);
        if ($existingProgress === null || $existingProgress < WatchHistory::COMPLETED_THRESHOLD) {
            $this->logger->debug('Trakt history sync: item below 90%, skipping Phlix→Trakt', [
                'media_item_id' => $mediaItemId,
                'progress' => $existingProgress ?? 0,
            ]);
            return false;
        }

        try {
            $item = $this->buildMediaItem($mediaItemId, $existing);
            $watchedAt = $this->parseLastWatchedAt($lastWatchedAt);

            $response = $this->api->addToHistory($item, $watchedAt, $this->settings->accessToken ?? '');

            if (($response['skipped'] ?? null) === true) {
                // PG-129: the hasAnyId skip means nothing was pushed. On the
                // parent this path was a doomed POST that 400'd into the
                // exception arm below (also false) — the cheap skip keeps the
                // observable truth: a skipped push is NOT a successful one.
                // PLATE2-TRAKT (r1 INFO-1 cure): that same truth table now
                // separates the UNRETRYABLE class — zero attempts were made
                // and none ever could succeed, so null tells the caller to
                // count the skip instead of journaling a doomed replay.
                $this->logger->debug('Trakt history sync: Phlix→Trakt push skipped (no external ID)', [
                    'media_item_id' => $mediaItemId,
                ]);
                return null;
            }

            $this->logger->info('Trakt history sync: pushed to Trakt', [
                'media_item_id' => $mediaItemId,
            ]);

            return true;
        } catch (TraktAuthenticationException $e) {
            // Auth failures rethrow (see method docblock): only the caller
            // holds the credential-recovery machinery (gated refresh +
            // single re-push). Swallowing it here — the parent's blanket
            // parent-class catch — made a dead token a silent, permanent
            // push death (review trakt__secaudit #1 / trakt__srphp #12).
            throw $e;
        } catch (TraktRateLimitException $e) {
            // phlix-trakt-011/014: consume the hint for the whole process,
            // then return false so the caller's push journal keeps the
            // completion for replay on a later tick.
            TraktPlugin::noteRateLimit($e->retryAfter);

            $this->logger->warning('Trakt history sync: push rate limited; window noted', [
                'media_item_id' => $mediaItemId,
                'retry_after' => $e->retryAfter,
            ]);

            return false;
        } catch (TraktApiException $e) {
            $this->logger->warning('Trakt history sync: failed to push to Trakt', [
                'media_item_id' => $mediaItemId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Parse the stored last-watched timestamp, degrading loudly (PG-135,
     * secaudit #9): a malformed value used to throw straight out of
     * syncPhlixToTrakt — the try/catch only covers API errors — losing a
     * legitimately-completed watch to one corrupt string. The pull side's
     * {@see self::parseWatchedAt()} already had the right shape: warn,
     * fall back to "now". The credit still belongs on the board.
     *
     * @param string $lastWatchedAt Stored ISO-8601-ish timestamp, or 'now'
     *
     * @return \DateTimeImmutable Parsed time, or the current time on failure.
     */
    private function parseLastWatchedAt(string $lastWatchedAt): \DateTimeImmutable
    {
        try {
            return new \DateTimeImmutable($lastWatchedAt);
        } catch (\Exception $e) {
            $this->logger->warning('Trakt history sync: failed to parse last_watched_at; using current time', [
                'value' => $lastWatchedAt,
                'error' => $e->getMessage(),
            ]);

            return new \DateTimeImmutable();
        }
    }

    /**
     * Batch-resolve local media item ids for a page of Trakt history entries.
     *
     * The rules are the ones the per-entry lookup applied before S-trakt-025
     * retired it (tmdb, tvdb, imdb priority; JSON_EXTRACT equality first,
     * LIKE fallback second), batched: each id-type costs one JSON_EXTRACT
     * IN (...) query and at most one LIKE ... OR ... query for the whole
     * page. All values stay bound parameters; LIKE metacharacters in remote
     * values are neutralised.
     *
     * @param array<array-key, mixed> $items History entries keyed as the caller keys them
     *
     * @return array<array-key, string|null> Resolved local id (or null) per input key
     */
    private function resolveMediaItemIdsBatch(array $items): array
    {
        $resolved = [];
        /** @var array<array-key, array<mixed, mixed>> $idsByKey */
        $idsByKey = [];
        foreach ($items as $key => $item) {
            $resolved[$key] = null;
            if (!is_array($item)) {
                continue;
            }
            // No payload-driven shortcuts: resolution goes through the
            // external-id lookup ONLY. A pre-seeded '_resolved_media_item_id'
            // key is ignored (review trakt__srphp m14) — it would let an
            // UNTRUSTED Trakt payload force writes against an arbitrary
            // local media item id. Tests steer the DB double instead.
            $movie = $item['movie'] ?? null;
            $episode = $item['episode'] ?? null;
            if (is_array($movie) && isset($movie['ids']) && is_array($movie['ids'])) {
                $idsByKey[$key] = $movie['ids'];
            } elseif (is_array($episode) && isset($episode['ids']) && is_array($episode['ids'])) {
                $idsByKey[$key] = $episode['ids'];
            }
        }

        foreach (['tmdb', 'tvdb', 'imdb'] as $idType) {
            // value => list of still-unresolved keys wanting it
            $wanted = [];
            foreach ($idsByKey as $key => $ids) {
                if ($resolved[$key] !== null) {
                    continue;
                }
                $externalId = $ids[$idType] ?? null;
                if ($externalId === null || $externalId === '' || !is_scalar($externalId)) {
                    continue;
                }
                $wanted[(string) $externalId][] = $key;
            }
            if ($wanted === []) {
                continue;
            }

            // Pass 1: typed-key JSON equality, one IN (...) query.
            // S-trakt-06 (phlix-trakt-013): the compared side is wrapped in
            // JSON_UNQUOTE so it lands in the same string domain as the
            // bound values — a numeric-stored {"tmdb_id": 123} and a
            // string-stored {"tmdb_id": "123"} both match "123". S-trakt-025
            // retired the single-row lookup with it, so this is the ONE
            // external-id comparison domain in src/ and there is no second
            // path left to disagree with (the retired name stays banned).
            $values = array_map('strval', array_keys($wanted));
            $jsonPath = '$.' . $idType . '_id';
            $marks = implode(',', array_fill(0, count($values), '?'));
            $rows = $this->db->query(
                'SELECT id, JSON_UNQUOTE(JSON_EXTRACT(metadata_json, ?)) AS ext_id FROM media_items'
                . " WHERE JSON_UNQUOTE(JSON_EXTRACT(metadata_json, ?)) IN ($marks)",
                array_merge([$jsonPath, $jsonPath], $values)
            );
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $id = $this->parseIdColumnFromQueryResult([$row]);
                    $ext = $row['ext_id'] ?? null;
                    if ($id === null || !is_scalar($ext)) {
                        continue;
                    }
                    $ext = (string) $ext;
                    foreach ($wanted[$ext] ?? [] as $key) {
                        $resolved[$key] ??= $id;
                    }
                    unset($wanted[$ext]);
                }
            }

            if ($wanted === []) {
                continue;
            }

            // Pass 2: LIKE fallback (older MySQL / differently stored values),
            // one OR'd query for the values the JSON pass did not resolve.
            $patterns = [];
            $needles = [];
            foreach (array_keys($wanted) as $value) {
                $value = (string) $value;
                $patterns[] = '%"' . $idType . '\\_id":"' . self::escapeLikeWildcards($value) . '"%';
                $needles[$value] = '"' . $idType . '_id":"' . $value . '"';
            }
            $likeSql = implode(' OR ', array_fill(0, count($patterns), 'metadata_json LIKE ?'));
            $rows = $this->db->query(
                "SELECT id, metadata_json FROM media_items WHERE $likeSql",
                $patterns
            );
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = $this->parseIdColumnFromQueryResult([$row]);
                $meta = $row['metadata_json'] ?? null;
                if ($id === null || !is_string($meta)) {
                    continue;
                }
                foreach ($needles as $value => $needle) {
                    // LIKE under the default collation is case-insensitive.
                    if (isset($wanted[$value]) && stripos($meta, $needle) !== false) {
                        foreach ($wanted[$value] as $key) {
                            $resolved[$key] ??= $id;
                        }
                        unset($wanted[$value]);
                    }
                }
            }
        }

        return $resolved;
    }

    /**
     * Parse the host row's progress percentage at the read boundary (PG-136).
     *
     * One narrow typed reader for `progress_percent`, the template every
     * other host-row read in this class already follows (see
     * {@see self::parseIdColumnFromQueryResult()} below and the is_numeric
     * law in TraktPlugin's push gate). Numeric payloads — including the
     * numeric strings PDO's emulated prepares deliver — become floats;
     * anything else (corrupt strings, arrays, nulls) is NOT-KNOWN and comes
     * back null. Callers decide what unknown means: the pull overwrites the
     * row (repair), the push declines to credit it (conservative). The
     * parent compared the raw mixed value directly against the float
     * threshold, letting PHP 8's string-cast ordering silently invert both
     * guards ('n/a' >= 90.0 is TRUE; 'n/a' < 90.0 is FALSE).
     *
     * @param mixed $value Raw `progress_percent` from the host row
     *
     * @return float|null Percentage as a float, null when not numeric
     */
    private function parseProgressPercent(mixed $value): ?float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }

        return null;
    }

    /**
     * Decide whether a local watch-history row is a live in-progress
     * session the pull must not touch (trakt-048 / S-trakt-044).
     *
     * The row must carry a playing/paused status AND a `last_watched_at`
     * heartbeat inside {@see self::LIVE_SESSION_WINDOW_SECONDS}. Anything
     * unreadable — no row, absent/non-string status, absent or
     * unparseable stamp — answers false, the pre-existing import behavior:
     * the guard protects only a session the row positively shows to be
     * live, and never blocks an import on a guess (same conservative-read
     * law as {@see self::parseProgressPercent()} above, applied to the
     * other side of the conflict).
     *
     * @param array<mixed, mixed>|null $existing Local row from getForMediaItem()
     *
     * @return bool True when the row is a live session the pull must skip.
     */
    private function hasLiveWatchSession(?array $existing): bool
    {
        if ($existing === null) {
            return false;
        }

        $status = $existing['playback_status'] ?? null;
        if (
            !is_string($status)
            || ($status !== WatchHistory::STATUS_PLAYING && $status !== WatchHistory::STATUS_PAUSED)
        ) {
            return false;
        }

        $lastWatchedAt = $existing['last_watched_at'] ?? null;
        if (!is_string($lastWatchedAt) || $lastWatchedAt === '') {
            return false;
        }

        try {
            $heartbeat = new \DateTimeImmutable($lastWatchedAt);
        } catch (\Exception $e) {
            return false;
        }

        return $heartbeat->getTimestamp() >= time() - self::LIVE_SESSION_WINDOW_SECONDS;
    }

    /**
     * Extract the id column from a db query result, if present.
     *
     * The host db abstraction returns mixed; this is the single typed boundary
     * that parses a one-row SELECT result into its id value.
     *
     * @param mixed $result Raw db->query() return value.
     *
     * @return string|null The row's id as a string, null when absent.
     */
    private function parseIdColumnFromQueryResult(mixed $result): ?string
    {
        if (!is_array($result)) {
            return null;
        }

        $row = $result[0] ?? null;
        if (!is_array($row)) {
            return null;
        }

        $id = $row['id'] ?? null;
        if (is_string($id)) {
            return $id;
        }
        if (is_int($id)) {
            return (string) $id;
        }
        return null;
    }

    /**
     * Resolve a local media item ID by EXACT normalized title+year equality.
     *
     * S-trakt-025 (finding trakt-026): this fallback used to be
     * `name LIKE '%title%' ... LIMIT 1` — a substring guess on
     * upstream-supplied text, so a remote account could name a popular
     * fragment and bind a rating to an unintended local item, and LIMIT 1
     * silently kept whichever row the engine met first. The law now: the
     * remote title is normalised (whitespace collapsed, trimmed,
     * case-folded) and compared for EQUALITY, the year is compared in the
     * JSON_UNQUOTE string domain (the old '%"year":"NNNN"%' LIKE arm missed
     * a numeric-stored {"year":2024} outright), and a match against more
     * than one distinct local item is REFUSED loudly instead of resolved
     * by row order. Fail-closed everywhere: no unique exact hit, no bind.
     *
     * @param string $title Media title (remote text)
     * @param int|null $year Release year
     * @param string $type movie or episode
     *
     * @return string|null Local media_items.id when EXACTLY one item matches.
     */
    private function findMediaItemIdByExactTitleYear(string $title, ?int $year, string $type): ?string
    {
        $needle = self::normalizeTitleForMatch($title);
        if ($needle === '') {
            return null;
        }

        if ($year !== null) {
            $result = $this->db->query(
                'SELECT id FROM media_items WHERE LOWER(name) = ?'
                . " AND JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '\$.year')) = ? AND type = ?",
                [$needle, (string) $year, $type]
            );
        } else {
            $result = $this->db->query(
                'SELECT id FROM media_items WHERE LOWER(name) = ? AND type = ?',
                [$needle, $type]
            );
        }

        // Collect EVERY candidate — no LIMIT 1: which row the engine meets
        // first is storage order, and letting that decide the bind is the
        // unintended-item hole this cure closes. Dedupe by VALUE, not by
        // array key: PHP coerces a decimal-string key to int, and
        // parseIdColumnFromQueryResult lawfully returns (string) $id for an
        // INT id column, so a keyed set would hand array_key_first() an int
        // and the ?string return would die with a TypeError instead of the
        // fail-closed null this method promises (r1 finding 1).
        /** @var array<int, string> $candidates */
        $candidates = [];
        if (is_array($result)) {
            foreach ($result as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = $this->parseIdColumnFromQueryResult([$row]);
                if ($id !== null && !in_array($id, $candidates, true)) {
                    $candidates[] = $id;
                }
            }
        }

        if (count($candidates) > 1) {
            $this->logger->warning('Trakt history sync: exact title/year match ambiguous; refusing to bind', [
                'title' => RemoteText::bound($title),
                'year' => $year,
                'type' => $type,
                'candidates' => count($candidates),
            ]);

            return null;
        }

        $mediaItemId = count($candidates) === 1 ? ($candidates[0] ?? null) : null;
        if ($mediaItemId === null) {
            return null;
        }

        // Finding 032: $title is remote text (it lifted out of a Trakt
        // payload upstream of this fallback) — bound it on the way into
        // the log; year/type/id are locally-shaped values, not remote.
        $this->logger->debug('Trakt history sync: resolved media item via exact title/year fallback', [
            'title' => RemoteText::bound($title),
            'year' => $year,
            'type' => $type,
            'id' => $mediaItemId,
        ]);

        return $mediaItemId;
    }

    /**
     * Normalise a title for exact-equality matching (S-trakt-025).
     *
     * Collapse internal whitespace runs to single spaces, trim, case-fold.
     * A PCRE failure (invalid UTF-8 under /u) yields '' — fail-closed: an
     * unnormalisable remote title binds nothing.
     *
     * @param string $title Raw (possibly remote) title
     *
     * @return string Normalised needle, or '' when the title is unusable.
     */
    private static function normalizeTitleForMatch(string $title): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', $title);
        if ($collapsed === null) {
            return '';
        }

        return mb_strtolower(trim($collapsed));
    }

    /**
     * Neutralise MySQL LIKE metacharacters in a literal value.
     *
     * `%` (any run) and `_` (any single char) are wildcards inside a LIKE
     * pattern; MySQL's default LIKE escape character is the backslash. Values
     * that reach a LIKE pattern from a remote payload must have these escaped
     * or a hostile provider can widen a fuzzy match. Backslashes are doubled
     * first so pre-existing ones keep their literal meaning.
     *
     * @param string $value Raw remote-supplied literal
     *
     * @return string LIKE-safe literal (still bound as a parameter)
     *
     * @since 1.5.0
     */
    private static function escapeLikeWildcards(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Parse watched_at timestamp from a Trakt history item.
     *
     * @param array<string, mixed> $item Trakt history item
     *
     * @return \DateTimeImmutable
     */
    private function parseWatchedAt(array $item): \DateTimeImmutable
    {
        $watchedAt = $item['watched_at'] ?? null;
        if ($watchedAt !== null && is_string($watchedAt)) {
            try {
                return new \DateTimeImmutable($watchedAt);
            } catch (\Exception $e) {
                // Finding 032: both arms here are remote-derived text — the
                // unparsable watched_at value itself, and a DateTimeImmutable
                // message that embeds it — so both cross the RemoteText
                // boundary before reaching the log.
                $this->logger->warning('Trakt history sync: failed to parse watched_at timestamp', [
                    'watched_at' => RemoteText::bound($watchedAt),
                    'error' => RemoteText::bound($e->getMessage()),
                ]);
            }
        }
        return new \DateTimeImmutable();
    }

    /**
     * Extract duration in ticks from a Trakt history item.
     *
     * Trakt's `runtime` (top-level, or on the embedded movie/episode object)
     * is expressed in WHOLE MINUTES — the same unit as the TMDB-style
     * metadata `runtime` that {@see DurationSizing} scales by 60 on the
     * local arm. Reading it as seconds (TRK-S9) sized a 120-minute film at
     * two minutes, so both arms now agree to the tick. A non-positive
     * runtime is "unknown" (0), letting the caller fall back to local truth.
     *
     * phlix-trakt-034: a runtime that cannot survive an int-tick cast —
     * scientific notation saturating to INF, an infinity, or a magnitude
     * beyond int range — reads as unknown through the same 0 return, so a
     * corrupt payload field can never land 0 ticks or a wrapped duration
     * and always routes the caller to its local-truth fallback.
     *
     * Honest scope: {@see TraktApi::getWatchedHistory()} does not request
     * `extended=full`, so a real pull's default payload carries no runtime
     * and this arm returns 0; it fires only when an entry does supply one.
     *
     * @param array<string, mixed> $item Trakt history item
     *
     * @return int Duration in ticks (0 if unknown)
     */
    private function extractDurationTicks(array $item): int
    {
        $runtime = $item['runtime'] ?? null;
        if (!is_numeric($runtime)) {
            $movie = $item['movie'] ?? null;
            if (is_array($movie) && isset($movie['runtime']) && is_numeric($movie['runtime'])) {
                $runtime = $movie['runtime'];
            } else {
                $episode = $item['episode'] ?? null;
                if (is_array($episode) && isset($episode['runtime']) && is_numeric($episode['runtime'])) {
                    $runtime = $episode['runtime'];
                }
            }
        }

        $minutes = DurationSizing::positiveFiniteDuration($runtime);
        if ($minutes === null) {
            return 0;
        }

        return self::ticksFromSeconds($minutes * 60.0);
    }

    /**
     * Scale seconds to host ticks, reading overflow as unknown.
     *
     * phlix-trakt-034: `(int)` of a float beyond PHP_INT_MAX wraps to
     * garbage and `(int) INF` truncates to 0 on x86-64, so the seconds ×
     * TICKS_PER_SECOND product is gated BEFORE the cast. A product at or
     * past the int ceiling is not a duration, it is a corrupt field:
     * return 0 so callers take their local-truth fallback instead of
     * persisting a wrapped timestamp.
     *
     * @param float $seconds Duration in seconds (finite, positive)
     *
     * @return int Duration in ticks (0 if beyond int range)
     */
    private static function ticksFromSeconds(float $seconds): int
    {
        $ticks = $seconds * WatchHistory::TICKS_PER_SECOND;

        if (!is_finite($ticks) || $ticks >= (float) PHP_INT_MAX) {
            return 0;
        }

        return (int) round($ticks);
    }

    /**
     * Size a completed-history row from local truth (PG-127).
     *
     * Split into its two arms by S-trakt-06 so the history loop can batch
     * the metadata reads: {@see self::existingRowDurationTicks()} reads the
     * host row already in hand, {@see self::metadataDurationTicks()} sizes
     * from a prefetched metadata_json value. Laws are unchanged: first arm
     * already-trusted local state (no query); otherwise the media item's
     * metadata duration via {@see DurationSizing}, scaled to ticks; 0 when
     * neither side carries a positive duration — the caller must then
     * preserve local state rather than write a destructive 0/0 row.
     *
     * @param array<string, mixed>|null $existing Local history row, if any
     *
     * @return int Duration in ticks from the row itself (0 if not carried)
     */
    private function existingRowDurationTicks(?array $existing): int
    {
        $rowTicks = $existing['duration_ticks'] ?? null;
        if (is_numeric($rowTicks) && (int) $rowTicks > 0) {
            return (int) $rowTicks;
        }

        return 0;
    }

    /**
     * Size a completed-history row from a media item's metadata JSON.
     *
     * The decode-and-scale half of the PG-127 law, reading a value from the
     * {@see self::prefetchMetadataJson()} map; anything unusable (missing
     * row, bad JSON, no positive duration) is unknown and comes back 0 —
     * identical to what the old per-entry `WHERE id = ?` query yielded when
     * it found nothing.
     *
     * @param mixed $metadataJson Raw metadata_json value, if prefetched
     *
     * @return int Duration in ticks (0 if unknown)
     */
    private function metadataDurationTicks(mixed $metadataJson): int
    {
        if (!is_string($metadataJson) || $metadataJson === '') {
            return 0;
        }

        $decoded = json_decode($metadataJson, true);
        if (!is_array($decoded)) {
            return 0;
        }

        // JSON decodes to array<mixed,mixed>; keep string keys only — the
        // same narrowing the pull loop applies to Trakt item maps.
        $metadata = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $metadata[$key] = $value;
            }
        }

        $seconds = DurationSizing::secondsFromMetadata($metadata);
        if ($seconds <= 0.0) {
            return 0;
        }

        return self::ticksFromSeconds($seconds);
    }

    /**
     * Read metadata_json for a set of media items in ONE query.
     *
     * S-trakt-06 (phlix-trakt-007): the PG-127 duration fallback used to
     * issue `SELECT metadata_json ... WHERE id = ? LIMIT 1` per history
     * entry; every id is known before the first write, so the whole set
     * rides a single bound IN (...) query. Ids absent from the result map
     * simply stay unknown, exactly like a query that returned no row.
     *
     * @param list<string> $mediaItemIds Unique local media item IDs
     *
     * @return array<string, mixed> media item id => raw metadata_json value
     */
    private function prefetchMetadataJson(array $mediaItemIds): array
    {
        $marks = implode(',', array_fill(0, count($mediaItemIds), '?'));
        $rows = $this->db->query(
            "SELECT id, metadata_json FROM media_items WHERE id IN ($marks)",
            $mediaItemIds
        );

        $byId = [];
        if (!is_array($rows)) {
            return $byId;
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = $row['id'] ?? null;
            if (is_int($id)) {
                $id = (string) $id;
            }
            if (!is_string($id) || $id === '') {
                continue;
            }
            $byId[$id] = $row['metadata_json'] ?? null;
        }

        return $byId;
    }

    /**
     * Read the local watch-history rows for a set of media items in ONE query.
     *
     * S-trakt-07 (phlix-trakt-007): the pull's read-side decisions used to
     * issue one `getForMediaItem()` SELECT per remote entry (up to 10,000
     * serial round trips before the first write). Every id is resolved
     * before any decision runs, so the whole set rides one bound IN (...)
     * query per page-sized chunk — the same shape the external-id resolver
     * and {@see self::prefetchMetadataJson()} already use.
     *
     * The statement mirrors the host repository's own read
     * (`WatchHistory::getForMediaItem()`: `SELECT * FROM watch_history
     * WHERE profile_id = ? AND media_item_id = ?`) with the id equality
     * batched; the `idx_profile_media` unique index serves both. Rows
     * returned here are the raw driver records rather than the host's
     * hydrated DTO array — the pull consumes only the four columns the
     * typed readers already coerce (progress_percent, playback_status,
     * last_watched_at, duration_ticks), and each of those readers accepts
     * the numeric-string shapes a driver hands back, so the two shapes
     * decide identically. Items the profile never played stay absent, which
     * is what a no-row query returned before.
     *
     * @param string $profileId Profile whose rows are read
     * @param list<string> $mediaItemIds Unique local media item IDs
     *
     * @return array<string, array<mixed, mixed>> media item id => raw row
     */
    private function prefetchWatchHistoryRows(string $profileId, array $mediaItemIds): array
    {
        if ($mediaItemIds === []) {
            return [];
        }

        $marks = implode(',', array_fill(0, count($mediaItemIds), '?'));
        $rows = $this->db->query(
            "SELECT * FROM watch_history WHERE profile_id = ? AND media_item_id IN ($marks)",
            array_merge([$profileId], $mediaItemIds)
        );

        $byId = [];
        if (!is_array($rows)) {
            return $byId;
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = $row['media_item_id'] ?? null;
            if (!is_string($id) || $id === '') {
                continue;
            }
            $byId[$id] = $row;
        }

        return $byId;
    }

    /**
     * Move the history watermark after a completed walk — cache and ledger.
     *
     * S-trakt-06 (phlix-trakt-007). Laws:
     * - A walk that hit (or exactly filled) the page cap did NOT see the
     *   newest entries; advancing from it would skip history on every later
     *   delta, so truncated walks never move the watermark.
     * - Only timestamps that parse strictly count ({@see
     *   self::newestWatchedAt()}); parseWatchedAt's now-fallback must never
     *   leak a fabricated time into the watermark.
     * - S-trakt-018: a row dated past "now" never anchors the watermark
     *   either — the forward-only map would then start every later delta in
     *   the future and starve the import until restart. The far-future row
     *   is dropped with a warning and the newest genuine timestamp wins.
     * - The value only ever moves forward, and an empty/uncountable walk
     *   leaves the previous watermark untouched rather than clobbering it.
     * - S-trakt-07 (phlix-trakt-007): the frontier is written to BOTH
     *   stores — the process-lifetime cache and the host settings ledger —
     *   and the comparison is against the higher of the two, so a sibling
     *   worker that already advanced the ledger can never be walked
     *   backwards by a laggard. A ledger write that fails warns and is
     *   swallowed: the cache still holds the advance for this process, and
     *   the worst a lost write costs is one re-walk after restart.
     *
     * @param string $username Trakt username whose walk completed
     * @param array<mixed> $history Every entry the walk returned
     */
    private function advanceHistoryWatermark(string $username, array $history): void
    {
        if (count($history) >= self::HISTORY_MAX_PAGES * self::HISTORY_PAGE_SIZE) {
            return;
        }

        $newest = $this->newestWatchedAt($history);
        if ($newest === null) {
            return;
        }

        $current = max(self::$historyWatermarks[$username] ?? 0, $this->readPersistedWatermarks()[$username] ?? 0);
        if ($newest > $current) {
            self::$historyWatermarks[$username] = $newest;
            $this->persistHistoryWatermark($username, $newest);
        }
    }

    /**
     * The trusted frontier for one username: the persisted ledger and the
     * process-lifetime cache, whichever is further along.
     *
     * S-trakt-07 (phlix-trakt-007). A cold process with a ledger resumes
     * from the ledger; a standalone install with no ledger (or one whose
     * read failed) falls back to the cache, which is the whole store it
     * always had. Null when neither has ever advanced — the full pull.
     *
     * @param string $username Trakt username whose frontier is asked for
     *
     * @return int|null Unix epoch to send as `start_at`, null for a full walk.
     */
    private function historyWatermarkFor(string $username): ?int
    {
        $frontier = max(
            self::$historyWatermarks[$username] ?? 0,
            $this->readPersistedWatermarks()[$username] ?? 0
        );

        return $frontier > 0 ? $frontier : null;
    }

    /**
     * Read the persisted per-username watermark map from the host ledger.
     *
     * Every unusable shape — no store, a store missing the read leg, no
     * row, a non-array value, a throwing read — is the empty map, which
     * reads as "never walked" and costs a full pull (the safe direction:
     * a delta start point is a trust, and an untrusted one is not used).
     * Values are filtered to positive ints; a corrupt entry cannot lift the
     * frontier any more than a future-dated row can (S-trakt-018).
     *
     * @return array<string, int> username => watermark epoch
     */
    private function readPersistedWatermarks(): array
    {
        if ($this->watermarkStore === null || !method_exists($this->watermarkStore, 'getOverride')) {
            return [];
        }

        try {
            $row = $this->watermarkStore->getOverride(TraktPlugin::HISTORY_WATERMARK_KEY);
        } catch (\Throwable) {
            return [];
        }

        if (!is_array($row)) {
            return [];
        }

        $value = $row['value'] ?? null;
        if (!is_array($value)) {
            return [];
        }

        $map = [];
        foreach ($value as $username => $epoch) {
            if (is_string($username) && $username !== '' && is_int($epoch) && $epoch > 0) {
                $map[$username] = $epoch;
            }
        }

        return $map;
    }

    /**
     * Write one username's frontier into the persisted watermark map.
     *
     * Read-modify-write over the whole map so a multi-username ledger is
     * never clobbered down to the username that just walked. Failures warn
     * and are swallowed — the pull already landed its rows, and losing the
     * bookkeeping only lets a later cold walk re-read history it has
     * already imported.
     *
     * @param string $username Trakt username whose frontier moved
     * @param int $epoch The new watermark epoch
     */
    private function persistHistoryWatermark(string $username, int $epoch): void
    {
        if ($this->watermarkStore === null || !method_exists($this->watermarkStore, 'set')) {
            return;
        }

        $map = $this->readPersistedWatermarks();
        $map[$username] = $epoch;

        try {
            $this->watermarkStore->set(TraktPlugin::HISTORY_WATERMARK_KEY, $map, 'json');
        } catch (\Throwable $e) {
            $this->logger->warning('Trakt history sync: could not persist the history watermark', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Newest strictly-parseable watched_at across a walked history list.
     *
     * Deliberately NOT {@see self::parseWatchedAt()} — that method warns
     * once per entry and falls back to "now", a fabricated timestamp that
     * must never anchor the delta watermark. Here an unparsable or absent
     * watched_at simply does not count.
     *
     * S-trakt-018 (phlix-trakt-018): a row dated past "now" does not count
     * either. The watermark is forward-only and process-lifetime, so one
     * poisoned far-future watched_at would anchor every later delta in the
     * future and starve the import until a restart; the newest GENUINE
     * timestamp must still advance the frontier, so the candidate is
     * dropped (loudly) rather than the whole walk being distrusted.
     *
     * @param array<mixed> $history Walked history entries (mixed shapes)
     *
     * @return int|null Unix epoch of the newest parseable entry, null if none
     */
    private function newestWatchedAt(array $history): ?int
    {
        $newest = null;
        $now = time();

        foreach ($history as $item) {
            if (!is_array($item)) {
                continue;
            }
            $watchedAt = $item['watched_at'] ?? null;
            if ($watchedAt === null || !is_string($watchedAt)) {
                continue;
            }
            try {
                $epoch = (new \DateTimeImmutable($watchedAt))->getTimestamp();
            } catch (\Exception) {
                continue;
            }
            if ($epoch > $now) {
                $this->logger->warning('Trakt history sync: ignoring future-dated watched_at in watermark', [
                    'watched_at' => RemoteText::bound($watchedAt),
                ]);

                continue;
            }
            if ($newest === null || $epoch > $newest) {
                $newest = $epoch;
            }
        }

        return $newest;
    }

    /**
     * Build a MediaItem from local history data.
     *
     * @param string $mediaItemId Media item UUID
     * @param array<string, mixed> $historyEntry Local watch history entry
     *
     * @return MediaItem
     */
    private function buildMediaItem(string $mediaItemId, array $historyEntry): MediaItem
    {
        $name = is_string($historyEntry['media_name'] ?? null) ? $historyEntry['media_name'] : 'Unknown';
        $type = is_string($historyEntry['media_type'] ?? null) ? $historyEntry['media_type'] : 'movie';
        $path = '';
        $metadata = is_array($historyEntry['metadata'] ?? null) ? $historyEntry['metadata'] : [];

        return new MediaItem(
            id: $mediaItemId,
            name: $name,
            type: $type,
            path: $path,
            metadata: $metadata
        );
    }

    /**
     * Sync ratings from Trakt→Phlix.
     *
     * Pulls ratings from Trakt and persists them to the canonical
     * user_item_data.rating column for matched items.
     * Uses the same batched external-id resolution as the history pull,
     * with an EXACT normalized title/year fallback for entries the batch
     * leaves unresolved (S-trakt-025).
     *
     * Two laws the history pull already carried and this surface now shares
     * (PG-133/PG-135): the fetch walks ALL pages (a page-1-only pull was a
     * silent 100-item cap dressed up as a complete sync), and a credential
     * failure RETHROWS to the caller's recovery rather than degrading to a
     * zero-count that reads as "user has no ratings".
     *
     * UNWIRED seam status (PG-141): no production caller triggers this
     * pull yet — it is exercised only by its tests until a wiring wave
     * gives the ratings surfaces a trigger (see class docblock). The
     * pre-wiring hardening (S-trakt-025) landed first: the item resolver
     * is exact-equality with multi-candidate refusal (trakt-026) and ids
     * batch-resolve before any write (trakt-056); the seam itself stays
     * unwired, pinned by tests/Unit/TraktRatingsSeamHardeningTest.php.
     *
     * @param string $profileId Profile ID to sync ratings for
     *
     * @return int Number of ratings persisted (when the profile's owning
     *             user cannot be resolved, nothing is written at all and
     *             the pull returns 0)
     *
     * @throws TraktAuthenticationException When the credential is rejected
     *                                      (401) — caller owns recovery.
     *
     * @since 1.1.0
     */
    public function syncRatingsTraktToPhlix(string $profileId): int
    {
        if (!$this->settings->isConfigured()) {
            $this->logger->debug('Trakt history sync: plugin not configured, skipping ratings Trakt→Phlix');
            return 0;
        }

        if (!$this->settings->syncEnabled) {
            $this->logger->debug('Trakt history sync: sync disabled, skipping ratings Trakt→Phlix');
            return 0;
        }

        try {
            $ratings = $this->fetchAllRatings();
        } catch (TraktAuthenticationException $e) {
            // Same rethrow law as syncTraktToPhlix() above — a dead
            // credential is not a transient fetch failure.
            throw $e;
        } catch (TraktApiException $e) {
            $this->logger->warning('Trakt history sync: failed to fetch Trakt ratings', [
                'error' => $e->getMessage(),
            ]);
            return 0;
        }

        $updated = 0;

        // S-trakt-025 (finding trakt-056): batch-resolve ids FIRST, on the
        // history pull's pattern (TRK-10) — the pre-fix loop paid ~8 serial
        // queries per rating (external-id lookups, fuzzy item fallback,
        // profile owner) and would have imported the trakt-007 N+1 failure
        // mode the moment PG-141 wires this seam. Pass 1: the chunked
        // external-id batch. Pass 2: the exact title/year fallback, run
        // only for entries the batch left unresolved. Pass 3: the profile
        // owner, resolved ONCE for the whole pull — it never varied per
        // entry, the old code just re-asked every row.
        /** @var array<array-key, string|null> $resolved */
        $resolved = [];
        foreach (array_chunk($ratings, self::HISTORY_PAGE_SIZE, true) as $chunk) {
            foreach ($this->resolveMediaItemIdsBatch($chunk) as $k => $v) {
                $resolved[$k] = $v;
            }
        }

        /** @var array<array-key, array{id: string, rating: array<mixed, mixed>}> $targets */
        $targets = [];
        foreach ($ratings as $key => $rating) {
            if (!is_array($rating)) {
                continue;
            }

            $mediaItemId = $resolved[$key] ?? null;
            if ($mediaItemId === null) {
                $mediaItemId = $this->findMediaItemIdFromRating($rating);
            }
            if ($mediaItemId !== null) {
                $targets[$key] = ['id' => $mediaItemId, 'rating' => $rating];
            }
        }

        if ($targets !== []) {
            $userId = $this->findUserIdForProfile($profileId);
            if ($userId === null) {
                // Same C06 law as the per-entry arm it replaces: without a
                // real owning account there is nothing honest to write —
                // inventing an identity corrupts user data. Said once for
                // the whole pull now instead of once per row.
                $this->logger->warning('Trakt history sync: no user owns the sync profile; ratings not persisted', [
                    'profile_id' => $profileId,
                    'ratings_matched' => count($targets),
                ]);
            } else {
                foreach ($targets as $entry) {
                    $mediaItemId = $entry['id'];

                    $ratingValue = $this->extractRatingValue($entry['rating']);
                    if ($ratingValue === null) {
                        continue;
                    }

                    // Persist through the canonical user_item_data.rating seam;
                    // only writes that actually landed are counted (pre-fix the
                    // counter incremented on a call that discarded the rating
                    // and zeroed the watch_history row instead).
                    if ($this->updateLocalRating($userId, $profileId, $mediaItemId, $ratingValue)) {
                        $updated++;

                        $this->logger->debug('Trakt history sync: synced rating from Trakt', [
                            'media_item_id' => $mediaItemId,
                            'rating' => $ratingValue,
                        ]);
                    }
                }
            }
        }

        $this->logger->info('Trakt history sync: completed ratings Trakt→Phlix sync', [
            'profile_id' => $profileId,
            'ratings_updated' => $updated,
        ]);

        return $updated;
    }

    /**
     * Find media item ID from a Trakt rating entry via the exact fallback.
     *
     * S-trakt-025: the batch external-id pass has already run over every
     * entry before this is called, so what reaches here is precisely the
     * set the batch left unresolved — this is the title/year fallback
     * ONLY. Re-asking the external-id path per entry would rebuild the
     * N+1 the batch exists to remove, and the substring LIKE this used to
     * fall through to is gone (finding trakt-026), replaced by
     * {@see self::findMediaItemIdByExactTitleYear()}.
     *
     * @param array<mixed, mixed> $rating Trakt rating entry
     *
     * @return string|null Local media item ID if exactly one item matches
     */
    private function findMediaItemIdFromRating(array $rating): ?string
    {
        $movie = $rating['movie'] ?? null;
        $episode = $rating['episode'] ?? null;

        $ids = null;
        $title = null;
        $year = null;
        $type = 'movie';

        if (is_array($movie) && isset($movie['ids']) && is_array($movie['ids'])) {
            $ids = $movie['ids'];
            $title = $movie['title'] ?? null;
            $year = self::ratingYear($movie['year'] ?? null);
            $type = 'movie';
        } elseif (is_array($episode) && isset($episode['ids']) && is_array($episode['ids'])) {
            $ids = $episode['ids'];
            $title = $episode['title'] ?? null;
            $year = self::ratingYear($episode['year'] ?? null);
            $type = 'episode';
        }

        if ($ids === null) {
            return null;
        }

        if (is_string($title) && $title !== '') {
            return $this->findMediaItemIdByExactTitleYear($title, $year, $type);
        }

        return null;
    }

    /**
     * Trust a remote rating year only inside the plausible release range.
     *
     * The old arm cast anything is_numeric straight to int, so a payload
     * year of '1e400' became int 0 (PHP 8.3: both the numeric-string cast
     * and the out-of-range float cast land on 0, no notice) and that bogus
     * year then drove the title/year lookup; a number outside 1800-9999 is
     * not a year and reads as "no year" — the same distrust of remote
     * numeric shapes phlix-trakt-034 applied to runtime.
     *
     * @param mixed $year Raw remote value
     *
     * @return int|null Usable release year, or null.
     */
    private static function ratingYear(mixed $year): ?int
    {
        if (!is_numeric($year) || $year < 1800 || $year > 9999) {
            return null;
        }

        return (int) $year;
    }

    /**
     * Extract the rating value from a Trakt rating entry.
     *
     * @param array<mixed, mixed> $rating Trakt rating entry
     *
     * @return int|null Rating value (1-10) or null if invalid
     */
    private function extractRatingValue(array $rating): ?int
    {
        $ratingValue = $rating['rating'] ?? null;

        if (!is_numeric($ratingValue)) {
            return null;
        }

        $value = (int) $ratingValue;
        if ($value < 1 || $value > 10) {
            return null;
        }

        return $value;
    }

    /**
     * Persist a pulled Trakt rating into the host's canonical rating column.
     *
     * Ratings live in `user_item_data.rating` (INT NULL, inclusive 1-10) and
     * are keyed by the (user_id, profile_id, item_id) primary key widened by
     * the server's migration 100. watch_history has no rating column: the
     * pre-fix code called WatchHistory::updateProgress() with a non-existent
     * sixth argument (the host method takes five, so the rating was silently
     * dropped) while position=0/duration=0/completed zeroed the user's
     * resume position, duration and progress on every sync — user data loss
     * for every rated item (review trakt__srphp row 42, C2).
     *
     * The write carries the host's UserItemDataRepository::setRating()
     * semantics: its ON DUPLICATE arm touches ONLY the rating column, so
     * an existing row's favorite / like_level / watched companions survive.
     * The arm speaks MySQL 8.0.19+ row-alias syntax rather than the
     * VALUES(col) reference, which is deprecated since 8.0.20 — every
     * execution raises Warning 1287 and its removal is announced
     * (phlix-trakt-040). The rating path never writes watch_history.
     *
     * @param string $userId Owning account UUID, resolved ONCE by the
     *                       caller (S-trakt-025: the per-entry re-ask was
     *                       part of the ratings N+1)
     * @param string $profileId Profile ID the sync runs for
     * @param string $mediaItemId Local media item ID
     * @param int $rating Rating value (1-10)
     *
     * @return bool True ONLY when the driver reports the write landed;
     *              false when the query failed.
     */
    private function updateLocalRating(string $userId, string $profileId, string $mediaItemId, int $rating): bool
    {
        $result = $this->db->query(
            'INSERT INTO user_item_data (user_id, profile_id, item_id, rating)
             VALUES (?, ?, ?, ?)
             AS new_row
             ON DUPLICATE KEY UPDATE rating = new_row.rating',
            [$userId, $profileId, $mediaItemId, $rating]
        );

        // PG-134: the driver's answer IS the truth of the write. Per the
        // seam contract (Workerman\MySQL\Connection::query(): array|false,
        // false = failed call) only `false` means failure — a successful
        // upsert that changed no rows (re-pull of an identical rating)
        // still returns a non-false result and IS persisted state, so it
        // counts. Returning true over a false would let the sync report
        // ratings that never landed, and nothing would ever replay them.
        if ($result === false) {
            $this->logger->warning('Trakt history sync: rating write failed; not counted', [
                'media_item_id' => $mediaItemId,
            ]);

            return false;
        }

        return true;
    }

    /**
     * Resolve the account that owns a profile.
     *
     * @param string $profileId Profile UUID.
     *
     * @return string|null Owning user UUID, or null when no user_profiles
     *                      row matches the profile.
     */
    private function findUserIdForProfile(string $profileId): ?string
    {
        $result = $this->db->query(
            'SELECT user_id FROM user_profiles WHERE id = ? LIMIT 1',
            [$profileId]
        );

        $row = is_array($result) ? ($result[0] ?? null) : null;
        $userId = is_array($row) ? ($row['user_id'] ?? null) : null;

        return is_string($userId) && $userId !== '' ? $userId : null;
    }

    /**
     * Sync a rating from Phlix→Trakt.
     *
     * Pushes a local rating to Trakt for a specific media item.
     *
     * Credential law (PG-135): a 401 rethrows for caller-side recovery;
     * transient API failures degrade to a logged false.
     *
     * UNWIRED seam status (PG-141): no production caller triggers this
     * push yet — it is exercised only by its tests until a wiring wave
     * gives the ratings surfaces a trigger (see class docblock).
     *
     * @param string $mediaItemId Media item that was rated
     * @param int $rating Rating value (1-10)
     *
     * @return bool True when successfully pushed to Trakt
     *
     * @throws TraktAuthenticationException When the credential is rejected
     *                                      (401) — caller owns recovery.
     *
     * @since 1.1.0
     */
    public function syncRatingsPhlixToTrakt(string $mediaItemId, int $rating): bool
    {
        if (!$this->settings->isConfigured()) {
            $this->logger->debug('Trakt history sync: plugin not configured, skipping ratings Phlix→Trakt');
            return false;
        }

        if (!$this->settings->syncEnabled) {
            $this->logger->debug('Trakt history sync: sync disabled, skipping ratings Phlix→Trakt');
            return false;
        }

        $existing = $this->watchHistory->getForMediaItem(TraktPlugin::DEFAULT_PROFILE_ID, $mediaItemId);
        if ($existing === null) {
            $this->logger->debug('Trakt history sync: no local history for item, skipping rating sync', [
                'media_item_id' => $mediaItemId,
            ]);
            return false;
        }

        try {
            $item = $this->buildMediaItem($mediaItemId, $existing);
            $clampedRating = max(1, min(10, $rating));

            $this->api->addRating($item, $clampedRating, $this->settings->accessToken ?? '');

            $this->logger->info('Trakt history sync: pushed rating to Trakt', [
                'media_item_id' => $mediaItemId,
                'rating' => $clampedRating,
            ]);

            return true;
        } catch (TraktAuthenticationException $e) {
            // PG-135: same credential law as the history push — a 401
            // rethrows to a caller that can actually recover it; the
            // blanket parent-catch turned dead credentials into a silent
            // per-call false no one could act on.
            throw $e;
        } catch (TraktApiException $e) {
            $this->logger->warning('Trakt history sync: failed to push rating to Trakt', [
                'media_item_id' => $mediaItemId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }
}
