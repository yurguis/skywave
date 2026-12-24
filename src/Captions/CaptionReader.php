<?php

declare(strict_types=1);
/**
 * @author Yurguis Garcia <yurguis@gmail.com>
 */

namespace Skywave\Captions;

use Skywave\Captions\Dash\DashManifest;
use Skywave\Captions\Dash\TarStreamReader;
use Skywave\Captions\Dash\TtmlCaptions;
use Skywave\Hdhomerun\Exception\StreamException;

/**
 * Reads the captions of an ATSC 3.0 station off the air.
 *
 * Device firmware 20261223 serves a station as a tar stream of DASH segments. Its video and
 * audio are encrypted under a key this machine does not have and never will -- the licence
 * is a group licence provisioned inside certified television hardware -- but the caption
 * track carries no protection at all. So an encrypted station that cannot be watched here
 * can still be read.
 *
 * Only the caption members and the manifest are taken; every other member is counted and
 * dropped without being held, which is what keeps a megabyte-per-segment video track from
 * costing anything.
 *
 * A read asks for a length and lets the device close the stream when it has sent it, which
 * is what the format is documented to expect. Closing it from this end instead leaves the
 * tuner busy for several seconds afterwards, and a run of reads cut short that way stops
 * the streaming port answering at all for a while.
 */
class CaptionReader
{
    public const HTTP_PORT = 5004;

    /**
     * Only two of a FLEX 4K's four tuners receive ATSC 3.0, and the other two answer a
     * request for one with "Tune Failed". Measured on the device rather than read
     * anywhere: tuners 2 and 3 refuse every 3.0 channel.
     */
    public const ATSC3_TUNERS = [0, 1];

    /**
     * Two consecutive segments both carry a caption that spans the boundary between them,
     * the second with its start moved up to the boundary. They are the same line said
     * once, so they are joined when the join is this tight.
     */
    private const CONTINUATION_TOLERANCE = 0.25;

    /** A caption line longer than this is a broken read, not a sentence. */
    private const LONGEST_TEXT = 2000;

    /**
     * How far back to look for a line that is still on screen. A roll-up caption shows
     * three or four rows and scrolls them, so a line stored a moment ago may have moved up
     * a row or two before it is sent again.
     */
    private const ROLL_UP_LINES = 8;

    /**
     * The device needs a few seconds between streams on one tuner. Asked again too soon it
     * answers "807 No Video Data", or drops the connection without answering at all --
     * both of which pass on their own, so they are worth waiting out rather than reporting.
     */
    private const ATTEMPTS            = 3;
    private const RETRY_PAUSE_SECONDS = 5;

    /**
     * How much longer than the length asked for to keep reading. The device spends a few
     * seconds tuning and filling before the first segment arrives, so a stream asked for
     * ten seconds takes about fifteen; this is only a watchdog for a device that never
     * closes at all.
     */
    private const STREAM_GRACE_SECONDS = 15;

    /**
     * Where a station's DASH stream is served.
     *
     * With no tuner named the device picks one, which is what to do unless a particular
     * tuner has been reserved.
     */
    public static function dashStreamUrl(string $host, string $virtual, ?int $tuner = null): string
    {
        return sprintf(
            'http://%s:%d/%s/v%s?format=dashstream',
            $host,
            self::HTTP_PORT,
            $tuner === null ? 'auto' : "tuner$tuner",
            $virtual
        );
    }

    /**
     * The same address, asking the device to send a given length and then stop.
     *
     * Any length already in the address is replaced, so a stream address the device itself
     * reported can be passed straight in.
     */
    public static function withDuration(string $url, int $seconds): string
    {
        [$address, $query] = array_pad(explode('?', $url, 2), 2, '');

        parse_str($query, $parameters);
        $parameters['duration'] = max(1, $seconds);

        return $address . '?' . http_build_query($parameters);
    }

