<?php

namespace Skywave\Tests\Captions;

use PHPUnit\Framework\TestCase;
use Skywave\Captions\CaptionReader;

/**
 * Turning a stream of segments into a transcript.
 *
 * A caption that is still on screen when a segment ends is sent again in the next one, with
 * its start moved up to the boundary. On the air that is one line said once; stored as it
 * arrives it would be two or three rows saying the same thing. The reader joins them, and
 * what comes out is what a person watching would have read.
 */
class CaptionReaderTest extends TestCase
{
    public function testACaptionSpanningSegmentsIsOneLine(): void
    {
        // Taken from WFOR: the same sentence in three consecutive segments, each picking up
        // where the last left off.
        $cues = self::read([
            self::segment('<p begin="5510:08:39.394" end="5510:08:40.880">Sharon, I understand</p>'),
            self::segment('<p begin="5510:08:40.880" end="5510:08:41.930">Sharon, I understand</p>'),
            self::segment('<p begin="5510:08:41.930" end="5510:08:42.400">Sharon, I understand</p>'),
        ]);

        $this->assertCount(1, $cues);
        $this->assertSame('Sharon, I understand', $cues[0]['text']);
        $this->assertSame(19836519.394, $cues[0]['begin']);
        $this->assertSame(19836522.400, $cues[0]['end']);
    }

    public function testTheSameWordsSaidAgainLaterAreTwoLines(): void
    {
        // A gap means it was said twice, not that it stayed on screen.
        $cues = self::read([
            self::segment('<p begin="00:00:01.000" end="00:00:02.000">Yeah.</p>'),
            self::segment('<p begin="00:00:40.000" end="00:00:41.000">Yeah.</p>'),
        ]);

        $this->assertCount(2, $cues);
    }

    public function testReadingTheSameSegmentTwiceStoresItOnce(): void
    {
        $segment = self::segment('<p begin="00:00:01.000" end="00:00:02.000">Once.</p>');

        $this->assertCount(1, self::read([$segment, $segment]));
    }

    public function testItKeepsTheEncryptedMembersOutOfTheWay(): void
    {
        $result = self::readStream([
            'video-0-init.m4v' => str_repeat('V', 4096),
            'caption-0-1.m4s'  => self::segment('<p begin="00:00:01.000" end="00:00:02.000">Hello.</p>'),
            'audio-0-1.m4a'    => str_repeat('A', 2048),
            'video-0-1.m4v'    => str_repeat('V', 8192),
        ]);

        $this->assertSame(3, $result['skipped']);
        $this->assertSame(1, $result['segments']);
        $this->assertCount(1, $result['cues']);
    }

    public function testAnInitFileIsNotASegmentRead(): void
    {
        // Each track's init file is sent again before every one of its segments. Counting
        // the caption one would make a read of nothing but init files -- which is what a
        // station gives for a while after it is tuned -- report work it did not do.
        $result = self::readStream([
            'caption-0-init.m4s' => self::initFile(),
            'caption-0-1.m4s'    => self::segment('<p begin="00:00:01.000" end="00:00:02.000">Hello.</p>'),
        ]);

        $this->assertSame(1, $result['segments']);
        $this->assertSame(0, $result['skipped']);
        $this->assertCount(1, $result['cues']);
    }

    public function testAReadAsksTheDeviceForTheLength(): void
    {
        // The device ends the stream itself when it is told how much to send, which is the
        // documented way to take a fixed stretch and leaves the tuner usable straight after.
        $this->assertSame(
            'http://10.0.0.8:5004/tuner0/v104.1?format=dashstream&duration=60',
            CaptionReader::withDuration('http://10.0.0.8:5004/tuner0/v104.1?format=dashstream', 60)
        );
    }

    public function testTheLengthReplacesOneTheAddressAlreadyCarries(): void
    {
        // The address a device reports for a station can be passed straight in.
        $this->assertSame(
            'http://10.0.0.8:5004/auto/v104.1?format=dashstream&duration=30',
            CaptionReader::withDuration('http://10.0.0.8:5004/auto/v104.1?format=dashstream&duration=600', 30)
        );
    }

    public function testEachLineGetsATimeOfDay(): void
    {
        $before = time();
        $cues   = self::read([
            self::segment('<p begin="00:00:10.000" end="00:00:11.000">First.</p>'),
            self::segment('<p begin="00:00:40.000" end="00:00:41.000">Second.</p>'),
        ]);

        // The station's clock says the second line came thirty seconds after the first, and
        // the stored times have to say the same, whatever the clock is counting from.
        $this->assertGreaterThanOrEqual($before, $cues[0]['at']);
        $this->assertSame(30, $cues[1]['at'] - $cues[0]['at']);
    }

