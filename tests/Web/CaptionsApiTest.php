<?php

namespace Skywave\Tests\Web;

use PHPUnit\Framework\TestCase;
use Skywave\Guide\GuideStore;
use Skywave\Hdhomerun\Discovery;
use Skywave\Web\Api;
use Symfony\Component\HttpFoundation\Request;

/**
 * Serving the transcript of a station that cannot be watched.
 *
 * An encrypted ATSC 3.0 station has no picture here and never will. Its caption track is
 * broadcast unprotected, so the page can at least show what is being said, and the guide
 * has to say which stations have anything to show before the page asks.
 */
class CaptionsApiTest extends TestCase
{
    private const DEVICE = '192.168.1.62';

    private string $directory;

    private GuideStore $guide;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/skywave-captions-api-' . bin2hex(random_bytes(6));
        mkdir($this->directory);

        putenv('GUIDE_DB=' . $this->directory . '/guide.sqlite');

        $this->guide = new GuideStore($this->directory . '/guide.sqlite');
        $this->guide->saveAtsc3Lineup(self::DEVICE, [
            [
                'virtual'    => '104.1',
                'name'       => 'WFOR-TV',
                'videoCodec' => 'HEVC',
                'audioCodec' => 'AC4',
                'drm'        => true,
                'hd'         => true,
                'dashUrl'    => 'http://192.168.1.62:5004/auto/v104.1?format=dashstream',
            ],
            [
                'virtual'    => '106.1',
                'name'       => 'WTVJ-DT',
                'videoCodec' => 'HEVC',
                'audioCodec' => 'AC4',
                'drm'        => true,
                'hd'         => true,
            ],
        ]);
    }

    protected function tearDown(): void
    {
        putenv('GUIDE_DB');
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    public function testItServesWhatWasSaid(): void
    {
        $this->guide->saveAtsc3Captions(self::DEVICE, '104.1', [
            ['text' => 'Whoa, what was that?', 'begin' => 100.0, 'end' => 101.0, 'at' => time() - 60, 'region' => null],
        ]);

        $body = $this->get('/api/captions/104.1?device=' . self::DEVICE);

        $this->assertSame('WFOR-TV', $body['name']);
        $this->assertTrue($body['drm']);
        $this->assertTrue($body['readable']);
        $this->assertSame(['Whoa, what was that?'], array_column($body['captions'], 'text'));
    }

    public function testAStationWithNoDashAddressCannotBeRead(): void
    {
        // Firmware older than 20261223 reports no DASH address, and without one there is
        // no way to reach the caption track at all.
        $body = $this->get('/api/captions/106.1?device=' . self::DEVICE);

        $this->assertFalse($body['readable']);
        $this->assertSame([], $body['captions']);
    }

    public function testOnlyTheHoursAskedForComeBack(): void
    {
        $this->guide->saveAtsc3Captions(self::DEVICE, '104.1', [
            ['text' => 'Yesterday.', 'begin' => 10.0, 'end' => 11.0, 'at' => time() - 20 * 3600, 'region' => null],
            ['text' => 'Just now.', 'begin' => 20.0, 'end' => 21.0, 'at' => time() - 60, 'region' => null],
        ]);

        $this->assertSame(['Just now.'], array_column($this->get('/api/captions/104.1?device=' . self::DEVICE . '&hours=2')['captions'], 'text'));
        $this->assertCount(2, $this->get('/api/captions/104.1?device=' . self::DEVICE . '&hours=24')['captions']);
    }

    public function testAnUnknownStationIsNotFound(): void
    {
        $response = $this->handle('/api/captions/999.9?device=' . self::DEVICE);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testTheGuideSaysWhichStationsHaveATranscript(): void
    {
        $this->guide->saveAtsc3Captions(self::DEVICE, '104.1', [
            ['text' => 'Something.', 'begin' => 10.0, 'end' => 11.0, 'at' => time(), 'region' => null],
        ]);

        $captions = $this->get('/api/guide?device=' . self::DEVICE)['captions'];

        $this->assertSame(1, $captions['104.1']['cues']);
        $this->assertArrayNotHasKey('106.1', $captions);
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $path): array
    {
        return json_decode((string) $this->handle($path)->getContent(), true);
    }

    private function handle(string $path): \Symfony\Component\HttpFoundation\JsonResponse
    {
        return (new Api(new Discovery(), [], null, $this->guide))->handle(Request::create($path, 'GET'));
    }
}
