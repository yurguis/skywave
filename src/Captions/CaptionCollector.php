<?php

declare(strict_types=1);
/**
 * @author Yurguis Garcia <yurguis@gmail.com>
 */

namespace Skywave\Captions;

use Skywave\Dvr\TunerReservations;
use Skywave\Guide\GuideCollector;
use Skywave\Guide\GuideStore;
use Skywave\Hdhomerun\Device;
use Skywave\Hdhomerun\Exception\HdhomerunException;
use Skywave\Hdhomerun\Exception\StreamException;
use Throwable;

/**
 * Keeps a record of what encrypted ATSC 3.0 stations are saying.
 *
 * Reading a station costs a tuner for as long as it lasts, and only two of a FLEX 4K's
 * tuners receive 3.0 at all -- the same two anything else 3.0 would need. So a sweep takes
 * each station for a short stretch and gives the tuner straight back, rather than holding
 * one open. A recording always wins: a tuner somebody has reserved is never touched.
 */
class CaptionCollector
{
    /** Captions older than this are swept away; a fortnight of talk is a lot of rows. */
    public const KEEP_SECONDS = 14 * 86400;

    private GuideStore $store;
    private TunerReservations $reservations;
    private CaptionReader $reader;
    private int $secondsPerStation;
    /** @var callable(string): void */
    private $log;

    /**
     * @param int $secondsPerStation how long to listen to one station in a sweep
     * @param callable(string): void|null $log progress lines
     */
    public function __construct(
        GuideStore $store,
        TunerReservations $reservations,
        int $secondsPerStation = 60,
        ?callable $log = null,
        ?CaptionReader $reader = null
    ) {
        $this->store             = $store;
        $this->reservations      = $reservations;
        $this->secondsPerStation = max(5, $secondsPerStation);
        $this->log               = $log ?? static function (string $line): void {
        };
        $this->reader = $reader ?? new CaptionReader();
    }

    /**
     * Read each of a device's ATSC 3.0 stations in turn.
     *
     * @param string|null $onlyVirtual read just this station, when given
     * @return array{stations: int, cues: int, errors: list<string>}
     */
    public function sweep(string $host, ?string $onlyVirtual = null): array
    {
        $this->refreshLineup($host);

        $stations = $this->stations($host, $onlyVirtual);
        $totals   = ['stations' => 0, 'cues' => 0, 'errors' => []];

        if ($stations === []) {
            ($this->log)("No ATSC 3.0 stations with a DASH address on $host; a guide refresh finds them");

            return $totals;
        }

        foreach ($stations as $station) {
            try {
                $saved = $this->readStation($host, $station, $this->secondsPerStation);
                $totals['stations']++;
                $totals['cues'] += $saved;
            } catch (Throwable $e) {
                $totals['errors'][] = "{$station['virtual']}: {$e->getMessage()}";
                ($this->log)("  {$station['virtual']} failed: {$e->getMessage()}");
            }
        }

        $dropped = $this->store->pruneAtsc3Captions(time() - self::KEEP_SECONDS);

        if ($dropped > 0) {
            ($this->log)("Dropped $dropped caption(s) older than " . (self::KEEP_SECONDS / 86400) . ' days');
        }

        ($this->log)(sprintf('Captions updated: %d station(s), %d new line(s)', $totals['stations'], $totals['cues']));

        return $totals;
    }

