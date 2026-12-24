<?php

declare(strict_types=1);
/**
 * @author Yurguis Garcia <yurguis@gmail.com>
 */

/**
 * ATSC 3.0 caption reader.
 *
 *   php tools/captions.php read <ip> [<channel>] [--seconds=60]   read once and store
 *   php tools/captions.php run [--interval=15] [--seconds=60]     keep reading, forever
 *   php tools/captions.php show <ip> <channel> [--hours=6]        print what is stored
 *
 * Encrypted ATSC 3.0 stations cannot be watched here: their video and audio are locked to
 * a licence that lives inside certified television hardware. Their caption track carries no
 * protection at all, so this reads the words even though the picture is out of reach.
 *
 * Reading costs a tuner for as long as it runs, and only the tuners that receive ATSC 3.0
 * will do. Recordings come first: a reserved tuner is left alone.
 */

use Skywave\Captions\CaptionCollector;
use Skywave\Dvr\TunerReservations;
use Skywave\Guide\GuideStore;
use Skywave\Hdhomerun\Discovery;

require_once __DIR__ . '/../vendor/autoload.php';

const USAGE = <<<'TXT'
Usage:
  php tools/captions.php read <ip> [<channel>] [--seconds=60]
  php tools/captions.php run [--interval=15] [--seconds=60]
  php tools/captions.php show <ip> <channel> [--hours=6]

TXT;

$positional = [];
$options    = [];

foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $argument, $match)) {
        $options[$match[1]] = $match[2];
    } else {
        $positional[] = $argument;
    }
}

$logFile = $options['log'] ?? null;

$log = static function (string $line) use ($logFile): void {
    $entry = date('Y-m-d H:i:s') . " $line\n";
    fwrite(STDOUT, $entry);

    if ($logFile !== null) {
        @file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);
    }
};

$store        = GuideStore::fromEnvironment();
$reservations = TunerReservations::fromEnvironment();
$seconds      = (int) ($options['seconds'] ?? 60);
$collector    = new CaptionCollector($store, $reservations, $seconds, $log);

switch ($positional[0] ?? '') {
    case 'read':
        if (!isset($positional[1])) {
            fwrite(STDERR, USAGE);

            exit(1);
        }

        $result = $collector->sweep($positional[1], $positional[2] ?? null);

        exit($result['errors'] === [] ? 0 : 1);

    case 'run':
        $interval = max(1, (int) ($options['interval'] ?? 15)) * 60;
        $log("Reading ATSC 3.0 captions every " . ($interval / 60) . " minute(s), {$seconds}s per station");

        while (true) {
            foreach (knownDevices($store) as $host) {
                try {
                    $collector->sweep($host);
                } catch (Throwable $e) {
                    $log("$host: {$e->getMessage()}");
                }
            }

            sleep($interval);
        }

        // Unreachable: "run" is stopped by the container, not by falling out of the loop.
        // no break

    case 'show':
        if (!isset($positional[1], $positional[2])) {
            fwrite(STDERR, USAGE);

            exit(1);
        }

        $since = time() - max(1, (int) ($options['hours'] ?? 6)) * 3600;
        $cues  = $store->getAtsc3Captions($positional[1], $positional[2], $since, 2000);

        if ($cues === []) {
            fwrite(STDOUT, "Nothing stored for {$positional[2]} in that window.\n");

            exit(0);
        }

        foreach ($cues as $cue) {
            fwrite(STDOUT, date('H:i:s', $cue['at']) . '  ' . str_replace("\n", ' ', $cue['text']) . "\n");
        }

        exit(0);

    default:
        fwrite(STDERR, USAGE);

        exit(1);
}

/**
 * Every device with an ATSC 3.0 station already in the guide, plus the ones configured by
 * hand and the ones discovery finds.
 *
 * A device with no 3.0 lineup stored has nothing to read here, but it is still asked: its
 * lineup may have arrived since, and the sweep simply says so and moves on.
 *
 * @return list<string>
 */
function knownDevices(GuideStore $store): array
{
    $hosts = array_column($store->getAtsc3Lineup(), 'device');

    foreach (explode(',', (string) getenv('HDHOMERUN_DEVICES')) as $host) {
        if (trim($host) !== '') {
            $hosts[] = trim($host);
        }
    }

    try {
        foreach ((new Discovery())->findDevices() as $device) {
            $hosts[] = $device->getIp();
        }
    } catch (Throwable $e) {
        // Discovery failing changes nothing for the devices already known.
    }

    return array_values(array_unique(array_filter($hosts)));
}
