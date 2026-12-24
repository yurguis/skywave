<?php

declare(strict_types=1);
/**
 * @author Yurguis Garcia <yurguis@gmail.com>
 */

namespace Skywave\Captions\Dash;

/**
 * Just enough ISO base media file format to reach inside a DASH segment.
 *
 * A segment is a flat sequence of boxes, each a 32-bit length and a four character type
 * followed by its contents. Only the top level is walked here, which is all it takes to
 * find the payload: a text segment keeps its whole TTML document in one `mdat`.
 */
class Mp4Boxes
{
    private const HEADER = 8;

    /**
     * The contents of every top-level box of one type, in the order they appear.
     *
     * @return list<string>
     */
    public static function find(string $segment, string $type): array
    {
        $found  = [];
        $length = strlen($segment);
        $offset = 0;

        while ($offset + self::HEADER <= $length) {
            $size = self::sizeAt($segment, $offset, $length);

            if ($size === null) {
                break;
            }

            if (substr($segment, $offset + 4, 4) === $type) {
                $found[] = substr($segment, $offset + $size['header'], $size['total'] - $size['header']);
            }

            $offset += $size['total'];
        }

        return $found;
    }

    /**
     * How long the box at $offset is, and how much of that is its header.
     *
     * A size of 1 means the real length is a 64-bit number after the type, and 0 means the
     * box runs to the end of the segment. Anything that would not advance, or would run
     * past the end, stops the walk: the rest cannot be read as boxes.
     *
     * @return array{total: int, header: int}|null
     */
    private static function sizeAt(string $segment, int $offset, int $length): ?array
    {
        $declared = unpack('N', substr($segment, $offset, 4));

        if ($declared === false) {
            return null;
        }

        $size   = $declared[1];
        $header = self::HEADER;

        if ($size === 1) {
            // 64-bit length, in the eight bytes after the type. PHP's integers are signed
            // 64-bit, so a length with the top bit set would come back negative; the bound
            // check below throws that out with everything else impossible.
            $large = unpack('J', substr($segment, $offset + self::HEADER, 8));

            if ($large === false) {
                return null;
            }

            $size   = $large[1];
            $header = self::HEADER + 8;
        } elseif ($size === 0) {
            $size = $length - $offset;
        }

        if ($size < $header || $offset + $size > $length) {
            return null;
        }

        return ['total' => $size, 'header' => $header];
    }
}
