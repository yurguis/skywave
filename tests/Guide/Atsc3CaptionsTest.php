<?php

namespace Skywave\Tests\Guide;

use PHPUnit\Framework\TestCase;
use Skywave\Guide\GuideStore;

/**
 * Keeping what an encrypted ATSC 3.0 station said.
 *
 * These stations cannot be watched here and never will be, so their captions are the only
 * record of what was on. Reading the same stretch of air twice -- two sweeps overlapping,
 * or one retried after a refusal -- has to leave one copy of it.
 */
class Atsc3CaptionsTest extends TestCase
{
    private const DEVICE = '192.168.1.62';

    private string $directory;

    private GuideStore $store;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/skywave-captions-' . bin2hex(random_bytes(6));
        mkdir($this->directory);

        $this->store = new GuideStore($this->directory . '/guide.sqlite');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    public function testItStoresWhatWasSaid(): void
    {
        $saved = $this->store->saveAtsc3Captions(self::DEVICE, '104.1', [
            self::cue('Sharon, I understand', 19836519.394, 19836520.880),
            self::cue('- Yeah.', 19836522.030, 19836522.882),
        ]);

        $this->assertSame(2, $saved);

        $stored = $this->store->getAtsc3Captions(self::DEVICE, '104.1');

        $this->assertSame(['Sharon, I understand', '- Yeah.'], array_column($stored, 'text'));
        $this->assertSame(19836519.394, $stored[0]['begin']);
    }

    public function testReadingTheSameAirTwiceStoresItOnce(): void
    {
        $cues = [self::cue('Said once.', 100.0, 102.0)];

        $this->assertSame(1, $this->store->saveAtsc3Captions(self::DEVICE, '104.1', $cues));
        $this->assertSame(0, $this->store->saveAtsc3Captions(self::DEVICE, '104.1', $cues));
        $this->assertCount(1, $this->store->getAtsc3Captions(self::DEVICE, '104.1'));
    }

    public function testASecondReadCanOnlyExtendALine(): void
    {
        // A sweep that catches the end of a line the previous one started should lengthen
        // it, not shorten it back to what the shorter reading saw.
        $this->store->saveAtsc3Captions(self::DEVICE, '104.1', [self::cue('Still talking.', 100.0, 104.0)]);
        $this->store->saveAtsc3Captions(self::DEVICE, '104.1', [self::cue('Still talking.', 100.0, 102.0)]);

        $stored = $this->store->getAtsc3Captions(self::DEVICE, '104.1');

        $this->assertCount(1, $stored);
        $this->assertSame(104.0, $stored[0]['end']);
    }

    public function testStationsAreKeptApart(): void
    {
        $this->store->saveAtsc3Captions(self::DEVICE, '104.1', [self::cue('On WFOR.', 10.0, 11.0)]);
        $this->store->saveAtsc3Captions(self::DEVICE, '106.1', [self::cue('On WTVJ.', 10.0, 11.0)]);

        $this->assertSame(['On WFOR.'], array_column($this->store->getAtsc3Captions(self::DEVICE, '104.1'), 'text'));
        $this->assertSame(['On WTVJ.'], array_column($this->store->getAtsc3Captions(self::DEVICE, '106.1'), 'text'));
    }

    public function testALimitKeepsTheMostRecentAndStillReadsForwards(): void
    {
        $cues = [];

        foreach (range(1, 10) as $index) {
            $cues[] = self::cue("Line $index.", 100.0 + $index, 101.0 + $index, time() - 100 + $index);
        }

        $this->store->saveAtsc3Captions(self::DEVICE, '104.1', $cues);

        $stored = $this->store->getAtsc3Captions(self::DEVICE, '104.1', 0, 3);

        $this->assertSame(['Line 8.', 'Line 9.', 'Line 10.'], array_column($stored, 'text'));
    }

    public function testOnlyTheWindowAskedForComesBack(): void
    {
        $this->store->saveAtsc3Captions(self::DEVICE, '104.1', [
            self::cue('Hours ago.', 10.0, 11.0, time() - 7200),
            self::cue('Just now.', 20.0, 21.0, time()),
        ]);

        $recent = $this->store->getAtsc3Captions(self::DEVICE, '104.1', time() - 600);

        $this->assertSame(['Just now.'], array_column($recent, 'text'));
    }

    public function testOldTalkIsSweptAway(): void
    {
        $this->store->saveAtsc3Captions(self::DEVICE, '104.1', [
            self::cue('Last fortnight.', 10.0, 11.0, time() - 20 * 86400),
            self::cue('Today.', 20.0, 21.0, time()),
        ]);

        $this->assertSame(1, $this->store->pruneAtsc3Captions(time() - 14 * 86400));
        $this->assertSame(['Today.'], array_column($this->store->getAtsc3Captions(self::DEVICE, '104.1'), 'text'));
    }

    public function testItSaysHowMuchHasBeenCaptured(): void
    {
        $this->store->saveAtsc3Captions(self::DEVICE, '104.1', [
            self::cue('First.', 10.0, 11.0, 1000),
            self::cue('Last.', 20.0, 21.0, 2000),
        ]);

        $summary = $this->store->getAtsc3CaptionSummary(self::DEVICE);

        $this->assertSame(2, $summary['104.1']['cues']);
        $this->assertSame(1000, $summary['104.1']['first']);
        $this->assertSame(2000, $summary['104.1']['last']);
    }

    public function testTheLinesOfOneCaptionKeepTheirOrder(): void
    {
        // Both lines of a two-line caption start at the same instant, so nothing in the
        // times tells them apart; stored order is what says which was read first.
        $this->store->saveAtsc3Captions(self::DEVICE, '104.1', [
            self::cue('61% of Americans', 100.0, 103.0, 1000),
            self::cue('said they are considering', 100.0, 103.0, 1000),
            self::cue('leaving their jobs.', 103.0, 105.0, 1003),
        ]);

        $this->assertSame(
            ['61% of Americans', 'said they are considering', 'leaving their jobs.'],
            array_column($this->store->getAtsc3Captions(self::DEVICE, '104.1'), 'text')
        );
    }

    public function testBlankLinesAreNotStored(): void
    {
        $saved = $this->store->saveAtsc3Captions(self::DEVICE, '104.1', [
            self::cue('   ', 10.0, 11.0),
            self::cue('', 12.0, 13.0),
        ]);

        $this->assertSame(0, $saved);
        $this->assertSame([], $this->store->getAtsc3Captions(self::DEVICE, '104.1'));
    }

    /**
     * @return array{text: string, begin: ?float, end: ?float, at: int, region: ?string}
     */
    private static function cue(string $text, ?float $begin, ?float $end, ?int $at = null): array
    {
        return [
            'text'   => $text,
            'begin'  => $begin,
            'end'    => $end,
            'at'     => $at ?? time(),
            'region' => 'bottom',
        ];
    }
}