    /**
     * Listen to one station for a stretch, storing what is said.
     *
     * @return int new lines stored
     * @throws StreamException when no tuner can be had or the device refuses
     */
    public function readStation(string $host, array $station, int $seconds): int
    {
        $virtual = (string) $station['virtual'];
        $tuner   = $this->claimTuner($host, $virtual);

        if ($tuner === null) {
            throw new StreamException('No ATSC 3.0 tuner is free', true);
        }

        [$index, $token] = $tuner;

        try {
            $url    = CaptionReader::dashStreamUrl($host, $virtual, $index);
            $result = $this->reader->read($url, $seconds);
            $saved  = $this->store->saveAtsc3Captions($host, $virtual, $result['cues']);

            ($this->log)(sprintf(
                '  %s on tuner %d: %d line(s), %d new, %d segment(s) in %.1fs (%d encrypted member(s) dropped)',
                $virtual,
                $index,
                count($result['cues']),
                $saved,
                $result['segments'],
                $result['seconds'],
                $result['skipped']
            ));

            return $saved;
        } finally {
            // Hold the reservation until the device has actually let the tuner go.
            // Released any sooner, the next station -- or a recording -- claims a tuner
            // the device still thinks is streaming, and gets refused for it.
            $this->waitForRelease($host, $index);
            $this->reservations->release($token);
        }
    }

    /**
     * Take one of the tuners that can receive ATSC 3.0.
     *
     * Both halves have to agree: the device has to call the tuner idle, and nothing in this
     * application may have reserved it. The reservation is taken first, so a recording that
     * starts mid-read cannot pick the same tuner.
     *
     * @return array{0: int, 1: string}|null the tuner index and the reservation to release
     */
    private function claimTuner(string $host, string $virtual): ?array
    {
        foreach (CaptionReader::ATSC3_TUNERS as $index) {
            if ($this->reservations->isReserved($host, $index)) {
                continue;
            }

            if (!$this->isIdle($host, $index)) {
                continue;
            }

            // A sweep can outlast a single reservation, so ask for the whole read plus a
            // margin rather than the default.
            $token = $this->reservations->reserve($host, $index, "captions $virtual", $this->secondsPerStation + 30);

            if ($token !== null) {
                return [$index, $token];
            }
        }

        return null;
    }

    /**
     * Wait for the device to finish with a tuner after its stream closes.
     *
     * An ATSC 3.0 tuner takes noticeably longer to let go than a 1.0 one, and asking it for
     * the next station too early is answered with "No Video Data".
     */
    private function waitForRelease(string $host, int $index): void
    {
        $deadline = microtime(true) + 8.0;

        while (microtime(true) < $deadline) {
            if ($this->isIdle($host, $index)) {
                return;
            }

            usleep(250000);
        }
    }

    /**
     * Whether the device itself considers a tuner free. A tuner keeps its last channel
     * long after anyone has finished with it, so what counts is whether something is
     * streaming from it or holding its lock.
     */
    private function isIdle(string $host, int $index): bool
    {
        try {
            $tuner = Device::at($host)->getTuner($index);

            return $tuner->getTarget() === 'none' && in_array($tuner->getLockOwner(), [null, 'none'], true);
        } catch (HdhomerunException $e) {
            return false;
        }
    }

    /**
     * Bring the device's ATSC 3.0 stations up to date before reading them.
     *
     * Costs one request and no tuner. A device that will not answer leaves whatever is
     * already stored in place, which is still worth trying to read.
     */
    private function refreshLineup(string $host): void
    {
        try {
            (new GuideCollector($this->store))->refreshAtsc3Lineup(Device::at($host));
        } catch (Throwable $e) {
            ($this->log)("Could not refresh the ATSC 3.0 lineup of $host: {$e->getMessage()}");
        }
    }

    /**
     * The device's ATSC 3.0 stations that can actually be read: the ones whose DASH address
     * the device reports.
     *
     * @return list<array<string, mixed>>
     */
    private function stations(string $host, ?string $onlyVirtual): array
    {
        $stations = array_values(array_filter(
            $this->store->getAtsc3Lineup($host),
            static fn (array $channel): bool => ($channel['dashUrl'] ?? null) !== null
                && ($onlyVirtual === null || (string) $channel['virtual'] === $onlyVirtual)
        ));

        usort($stations, static fn (array $a, array $b) => strnatcmp((string) $a['virtual'], (string) $b['virtual']));

        return $stations;
    }
}
