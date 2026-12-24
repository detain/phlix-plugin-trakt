<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Auth\WatchHistory;
use Phlix\Plugins\Scrobbler\Trakt\TraktApi;
use Phlix\Plugins\Scrobbler\Trakt\TraktHistorySync;
use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Workerman\MySQL\TestableConnection;

/**
 * Guards the DB seam between this plugin and the host connection class.
 *
 * The 2026-10-28 senior-PHP review (trakt__srphp C1) found that
 * TraktHistorySync called `db->real_escapeString()` — a method that does NOT
 * exist on the production `Workerman\MySQL\Connection` (upstream walkor/mysql
 * is PDO-based: values travel only through `query($sql, $params)` bound
 * placeholders; it exposes no escape_* primitive at all). The unit stub had
 * fabricated the method, so 245 tests stayed green while every Trakt→Phlix
 * pull sync fataled in production.
 *
 * These tests pin the law at three levels:
 *  1. a source-wide method allow-list (kills any fabricated host method);
 *  2. the external-ID lookup binding the RAW value for JSON_EXTRACT equality
 *     and a LIKE-metacharacter-neutralised pattern for the LIKE fallback;
 *  3. the title/year fallback binding the normalised remote title as an
 *     EQUALITY parameter — S-trakt-025 (finding trakt-026) retired the LIKE
 *     arm entirely, so there is no pattern left to neutralise: a remote
 *     title can match one local item exactly or bind nothing.
 */
#[AllowMockObjectsWithoutExpectations]
final class TraktDbSeamTest extends TestCase
{
    /**
     * The exact public surface of upstream Workerman\MySQL\Connection that
     * plugin code may call (verified against upstream src/Connection.php:
     * query(), beginTrans(), commitTrans(), rollBackTrans()).
     */
    private const ALLOWED_DB_METHODS = ['query', 'beginTrans', 'commitTrans', 'rollBackTrans'];

