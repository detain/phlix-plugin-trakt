<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use PHPUnit\Framework\TestCase;

/**
 * Stub-vs-vendor signature guard (review trakt__srphp finding phlix-trakt-029,
 * plan step S-trakt-028).
 *
 * tests/stubs/Workerman/ stands in for the host-supplied workerman classes so
 * the Unit suite runs standalone. That only stays honest while every stub
 * member still matches the real upstream signature — the C1 lesson (a
 * fabricated Connection::real_escapeString() kept every pull test green while
 * production fataled on the undefined method) says a stub that drifts from
 * vendor is worse than no stub at all. Until this file nothing ever diffed
 * the stubs against the real classes.
 *
 * The guard parses the stub files with token_get_all() and compares each
 * declared member against the same-named method in the upstream vendor tree
 * (workerman/workerman, workerman/http-client, workerman/mysql,
 * workerman/psr7). The upstream tree is located via PHLIX_UPSTREAM_VENDOR
 * (the CI coroutine leg of S-trakt-028 points it at a throwaway composer
 * install of the host's constraints) or at the sibling phlix-server checkout;
 * with neither present the vendor-facing tests skip — the dedicated swoole
 * CI leg always provides one and runs this class with --fail-on-skipped.
 *
 * Comparison modes:
 *  - strict: full signature equality (staticness, parameter names/types/
 *    defaults/by-ref/variadic, return type) modulo the documented
 *    divergences below;
 *  - exists: the upstream class exposes the method at all. workerman/mysql is
 *    untyped legacy code; the stub's typed narrowing (query(): array|false)
 *    is the documented seam contract src/TraktHistorySync.php branches on, so
 *    a token diff there would pin noise. Existence is what catches the C1
 *    shape: a fabricated or upstream-removed method.
 *
 * Every public stub member must appear in the SURFACE table: re-introducing
 * a fabricated method reddens the accounting test, and an upstream rename or
 * removal reddens the existence test. Constructors are exempt by design —
 * they build the test double, and the plugin's own construction law (new
 * \Workerman\Http Client with the strict-TLS config) is pinned by
 * HttpClientAsyncTest, not here.
 */
final class WorkermanStubSignatureGuardTest extends TestCase
{
    private const STUB_ROOT = __DIR__ . '/../stubs/Workerman';

    /**
     * The guarded surface, per stub class: the stub file, the upstream files
     * to search (most-derived first), and every public member classified as
     * strict-compared, existence-compared, or test-support (stub-only statics
     * that record state for assertions or drive the simulated behaviour —
     * never called from src/).
     *
     * @var array<string, array{stub: string, upstream: list<string>, strict: list<string>, exists: list<string>, support: list<string>}>
     */
    private const SURFACE = [
        'Workerman\Timer' => [
            'stub' => 'Timer.php',
            'upstream' => ['workerman/workerman/src/Timer.php'],
            'strict' => ['add', 'del'],
            'exists' => [],
            // S-trakt-051: `tick` is the test driver that turns the queued arms
            // (add() no longer fires inline). Upstream has a PROTECTED static
            // tick(): void — the event-loop reaper internal to Workerman, a
            // different member with a different visibility and return type,
            // which is why the parser (public members only) cannot compare it
            // and why it is support, not strict: src/ must never call it.
            'support' => ['reset', 'tick'],
        ],
        'Workerman\Http\Client' => [
            'stub' => 'Http/Client.php',
            'upstream' => ['workerman/http-client/src/Client.php'],
            'strict' => ['request'],
            'exists' => [],
            'support' => ['reset'],
        ],
        'Workerman\Http\Response' => [
            'stub' => 'Http/Response.php',
            'upstream' => [
                // The wire class is Workerman\Http\Response; its methods are
                // inherited: getStatusCode() in Workerman\Psr7\Response,
                // getHeaders()/getBody() in Workerman\Psr7\MessageTrait.
                'workerman/http-client/src/Response.php',
                'workerman/psr7/src/Response.php',
                'workerman/psr7/src/MessageTrait.php',
            ],
            'strict' => ['getStatusCode', 'getHeaders', 'getBody'],
            'exists' => [],
            'support' => [],
        ],
        'Workerman\MySQL\Connection' => [
            'stub' => 'MySQL/Connection.php',
            'upstream' => ['workerman/mysql/src/Connection.php'],
            'strict' => [],
            'exists' => ['query', 'beginTrans', 'commitTrans', 'rollBackTrans'],
            'support' => [],
        ],
    ];

