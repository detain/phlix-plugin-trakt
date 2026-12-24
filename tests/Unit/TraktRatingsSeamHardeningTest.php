<?php

/**
 * TraktRatingsSeamHardeningTest — S-trakt-025 (findings trakt-026, trakt-056).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins the three halves of the pre-PG-141 ratings-seam hardening:
 *
 *  1. The seam stays UNWIRED (trakt-026's premise is that the fuzzy bind
 *     becomes live the moment PG-141 lands a trigger — this test reddens if
 *     a wiring wave lands WITHOUT the hardening below, and the docblock
 *     note itself must survive).
 *  2. The resolver is exact-equality: the substring `name LIKE '%...%'`
 *     fallback and its retired resolver name are gone from the whole of
 *     src/, the exact resolver exists with its multi-candidate refusal, and
 *     the external-id batch keeps its 'No payload-driven shortcuts' law.
 *  3. The ratings pull batch-resolves ids BEFORE its first write instead
 *     of the trakt-056 N+1 (per-entry user/item/owner lookups).
 *
 * Source-scan guards follow the repo's existing shape (TraktDbSeamTest's
 * method allow-list, TraktScrobbleTimerOneShotTest's file_get_contents of
 * src). Comments are blanked through the PHP tokenizer before every
 * code-shape assertion, so prose that NAMES the retired pattern (the cure
 * docblocks quote it) can never satisfy or defeat a scan — string literals
 * survive, because the SQL shapes under test live inside them.
 */