    public function testThePluginOnlyCallsDbMethodsTheUpstreamConnectionProvides(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/src/*.php');
        $this->assertNotEmpty($files, 'No plugin sources found to scan.');

        $unknown = [];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all('/\$this->db->(\w+)\s*\(/', $source, $matches);
            foreach ($matches[1] as $method) {
                if (!in_array($method, self::ALLOWED_DB_METHODS, true)) {
                    $unknown[] = basename($file) . ': $this->db->' . $method . '()';
                }
            }
        }

        $this->assertSame(
            [],
            array_values(array_unique($unknown)),
            'The plugin calls methods on the injected \Workerman\MySQL\Connection that the'
            . ' upstream production class does not provide. It binds values through'
            . ' query($sql, $params) PDO placeholders and exposes no escaping primitive.'
        );
    }

    /**
     * S-trakt-025: the former single-row external-id lookup is retired —
     * the batch path is now the ONLY external-id resolution, so these are
     * the legs the C1 law must hold on. One hostile imdb id through the
     * batch: JSON_EXTRACT equality binds the RAW value (leg 1), and the
     * LIKE fallback binds a pattern whose metacharacters are neutralised
     * (leg 2) — the structural `_` before `id` and any %, _ or \ from the
     * payload are backslash-escaped, so the fallback can only ever match
     * the literal JSON key/value. Values are still bound parameters (the
     * host class exposes no SQL escaping primitive).
     */
    public function testExternalIdLookupBindsRawEqualityValueAndNeutralisedLikePattern(): void
    {
        $hostileId = "tt1'2\"3\\\\4";

        $db = new TestableConnection();
        // JSON pass misses so the LIKE fallback also executes; the fallback
        // row carries the metadata the batch re-verifies against the raw
        // needle (the batch double-checks what LIKE matched server-side).
        $db->setResults([[], [['id' => 'resolved-by-like', 'metadata_json' => '{"imdb_id":"' . $hostileId . '"}']]]);
        $sync = $this->createSync($db);

        $items = [
            ['movie' => ['ids' => ['imdb' => $hostileId]]],
        ];
        $out = $this->invokePrivate($sync, 'resolveMediaItemIdsBatch', [$items]);

        $this->assertSame([0 => 'resolved-by-like'], $out);

        $calls = $db->getCalls();
        $this->assertCount(2, $calls);

        // Leg 1: JSON_EXTRACT binds the path and the RAW external id.
        $this->assertStringContainsString('JSON_EXTRACT', $calls[0]['sql']);
        $this->assertSame(['$.imdb_id', '$.imdb_id', $hostileId], $calls[0]['params']);

        // Leg 2: the LIKE fallback pattern — % _ and \ from the payload all
        // backslash-escaped.
        $this->assertStringContainsString('LIKE', $calls[1]['sql']);
        $this->assertSame(
            // Same $hostileId with its backslash doubled by the LIKE escaper.
            ['%"imdb\\_id":"' . "tt1'2\"3\\\\\\\\4" . '"%'],
            $calls[1]['params']
        );
    }

    public function testBatchResolveIssuesOneJsonQueryPerIdTypeForAWholePage(): void
    {
        $db = new TestableConnection();
        // One JSON pass resolves both tmdb ids; nothing left to look up.
        $db->setResults([[
            ['id' => 'm1', 'ext_id' => '11'],
            ['id' => 'm2', 'ext_id' => '22'],
        ]]);
        $sync = $this->createSync($db);

        $items = [
            ['movie' => ['ids' => ['tmdb' => 11, 'imdb' => 'tt1']]],
            ['movie' => ['ids' => ['tmdb' => 22]]],
            'junk',
        ];
        $out = $this->invokePrivate($sync, 'resolveMediaItemIdsBatch', [$items]);

        $this->assertSame([0 => 'm1', 1 => 'm2', 2 => null], $out);
        $calls = $db->getCalls();
        $this->assertCount(1, $calls);
        $this->assertStringContainsString('IN (?,?)', $calls[0]['sql']);
        $this->assertSame(['$.tmdb_id', '$.tmdb_id', '11', '22'], $calls[0]['params']);
    }

    public function testBatchResolveFallsBackToOrLikeThenNextIdType(): void
    {
        $db = new TestableConnection();
        $db->setResults([
            [],                                                       // tmdb JSON miss
            [['id' => 'm1', 'metadata_json' => '{"tmdb_id":"11"}']],  // tmdb LIKE hit
            [],                                                       // imdb JSON miss for item 1
            [],                                                       // imdb LIKE miss
        ]);
        $sync = $this->createSync($db);

        $items = [
            ['movie' => ['ids' => ['tmdb' => 11]]],
            ['movie' => ['ids' => ['tmdb' => 22, 'imdb' => 'tt9']]],
        ];
        $out = $this->invokePrivate($sync, 'resolveMediaItemIdsBatch', [$items]);

        $this->assertSame([0 => 'm1', 1 => null], $out);
        $calls = $db->getCalls();
        $this->assertCount(4, $calls);
        $this->assertStringContainsString('metadata_json LIKE ? OR metadata_json LIKE ?', $calls[1]['sql']);
        $this->assertSame(['$.imdb_id', '$.imdb_id', 'tt9'], $calls[2]['params']);
    }

    /**
     * TRK-S10: two page entries sharing one external id resolve off ONE
     * bound value and both receive the matched media item.
     */
    public function testBatchResolveTwoEntriesSharingOneExternalIdBothResolve(): void
    {
        $db = new TestableConnection();
        $db->setResults([[['id' => 'm1', 'ext_id' => '11']]]);
        $sync = $this->createSync($db);

        $items = [
            ['movie' => ['ids' => ['tmdb' => 11]]],
            ['movie' => ['ids' => ['tmdb' => 11]]],
        ];
        $out = $this->invokePrivate($sync, 'resolveMediaItemIdsBatch', [$items]);

        $this->assertSame([0 => 'm1', 1 => 'm1'], $out);
        $calls = $db->getCalls();
        $this->assertCount(1, $calls);
        $this->assertStringContainsString('IN (?)', $calls[0]['sql']);
        $this->assertSame(['$.tmdb_id', '$.tmdb_id', '11'], $calls[0]['params']);
    }

    /**
     * TRK-S10: the OR'd LIKE fallback escapes wildcards per pattern, and a
     * shared external id contributes one pattern that resolves both entries.
     */
    public function testBatchResolveLikeFallbackEscapesWildcardsAndSharesOneId(): void
    {
        $db = new TestableConnection();
        $db->setResults([
            [],                                                                 // JSON miss
            [['id' => 'm7', 'metadata_json' => '{"imdb_id":"a%b_c"}']],         // LIKE hit
        ]);
        $sync = $this->createSync($db);

        $items = [
            ['movie' => ['ids' => ['imdb' => 'a%b_c']]],
            ['movie' => ['ids' => ['imdb' => 'a%b_c']]],
            ['movie' => ['ids' => ['imdb' => 'x_y']]],
        ];
        $out = $this->invokePrivate($sync, 'resolveMediaItemIdsBatch', [$items]);

        $this->assertSame([0 => 'm7', 1 => 'm7', 2 => null], $out);
        $calls = $db->getCalls();
        $this->assertCount(2, $calls);
        $this->assertStringContainsString('metadata_json LIKE ? OR metadata_json LIKE ?', $calls[1]['sql']);
        $this->assertSame(
            ['%"imdb\\_id":"a\\%b\\_c"%', '%"imdb\\_id":"x\\_y"%'],
            $calls[1]['params']
        );
    }

    public function testTitleYearFallbackBindsNormalisedValueByEqualityNotLike(): void
    {
        $db = new TestableConnection();
        $db->setResults([[['id' => 'resolved-by-title']]]);
        $sync = $this->createSync($db);

        // A title shaped to exploit the old LIKE arm: wildcards, escapes,
        // ragged whitespace and case. Under the exact-equality law it is
        // simply normalised (collapse + trim + case-fold) and bound raw —
        // % and _ have no special meaning to `=`, so nothing to escape.
        $hostileTitle = '100%_done \\done';
        $result = $this->invokePrivate($sync, 'findMediaItemIdByExactTitleYear', [$hostileTitle, 2024, 'movie']);

        $this->assertSame('resolved-by-title', $result);

        $calls = $db->getCalls();
        $this->assertCount(1, $calls);
        $this->assertStringNotContainsStringIgnoringCase('name LIKE', $calls[0]['sql']);
        $this->assertStringNotContainsStringIgnoringCase('LIKE', $calls[0]['sql']);
        $this->assertSame(
            ['100%_done \done', '2024', 'movie'],
            $calls[0]['params']
        );
    }

    public function testLikeWildcardsAreEscapedBeforePercentAndUnderscore(): void
    {
        // Order matters: doubling backslashes first, then escaping wildcards,
        // so an original '\' can never synthesise a new escape sequence.
        $escaped = $this->escapeViaProductParser('a\\%b_c');

        $this->assertSame('a\\\\\\%b\\_c', $escaped);
    }

    /**
     * Invoke the product's private LIKE-escaping boundary parser.
     */
    private function escapeViaProductParser(string $value): string
    {
        $method = new \ReflectionMethod(TraktHistorySync::class, 'escapeLikeWildcards');
        $method->setAccessible(true);

        /** @var string $result */
        $result = $method->invoke(null, $value);

        return $result;
    }

    /**
     * @param array<int, mixed> $args
     */
    private function invokePrivate(TraktHistorySync $sync, string $method, array $args): mixed
    {
        $reflection = new \ReflectionMethod($sync, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($sync, $args);
    }

    private function createSync(TestableConnection $db): TraktHistorySync
    {
        return new TraktHistorySync(
            $this->createMock(TraktApi::class),
            $this->createMock(WatchHistory::class),
            new TraktSettings(
                accessToken: 'test-access',
                refreshToken: 'test-refresh',
                username: 'testuser'
            ),
            $db,
            new NullLogger()
        );
    }
}
