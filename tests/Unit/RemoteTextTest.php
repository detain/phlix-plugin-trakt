<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Trakt;

use Phlix\Plugins\Scrobbler\Trakt\RemoteText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the {@see RemoteText} boundary (PG-144): short remote text is
 * byte-identical through bound(), long remote text keeps a readable
 * prefix plus the marker, and the cut never splits a UTF-8 codepoint.
 * TRK-5: ASCII control characters (< 0x20 and 0x7f) are stripped at the
 * same boundary, before the length is measured.
 */
final class RemoteTextTest extends TestCase
{
    public function testEmptyTextPassesThroughUntouched(): void
    {
        $this->assertSame('', RemoteText::bound(''));
    }

    public function testShortTextPassesThroughUntouched(): void
    {
        $this->assertSame('invalid_grant', RemoteText::bound('invalid_grant'));
    }

    public function testTextAtTheExactCapPassesThroughUntouched(): void
    {
        $text = str_repeat('x', RemoteText::MAX_MESSAGE_CHARS);

        $this->assertSame($text, RemoteText::bound($text));
    }

    public function testLongTextIsCutToCapPlusMarker(): void
    {
        $text = str_repeat('x', RemoteText::MAX_MESSAGE_CHARS + 1);

        $bounded = RemoteText::bound($text);

        $this->assertSame(str_repeat('x', RemoteText::MAX_MESSAGE_CHARS) . RemoteText::MARKER, $bounded);
    }

    public function testMultiByteCutLandsOnACodepointBoundary(): void
    {
        // 'é' is two UTF-8 bytes; a byte-wise cut would strand half of it.
        $text = str_repeat('é', RemoteText::MAX_MESSAGE_CHARS * 2);

        $bounded = RemoteText::bound($text);

        $this->assertTrue(mb_check_encoding($bounded, 'UTF-8'), 'the bounded message must be valid UTF-8');
        $expectedLength = RemoteText::MAX_MESSAGE_CHARS + mb_strlen(RemoteText::MARKER, 'UTF-8');
        $this->assertSame($expectedLength, mb_strlen($bounded, 'UTF-8'));
        $this->assertStringStartsWith(str_repeat('é', 64), $bounded);
    }

    public function testCarriageReturnAndLineFeedAreStripped(): void
    {
        // A remote CR/LF would otherwise forge a second log line.
        $this->assertSame(
            'invalid_grantFAKE LOG LINE',
            RemoteText::bound("invalid_grant\r\nFAKE LOG LINE")
        );
    }

    public function testNulIsStripped(): void
    {
        $this->assertSame('beforeafter', RemoteText::bound("before\0after"));
    }

    public function testAnsiEscapeIntroducerAndDelAreStripped(): void
    {
        // ESC (0x1b) introduces terminal repaint sequences; DEL is 0x7f.
        $this->assertSame('[31mred[0m', RemoteText::bound("\x1b[31mred\x1b[0m\x7f"));
    }

    public function testEveryControlByteIsStrippedAndPrintableAsciiIsKept(): void
    {
        $controls = implode('', array_map('chr', [...range(0x00, 0x1F), 0x7F]));
        $printable = implode('', array_map('chr', range(0x20, 0x7E)));

        $this->assertSame('', RemoteText::bound($controls));
        $this->assertSame($printable, RemoteText::bound($printable));
    }

    public function testMultiByteTextSurvivesTheStripByteIdentical(): void
    {
        // Continuation bytes are >= 0x80, so the byte-wise class never touches them.
        $text = "Ungültiger Schlüssel — 無効なトークン";

        $this->assertSame($text, RemoteText::bound($text));
    }

    public function testControlCharactersDoNotCountTowardTheCap(): void
    {
        $printable = str_repeat('x', RemoteText::MAX_MESSAGE_CHARS);
        $text = str_repeat("\n", 64) . $printable;

        $this->assertSame($printable, RemoteText::bound($text));
    }

    public function testLongTextIsStrippedThenCut(): void
    {
        $text = str_repeat("x\r\n", RemoteText::MAX_MESSAGE_CHARS + 1);

        $this->assertSame(
            str_repeat('x', RemoteText::MAX_MESSAGE_CHARS) . RemoteText::MARKER,
            RemoteText::bound($text)
        );
    }

    /**
     * trakt-058 (FUZZ-005): the canonical trojan-source payload — a RLO
     * flips the run so the terminal renders "a fake.cppb" while the bytes
     * name a .cpp file, and the closing PDF cancels it. Both overrides
     * must be gone, leaving the honest byte order.
     */
    public function testTrojanSourceBidiOverrideIsStripped(): void
    {
        $text = 'a' . "\u{202E}" . 'fake.cpp' . "\u{202C}" . 'b';

        $this->assertSame('afake.cppb', RemoteText::bound($text));
        $this->assertStringNotContainsString("\u{202E}", RemoteText::bound($text));
        $this->assertStringNotContainsString("\u{202C}", RemoteText::bound($text));
    }