    /**
     * Stub members that intentionally differ from vendor, recorded as the
     * exact diff lines each must produce. The list pins BOTH sides: a stub
     * that stops diverging, and an upstream whose side of a recorded
     * divergence moved, each fail the comparison.
     *
     * @var array<string, list<string>>
     */
    private const DOCUMENTED_DIVERGENCES = [
        // The stub hands the body back as a plain string; upstream PSR-7
        // returns a StreamInterface whose __toString the production consumer
        // casts anyway (src/HttpClient.php: `(string) $response->getBody()`).
        // Keeping the stub typed to string is what lets the Unit suite build
        // responses without a stream implementation.
        'Workerman\Http\Response::getBody' => [
            "returnType: stub='string' upstream='StreamInterface'",
        ],
    ];

    public function testEveryStubMemberIsAccountedForInTheSurfaceTable(): void
    {
        $strictMembers = [];

        foreach (self::SURFACE as $fqcn => $entry) {
            $parsed = array_keys($this->parseStubMethods($entry['stub'], $this->shortName($fqcn)));
            $declared = array_merge($entry['strict'], $entry['exists'], $entry['support']);
            sort($parsed);
            sort($declared);

            self::assertSame(
                $declared,
                $parsed,
                "The public surface of {$fqcn} (tests/stubs/{$entry['stub']}) no longer matches the SURFACE"
                . ' table. Every stub member must be classified strict/exists/support: a new member that'
                . ' claims an upstream method must face the vendor comparison (and fail if vendor has no'
                . ' such method — the C1 law), and a removed one must leave the table with it.'
            );

            foreach ($entry['strict'] as $method) {
                $strictMembers[] = "{$fqcn}::{$method}";
            }
        }

        foreach (array_keys(self::DOCUMENTED_DIVERGENCES) as $key) {
            self::assertContains(
                $key,
                $strictMembers,
                "Stale documented divergence '{$key}': every exemption must sit on a strict-compared"
                . ' member, or it silently stops guarding anything.'
            );
        }
    }

    public function testStubMembersExistUpstream(): void
    {
        $vendor = $this->upstreamVendorRoot();

        foreach (self::SURFACE as $fqcn => $entry) {
            foreach ([...$entry['strict'], ...$entry['exists']] as $method) {
                $signature = $this->findUpstreamMethod($vendor, $entry['upstream'], $method);

                self::assertNotNull(
                    $signature,
                    "{$fqcn}::{$method}() is declared in the stub but exists nowhere in the upstream"
                    . ' vendor tree — the stub is fabricating (C1) or vendor renamed/removed it. Either'
                    . ' way src/ must stop calling it or the stub must stop claiming it.'
                );
            }
        }
    }

    public function testStrictStubMembersMatchUpstreamSignatures(): void
    {
        $vendor = $this->upstreamVendorRoot();

        foreach (self::SURFACE as $fqcn => $entry) {
            foreach ($entry['strict'] as $method) {
                $stubSig = $this->parseStubMethods($entry['stub'], $this->shortName($fqcn))[$method];
                $upSig = $this->findUpstreamMethod($vendor, $entry['upstream'], $method);
                self::assertNotNull($upSig, "unreachable: testStubMembersExistUpstream() bounds this");

                $diff = $this->diffSignatures($stubSig, $upSig);
                $expected = self::DOCUMENTED_DIVERGENCES["{$fqcn}::{$method}"] ?? [];

                self::assertSame(
                    $expected,
                    $diff,
                    "tests/stubs/{$entry['stub']} drifts from vendor for {$fqcn}::{$method}() beyond the"
                    . ' documented divergences — the unit tests are now asserting against a signature the'
                    . ' host runtime does not have. Align the stub (and, if the drift is in a return the'
                    . ' tests exploit, record the exemption here with its reason).'
                );
            }
        }
    }

    public function testGuardIsNonVacuous(): void
    {
        $strict = 0;
        $exists = 0;
        foreach (self::SURFACE as $entry) {
            $strict += count($entry['strict']);
            $exists += count($entry['exists']);
        }

        self::assertGreaterThanOrEqual(6, $strict, 'the strict surface shrank — the guard is thinning');
        self::assertGreaterThanOrEqual(4, $exists, 'the existence surface shrank — the guard is thinning');

        // And the parser actually sees what the table claims, stub-side.
        foreach (self::SURFACE as $fqcn => $entry) {
            $parsed = $this->parseStubMethods($entry['stub'], $this->shortName($fqcn));
            self::assertNotEmpty($parsed, "stub parser found no public methods in {$entry['stub']}");
            foreach ($entry['strict'] as $method) {
                self::assertArrayHasKey($method, $parsed, "{$fqcn}::{$method}() missing from parsed stub");
            }
        }
    }

