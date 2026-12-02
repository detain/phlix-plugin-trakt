<?php

declare(strict_types=1);

// Load the composer autoloader
require_once __DIR__ . '/../vendor/autoload.php';

// Load Workerman MySQL Connection stub for testing
require_once __DIR__ . '/stubs/Workerman/MySQL/Connection.php';

// Load Workerman HTTP client stubs for testing (requestAsync coverage). The
// real classes are host-supplied by phlix-server and are not in this plugin's
// dependency closure, so the stubs are registered unless the host already
// provided them.
if (!class_exists(\Workerman\Http\Response::class)) {
    require_once __DIR__ . '/stubs/Workerman/Http/Response.php';
}
if (!class_exists(\Workerman\Http\Client::class)) {
    require_once __DIR__ . '/stubs/Workerman/Http/Client.php';
}
// Timer stub so the scrobble arms are recorded and their arguments asserted
// instead of falling through to the plugin's synchronous branch (the blind spot
// that let a persistent 0ms timer ship). One-shot arms run inline; persistent
// arms are recorded only, never fired.
if (!class_exists(\Workerman\Timer::class)) {
    require_once __DIR__ . '/stubs/Workerman/Timer.php';
}

/**
 * Stubs for the host-supplied transport-gate helpers (PG-125).
 *
 * HttpClient::asyncTransportUsable() copies the phlix-server gate
 * (Phlix\Common\Runtime\WorkerContext + Phlix\Common\Http\EventLoopTls):
 * the cooperative async path only runs inside a coroutine on a live event
 * loop, and never for https while the Swoole loop stalls TLS reads. Those
 * classes live in the Phlix server and are not part of this plugin's
 * dependency closure, so standalone PHPUnit registers flag-driven stubs —
 * exactly the seam the async tests need to drive each branch deterministically.
 * (Inside the host the real classes win and these are never defined.)
 */
if (!class_exists(\Phlix\Common\Runtime\WorkerContext::class)) {
    class WorkerContextStub
    {
        /** Force isEventLoopRunning(). */
        public static bool $eventLoopRunning = false;

        /** Force inCoroutine(). */
        public static bool $inCoroutine = false;

        public static function isEventLoopRunning(): bool
        {
            return self::$eventLoopRunning;
        }

        public static function inCoroutine(): bool
        {
            return self::$inCoroutine;
        }
    }

    class_alias(WorkerContextStub::class, \Phlix\Common\Runtime\WorkerContext::class);
}
if (!class_exists(\Phlix\Common\Http\EventLoopTls::class)) {
    class EventLoopTlsStub
    {
        /** When true, requiresBlockingCurl() answers true for https URLs. */
        public static bool $swooleLoopActive = false;

        public static function requiresBlockingCurl(string $url): bool
        {
            return self::$swooleLoopActive && stripos($url, 'https://') === 0;
        }
    }

    class_alias(EventLoopTlsStub::class, \Phlix\Common\Http\EventLoopTls::class);
}

/**
 * Stub for host-supplied Phlix\Auth\WatchHistory class.
 *
 * The real WatchHistory lives in the Phlix server and is not part of this
 * plugin's dependency closure. We register a minimal stub so that
 * TraktHistorySync can be instantiated in unit tests.
 *
 * NOTE: This class must NOT be final because PHPUnit needs to create a mock.
 */
if (!class_exists(\Phlix\Auth\WatchHistory::class)) {
    class WatchHistoryStub
    {
        // Mirrors the HOST's status vocabulary exactly (phlix-server
        // src/Auth/WatchHistory.php: STATUS_PLAYING/Paused/Stopped/Completed,
        // review trakt__srphp finding phlix-trakt-022). The old stub fabricated
        // a fifth constant STATUS_IN_PROGRESS = 'in_progress' that the host
        // never had; nothing in src/ ever read it. Host-constant parity is now
        // pinned by tests/Unit/HostStubFidelityTest.
        public const COMPLETED_THRESHOLD = 90.0;
        public const STATUS_PLAYING = 'playing';
        public const STATUS_PAUSED = 'paused';
        public const STATUS_STOPPED = 'stopped';
        public const STATUS_COMPLETED = 'completed';
        // Mirrors the HOST's arithmetic constant (phlix-server
        // src/Auth/WatchHistory.php `public const TICKS_PER_SECOND = 10000`),
        // which every tick computation in this plugin resolves through
        // WatchHistory::TICKS_PER_SECOND. The old fixture value 10_000_000
        // matched only the host's PROSE docblock ("100-nanosecond intervals"),
        // which contradicts the host's own /10000 math (reported upstream as a
        // server-side ticket, review trakt__srphp M7). The plugin follows the
        // host's numbers: where the host does the division, its constant wins.
        public const TICKS_PER_SECOND = 10000;

        public function getForMediaItem(string $profileId, string $mediaItemId): ?array
        {
            return null;
        }

        /**
         * Mirrors the host signature (phlix-server src/Auth/WatchHistory.php):
         * five parameters, nullable duration, array return. The pre-C06 stub
         * fabricated a fourth arg `int $durationTicks` (non-nullable, no
         * default) and `void`, which let a non-existent 6th-argument call
         * compile and pass every mock-based test (review trakt__srphp C2).
         */
        public function updateProgress(
            string $profileId,
            string $mediaItemId,
            int $positionTicks,
            ?int $durationTicks = null,
            string $status = self::STATUS_PLAYING
        ): array {
            return [];
        }
    }

    class_alias(WatchHistoryStub::class, \Phlix\Auth\WatchHistory::class);
}