    /**
     * Read one station for a while.
     *
     * @return array{
     *     cues: list<array{text: string, begin: ?float, end: ?float, at: int, region: ?string}>,
     *     manifest: ?array<string, mixed>,
     *     segments: int,
     *     captionBytes: int,
     *     skipped: int,
     *     seconds: float
     * }
     * @throws StreamException
     */
    public function read(string $url, int $seconds, int $attempts = self::ATTEMPTS): array
    {
        $url     = self::withDuration($url, $seconds);
        $failure = null;

        for ($attempt = 1; $attempt <= max(1, $attempts); $attempt++) {
            try {
                return $this->open($url, $seconds);
            } catch (StreamException $e) {
                $failure = $e;

                // "Tune Failed" is the device saying this tuner will never receive this
                // station, which waiting does not change. Everything else is the device
                // still settling after the last stream, and usually passes.
                if (str_contains($e->getMessage(), 'Tune Failed') || $attempt === max(1, $attempts)) {
                    break;
                }

                sleep(self::RETRY_PAUSE_SECONDS);
            }
        }

        throw $failure ?? new StreamException("Unable to read $url");
    }

    /**
     * One attempt at the stream.
     *
     * @return array<string, mixed>
     * @throws StreamException
     */
    private function open(string $url, int $seconds): array
    {
        $context = stream_context_create(['http' => [
            'timeout'          => 10.0,
            'ignore_errors'    => true,
            'protocol_version' => 1.1,
            'header'           => "Connection: close\r\n",
        ]]);
        $handle = @fopen($url, 'rb', false, $context);

        if ($handle === false) {
            // The device drops the connection outright while a previous stream is still
            // letting go, which arrives here rather than as a status code.
            throw new StreamException("Unable to open $url: " . (error_get_last()['message'] ?? 'unknown error'));
        }

        try {
            self::assertOpened($handle);
            stream_set_timeout($handle, 5);

            return $this->readStream($handle, $seconds + self::STREAM_GRACE_SECONDS);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Read an already-open stream, which is how a saved capture is replayed.
     *
     * @param resource $handle
     * @return array{
     *     cues: list<array{text: string, begin: ?float, end: ?float, at: int, region: ?string}>,
     *     manifest: ?array<string, mixed>,
     *     segments: int,
     *     captionBytes: int,
     *     skipped: int,
     *     seconds: float
     * }
     * @throws StreamException
     */
    public function readStream($handle, int $seconds): array
    {
        $started      = microtime(true);
        $deadline     = $started + max(1, $seconds);
        $cues         = [];
        $manifest     = null;
        $segments     = 0;
        $captionBytes = 0;
        $skipped      = 0;

        (new TarStreamReader($handle, $deadline))->each(
            static function (string $name) use (&$skipped): bool {
                if ($name === 'manifest.mpd') {
                    return true;
                }

                if (str_starts_with($name, 'caption-')) {
                    // Every track's init file is sent again before each of its segments.
                    // The caption one holds no document, so taking it would only make the
                    // count of segments read say more than was read.
                    return !self::isInitFile($name);
                }

                $skipped++;

                return false;
            },
            static function (string $name, string $bytes) use (&$cues, &$manifest, &$segments, &$captionBytes, $deadline): bool {
                if ($name === 'manifest.mpd') {
                    $manifest ??= DashManifest::describe($bytes);

                    return microtime(true) < $deadline;
                }

                $captionBytes += strlen($bytes);
                $segments++;

                foreach (TtmlCaptions::fromSegment($bytes) as $cue) {
                    self::add($cues, $cue, time());
                }

                return microtime(true) < $deadline;
            }
        );

        return [
            'cues'         => self::withWallClock($cues),
            'manifest'     => $manifest,
            'segments'     => $segments,
            'captionBytes' => $captionBytes,
            'skipped'      => $skipped,
            'seconds'      => round(microtime(true) - $started, 1),
        ];
    }

    private static function isInitFile(string $name): bool
    {
        return str_contains($name, '-init.');
    }

    /**
     * Add what a cue shows, a line at a time.
     *
     * A cue is a picture of the screen, not a thing that was said, and stations caption in
     * two quite different ways. A recorded programme pops a whole caption up at once and
     * resends it unchanged while it stays on screen. Live news rolls: the bottom line is
     * painted a few characters at a time and the lines above scroll up, so forty seconds of
     * a news desk arrives as a hundred and sixty cues, nearly all of them half-written
     * copies of the same sentence.
     *
     * Working in lines rather than cues handles both. A line already on screen is
     * recognised wherever it has scrolled to, and a line still being painted replaces the
     * part of itself that was there before, so what is stored is the sentence rather than
     * every keystroke of it.
     *
     * @param list<array{text: string, begin: ?float, end: ?float, at: int, region: ?string}> $cues
     * @param array{text: string, begin: ?float, end: ?float, region: ?string} $cue
     */
    private static function add(array &$cues, array $cue, int $now): void
    {
        foreach (explode("\n", $cue['text']) as $line) {
            $line = trim($line);

            if ($line !== '' && strlen($line) <= self::LONGEST_TEXT) {
                self::addLine($cues, $line, $cue, $now);
            }
        }
    }

    /**
     * @param list<array{text: string, begin: ?float, end: ?float, at: int, region: ?string}> $cues
     * @param array{text: string, begin: ?float, end: ?float, region: ?string} $cue
     */
    private static function addLine(array &$cues, string $line, array $cue, int $now): void
    {
        $count = count($cues);
        $last  = $count === 0 ? null : $cues[$count - 1];

        // Still being written: the line now on screen begins with the one stored, so it is
        // that line with more of it typed in.
        if ($last !== null && $line !== $last['text'] && str_starts_with($line, $last['text']) && self::follows($last, $cue)) {
            $cues[$count - 1]['text'] = $line;
            $cues[$count - 1]['end']  = self::later($last['end'], $cue['end']);

            return;
        }

        // Already on screen. It may have scrolled up a row or two since it was stored, so
        // the last few lines are checked rather than only the last.
        for ($index = $count - 1; $index >= max(0, $count - self::ROLL_UP_LINES); $index--) {
            if ($cues[$index]['text'] === $line && self::follows($cues[$index], $cue)) {
                $cues[$index]['end'] = self::later($cues[$index]['end'], $cue['end']);

                return;
            }
        }

        $cues[] = [
            'text'   => $line,
            'begin'  => $cue['begin'],
            'end'    => $cue['end'],
            'at'     => $now,
            'region' => $cue['region'],
        ];
    }

    /**
     * Whether a cue carries straight on from a stored line, rather than saying the same
     * words again later. Without this, a station that says "Yeah." twice in a programme
     * would have it recorded once.
     *
     * @param array{begin: ?float, end: ?float} $stored
     * @param array{begin: ?float, end: ?float} $cue
     */
    private static function follows(array $stored, array $cue): bool
    {
        if ($cue['begin'] === null || $stored['begin'] === $cue['begin']) {
            // The same segment read twice, which is not a repetition of anything.
            return true;
        }

        return $stored['end'] !== null && abs($cue['begin'] - $stored['end']) <= self::CONTINUATION_TOLERANCE;
    }

    private static function later(?float $first, ?float $second): ?float
    {
        if ($first === null) {
            return $second;
        }

        return $second === null ? $first : max($first, $second);
    }

    /**
     * Put a wall clock time on each cue.
     *
     * The times in the document run on the station's own media clock, which starts
     * somewhere months back and says nothing about when a line was spoken. What it is good
     * for is spacing: the clock is linear, so anchoring the first cue to the moment its
     * segment arrived dates the rest exactly, give or take the few seconds a live stream
     * runs behind.
     *
     * @param list<array{text: string, begin: ?float, end: ?float, at: int, region: ?string}> $cues
     * @return list<array{text: string, begin: ?float, end: ?float, at: int, region: ?string}>
     */
    private static function withWallClock(array $cues): array
    {
        $anchorBegin = null;
        $anchorAt    = null;

        foreach ($cues as $cue) {
            if ($cue['begin'] !== null) {
                $anchorBegin = $cue['begin'];
                $anchorAt    = $cue['at'];

                break;
            }
        }

        if ($anchorBegin === null || $anchorAt === null) {
            return $cues;
        }

        return array_map(static function (array $cue) use ($anchorBegin, $anchorAt): array {
            if ($cue['begin'] !== null) {
                $cue['at'] = $anchorAt + (int) round($cue['begin'] - $anchorBegin);
            }

            return $cue;
        }, $cues);
    }

    /**
     * @param resource $handle
     */
    private static function assertOpened($handle): void
    {
        $headers = stream_get_meta_data($handle)['wrapper_data'] ?? [];
        $status  = is_array($headers) && isset($headers[0]) ? (string) $headers[0] : '';

        if (preg_match('#^HTTP/\S+ 200\b#', $status)) {
            return;
        }

        $detail = $status;

        foreach ((array) $headers as $header) {
            if (stripos((string) $header, 'X-HDHomeRun-Error:') === 0) {
                $detail = trim(substr((string) $header, strlen('X-HDHomeRun-Error:')));
            }
        }

        throw new StreamException("The device refused the stream request ($detail)", true);
    }
}
