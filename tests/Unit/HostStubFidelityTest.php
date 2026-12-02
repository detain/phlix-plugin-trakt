<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Auth\WatchHistory;
use Phlix\Media\Library\MediaItem;
use PHPUnit\Framework\TestCase;

/**
 * Host-stub fidelity pins (review trakt__srphp finding phlix-trakt-022).
 *
 * The plugin's test doubles for the host-supplied Phlix\Auth\WatchHistory
 * and Phlix\Media\Library\MediaItem used to drift from the real classes:
 *  - the WatchHistory stub fabricated a fifth status constant
 *    STATUS_IN_PROGRESS = 'in_progress' that the host never had;
 *  - MediaItem stubs existed in three copies (bootstrap.php, TraktApiTest,
 *    TraktPluginTest) with two different bodies, and every copy read the
 *    decoded `metadata` array key while the host's fromRow() consumes only
 *    the `metadata_json` string column; every copy also fabricated a
 *    'movie' default for a missing type that the host does not have.
 *
 * This test pins the surviving canonical stub (tests/bootstrap.php) to the
 * host truth (phlix-server src/Auth/WatchHistory.php and
 * src/Media/Library/MediaItem.php) so any future drift reddens here. It
 * passes standalone (stub world) and inside a host run (real classes):
 * every assertion is a property of the host contract, not of the stub.
 */
final class HostStubFidelityTest extends TestCase
{
    /**
     * The host's status vocabulary is exactly playing/paused/stopped/completed
     * (phlix-server src/Auth/WatchHistory.php :74-:97) — no in_progress.
     */
    public function testWatchHistoryStatusConstantsMatchTheHostVocabulary(): void
    {
        $constants = (new \ReflectionClass(WatchHistory::class))->getConstants();

        $statuses = [];
        foreach ($constants as $name => $value) {
            if (str_starts_with($name, 'STATUS_')) {
                $this->assertIsString($value, 'Host STATUS_* constants are strings.');
                $statuses[] = $value;
            }
        }

        sort($statuses);
        self::assertSame(['completed', 'paused', 'playing', 'stopped'], $statuses);
        self::assertArrayNotHasKey('STATUS_IN_PROGRESS', $constants);
    }

    /**
     * Host arithmetic constants (phlix-server WatchHistory.php :108, :128).
     */
    public function testWatchHistoryNumericConstantsMatchTheHost(): void
    {
        self::assertSame(90.0, WatchHistory::COMPLETED_THRESHOLD);
        self::assertSame(10000, WatchHistory::TICKS_PER_SECOND);
    }

    /**
     * The host's MediaItem is final with readonly promoted properties
     * id/name/type/path/metadata (phlix-server src/Media/Library/MediaItem.php).
     */
    public function testMediaItemShapeMatchesTheHost(): void
    {
        $class = new \ReflectionClass(MediaItem::class);
        self::assertTrue($class->isFinal(), 'Host MediaItem is final.');

        $expected = [
            'id' => 'string',
            'name' => 'string',
            'type' => 'string',
            'path' => 'string',
            'metadata' => 'array',
        ];
        foreach ($expected as $property => $type) {
            self::assertTrue($class->hasProperty($property), "MediaItem::{$property} exists.");
            $reflection = $class->getProperty($property);
            self::assertTrue($reflection->isPublic());
            self::assertTrue($reflection->isReadOnly(), "MediaItem::{$property} is readonly.");
            self::assertSame(
                $type,
                (string) $reflection->getType(),
                "MediaItem::{$property} is typed {$type}."
            );
        }
    }

    /**
     * fromRow() consumes ONLY the metadata_json string column — a pre-decoded
     * `metadata` array key on the row is invisible to it (host law, proven by
     * this pin both against the stub and against the real class in a host run).
     */
    public function testFromRowReadsMetadataJsonOnly(): void
    {
        $item = MediaItem::fromRow([
            'id' => 'm1',
            'name' => 'Matrix',
            'type' => 'movie',
            'path' => '/movies/m.mkv',
            'metadata_json' => '{"tmdb_id":42,"imdb_id":"tt0133093"}',
            'metadata' => ['fabricated' => 'ignored'],
        ]);

        self::assertSame(['tmdb_id' => 42, 'imdb_id' => 'tt0133093'], $item->metadata);

        $withoutJson = MediaItem::fromRow([
            'id' => 'm2',
            'name' => 'Ghost',
            'type' => 'movie',
            'path' => '/movies/g.mkv',
            'metadata' => ['tmdb_id' => 42],
        ]);
        self::assertSame([], $withoutJson->metadata);
    }

    /**
     * Non-string metadata_json decodes to no metadata (the host hydrator
     * guarantees a string or '{}', and anything else yields the empty map).
     */
    public function testFromRowIgnoresNonStringMetadataJson(): void
    {
        $item = MediaItem::fromRow([
            'id' => 'm3',
            'name' => 'Null',
            'type' => 'movie',
            'path' => '/movies/n.mkv',
            'metadata_json' => ['tmdb_id' => 42],
        ]);
        self::assertSame([], $item->metadata);
    }

    /**
     * A JSON object with numeric keys loses them under the host's
     * string-key walk (array_filter ARRAY_FILTER_USE_KEY IS_STRING analogue).
     */
    public function testFromRowKeepsOnlyStringKeysOfDecodedMetadata(): void
    {
        $item = MediaItem::fromRow([
            'id' => 'm4',
            'name' => 'Keys',
            'type' => 'movie',
            'path' => '/movies/k.mkv',
            'metadata_json' => '{"0":"dropped","trakt_id":7}',
        ]);
        self::assertSame(['trakt_id' => 7], $item->metadata);
    }

    /**
     * A missing/invalid type yields '' — the host has no 'movie' default.
     * The fabricated 'movie' fallback was one of the drifts this step killed.
     */
    public function testFromRowHasNoMovieTypeDefault(): void
    {
        $item = MediaItem::fromRow([
            'id' => 'm5',
            'name' => 'Untyped',
            'path' => '/movies/u.mkv',
        ]);
        self::assertSame('', $item->type);
    }

    /**
     * Single-definition law: the duplicate MediaItemStub classes that used to
     * live in TraktApiTest.php and TraktPluginTest.php (with divergent fromRow
     * bodies) are gone suite-wide; bootstrap's alias is the only definition.
     */
    public function testDuplicateMediaItemStubIsGone(): void
    {
        self::assertFalse(
            class_exists('MediaItemStub', false),
            'The duplicate MediaItemStub must not be re-introduced by any test file.'
        );
    }
}
