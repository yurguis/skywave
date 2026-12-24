<?php

namespace Skywave\Tests\Captions;

use PHPUnit\Framework\TestCase;
use Skywave\Captions\Dash\TarStreamReader;
use Skywave\Hdhomerun\Exception\StreamException;

/**
 * Reading the tar stream a device serves for an ATSC 3.0 channel.
 *
 * The point of reading it rather than extracting it is that most of what arrives is
 * encrypted video nobody here can use. A member the caller does not want must be skipped
 * off the socket without ever being assembled, or a megabyte-per-segment video track would
 * cost as much as one that could be played.
 */
class TarStreamReaderTest extends TestCase
{
    public function testItReadsOnlyTheMembersAskedFor(): void
    {
        $stream = self::tar([
            'manifest.mpd'        => '<MPD/>',
            'video-0-9907979.m4v' => str_repeat('V', 4096),
            'caption-0-99.m4s'    => 'captions here',
            'audio-0-9907979.m4a' => str_repeat('A', 2048),
        ]);

        $taken = [];

        self::reader($stream)->each(
            static fn (string $name): bool => str_starts_with($name, 'caption-') || $name === 'manifest.mpd',
            static function (string $name, string $bytes) use (&$taken): bool {
                $taken[$name] = $bytes;

                return true;
            }
        );

        $this->assertSame(['manifest.mpd', 'caption-0-99.m4s'], array_keys($taken));
        $this->assertSame('captions here', $taken['caption-0-99.m4s']);
    }

    public function testSkippingAMemberStillFindsTheNextOne(): void
    {
        // The skipped member is not a whole number of blocks, so getting back in step
        // depends on the padding being accounted for rather than only the content.
        $stream = self::tar([
            'video-0-1.m4v'   => str_repeat('V', 1000),
            'caption-0-1.m4s' => 'first',
            'video-0-2.m4v'   => str_repeat('V', 517),
            'caption-0-2.m4s' => 'second',
        ]);

        $texts = [];

        self::reader($stream)->each(
            static fn (string $name): bool => str_starts_with($name, 'caption-'),
            static function (string $name, string $bytes) use (&$texts): bool {
                $texts[] = $bytes;

                return true;
            }
        );

        $this->assertSame(['first', 'second'], $texts);
    }

    public function testItStopsWhenTheCallerSaysSo(): void
    {
        $stream = self::tar([
            'caption-0-1.m4s' => 'first',
            'caption-0-2.m4s' => 'second',
            'caption-0-3.m4s' => 'third',
        ]);

        $texts = [];

        self::reader($stream)->each(
            static fn (string $name): bool => true,
            static function (string $name, string $bytes) use (&$texts): bool {
                $texts[] = $bytes;

                return count($texts) < 2;
            }
        );

        $this->assertSame(['first', 'second'], $texts);
    }

    public function testItRefusesAStreamThatIsNotTar(): void
    {
        // What the device sends for an ATSC 1.0 channel, which answers the same request
        // with a transport stream and the tar content type anyway.
        $stream = self::stream("\x47" . str_repeat("\xff", 2000));

        $this->expectException(StreamException::class);

        self::reader($stream)->each(
            static fn (string $name): bool => true,
            static fn (string $name, string $bytes): bool => true
        );
    }

    public function testATruncatedMemberEndsTheReadRatherThanFailing(): void
    {
        // A live stream is cut off wherever the deadline falls, which is mid-member far
        // more often than not.
        $stream = self::stream(substr(self::archive(['caption-0-1.m4s' => str_repeat('x', 3000)]), 0, 1200));

        $taken = [];

        self::reader($stream)->each(
            static fn (string $name): bool => true,
            static function (string $name, string $bytes) use (&$taken): bool {
                $taken[] = $name;

                return true;
            }
        );

        $this->assertSame([], $taken);
    }

    /**
     * @param resource $stream
     */
    private static function reader($stream): TarStreamReader
    {
        return new TarStreamReader($stream, microtime(true) + 5);
    }

    /**
     * @param array<string, string> $members
     * @return resource
     */
    private static function tar(array $members)
    {
        return self::stream(self::archive($members));
    }

    /**
     * @return resource
     */
    private static function stream(string $bytes)
    {
        $handle = fopen('php://memory', 'r+b');
        fwrite($handle, $bytes);
        rewind($handle);

        return $handle;
    }

    /**
     * A ustar archive, built the way the device builds one. Shared with the reader's own
     * tests, which need a stream of segments to turn into a transcript.
     *
     * @param array<string, string> $members
     */
    public static function archive(array $members): string
    {
        $archive = '';

        foreach ($members as $name => $content) {
            $header = str_pad($name, 100, "\0");
            $header .= str_pad('0000664', 8, "\0");
            $header .= str_pad('0177776', 8, "\0");
            $header .= str_pad('0177776', 8, "\0");
            $header .= str_pad(sprintf('%011o', strlen($content)), 12, "\0");
            $header .= str_pad(sprintf('%011o', time()), 12, "\0");
            // The checksum field is counted as spaces while the checksum is worked out.
            $header .= str_repeat(' ', 8);
            $header .= '0';
            $header .= str_pad('', 100, "\0");
            $header .= "ustar\0" . '00';
            $header = str_pad($header, 512, "\0");

            $checksum = 0;

            for ($i = 0; $i < 512; $i++) {
                $checksum += ord($header[$i]);
            }

            $header = substr_replace($header, str_pad(sprintf('%06o', $checksum), 7, "\0") . ' ', 148, 8);

            $archive .= $header . str_pad($content, (int) (ceil(strlen($content) / 512) * 512), "\0");
        }

        return $archive . str_repeat("\0", 1024);
    }
}
