<?php

declare(strict_types=1);
/**
 * @author Yurguis Garcia <yurguis@gmail.com>
 */

namespace Skywave\Captions\Dash;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * What a station's DASH manifest says about itself.
 *
 * For an encrypted ATSC 3.0 service this is the only description there is. Those services
 * send no service layer signalling, so a scan finds nothing and the device's own lineup
 * gives a name and little else. The manifest names every track: how big the picture is,
 * which languages are spoken, whether captions are carried, and which of it is encrypted.
 *
 * Read for description only. Nothing here acquires a key or decrypts anything: the
 * protection a track declares is recorded as a fact about the station.
 */
class DashManifest
{
    private const MPD_NAMESPACE  = 'urn:mpeg:dash:schema:mpd:2011';
    private const CENC_NAMESPACE = 'urn:mpeg:cenc:2013';

    /** The content protection scheme a track names when it is Widevine. */
    private const WIDEVINE = 'urn:uuid:edef8ba9-79d6-4ace-a3c8-27dcd51d21ed';

    /**
     * Describe a manifest, or null when it cannot be read as one.
     *
     * @return array{
     *     video: ?array{codec: ?string, width: ?int, height: ?int, bandwidth: ?int, encrypted: bool},
     *     audio: list<array{codec: ?string, language: ?string, channels: ?int, bandwidth: ?int, encrypted: bool}>,
     *     captions: list<array{codec: ?string, language: ?string, encrypted: bool}>,
     *     protection: ?string
     * }|null
     */
    public static function describe(string $xml): ?array
    {
        $xml = trim($xml);

        if ($xml === '') {
            // A manifest member can arrive empty when a read lands on the moment the device
            // is rewriting it, and loadXML treats an empty document as a programming error
            // rather than a parse failure.
            return null;
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $parsed   = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOENT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$parsed) {
            return null;
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('mpd', self::MPD_NAMESPACE);
        $sets = $xpath->query('//mpd:AdaptationSet');

        if ($sets === false || $sets->length === 0) {
            return null;
        }

        $description = ['video' => null, 'audio' => [], 'captions' => [], 'protection' => null];

        foreach ($sets as $set) {
            if (!$set instanceof DOMElement) {
                continue;
            }

            $kind      = self::kindOf($set);
            $encrypted = self::isEncrypted($set, $xpath);
            $codec     = self::codecOf($set, $xpath);
            $bandwidth = self::bandwidthOf($set, $xpath);

            if ($encrypted && $description['protection'] === null) {
                $description['protection'] = self::protectionOf($set, $xpath);
            }

            if ($kind === 'video' && $description['video'] === null) {
                $description['video'] = [
                    'codec'     => $codec,
                    'width'     => self::intOrNull($set->getAttribute('width')),
                    'height'    => self::intOrNull($set->getAttribute('height')),
                    'bandwidth' => $bandwidth,
                    'encrypted' => $encrypted,
                ];

                continue;
            }

            if ($kind === 'audio') {
                $description['audio'][] = [
                    'codec'     => $codec,
                    'language'  => self::languageOf($set),
                    'channels'  => self::channelsOf($set, $xpath),
                    'bandwidth' => $bandwidth,
                    'encrypted' => $encrypted,
                ];

                continue;
            }

            if ($kind === 'text') {
                $description['captions'][] = [
                    'codec'     => $codec,
                    'language'  => self::languageOf($set),
                    'encrypted' => $encrypted,
                ];
            }
        }

        return $description;
    }

    /**
     * Whether a track is encrypted, which is simply whether it says so. The caption track
     * of an otherwise encrypted service declares nothing, and that absence is the fact
     * worth reading.
     */
    private static function isEncrypted(DOMElement $set, DOMXPath $xpath): bool
    {
        $protection = $xpath->query('./mpd:ContentProtection', $set);

        return $protection !== false && $protection->length > 0;
    }

    /**
     * The protection scheme named, in words rather than as a UUID.
     */
    private static function protectionOf(DOMElement $set, DOMXPath $xpath): ?string
    {
        $protection = $xpath->query('./mpd:ContentProtection', $set);

        if ($protection === false) {
            return null;
        }

        foreach ($protection as $element) {
            if ($element instanceof DOMElement && strtolower($element->getAttribute('schemeIdUri')) === self::WIDEVINE) {
                return 'widevine';
            }
        }

        return 'cenc';
    }

    /**
     * What a set carries. Older manifests leave contentType out and only the mime type
     * says, so both are consulted.
     */
    private static function kindOf(DOMElement $set): ?string
    {
        $type = strtolower($set->getAttribute('contentType'));

        if ($type !== '') {
            return $type;
        }

        $mime = strtolower($set->getAttribute('mimeType'));

        return match (true) {
            str_starts_with($mime, 'video/') => 'video',
            str_starts_with($mime, 'audio/') => 'audio',
            str_starts_with($mime, 'application/mp4'),
            str_starts_with($mime, 'text/') => 'text',
            default                         => null,
        };
    }

    /**
     * The codec, which sits on the set or on the representation inside it.
     */
    private static function codecOf(DOMElement $set, DOMXPath $xpath): ?string
    {
        $codec = $set->getAttribute('codecs');

        if ($codec !== '') {
            return $codec;
        }

        $representation = self::firstRepresentation($set, $xpath);
        $codec          = $representation?->getAttribute('codecs') ?? '';

        return $codec === '' ? null : $codec;
    }

    private static function bandwidthOf(DOMElement $set, DOMXPath $xpath): ?int
    {
        return self::intOrNull(self::firstRepresentation($set, $xpath)?->getAttribute('bandwidth') ?? '');
    }

    private static function channelsOf(DOMElement $set, DOMXPath $xpath): ?int
    {
        $configuration = $xpath->query('.//mpd:AudioChannelConfiguration', $set);

        if ($configuration === false || $configuration->length === 0) {
            return null;
        }

        $first = $configuration->item(0);

        return $first instanceof DOMElement ? self::intOrNull($first->getAttribute('value')) : null;
    }

    private static function languageOf(DOMElement $set): ?string
    {
        $language = trim($set->getAttribute('lang'));

        return $language === '' ? null : strtolower($language);
    }

    private static function firstRepresentation(DOMElement $set, DOMXPath $xpath): ?DOMElement
    {
        $representations = $xpath->query('./mpd:Representation', $set);

        if ($representations === false || $representations->length === 0) {
            return null;
        }

        $first = $representations->item(0);

        return $first instanceof DOMElement ? $first : null;
    }

    private static function intOrNull(string $value): ?int
    {
        return preg_match('/^\d+$/', trim($value)) ? (int) $value : null;
    }
}
