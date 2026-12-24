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
 * Bounds untrusted remote text before it is echoed into exception messages.
 *
 * Every string an error path lifts out of a Trakt response body — an
 * `error`, a `message`, an OAuth `error_description` — is remote text:
 * the upstream API, or anything masquerading as it on the wire, chooses
 * its length and its content. Copying it verbatim into a
 * {@see TraktApiException} lets a hostile or merely broken endpoint
 * inflate log lines and admin-UI toasts without limit (review
 * trakt__secaudit info #7 / PG-144), so the boundary cuts long values
 * down to a readable prefix plus an honest marker instead.
 *
 * The same boundary also strips ASCII control characters (every byte
 * below 0x20 — CR, LF, NUL, TAB, ESC, … — plus DEL 0x7f) before the
 * length is measured (TRK-S5): a remote CR/LF would otherwise forge a
 * second log line, and an ESC sequence would repaint the operator's
 * terminal when the log is tailed.
 *
 * A second pass strips the Unicode invisibles (trakt-058 / FUZZ-005):
 * every `\p{Cf}` format character — bidi overrides and isolates,
 * zero-width joiners, word joiner, BOM, soft hyphen — plus U+2028 LINE
 * SEPARATOR and U+2029 PARAGRAPH SEPARATOR. That is the trojan-source
 * family: characters a log line or an admin-UI toast renders as
 * nothing, or as a line break the ASCII control law never sees, while
 * they reorder what the operator actually reads.
 *
 * The cut is codepoint-safe for UTF-8: a truncated message is still
 * rendered to humans, and a broken codepoint would ride into log files
 * as replacement characters that obscure the next grep.
 *
 * @package Phlix\Plugins\Scrobbler\Trakt
 */
final class RemoteText
{
    /** Longest kept stretch of remote text, in characters (not bytes). */
    public const MAX_MESSAGE_CHARS = 512;

    /** Appended when text was cut, so consumers never read a bound value as complete. */
    public const MARKER = ' [truncated]';

    /**
     * Byte-wise fallback for the trakt-058 Unicode strip.
     *
     * The UTF-8 encodings of the trojan-source family — the `\p{Cf}`
     * members that can hide or reorder Latin-script text plus U+2028 and
     * U+2029 — used when the `u`-modifier pass in {@see bound()} cannot
     * run because the input is not well-formed UTF-8. Every lead byte
     * here is >= 0xC2, and a continuation byte never exceeds 0xBF, so
     * none of these sequences can occur inside some other valid
     * character: the byte match is exact on valid text and still
     * removes the invisibles from broken text.
     *
     * Deliberately narrower than `\p{Cf}`: the astral members (musical
     * format symbols, tag characters) cannot reorder anything an
     * operator reads, and the `u` path already covers them for the
     * well-formed input that is the normal case.
     */
    private const INVISIBLE_BYTE_SEQUENCES =
        '/\xC2\xAD'                                    // U+00AD soft hyphen
        . '|\xD8[\x80-\x85]'                           // U+0600..U+0605 Arabic number signs
        . '|\xD8\x9C'                                  // U+061C Arabic letter mark
        . '|\xDB\x9D'                                  // U+06DD Arabic end of ayah
        . '|\xDC\x8F'                                  // U+070F Syriac abbreviation mark
        . '|\xE0\xA3\xA2'                              // U+08E2 Arabic disjunction mark
        . '|\xE1\xA0\x8E'                              // U+180E Mongolian vowel separator
        . '|\xE2\x80[\x8B-\x8F]'                       // U+200B..U+200F ZWSP/ZWNJ/ZWJ/LRM/RLM
        . '|\xE2\x80[\xA8-\xAE]'                       // U+2028/9 line+paragraph sep, U+202A..E embeds/overrides
        . '|\xE2\x81[\xA0-\xA4]'                       // U+2060..U+2064 invisible operators
        . '|\xE2\x81[\xA6-\xAF]'                       // U+2066..U+206F bidi isolates
        . '|\xEF\xBB\xBF'                              // U+FEFF byte order mark
        . '|\xEF\xBF[\xB9-\xBB]'                       // U+FFF9..U+FFFB interlinear annotation
        . '|\xF0\x91\x82\xBD'                          // U+110BD Sora Sompeng format sign
        . '|\xF0\x9B\xB2[\xA0-\xA3]'                   // U+1BCA0..U+1BCA3 shorthand format controls
        . '/';

    /**
     * Strip ASCII control characters from $text, then return it when it
     * fits, or its first {@see MAX_MESSAGE_CHARS} characters plus the
     * truncation marker.
     *
     * Pure: the same input always yields the same output, and short
     * printable text — the normal case — passes through byte-identical so
     * existing verbatim-message law pins stay green.
     *
     * The strip runs byte-wise (no `u` modifier) on purpose: every byte of
     * a multi-byte UTF-8 sequence is >= 0x80, so the class can never split
     * a codepoint, and malformed UTF-8 is still sanitized instead of making
     * the whole match fail.
     */
    public static function bound(string $text): string
    {
        // A single-byte character class cannot backtrack or hit a PCRE
        // limit, so null is unreachable; '' is the fail-closed fallback
        // that keeps the type total without echoing unsanitized text.
        $text = preg_replace('/[\x00-\x1F\x7F]/', '', $text) ?? '';

        // trakt-058 (FUZZ-005): the Unicode invisibles. `\p{Cf}` is the
        // format-character category — bidi overrides, embeds and
        // isolates, zero-width spaces and joiners, invisible operators,
        // BOM, soft hyphen — and U+2028/U+2029 are added by hand because
        // they are Zl/Zp, not Cf, yet a log tail or a JSON-embedded
        // toast renderer treats them as line and paragraph breaks. The
        // `u` modifier is what makes the category complete, and it
        // applies to well-formed UTF-8 only: on a malformed byte
        // sequence the match fails (null) and the byte-wise fallback
        // below still removes the same characters, so broken input is
        // sanitized rather than passed through unsanitized.
        $stripped = preg_replace('/[\x{2028}\x{2029}\p{Cf}]/u', '', $text);
        $text = $stripped
            ?? preg_replace(self::INVISIBLE_BYTE_SEQUENCES, '', $text)
            ?? '';

        if (mb_strlen($text, 'UTF-8') <= self::MAX_MESSAGE_CHARS) {
            return $text;
        }

        return mb_substr($text, 0, self::MAX_MESSAGE_CHARS, 'UTF-8') . self::MARKER;
    }
}