    public function testAStationSayingNothingYieldsNothing(): void
    {
        $this->assertSame([], self::read([self::segment('')]));
    }

    public function testALineBeingPaintedIsStoredOnceItIsWritten(): void
    {
        // How WTVJ captions a live news desk: the bottom line is typed in a few characters
        // at a time and every state of it goes out. Stored as they arrive, twenty seconds
        // of this came to a hundred and sixty rows.
        $cues = self::read([
            self::segment('<p begin="00:00:01.000" end="00:00:01.100">[</p>'),
            self::segment('<p begin="00:00:01.100" end="00:00:01.200">[ CH</p>'),
            self::segment('<p begin="00:00:01.200" end="00:00:01.300">[ CHEE</p>'),
            self::segment('<p begin="00:00:01.300" end="00:00:01.400">[ CHEERS</p>'),
            self::segment('<p begin="00:00:01.400" end="00:00:02.000">[ CHEERS AND APPLAUSE ]</p>'),
        ]);

        $this->assertCount(1, $cues);
        $this->assertSame('[ CHEERS AND APPLAUSE ]', $cues[0]['text']);
        $this->assertSame(1.0, $cues[0]['begin']);
        $this->assertSame(2.0, $cues[0]['end']);
    }

    public function testALineThatScrollsUpIsNotStoredAgain(): void
    {
        // The roll-up window holds a few rows and shifts: a line that was at the bottom is
        // further up two cues later, unchanged and already recorded.
        $cues = self::read([
            self::segment('<p begin="00:00:01.000" end="00:00:02.000">HAS PROJECTED THAT<br />SCOTT COLOM HAS WON</p>'),
            self::segment('<p begin="00:00:02.000" end="00:00:03.000">HAS PROJECTED THAT<br />SCOTT COLOM HAS WON<br />THE SENATE RAC</p>'),
            self::segment('<p begin="00:00:03.000" end="00:00:04.000">SCOTT COLOM HAS WON<br />THE SENATE RACE.</p>'),
        ]);

        $this->assertSame(
            ['HAS PROJECTED THAT', 'SCOTT COLOM HAS WON', 'THE SENATE RACE.'],
            array_column($cues, 'text')
        );
    }

    public function testATwoLineCaptionIsStoredAsItsLines(): void
    {
        $cues = self::read([
            self::segment('<p begin="00:00:01.000" end="00:00:03.000">You know female<br />octopuses will oftentimes</p>'),
            self::segment('<p begin="00:00:03.000" end="00:00:04.000">You know female<br />octopuses will oftentimes</p>'),
        ]);

        $this->assertSame(['You know female', 'octopuses will oftentimes'], array_column($cues, 'text'));
    }

    /**
     * @param list<string> $segments
     * @return list<array<string, mixed>>
     */
    private static function read(array $segments): array
    {
        $members = ['manifest.mpd' => '<MPD/>'];

        foreach ($segments as $index => $segment) {
            $members["caption-0-$index.m4s"] = $segment;
        }

        return self::readStream($members)['cues'];
    }

    /**
     * @param array<string, string> $members
     * @return array<string, mixed>
     */
    private static function readStream(array $members): array
    {
        $handle = fopen('php://memory', 'r+b');
        fwrite($handle, TarStreamReaderTest::archive($members));
        rewind($handle);

        $result = (new CaptionReader())->readStream($handle, 5);
        fclose($handle);

        return $result;
    }

    /**
     * One text segment: the boxes a device sends, with the TTML document in the `mdat`.
     */
    private static function segment(string $body): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" ?><tt xmlns="http://www.w3.org/ns/ttml"'
            . ' xmlns:tts="http://www.w3.org/ns/ttml#styling" xml:lang="ENG">'
            . "<body><div>$body</div></body></tt>";

        return self::box('styp', 'msdhmsix')
            . self::box('moof', str_repeat("\0", 24))
            . self::box('mdat', $xml);
    }

    /**
     * A track's init file: the boxes that describe it, and no document.
     */
    private static function initFile(): string
    {
        return self::box('ftyp', 'dash') . self::box('moov', str_repeat("\0", 32));
    }

    private static function box(string $type, string $content): string
    {
        return pack('N', 8 + strlen($content)) . $type . $content;
    }
}