    // -----------------------------------------------------------------------
    // Upstream location.
    // -----------------------------------------------------------------------

    private function upstreamVendorRoot(): string
    {
        $candidates = [];

        $env = getenv('PHLIX_UPSTREAM_VENDOR');
        if (is_string($env) && $env !== '') {
            $candidates[] = $env;
        }
        // Sibling checkout of the host, as it sits in the estate workspace.
        $candidates[] = \dirname(__DIR__, 3) . '/phlix-server/vendor';

        foreach ($candidates as $dir) {
            $real = realpath($dir);
            if (
                $real !== false
                && is_dir($real . '/workerman/workerman')
                && is_dir($real . '/workerman/http-client')
                && is_dir($real . '/workerman/mysql')
                && is_dir($real . '/workerman/psr7')
            ) {
                return $real;
            }
        }

        $this->markTestSkipped(
            'no upstream workerman vendor tree reachable (set PHLIX_UPSTREAM_VENDOR or check out'
            . ' phlix-server beside this plugin); the CI coroutine leg of S-trakt-028 provides one.'
        );
    }

    /**
     * @param list<string> $files vendor-relative, most-derived first
     * @return array{static: bool, params: list<array{name: string, type: ?string, default: ?string, byRef: bool, variadic: bool}>, returnType: ?string}|null
     */
    private function findUpstreamMethod(string $vendorRoot, array $files, string $method): ?array
    {
        foreach ($files as $relative) {
            $path = $vendorRoot . '/' . $relative;
            if (!is_file($path)) {
                continue;
            }

            $tokens = token_get_all((string) file_get_contents($path));
            $methods = $this->collectPublicMethods($tokens, 0, count($tokens));
            if (isset($methods[$method])) {
                return $methods[$method];
            }
        }

        return null;
    }

    // -----------------------------------------------------------------------
    // Token-level signature parser.
    // -----------------------------------------------------------------------

    /**
     * Public methods (minus the constructor) of the named class in a stub file.
     *
     * @return array<string, array{static: bool, params: list<array{name: string, type: ?string, default: ?string, byRef: bool, variadic: bool}>, returnType: ?string}>
     */
    private function parseStubMethods(string $stubFile, string $classShortName): array
    {
        $path = self::STUB_ROOT . '/' . $stubFile;
        self::assertFileExists($path);
        $tokens = token_get_all((string) file_get_contents($path));
        $count = count($tokens);

        // Bound the walk to the named class body: the MySQL stub file also
        // declares TestableConnection, which is test scaffolding, not surface.
        $bodyStart = null;
        $bodyEnd = $count;
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_CLASS) {
                continue;
            }

            // `Foo::class` is T_CLASS too — skip the resolution form.
            if ($this->previousMeaningful($tokens, $i) === T_DOUBLE_COLON) {
                continue;
            }

            $nameIndex = $this->nextMeaningfulIndex($tokens, $i + 1, $count);
            if (
                $nameIndex === null
                || !is_array($tokens[$nameIndex])
                || $tokens[$nameIndex][0] !== T_STRING
                || $tokens[$nameIndex][1] !== $classShortName
            ) {
                continue;
            }

