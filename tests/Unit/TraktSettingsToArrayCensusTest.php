<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Plugins\Scrobbler\Trakt\TraktSettings;
use PHPUnit\Framework\TestCase;

/**
 * S-trakt-039 (trakt-041): the call-site census pin.
 *
 * TraktSettings::toArray() is the RAW-token serializer. The exposure law
 * (phlix-trakt-025) already keeps it off every public plugin surface; this
 * test keeps it off every src/ file too. The only sanctioned callers are
 * TraktSettings' own projections — toStorageArray() (at-rest payload) and
 * redact() (the log/display projection this step added). Anything else that
 * reaches for toArray() can leak credentials into a log line, so the scan
 * reddens the suite the moment such a call appears (mutation probe: add a
 * logging call → red).
 *
 * The scan runs over PHP tokens, not text: docblock {@see ...} mentions of
 * toArray() are law prose, not call sites, and must not trip the pin.
 */
final class TraktSettingsToArrayCensusTest extends TestCase
{
    /**
     * Paths relative to src/ permitted to CALL TraktSettings::toArray().
     * TraktSettings itself is the whole allow-list: its two internal
     * projections are the sanctioned raw-shape consumers. Matching is on
     * the full relative path, not the basename, so a future nested file
     * that merely shares the basename cannot slip into the allow-list.
     */
    private const ALLOW_LIST = ['TraktSettings.php'];

    public function testRedactExistsAsPublicProjection(): void
    {
        $method = new \ReflectionMethod(TraktSettings::class, 'redact');

        $this->assertTrue($method->isPublic(), 'redact() must be public for log/display callers');
        $this->assertFalse($method->isStatic(), 'redact() projects one settings instance');
        $this->assertCount(0, $method->getParameters(), 'redact() takes no arguments — nothing to misconfigure');
    }

    public function testNoRawToArrayCallerOutsideTheAllowList(): void
    {
        $src = dirname(__DIR__, 2) . '/src';
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)
        );

        $offenders = [];
        $allowedCalls = 0;
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            // Full path relative to the scan root ("TraktSettings.php",
            // "Sub/Foo.php") — the allow-list is keyed on this relative
            // path, not the basename, so a nested file that merely shares
            // the basename cannot slip into the allow-list.
            $relPath = ltrim(substr($file->getPathname(), strlen($src)), '/');
            $code = (string) file_get_contents($file->getPathname());
            foreach ($this->toArrayCallSites($code) as $line) {
                if (in_array($relPath, self::ALLOW_LIST, true)) {
                    $allowedCalls++;
                } else {
                    $offenders[] = $relPath . ':' . $line;
                }
            }
        }

        // Scanner sanity: the two sanctioned internal call sites
        // (toStorageArray and redact) must actually be seen — a broken
        // scan must never look like a passing census.
        $this->assertGreaterThanOrEqual(2, $allowedCalls, 'token scan must find the internal toArray() callers');
        $this->assertSame(
            [],
            $offenders,
            'only TraktSettings internals may call toArray(); log/display code must use redact()'
        );
    }

    /**
     * Line numbers of real toArray() CALL sites in the given PHP source:
     * a `toArray` string token preceded by ->, ?-> or :: and followed by '('.
     * The method DEFINITION (public function toArray) has no such operator
     * in front of it, and comments never reach the token stream.
     *
     * @return list<int>
     */
    private function toArrayCallSites(string $code): array
    {
        $tokens = \PhpToken::tokenize($code);
        $count = count($tokens);
        $lines = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!$token->is(T_STRING) || $token->text !== 'toArray') {
                continue;
            }

            $prev = $this->skipWhitespaceBackward($tokens, $i - 1);
            $next = $this->skipWhitespaceForward($tokens, $i + 1, $count);

            $isInvocation = $prev !== null
                && $prev->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]);
            $isOpenParen = $next !== null && $next->text === '(';

            if ($isInvocation && $isOpenParen) {
                $lines[] = $token->line;
            }
        }

        return $lines;
    }

    /**
     * @param list<\PhpToken> $tokens
     */
    private function skipWhitespaceBackward(array $tokens, int $from): ?\PhpToken
    {
        for ($j = $from; $j >= 0; $j--) {
            if (!$tokens[$j]->is([T_WHITESPACE])) {
                return $tokens[$j];
            }
        }

        return null;
    }

    /**
     * @param list<\PhpToken> $tokens
     */
    private function skipWhitespaceForward(array $tokens, int $from, int $count): ?\PhpToken
    {
        for ($k = $from; $k < $count; $k++) {
            if (!$tokens[$k]->is([T_WHITESPACE])) {
                return $tokens[$k];
            }
        }

        return null;
    }
}
