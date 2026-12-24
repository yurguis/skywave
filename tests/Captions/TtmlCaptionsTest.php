<?php

namespace Skywave\Tests\Captions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Skywave\Captions\Dash\TtmlCaptions;

/**
 * Reading the caption track of an ATSC 3.0 station.
 *
 * The documents here are what WFOR actually puts on the air, abbreviated: styled spans
 * nested two deep, a `br` between the two lines a caption occupies on screen, entities for
 * the apostrophes, and a clock that started months ago.
 */
class TtmlCaptionsTest extends TestCase
{
    public function testItReadsTheWordsOutOfTheStyling(): void
    {
        $cues = TtmlCaptions::fromDocument(self::document(
            '<p begin="5510:08:39.394" end="5510:08:40.880" region="bottom">'
            . '<span style="sspan"><span tts:color="#808080ff">- Sharon, I understand you&apos;re</span>'
            . '<br /><span tts:color="#808080ff">fascinated with marine life.</span></span></p>'
        ));

        $this->assertCount(1, $cues);
        $this->assertSame("- Sharon, I understand you're\nfascinated with marine life.", $cues[0]['text']);
        $this->assertSame('bottom', $cues[0]['region']);
    }

    public function testItReadsTheClockTheStationRunsOn(): void
    {
        $cues = TtmlCaptions::fromDocument(self::document(
            '<p begin="5510:08:39.394" end="5510:08:40.880"><span>- Yeah.</span></p>'
        ));

        // 5510 hours in, which is where a station that has been on the air for months is.
        $this->assertSame(19836519.394, $cues[0]['begin']);
        $this->assertSame(19836520.880, $cues[0]['end']);
    }

    public function testAnEmptyBodyIsNoCaptions(): void
    {
        // Most segments look like this: there is a caption track, and nothing being said.
        $this->assertSame([], TtmlCaptions::fromDocument(self::document('')));
    }

    public function testRubbishIsDroppedRatherThanThrown(): void
    {
        $this->assertSame([], TtmlCaptions::fromDocument('<tt><body><div><p>unclosed'));
        $this->assertSame([], TtmlCaptions::fromDocument(''));
        $this->assertSame([], TtmlCaptions::fromDocument("\x00\x01binary"));
    }

    public function testItFindsTheDocumentInsideASegment(): void
    {
        $xml     = self::document('<p begin="00:00:01.000" end="00:00:02.000"><span>Hello.</span></p>');
        $segment = self::box('styp', 'msdhmsix') . self::box('moof', str_repeat("\0", 32)) . self::box('mdat', $xml);

        $cues = TtmlCaptions::fromSegment($segment);

        $this->assertCount(1, $cues);
        $this->assertSame('Hello.', $cues[0]['text']);
        $this->assertSame(1.0, $cues[0]['begin']);
    }

    /**
     * @return iterable<string, array{string, ?float}>
     */
    public static function timeExpressions(): iterable
    {
        yield 'clock time' => ['00:01:30.500', 90.5];
        yield 'frames are ignored' => ['01:00:00:12', 3600.0];
        yield 'seconds' => ['12.5s', 12.5];
        yield 'milliseconds' => ['250ms', 0.25];
        yield 'minutes' => ['2m', 120.0];
        yield 'nothing' => ['', null];
        yield 'not a time' => ['soon', null];
    }

    #[DataProvider('timeExpressions')]
    public function testTimeExpressions(string $expression, ?float $expected): void
    {
        $this->assertSame($expected, TtmlCaptions::seconds($expression));
    }

    private static function document(string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8" ?><tt xmlns="http://www.w3.org/ns/ttml"'
            . ' xmlns:tts="http://www.w3.org/ns/ttml#styling" xml:lang="ENG">'
            . '<head><layout><region xml:id="bottom" /></layout></head>'
            . "<body><div>$body</div></body></tt>";
    }

    private static function box(string $type, string $content): string
    {
        return pack('N', 8 + strlen($content)) . $type . $content;
    }
}
