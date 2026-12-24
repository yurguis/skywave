<?php

namespace Skywave\Tests\Captions;

use PHPUnit\Framework\TestCase;
use Skywave\Captions\Dash\DashManifest;

/**
 * What an encrypted ATSC 3.0 station says about itself.
 *
 * These stations send no service layer signalling, so a scan finds nothing and the device's
 * own lineup gives little more than a name. The manifest is the only description there is,
 * and the one thing it makes plain is which tracks are locked: on WFOR the video and both
 * audio tracks declare Widevine, and the caption track declares nothing at all.
 */
class DashManifestTest extends TestCase
{
    public function testItDescribesTheTracks(): void
    {
        $description = DashManifest::describe(self::manifest());

        $this->assertSame('hvc1.2.4.L123.B0', $description['video']['codec']);
        $this->assertSame(1920, $description['video']['width']);
        $this->assertSame(1080, $description['video']['height']);
        $this->assertSame(3804591, $description['video']['bandwidth']);

        $this->assertCount(2, $description['audio']);
        $this->assertSame(['eng', 'spa'], array_column($description['audio'], 'language'));
        $this->assertSame([6, 2], array_column($description['audio'], 'channels'));
        $this->assertSame('ac-4.02.01.01', $description['audio'][0]['codec']);
    }

    public function testThePictureAndSoundAreLockedAndTheWordsAreNot(): void
    {
        $description = DashManifest::describe(self::manifest());

        $this->assertTrue($description['video']['encrypted']);
        $this->assertSame([true, true], array_column($description['audio'], 'encrypted'));

        // The whole reason captions are readable here.
        $this->assertCount(1, $description['captions']);
        $this->assertFalse($description['captions'][0]['encrypted']);
        $this->assertSame('stpp.ttml.im1t', $description['captions'][0]['codec']);
    }

    public function testItNamesTheProtection(): void
    {
        $this->assertSame('widevine', DashManifest::describe(self::manifest())['protection']);
    }

    public function testAStationInTheClearDeclaresNoProtection(): void
    {
        $manifest    = str_replace(self::protection(), '', self::manifest());
        $description = DashManifest::describe($manifest);

        $this->assertFalse($description['video']['encrypted']);
        $this->assertNull($description['protection']);
    }

    public function testRubbishIsNotAManifest(): void
    {
        $this->assertNull(DashManifest::describe('not xml at all'));
        $this->assertNull(DashManifest::describe(''));
        $this->assertNull(DashManifest::describe('<MPD xmlns="urn:mpeg:dash:schema:mpd:2011"></MPD>'));
    }

    /**
     * WFOR's manifest, with the pssh payloads cut down to keep it readable.
     */
    private static function manifest(): string
    {
        $protection = self::protection();

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<MPD xmlns="urn:mpeg:dash:schema:mpd:2011" xmlns:cenc="urn:mpeg:cenc:2013"'
            . ' xmlns:dashif="https://dashif.org/" profiles="urn:mpeg:dash:profile:isoff-broadcast:2015" type="dynamic">'
            . '<Period id="P0" start="PT0S">'
            . '<AdaptationSet codecs="hvc1.2.4.L123.B0" contentType="video" mimeType="video/mp4" width="1920" height="1080">'
            . $protection
            . '<Representation id="video-0" bandwidth="3804591" />'
            . '</AdaptationSet>'
            . '<AdaptationSet codecs="ac-4.02.01.01" contentType="audio" lang="eng" mimeType="audio/mp4" audioSamplingRate="48000">'
            . '<AudioChannelConfiguration schemeIdUri="urn:mpeg:mpegB:cicp:ChannelConfiguration" value="6"/>'
            . $protection
            . '<Representation id="audio-0" bandwidth="196943" />'
            . '</AdaptationSet>'
            . '<AdaptationSet codecs="stpp.ttml.im1t" contentType="text" lang="eng" mimeType="application/mp4">'
            . '<Role schemeIdUri="urn:mpeg:dash:role:2011" value="caption"/>'
            . '<Representation id="caption-0" bandwidth="3868" />'
            . '</AdaptationSet>'
            . '<AdaptationSet codecs="ac-4.02.01.00" contentType="audio" lang="spa" mimeType="audio/mp4" audioSamplingRate="48000">'
            . '<AudioChannelConfiguration schemeIdUri="urn:mpeg:mpegB:cicp:ChannelConfiguration" value="2"/>'
            . $protection
            . '<Representation id="audio-1" bandwidth="101098" />'
            . '</AdaptationSet>'
            . '</Period></MPD>';
    }

    /**
     * The two elements an encrypted track carries: the common encryption scheme with its
     * key id, and Widevine with a licence that is a file on the device rather than a server
     * to ask -- which is exactly why only certified hardware can play it.
     */
    private static function protection(): string
    {
        return '<ContentProtection schemeIdUri="urn:mpeg:dash:mp4protection:2011" value="cenc"'
            . ' cenc:default_KID="2761712a-daa4-56a6-b5ae-5e27b4fce09a"/>'
            . '<ContentProtection schemeIdUri="urn:uuid:edef8ba9-79d6-4ace-a3c8-27dcd51d21ed">'
            . '<cenc:pssh>AAABtHBzc2gAAAAA7e+LqXnWSs6jyCfc1R0h7Q==</cenc:pssh>'
            . '<dashif:Laurl licenseType="groupLicense-1.0">file://atsc_group2_profile2.lic</dashif:Laurl>'
            . '</ContentProtection>';
    }
}
