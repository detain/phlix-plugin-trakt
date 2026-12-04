<?php

/**
 * Phlix media server component: Trakt.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Trakt;

/**
 * Local metadata duration sizing, shared by the scrobble path and the
 * history pull.
 *
 * Phlix stores a media item's length in `media_items.metadata_json` as
 * either `duration_seconds` (canonical, from the local probe) or `runtime`
 * (TMDB minutes, from metadata providers). The plugin resolves playback
 * durations from that pair in {@see TraktPlugin::resolveDurationSeconds()};
 * the Trakt→Phlix history pull needs the same reading for completed rows
 * whose Trakt entry carries no runtime (review trakt__srphp #3 / PG-127),
 * so the rule lives here once instead of a second copy drifting.
 *
 * Remote-origin values can reach the pair through the Trakt payload arms,
 * so both are read via {@see self::positiveFiniteDuration()}: a numeric
 * shape that cannot survive the int-tick casts downstream (scientific
 * notation, infinities, magnitudes beyond int range) reads as UNKNOWN
 * rather than as a duration.
 *
 * @package Phlix\Plugins\Scrobbler\Trakt
 */
final class DurationSizing
{
    /**
     * Ceiling for any duration destined for an int (seconds or ticks).
     *
     * Every consumer of this class ends in an int cast; a float above
     * PHP_INT_MAX wraps to garbage (or truncates to 0) when cast. A
     * "duration" beyond roughly 292 billion years is not a duration, it
     * is a corrupt field, so values at or above this ceiling are unknown.
     */
    private const MAX_SECONDS = PHP_INT_MAX;

    /**
     * Accept only numeric shapes that survive an int-tick cast.
     *
     * phlix-trakt-034: `is_numeric()` alone is not a shape gate — it
     * admits `'1e400'`, which floats to INF and whose `(int)` cast
     * truncates to 0 on x86-64 (wrapping elsewhere), and arbitrarily
     * wide integer strings whose float value wraps on cast. A remote
     * duration carrying any such shape must read as UNKNOWN (null) so
     * callers take their local-truth fallback instead of persisting 0
     * ticks or a wrapped value as a real duration.
     *
     * @param mixed $candidate Raw duration candidate (seconds or minutes)
     *
     * @return float|null Positive finite magnitude, or null for unknown
     */
    public static function positiveFiniteDuration(mixed $candidate): ?float
    {
        if (is_string($candidate) && stripos($candidate, 'e') !== false) {
            // Scientific-notation class. is_numeric() admits '1e400',
            // '1E5', '+3e7'; none of them is how a runtime ever arrives
            // from a sane payload, and their float values overflow to
            // INF or wrap once scaled to ticks. Reject the whole class.
            return null;
        }

        if (!is_numeric($candidate)) {
            return null;
        }

        $value = (float) $candidate;

        if (!is_finite($value) || $value <= 0.0 || $value > (float) self::MAX_SECONDS) {
            return null;
        }

        return $value;
    }

    /**
     * Resolve a duration in seconds from a metadata array.
     *
     * `duration_seconds` wins; a positive TMDB-style `runtime` (whole
     * minutes) is the fallback. Anything else — including the untrusted
     * numeric shapes rejected by {@see self::positiveFiniteDuration()}
     * and a minutes×60 product that would overflow the int ceiling —
     * yields 0.0; callers must treat 0.0 as "unknown" and never write it
     * as a real duration.
     *
     * @param array<string, mixed> $metadata Media item metadata
     *
     * @return float Duration in seconds (0.0 if unknown)
     */
    public static function secondsFromMetadata(array $metadata): float
    {
        $seconds = self::positiveFiniteDuration($metadata['duration_seconds'] ?? null);
        if ($seconds !== null) {
            return $seconds;
        }

        // TMDB runtime is expressed in whole minutes.
        $minutes = self::positiveFiniteDuration($metadata['runtime'] ?? null);
        if ($minutes === null) {
            return 0.0;
        }

        $seconds = $minutes * 60.0;

        return $seconds >= (float) self::MAX_SECONDS ? 0.0 : $seconds;
    }
}
