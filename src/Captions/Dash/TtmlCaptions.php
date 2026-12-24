<?php

declare(strict_types=1);
/**
 * @author Yurguis Garcia <yurguis@gmail.com>
 */

namespace Skywave\Captions\Dash;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

/**
 * The captions inside an ATSC 3.0 text segment.
 *
 * The text track is `stpp.ttml.im1t`: each segment carries one whole TTML document in its
 * `mdat`, and the document holds the lines on screen for that segment's couple of seconds.
 * Most segments carry an empty body, because most seconds have nothing being said.
 *
 * This is the one track in an encrypted service that arrives in the clear -- its
 * AdaptationSet carries no ContentProtection at all, and the segment has no `sinf` -- so it
 * is readable for stations whose video and audio are not.
 */
class TtmlCaptions
{
    private const TTML_NAMESPACE = 'http://www.w3.org/ns/ttml';

    /**
     * The lines in a text segment, each with the times the document gives them.
     *
     * Times are seconds from the start of the presentation timeline, which is the station's
     * own clock and means nothing by itself; what makes a line placeable is the moment it
     * was received, which only the caller knows.
     *
     * @return list<array{text: string, begin: ?float, end: ?float, region: ?string}>
     */
    public static function fromSegment(string $segment): array
    {
        $cues = [];

        foreach (Mp4Boxes::find($segment, 'mdat') as $payload) {
            foreach (self::fromDocument($payload) as $cue) {
                $cues[] = $cue;
            }
        }

        return $cues;
    }

    /**
     * The lines in one TTML document.
     *
     * @return list<array{text: string, begin: ?float, end: ?float, region: ?string}>
     */
    public static function fromDocument(string $xml): array
    {
        $xml = trim($xml);

        if ($xml === '' || !str_contains($xml, '<tt')) {
            return [];
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // A segment is whatever the station put on the air, so a malformed one is an
        // ordinary event rather than a fault: it is dropped and the next one is read.
        $parsed = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOENT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$parsed) {
            return [];
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('tt', self::TTML_NAMESPACE);
        $paragraphs = $xpath->query('//tt:body//tt:p');

        if ($paragraphs === false) {
            return [];
        }

        $cues = [];

        foreach ($paragraphs as $paragraph) {
            if (!$paragraph instanceof DOMElement) {
                continue;
            }

            $text = self::textOf($paragraph);

            if ($text === '') {
                continue;
            }

            $cues[] = [
                'text'   => $text,
                'begin'  => self::seconds($paragraph->getAttribute('begin')),
                'end'    => self::seconds($paragraph->getAttribute('end')),
                'region' => $paragraph->getAttribute('region') ?: null,
            ];
        }

        return $cues;
    }

    /**
     * A paragraph's words, with its line breaks kept.
     *
     * Captions nest `span` elements for styling and separate lines with `br`, and neither
     * is worth storing; what is wanted is what a viewer would read.
     */
    private static function textOf(DOMNode $node): string
    {
        $text = '';

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text .= $child->nodeValue ?? '';

                continue;
            }

            if (!$child instanceof DOMElement) {
                continue;
            }

            $text .= $child->localName === 'br' ? "\n" : self::textOf($child);
        }

        // Captions arrive padded and wrapped; collapse the runs but keep the breaks.
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace('/ ?\n ?/', "\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * A TTML time expression in seconds, or null when there is none.
     *
     * Two forms appear in practice: a clock time `hh:mm:ss.sss`, and an offset with a unit
     * such as `12.5s`. Frame-counted clock times (`hh:mm:ss:ff`) are read to the second,
     * since the frame rate is declared elsewhere and a caption is not worth a frame.
     */
    public static function seconds(string $expression): ?float
    {
        $expression = trim($expression);

        if ($expression === '') {
            return null;
        }

        if (preg_match('/^(\d+):([0-5]\d):([0-5]\d(?:\.\d+)?)$/', $expression, $match)) {
            return (int) $match[1] * 3600 + (int) $match[2] * 60 + (float) $match[3];
        }

        if (preg_match('/^(\d+):([0-5]\d):([0-5]\d):(\d+)$/', $expression, $match)) {
            return (float) ((int) $match[1] * 3600 + (int) $match[2] * 60 + (int) $match[3]);
        }

        if (preg_match('/^(\d+(?:\.\d+)?)(h|m|s|ms|f|t)$/', $expression, $match)) {
            $value = (float) $match[1];

            return match ($match[2]) {
                'h'     => $value * 3600,
                'm'     => $value * 60,
                's'     => $value,
                'ms'    => $value / 1000,
                default => null,
            };
        }

        return null;
    }
}