            for ($k = $nameIndex; $k < $count; $k++) {
                if ($tokens[$k] === '{') {
                    $bodyStart = $k + 1;
                    $depth = 1;
                    for ($m = $bodyStart; $m < $count; $m++) {
                        if ($tokens[$m] === '{') {
                            $depth++;
                        } elseif ($tokens[$m] === '}') {
                            $depth--;
                            if ($depth === 0) {
                                $bodyEnd = $m;
                                break;
                            }
                        }
                    }
                    break 2;
                }
            }
        }

        self::assertNotNull($bodyStart, "class {$classShortName} not found in stub {$stubFile}");

        $methods = $this->collectPublicMethods($tokens, (int) $bodyStart, $bodyEnd);
        unset($methods['__construct']);

        return $methods;
    }

    /**
     * Every public (or unmodified = public) named method in a token window.
     *
     * @return array<string, array{static: bool, params: list<array{name: string, type: ?string, default: ?string, byRef: bool, variadic: bool}>, returnType: ?string}>
     */
    private function collectPublicMethods(array $tokens, int $from, int $to): array
    {
        $methods = [];
        $count = count($tokens);

        for ($i = $from; $i < $to; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_FUNCTION) {
                continue;
            }

            $nameIndex = $this->nextMeaningfulIndex($tokens, $i + 1, $to);
            if ($nameIndex === null || !is_array($tokens[$nameIndex]) || $tokens[$nameIndex][0] !== T_STRING) {
                continue; // closure — unnamed
            }

            $visibility = 'public';
            $static = false;
            $abstract = false;
            for ($k = $i - 1; $k >= $from; $k--) {
                $modifier = $tokens[$k];
                if (!is_array($modifier)) {
                    break; // ';' '}' '{' — previous member ends here
                }

                $id = $modifier[0];
                if ($this->isIgnorable($id)) {
                    continue;
                }

                if ($id === T_PUBLIC || $id === T_FINAL || (defined('T_READONLY') && $id === T_READONLY)) {
                    continue;
                }

                if ($id === T_ABSTRACT) {
                    $abstract = true;
                    continue;
                }

                if ($id === T_STATIC) {
                    $static = true;
                    continue;
                }

                if ($id === T_PROTECTED || $id === T_PRIVATE) {
                    $visibility = $tokens[$k][1];
                    break;
                }

                break; // anything else (T_STRING return of a previous member etc.)
            }

            if ($visibility !== 'public' || $abstract) {
                continue;
            }

            $signature = $this->parseSignature($tokens, $nameIndex, $to, $static);
            if ($signature !== null) {
                $methods[$tokens[$nameIndex][1]] = $signature;
            }
        }

        return $methods;
    }

    /**
     * @return array{static: bool, params: list<array{name: string, type: ?string, default: ?string, byRef: bool, variadic: bool}>, returnType: ?string}|null
     */
    private function parseSignature(array $tokens, int $nameIndex, int $to, bool $static): ?array
    {
        $open = $this->nextMeaningfulIndex($tokens, $nameIndex + 1, $to);
        if ($open === null || $tokens[$open] !== '(') {
            return null;
        }

        // Collect parameter token texts, splitting at top-level commas.
        $params = [];
        $current = [];
        $depth = 0;
        for ($i = $open + 1; $i < $to; $i++) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;

            if ($text === '(' || $text === '[' || $text === '{') {
                $depth++;
            } elseif ($text === ')' && $depth === 0) {
                break;
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $depth--;
            } elseif ($text === ',' && $depth === 0) {
                $params[] = $current;
                $current = [];
                continue;
            }

            $current[] = $text;
        }

        if ($current !== []) {
            $params[] = $current;
        }

        // Return type: after ')' up to '{' or ';'.
        $returnType = null;
        $close = null;
        // The ')' that ended the params is at the break point; re-find it.
        $depth = 0;
        for ($i = $open; $i < $to; $i++) {
            $text = is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            if ($text === '(') {
                $depth++;
            } elseif ($text === ')') {
                $depth--;
                if ($depth === 0) {
                    $close = $i;
                    break;
                }
            }
        }

        if ($close !== null) {
            $firstAfterParen = $this->nextMeaningfulIndex($tokens, $close + 1, $to);
            $firstText = $firstAfterParen === null
                ? null
                : (is_array($tokens[$firstAfterParen]) ? $tokens[$firstAfterParen][1] : $tokens[$firstAfterParen]);

            if ($firstText === ':') {
                $returnTokens = [];
                for ($i = $firstAfterParen + 1; $i < $to; $i++) {
                    $token = $tokens[$i];
                    if (is_array($token) && $this->isIgnorable($token[0])) {
                        continue;
                    }

                    $text = is_array($token) ? $token[1] : $token;
                    if ($text === '{' || $text === ';') {
                        break;
                    }

                    if (is_array($token) && $token[0] === T_ATTRIBUTE) {
                        return null;
                    }

                    $returnTokens[] = $text;
                }

                if ($returnTokens !== []) {
                    $returnType = $this->normalize($returnTokens);
                }
            }
        }

        $parsedParams = [];
        foreach ($params as $paramTokens) {
            $parsed = $this->parseParam($paramTokens);
            if ($parsed === null) {
                return null;
            }

            $parsedParams[] = $parsed;
        }

        return ['static' => $static, 'params' => $parsedParams, 'returnType' => $returnType];
    }

    /**
     * @param list<string> $tokenTexts
     * @return array{name: string, type: ?string, default: ?string, byRef: bool, variadic: bool}|null
     */
    private function parseParam(array $tokenTexts): ?array
    {
        $parts = [];
        foreach ($tokenTexts as $text) {
            $trimmed = trim($text);
            if ($trimmed !== '') {
                $parts[] = $trimmed;
            }
        }

        // Split off the default at the first top-level '='.
        $defaultParts = null;
        $head = [];
        $depth = 0;
        foreach ($parts as $part) {
            if ($part === '(' || $part === '[' || $part === '{') {
                $depth++;
            } elseif ($part === ')' || $part === ']' || $part === '}') {
                $depth--;
            }

            if ($part === '=' && $depth === 0 && $defaultParts === null) {
                $defaultParts = [];
                continue;
            }

            if ($defaultParts !== null) {
                $defaultParts[] = $part;
            } else {
                $head[] = $part;
            }
        }

        $name = null;
        $nameIndex = null;
        foreach ($head as $index => $part) {
            if (str_starts_with($part, '$')) {
                $name = $part;
                $nameIndex = $index;
                break;
            }
        }

        if ($name === null || $nameIndex === null) {
            return null;
        }

        $byRef = false;
        $variadic = false;
        $typeParts = [];
        foreach (array_slice($head, 0, $nameIndex) as $part) {
            if ($part === '&') {
                $byRef = true;
                continue;
            }

            if ($part === '...') {
                $variadic = true;
                continue;
            }

            if (in_array($part, ['public', 'private', 'protected', 'readonly'], true)) {
                continue; // promoted property (constructors only; belt and braces)
            }

            $typeParts[] = $part;
        }

        return [
            'name' => $name,
            'type' => $typeParts === [] ? null : $this->normalize($typeParts),
            'default' => $defaultParts === null ? null : $this->normalize($defaultParts),
            'byRef' => $byRef,
            'variadic' => $variadic,
        ];
    }

    /**
     * @param list<string> $parts
     */
    private function normalize(array $parts): string
    {
        return implode('', $parts);
    }

    /**
     * @param array{static: bool, params: list<array{name: string, type: ?string, default: ?string, byRef: bool, variadic: bool}>, returnType: ?string} $stub
     * @param array{static: bool, params: list<array{name: string, type: ?string, default: ?string, byRef: bool, variadic: bool}>, returnType: ?string} $upstream
     * @return list<string>
     */
    private function diffSignatures(array $stub, array $upstream): array
    {
        $diff = [];

        if ($stub['static'] !== $upstream['static']) {
            $diff[] = $this->divergence('staticness', $stub['static'], $upstream['static']);
        }

        if (count($stub['params']) !== count($upstream['params'])) {
            $diff[] = $this->divergence('paramCount', count($stub['params']), count($upstream['params']));
        }

        $shared = min(count($stub['params']), count($upstream['params']));
        for ($i = 0; $i < $shared; $i++) {
            foreach (['name', 'type', 'default', 'byRef', 'variadic'] as $field) {
                if ($stub['params'][$i][$field] !== $upstream['params'][$i][$field]) {
                    $diff[] = $this->divergence("param[{$i}].{$field}", $stub['params'][$i][$field], $upstream['params'][$i][$field]);
                }
            }
        }

        if ($stub['returnType'] !== $upstream['returnType']) {
            $diff[] = $this->divergence('returnType', $stub['returnType'], $upstream['returnType']);
        }

        return $diff;
    }

    private function divergence(string $axis, mixed $stubValue, mixed $upstreamValue): string
    {
        return sprintf('%s: stub=%s upstream=%s', $axis, var_export($stubValue, true), var_export($upstreamValue, true));
    }

    private function shortName(string $fqcn): string
    {
        $position = strrpos($fqcn, '\\');

        return $position === false ? $fqcn : substr($fqcn, $position + 1);
    }

    private function isIgnorable(int $tokenId): bool
    {
        return $tokenId === T_WHITESPACE || $tokenId === T_COMMENT || $tokenId === T_DOC_COMMENT;
    }

    /**
     * @return int|null index of the next non-whitespace/non-comment token, or null
     */
    private function nextMeaningfulIndex(array $tokens, int $from, int $to): ?int
    {
        for ($i = $from; $i < $to; $i++) {
            $token = $tokens[$i];
            if (is_array($token) && $this->isIgnorable($token[0])) {
                continue;
            }

            return $i;
        }

        return null;
    }

    /**
     * @return int|null token id of the previous non-whitespace/non-comment token
     */
    private function previousMeaningful(array $tokens, int $index): ?int
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            $token = $tokens[$i];
            if (is_array($token) && $this->isIgnorable($token[0])) {
                continue;
            }

            return is_array($token) ? $token[0] : null;
        }

        return null;
    }
}
