<?php

declare(strict_types=1);
/**
 * @author Yurguis Garcia <yurguis@gmail.com>
 */

namespace Skywave\Captions\Dash;

use Skywave\Hdhomerun\Exception\StreamException;

/**
 * Reads the tar stream a device serves for an ATSC 3.0 channel.
 *
 * Firmware 20261223 answers `?format=dashstream` with `application/x-tar;profile=dashstream`:
 * one endless tar archive carrying a live DASH presentation, a member at a time, as the
 * segments come off the air. A manifest is reissued every couple of seconds, and between
 * manifests come the init and media segments for each track.
 *
 * Members arrive in no fixed order and the same name recurs for every new segment, so this
 * reads rather than extracts: each member is offered to a caller that says whether it wants
 * the bytes. A member nobody wants is skipped without ever being held in memory, which is
 * the point -- the video members are megabytes each, encrypted, and useless here.
 */
class TarStreamReader
{
    /** Tar works in 512-byte blocks: one header, then the content padded up to a multiple. */
    private const BLOCK = 512;

    /**
     * No member in this stream is anywhere near this big; the largest seen is a video
     * segment around a megabyte. A header claiming more means the stream has gone out of
     * step, and reading on would be reading noise.
     */
    private const LARGEST_MEMBER = 64 * 1024 * 1024;

    /** @var resource */
    private $handle;

    private string $buffer = '';

    private bool $finished = false;

    private float $deadline;

    /**
     * @param resource $handle an open, readable stream
     * @param float $deadline when to stop reading, as a microtime; the stream itself never
     *                        ends, so something has to say when enough has been read
     */
    public function __construct($handle, float $deadline)
    {
        $this->handle   = $handle;
        $this->deadline = $deadline;
    }

    /**
     * Read members until the stream ends or $wants stops asking for more.
     *
     * @param callable(string): bool $wants given a member name, true to receive its bytes
     * @param callable(string, string): bool $member given a name and its bytes; return
     *                                               false to stop reading
     * @throws StreamException when the stream stops making sense as tar
     */
    public function each(callable $wants, callable $member): void
    {
        while (!$this->finished) {
            $header = $this->read(self::BLOCK);

            if ($header === null) {
                return;
            }

            // Two zero blocks end a tar archive. A live stream never gets there, but a
            // capture replayed from a file does.
            if (trim($header, "\0") === '') {
                return;
            }

            $name = self::nameOf($header);
            $size = self::sizeOf($header);

            if ($name === '' || $size === null) {
                throw new StreamException('The device sent something that is not a tar stream');
            }

            // Content is padded out to a whole number of blocks; the padding is read and
            // dropped either way so the next header lands where it should.
            $padded = (int) (ceil($size / self::BLOCK) * self::BLOCK);

            if (!$wants($name)) {
                if (!$this->skip($padded)) {
                    return;
                }

                continue;
            }

            $content = $this->read($padded);

            if ($content === null) {
                return;
            }

            if ($member($name, substr($content, 0, $size)) === false) {
                return;
            }
        }
    }

    /**
     * The member's name, from the first field of its header.
     */
    private static function nameOf(string $header): string
    {
        $name = substr($header, 0, 100);
        $end  = strpos($name, "\0");

        return trim($end === false ? $name : substr($name, 0, $end));
    }

    /**
     * The member's size, from the octal field tar stores it in. Null when the field is not
     * a size, which is how a stream that has lost its place announces itself.
     */
    private static function sizeOf(string $header): ?int
    {
        $field = trim(substr($header, 124, 12), " \0");

        if ($field === '' || !preg_match('/^[0-7]+$/', $field)) {
            return null;
        }

        $size = (int) octdec($field);

        return $size < 0 || $size > self::LARGEST_MEMBER ? null : $size;
    }

    /**
     * Exactly $length bytes, or null when the stream ended first.
     */
    private function read(int $length): ?string
    {
        while (strlen($this->buffer) < $length) {
            if (!$this->fill()) {
                return null;
            }
        }

        $taken        = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, $length);

        return $taken;
    }

    /**
     * Drop $length bytes without keeping them. The whole reason the encrypted members cost
     * nothing: they are read off the socket and discarded a chunk at a time.
     */
    private function skip(int $length): bool
    {
        $remaining = $length - strlen($this->buffer);

        if ($remaining <= 0) {
            $this->buffer = substr($this->buffer, $length);

            return true;
        }

        $this->buffer = '';

        while ($remaining > 0) {
            if (!$this->fill()) {
                return false;
            }

            $take         = min($remaining, strlen($this->buffer));
            $this->buffer = substr($this->buffer, $take);
            $remaining -= $take;
        }

        return true;
    }

    /**
     * Pull one chunk from the stream into the buffer.
     *
     * An empty read means the socket's own timeout elapsed with nothing on it. That is not
     * the end of a live stream, so it is retried -- but only until the deadline, and only
     * because the read blocks for the socket timeout first. Without that block this would
     * spin.
     */
    private function fill(): bool
    {
        while (microtime(true) < $this->deadline) {
            if (feof($this->handle)) {
                break;
            }

            $chunk = fread($this->handle, 65536);

            if ($chunk === false) {
                break;
            }

            if ($chunk !== '') {
                $this->buffer .= $chunk;

                return true;
            }
        }

        $this->finished = true;

        return false;
    }
}