    /**
     * trakt-058: U+2028/U+2029 are not C0 controls, so the ASCII pass
     * never saw them, yet a log tail or a JSON-embedded toast renderer
     * treats them as line and paragraph breaks — the same log forgery the
     * CR/LF strip exists to stop.
     */
    public function testLineAndParagraphSeparatorsAreStripped(): void
    {
        $this->assertSame(
            'grantFAKE LOG LINEtypeset',
            RemoteText::bound("grant\u{2028}FAKE LOG LINE\u{2029}typeset")
        );
    }

    /**
     * trakt-058: the whole bidi/zero-width family, enumerated. Every one
     * of these renders as nothing (or as a reordering) in a terminal.
     *
     * @return array<string, array{0: string}>
     */
    public static function invisibleCharacterProvider(): array
    {
        return [
            'soft hyphen' => ["\u{00AD}"],
            'arabic number sign' => ["\u{0600}"],
            'arabic letter mark' => ["\u{061C}"],
            'arabic end of ayah' => ["\u{06DD}"],
            'syriac abbreviation mark' => ["\u{070F}"],
            'arabic disjunction mark' => ["\u{08E2}"],
            'mongolian vowel separator' => ["\u{180E}"],
            'zero width space' => ["\u{200B}"],
            'zero width non-joiner' => ["\u{200C}"],
            'zero width joiner' => ["\u{200D}"],
            'left-to-right mark' => ["\u{200E}"],
            'right-to-left mark' => ["\u{200F}"],
            'line separator' => ["\u{2028}"],
            'paragraph separator' => ["\u{2029}"],
            'left-to-right embedding' => ["\u{202A}"],
            'right-to-left embedding' => ["\u{202B}"],
            'pop directional formatting' => ["\u{202C}"],
            'left-to-right override' => ["\u{202D}"],
            'right-to-left override' => ["\u{202E}"],
            'word joiner' => ["\u{2060}"],
            'function apply' => ["\u{2061}"],
            'invisible times' => ["\u{2062}"],
            'invisible separator' => ["\u{2063}"],
            'invisible plus' => ["\u{2064}"],
            'first strong isolate' => ["\u{2066}"],
            'left-to-right isolate' => ["\u{2067}"],
            'right-to-left isolate' => ["\u{2068}"],
            'first strong isolate terminator' => ["\u{2069}"],
            'byte order mark' => ["\u{FEFF}"],
            'interlinear annotation anchor' => ["\u{FFF9}"],
            'interlinear annotation separator' => ["\u{FFFA}"],
            'interlinear annotation terminator' => ["\u{FFFB}"],
            'musical tremando repeat' => ["\u{1D173}"],
            'sora sompeng format sign' => ["\u{110BD}"],
            'shorthand format overlay' => ["\u{1BCA0}"],
            'shorthand format rest' => ["\u{1BCA3}"],
        ];
    }

    /**
     * trakt-058: every enumerated invisible is removed while the
     * printable frame around it survives byte-identical.
     *
     * @param string $invisible one member of the strip family
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invisibleCharacterProvider')]
    public function testEveryInvisibleCharacterIsStripped(string $invisible): void
    {
        $this->assertSame('ab', RemoteText::bound('a' . $invisible . 'b'));
    }

    /**
     * trakt-058: the strip runs before the length is measured, so an
     * invisible-stuffed payload cannot smuggle bytes past the cap.
     */
    public function testInvisibleCharactersDoNotCountTowardTheCap(): void
    {
        $printable = str_repeat('x', RemoteText::MAX_MESSAGE_CHARS);
        $text = str_repeat("\u{202B}", 64) . $printable;

        $this->assertSame($printable, RemoteText::bound($text));
    }

    /**
     * The `u`-modifier pass only applies to well-formed UTF-8; a hostile
     * body is under no obligation to be well-formed. The byte-wise
     * fallback must still remove the invisibles rather than handing the
     * broken input straight through.
     */
    public function testInvisibleCharactersAreStrippedFromMalformedUtf8(): void
    {
        // 0xC3 0x28 is an invalid sequence, so preg_replace(.../u) fails.
        $text = "\xC3\x28" . "\u{202E}" . 'x' . "\u{200D}";

        $this->assertSame("\xC3\x28x", RemoteText::bound($text));
    }

    /**
     * The honest pass must stay honest: valid multi-byte text with no
     * invisibles is byte-identical through bound(), so existing
     * verbatim-message law pins keep holding.
     */
    public function testOrdinaryMultiByteTextIsUntouchedByTheInvisibleStrip(): void
    {
        $text = "Ün̈öme — 日本語\u{3000}text";

        $this->assertSame($text, RemoteText::bound($text));
    }
}
