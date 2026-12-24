<?php

/**
 * TraktPushJournal.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Trakt;

/**
 * In-process queue of completion pushes that did not reach Trakt.
 *
 * phlix-trakt-014: before this existed, a push lost to a transient failure
 * (5xx, timeout, 429 window) was simply dropped — even though Trakt's
 * /sync/history endpoint is idempotent, so replaying a completion is safe
 * and the only cost of not replaying is lost credit. The plugin now queues
 * such completions here and drains them once per scheduled tick
 * (see TraktPlugin::replayPushJournal()), one attempt per entry per tick.
 *
 * trakt-024 (S-trakt-023): entries are keyed by (account identity, media
 * item) — the linked Trakt username as at enqueue time, stamped into the
 * entry. Before this the key was the bare media item, so completions
 * queued under account A replayed verbatim when the operator unlinked
 * and re-linked account B within one worker lifetime — pushing the old
 * account's history into the new one. The stamp lets the drain drop
 * foreign-identity entries instead of replaying them (see
 * TraktPlugin::replayPushJournal()).
 *
 * Static-store law — identical to {@see TraktHistorySync::$historyWatermarks}:
 * resident workers construct fresh plugin/history-sync instances every
 * tick, so instance state cannot survive the re-attempts this queue
 * exists to serve. The scope is honestly process-lifetime: the queue does
 * NOT survive a restart. A durable on-disk journal would need a schema key
 * in phlix-shared and is disclosed as a deferred leg for this step.
 *
 * Entries carry only the media-item reference and push payload — never
 * access or refresh tokens; the custody rules that govern the plugin's
 * redaction paths apply here unchanged.
 *
 * @package Phlix\Plugins\Scrobbler\Trakt
 * @since 1.6.0
 */
final class TraktPushJournal
{
    /**
     * Cap on queued entries; overflow evicts the oldest-queued completion
     * (the caller logs the eviction — a full journal is worth hearing about).
     */
    public const MAX_ENTRIES = 100;

    /**
     * Entries that fail this many replay attempts are dropped with an error
     * log; a completion the limiter (or Trakt) persistently refuses must
     * not queue forever.
     */
    public const MAX_ATTEMPTS = 10;

    /**
     * @var array<string, array{identity: string, mediaItemId: string, watchedAt: string, durationTicks: int|null,
     *                          attempts: int, queuedAt: int}>
     */
    private static array $entries = [];

    private function __construct()
    {
    }

    /**
     * Map key for an (identity, item) pair — the same coalesce idiom as
     * {@see TraktPlugin::scrobbleCoalesceKey()} (trakt-024).
     */
    private static function key(string $identity, string $mediaItemId): string
    {
        return $identity . '|' . $mediaItemId;
    }

    /**
     * Queue a completion for replay under $identity (the linked Trakt
     * username as at enqueue time). Re-queueing a known (identity, item)
     * pair refreshes its payload (the newest watched_at is the fresher
     * completion truth, and the endpoint is idempotent either way) while
     * keeping its queue position and failure count. The same item queued
     * under two identities is two entries (trakt-024).
     *
     * @return array{identity: string, mediaItemId: string, watchedAt: string, durationTicks: int|null, attempts: int,
     *               queuedAt: int}|null the entry evicted to make room, or null when nothing was evicted
     */
    public static function enqueue(
        string $identity,
        string $mediaItemId,
        string $watchedAt,
        ?int $durationTicks
    ): ?array {
        $key = self::key($identity, $mediaItemId);
        if (isset(self::$entries[$key])) {
            self::$entries[$key]['watchedAt'] = $watchedAt;
            self::$entries[$key]['durationTicks'] = $durationTicks;

            return null;
        }

        $evicted = null;
        if (count(self::$entries) >= self::MAX_ENTRIES) {
            $oldestId = '';
            $oldestQueuedAt = PHP_INT_MAX;
            foreach (self::$entries as $id => $entry) {
                if ($entry['queuedAt'] < $oldestQueuedAt) {
                    $oldestQueuedAt = $entry['queuedAt'];
                    $oldestId = (string) $id;
                }
            }

            $evicted = self::$entries[$oldestId];
            unset(self::$entries[$oldestId]);
        }

        self::$entries[$key] = [
            'identity' => $identity,
            'mediaItemId' => $mediaItemId,
            'watchedAt' => $watchedAt,
            'durationTicks' => $durationTicks,
            'attempts' => 0,
            'queuedAt' => time(),
        ];

        return $evicted;
    }

    /**
     * Record a failed replay attempt; returns the entry's total attempts.
     * Unknown (identity, item) pairs return MAX_ATTEMPTS so callers treat
     * them as terminal rather than resurrecting forgotten entries.
     */
    public static function registerAttempt(string $identity, string $mediaItemId): int
    {
        $key = self::key($identity, $mediaItemId);
        if (!isset(self::$entries[$key])) {
            return self::MAX_ATTEMPTS;
        }

        return ++self::$entries[$key]['attempts'];
    }

    public static function forget(string $identity, string $mediaItemId): void
    {
        unset(self::$entries[self::key($identity, $mediaItemId)]);
    }

    /**
     * @return list<array{identity: string, mediaItemId: string, watchedAt: string, durationTicks: int|null,
     *                    attempts: int, queuedAt: int}>
     *               the queued entries, oldest-queued first
     */
    public static function entries(): array
    {
        $list = array_values(self::$entries);
        usort(
            $list,
            static fn (array $a, array $b): int => $a['queuedAt'] <=> $b['queuedAt']
        );

        return $list;
    }

    public static function count(): int
    {
        return count(self::$entries);
    }

    /**
     * @internal test seam — the process-lifetime static outlives any single case.
     */
    public static function resetForTests(): void
    {
        self::$entries = [];
    }
}