/**
 * Stub for host-supplied Phlix\Common\Uuid.
 *
 * The real Uuid lives in the Phlix server. DbTraktOAuthStateStore calls
 * Uuid::v4() to key each state row; a minimal stub lets it run in unit tests.
 */
if (!class_exists(\Phlix\Common\Uuid::class)) {
    final class UuidStub
    {
        public static function v4(): string
        {
            return sprintf(
                '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
                mt_rand(0, 0xffff),
                mt_rand(0, 0xffff),
                mt_rand(0, 0xffff),
                mt_rand(0, 0x0fff) | 0x4000,
                mt_rand(0, 0x3fff) | 0x8000,
                mt_rand(0, 0xffff),
                mt_rand(0, 0xffff),
                mt_rand(0, 0xffff),
            );
        }
    }

    class_alias(UuidStub::class, \Phlix\Common\Uuid::class);
}

/**
 * Stub for host-supplied Phlix\Admin\SettingsRepository.
 *
 * The real repository is DB-backed and lives in the Phlix server;
 * TraktOperatorConfig only calls getOverride(). This stub returns overrides
 * from a pre-seeded map so the config overlay can be exercised without a DB.
 *
 * NOTE: must NOT be final so PHPUnit can mock it if a test needs to.
 */
if (!class_exists(\Phlix\Admin\SettingsRepository::class)) {
    class SettingsRepositoryStub
    {
        /** @param array<string, array{value: mixed, value_type?: string}> $overrides */
        public function __construct(private array $overrides = [])
        {
        }

        /**
         * @return array{value: mixed, value_type: string}|null
         */
        public function getOverride(string $key): ?array
        {
            if (!array_key_exists($key, $this->overrides)) {
                return null;
            }

            $entry = $this->overrides[$key];

            return [
                'value' => $entry['value'] ?? null,
                'value_type' => $entry['value_type'] ?? 'string',
            ];
        }
    }

    class_alias(SettingsRepositoryStub::class, \Phlix\Admin\SettingsRepository::class);
}

/**
 * Stub for host-supplied Phlix\Media\Library\MediaItem.
 *
 * Faithful mirror of the host class (phlix-server
 * src/Media/Library/MediaItem.php, review trakt__srphp finding
 * phlix-trakt-022): final, readonly promoted properties, and fromRow()
 * that reads metadata ONLY from the `metadata_json` string column —
 * the host never reads a pre-decoded `metadata` array key, and it has
 * no 'movie' default for a missing type. The is_string() ternaries are
 * byte-equal to the host's RowMap::str($row, $key) helper (default '').
 * Shape pins live in tests/Unit/HostStubFidelityTest.
 */
if (!class_exists(\Phlix\Media\Library\MediaItem::class)) {
    final class MediaItemStubForHistory
    {
        public function __construct(
            public readonly string $id,
            public readonly string $name,
            public readonly string $type,
            public readonly string $path,
            public readonly array $metadata = [],
        ) {
        }

        public static function fromRow(array $row): self
        {
            $metadata = [];
            $raw = $row['metadata_json'] ?? null;
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $key => $value) {
                        if (is_string($key)) {
                            $metadata[$key] = $value;
                        }
                    }
                }
            }

            return new self(
                id: is_string($row['id'] ?? null) ? $row['id'] : '',
                name: is_string($row['name'] ?? null) ? $row['name'] : '',
                type: is_string($row['type'] ?? null) ? $row['type'] : '',
                path: is_string($row['path'] ?? null) ? $row['path'] : '',
                metadata: $metadata,
            );
        }
    }

    class_alias(MediaItemStubForHistory::class, \Phlix\Media\Library\MediaItem::class);
}