final class TraktRatingsSeamHardeningTest extends TestCase
{
    /**
     * Blank T_COMMENT/T_DOC_COMMENT tokens (newline-preserving); keep all
     * executable code and string literals verbatim.
     */
    private function codeOnly(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    $out .= str_repeat("\n", substr_count($token[1], "\n"));
                    continue;
                }
                $out .= $token[1];
            } else {
                $out .= $token;
            }
        }

        return $out;
    }

    /**
     * @return string code-only src/TraktHistorySync.php
     */
    private function syncCode(): string
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/TraktHistorySync.php');
        $this->assertIsString($source, 'src/TraktHistorySync.php must exist to be scanned');

        return $this->codeOnly($source);
    }

    /**
     * All src/*.php, code-only.
     *
     * @return array<string, string> basename => code-only source
     */
    private function allSyncCode(): array
    {
        $files = glob(dirname(__DIR__, 2) . '/src/*.php');
        $this->assertNotEmpty($files, 'No plugin sources found to scan.');

        $out = [];
        foreach ($files as $file) {
            $out[basename($file)] = $this->codeOnly((string) file_get_contents($file));
        }

        return $out;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function ratingsSeamEntryProvider(): array
    {
        return [
            'pull' => ['syncRatingsTraktToPhlix'],
            'push' => ['syncRatingsPhlixToTrakt'],
        ];
    }

    /**
     * PG-141 law, re-pinned by S-trakt-025: the ratings pair has ZERO
     * production callers — each name exists in src/ only as its own
     * declaration. A wiring wave landing without the hardening below (or
     * silently deleting it) reddens this test.
     *
     * @param string $entry one of the two unwired ratings seam entries
     */
    #[DataProvider('ratingsSeamEntryProvider')]
    public function testTheRatingsSeamHasNoProductionCaller(string $entry): void
    {
        $pattern = preg_quote($entry, '/');
        $declarations = 0;
        foreach ($this->allSyncCode() as $name => $code) {
            $declarations += (int) preg_match_all('/function\s+' . $pattern . '\s*\(/', $code);

            $uses = (int) preg_match_all('/(?<!function )' . $pattern . '\s*\(/', $code);
            $this->assertSame(
                0,
                $uses,
                "{$entry} gained a production CALLER in {$name} while the pre-wiring hardening "
                . '(S-trakt-025) must be verified present before any trigger lands.'
            );
        }

        $this->assertSame(1, $declarations, "{$entry} must be declared exactly once in src/");
    }

    /**
     * The UNWIRED seam note (PG-141) stays pinned in the file's prose, and
     * the hardening note the seat's acceptance names survives with it.
     */
    public function testTheUnwiredSeamNoteSurvivesInTheDocblocks(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/TraktHistorySync.php');

        $this->assertGreaterThanOrEqual(
            2,
            substr_count($source, 'UNWIRED seam status (PG-141)'),
            'both ratings entries must keep the PG-141 unwired-seam note'
        );
        $this->assertStringContainsString(
            'Pre-wiring hardening (S-trakt-025',
            $source,
            'the class docblock must pin the hardening note the acceptance names'
        );
    }

    /**
     * trakt-026 cure, estate-wide: no substring title lookup may exist
     * anywhere in src/ again — the fuzzy `name LIKE '%title%'` arm and the
     * retired resolver name are banned outright.
     */
    public function testNoSubstringTitleLookupSurvivesAnywhereInSrc(): void
    {
        foreach ($this->allSyncCode() as $name => $code) {
            $this->assertStringNotContainsString(
                'findMediaItemIdByTitleYear',
                $code,
                "{$name} still references the retired fuzzy resolver"
            );
            $this->assertDoesNotMatchRegularExpression(
                '/\bname\s+LIKE\b/i',
                $code,
                "{$name} still carries a LIKE match on item names — the trakt-026 substring-bind hole"
            );
        }
    }

    /**
     * trakt-026 cure, positive half: the exact resolver exists, compares in
     * the equality domain, and refuses an ambiguous bind instead of taking
     * a first row.
     */
    public function testTheExactTitleYearResolverExistsAndRefusesAmbiguity(): void
    {
        $code = $this->syncCode();
        $start = strpos($code, 'function findMediaItemIdByExactTitleYear');
        $this->assertIsInt($start, 'the exact-equality resolver must exist');

        // Slice the resolver body only (up to the next declaration) so the
        // LIMIT 1 ban cannot be tripped by an unrelated later query.
        $next = strpos($code, 'function normalizeTitleForMatch', $start);
        $this->assertIsInt($next);
        $body = substr($code, $start, $next - $start);

        $this->assertMatchesRegularExpression(
            '/LOWER\(name\) = \?/',
            $body,
            'title comparison is exact equality on the normalised needle'
        );
        $this->assertMatchesRegularExpression(
            '/count\(\$candidates\) > 1/',
            $body,
            'multi-candidate binds must be refused, not resolved by row order'
        );
        $this->assertStringNotContainsString(
            'LIMIT 1',
            $body,
            'the exact resolver must not LIMIT 1 its candidate set'
        );
    }

    /**
     * trakt-026 premise, batch half: the external-id batch keeps its
     * 'No payload-driven shortcuts' law (a pre-seeded _resolved key in a
     * remote payload must never steer the bind).
     */
    public function testTheBatchResolverKeepsItsNoPayloadDrivenShortcutsLaw(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/TraktHistorySync.php');

        $this->assertStringContainsString(
            'No payload-driven shortcuts',
            $source,
            'the batch resolver must keep the SRV-SEC-003 note that refuted payload-steered resolution'
        );
    }

    /**
     * trakt-056 cure: the ratings pull batch-resolves ids and resolves the
     * profile owner ONCE before its first write — the old loop asked
     * user/item/owner per entry (~8 statements each, the trakt-007 failure
     * mode waiting to be imported by the wiring wave).
     */
    public function testTheRatingsPullBatchResolvesBeforeItsFirstWrite(): void
    {
        $code = $this->syncCode();
        $start = strpos($code, 'function syncRatingsTraktToPhlix');
        $this->assertIsInt($start, 'the ratings pull entry must exist');
        $body = substr($code, $start);

        $batchAt = strpos($body, 'resolveMediaItemIdsBatch');
        $ownerAt = strpos($body, 'findUserIdForProfile');
        $writeAt = strpos($body, 'updateLocalRating');
        $this->assertIsInt($batchAt, 'the ratings pull must use the batched external-id resolver');
        $this->assertIsInt($ownerAt, 'the ratings pull must resolve the profile owner');
        $this->assertIsInt($writeAt, 'the ratings pull must persist through the canonical upsert');
        $this->assertLessThan($writeAt, $batchAt, 'ids must resolve BEFORE any rating write');
        $this->assertLessThan($writeAt, $ownerAt, 'the owner must resolve BEFORE any rating write');

        $ownerCalls = (int) preg_match_all('/(?<!function )findUserIdForProfile\s*\(/', $body);
        $this->assertSame(
            1,
            $ownerCalls,
            'the owner lookup runs once per pull — a second call site re-opens the per-entry N+1'
        );
    }
}
