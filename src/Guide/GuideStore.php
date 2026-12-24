<?php

declare(strict_types=1);
/**
 * @author Yurguis Garcia <yurguis@gmail.com>
 */

namespace Skywave\Guide;

use PDO;
use RuntimeException;

/**
 * SQLite storage for channel lineups and program guide events, shared by the web UI
 * and the background collector (WAL mode lets both use it at once).
 *
 * Channels are keyed by device address, physical channel and MPEG program number; events
 * by channel, ATSC event id and start time. Times are Unix timestamps (UTC).
 */
class GuideStore
{
    /** How an event's origin is told to the page: off the air, or from the internet. */
    public const SOURCE_BROADCAST = 'broadcast';
    public const SOURCE_ONLINE    = 'online';

    private PDO $db;

    public function __construct(string $path)
    {
        $directory = dirname($path);

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Unable to create $directory");
        }

        $this->db = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA busy_timeout = 5000');
        $this->db->exec('PRAGMA foreign_keys = ON');

        $this->migrate();
    }

    /**
     * Database at GUIDE_DB, by default data/guide.sqlite in the project.
     */
    public static function fromEnvironment(): self
    {
        $path = getenv('GUIDE_DB');

        return new self($path === false || $path === '' ? dirname(__DIR__, 2) . '/data/guide.sqlite' : $path);
    }

    /**
     * Replace a device's lineup with a channel scan result. Channels no longer found
     * are removed together with their events.
     *
     * @param list<array{physical: int, program: int, virtual: string, name: string, tsid: ?int, encrypted: bool, hd?: bool}> $channels
     */
    public function saveLineup(string $device, array $channels): void
    {
        $now = time();

        $this->transaction(function () use ($device, $channels, $now): void {
            $upsert = $this->db->prepare(
                'INSERT INTO channels (device, physical, program, virtual, name, tsid, encrypted, hd, updated_at)
                 VALUES (:device, :physical, :program, :virtual, :name, :tsid, :encrypted, :hd, :now)
                 ON CONFLICT (device, physical, program) DO UPDATE SET
                    virtual = excluded.virtual, name = excluded.name, tsid = excluded.tsid,
                    encrypted = excluded.encrypted, hd = excluded.hd, updated_at = excluded.updated_at'
            );

            $keep = [];

            foreach ($channels as $channel) {
                $upsert->execute([
                    'device'    => $device,
                    'physical'  => $channel['physical'],
                    'program'   => $channel['program'],
                    'virtual'   => $channel['virtual'],
                    'name'      => $channel['name'],
                    'tsid'      => $channel['tsid'],
                    'encrypted' => $channel['encrypted'] ? 1 : 0,
                    'hd'        => ($channel['hd'] ?? false) ? 1 : 0,
                    'now'       => $now,
                ]);
                $keep[] = $channel['physical'] . ':' . $channel['program'];
            }

            $existing = $this->db->prepare('SELECT id, physical, program FROM channels WHERE device = ?');
            $existing->execute([$device]);
            $delete = $this->db->prepare('DELETE FROM channels WHERE id = ?');

            foreach ($existing->fetchAll() as $row) {
                if (!in_array($row['physical'] . ':' . $row['program'], $keep, true)) {
                    $delete->execute([$row['id']]);
                }
            }
        });
    }

    /**
     * Channels of a device ordered by virtual channel number.
     *
     * @return list<array<string, mixed>>
     */
    public function getLineup(?string $device = null): array
    {
        $statement = $device === null
            ? $this->db->query('SELECT * FROM channels')
            : $this->db->prepare('SELECT * FROM channels WHERE device = ?');

        if ($device !== null) {
            $statement->execute([$device]);
        }

        $channels = array_map([self::class, 'castChannel'], $statement->fetchAll());
        usort($channels, fn (array $a, array $b) => [$a['device'], self::virtualKey($a['virtual'])] <=> [$b['device'], self::virtualKey($b['virtual'])]);

        return $channels;
    }

    /** Stations the device's own lineup reports. */
    public const ATSC3_SOURCE_LINEUP = 'lineup';

    /** Stations read from the broadcast's Service List Table, which the lineup omits. */
    public const ATSC3_SOURCE_SLT = 'slt';

    /**
     * The 1.0 channel an ATSC 3.0 service simulcasts, by the numbering the device uses: a
     * hundred on the major channel. Null when the number cannot be one.
     *
     * Kept here so the guide and the pictures agree on what counts as a counterpart.
     */
    public static function atsc3Counterpart(string $virtual): ?string
    {
        if (!preg_match('/^(\d{1,4})\.(\d{1,4})$/', $virtual, $match) || (int) $match[1] <= 100) {
            return null;
        }

        return ((int) $match[1] - 100) . '.' . $match[2];
    }

    /**
     * Replace the ATSC 3.0 stations known for a device, for one source only.
     *
     * Deliberately not in `channels`: that table drives scanning, tuning and recording, and
     * nothing here can tune ATSC 3.0. Putting them there would have the collector trying to
     * tune physical channels that carry no transport stream.
     *
     * An application address already stored survives a save that does not mention one. No
     * source reports it -- neither the device lineup nor the broadcast -- so it is set from
     * outside this table, and a refresh that has never heard of it would otherwise erase it
     * every few hours.
     *
     * @param list<array<string, mixed>> $channels
     */
    public function saveAtsc3Lineup(string $device, array $channels, string $source = self::ATSC3_SOURCE_LINEUP): void
    {
        $now = time();

        $this->transaction(function () use ($device, $channels, $now, $source): void {
            // Read before the delete, which is what would otherwise take these with it.
            $applications = $this->applicationUrls($device);

            // Each source is the whole truth for what it reports, and nothing more: clearing
            // only its own rows lets a second source describe stations the first never
            // mentions without the two erasing each other every few hours.
            $this->db->prepare('DELETE FROM atsc3_channels WHERE device = ? AND source = ?')
                ->execute([$device, $source]);

            $insert = $this->db->prepare(
                'INSERT OR REPLACE INTO atsc3_channels
                    (device, virtual, name, video_codec, audio_codec, drm, broadband, hd, source, stream_url, app_url, dash_url, updated_at)
                 VALUES (:device, :virtual, :name, :video, :audio, :drm, :broadband, :hd, :source, :stream, :app, :dash, :now)'
            );

            foreach ($channels as $channel) {
                $virtual = (string) $channel['virtual'];

                $insert->execute([
                    'device'    => $device,
                    'virtual'   => $virtual,
                    'name'      => (string) $channel['name'],
                    'video'     => $channel['videoCodec'] ?? null,
                    'audio'     => $channel['audioCodec'] ?? null,
                    'drm'       => empty($channel['drm']) ? 0 : 1,
                    'broadband' => empty($channel['broadband']) ? 0 : 1,
                    'hd'        => empty($channel['hd']) ? 0 : 1,
                    'source'    => $source,
                    'stream'    => $channel['streamUrl'] ?? null,
                    'app'       => $channel['appUrl'] ?? $applications[$virtual] ?? null,
                    'dash'      => $channel['dashUrl'] ?? null,
                    'now'       => $now,
                ]);
            }
        });
    }

    /**
     * Each station's application address, by virtual channel.
     *
     * Keyed by virtual alone rather than by virtual and source: the table is unique on
     * (device, virtual), so a station has one address whichever source last described it.
     *
     * @return array<string, string>
     */
    private function applicationUrls(string $device): array
    {
        $statement = $this->db->prepare('SELECT virtual, app_url FROM atsc3_channels WHERE device = ? AND app_url IS NOT NULL');
        $statement->execute([$device]);

        $urls = [];

        foreach ($statement->fetchAll() as $row) {
            $urls[(string) $row['virtual']] = (string) $row['app_url'];
        }

        return $urls;
    }

    /**
     * ATSC 3.0 stations, shaped like guide channels so the page draws them in the same
     * list. Events are filled in by the guide: a 3.0 multiplex carries no PSIP tables, so
     * they come from a service guide the broadcast announces or from the channel it
     * simulcasts, never from this table.
     *
     * @return list<array<string, mixed>>
     */
    public function getAtsc3Lineup(?string $device = null): array
    {
        $statement = $device === null
            ? $this->db->query('SELECT * FROM atsc3_channels')
            : $this->db->prepare('SELECT * FROM atsc3_channels WHERE device = ?');

        if ($device !== null) {
            $statement->execute([$device]);
        }

        return array_map(static fn (array $row): array => [
            // A string id keeps these clear of the integer ids real channels carry.
            'id'       => 'atsc3:' . $row['device'] . ':' . $row['virtual'],
            'device'   => $row['device'],
            'physical' => null,
            'program'  => null,
            'virtual'  => (string) $row['virtual'],
            'name'     => (string) $row['name'],
            'tsid'     => null,
            'audio'    => null,
            'hd'       => (bool) $row['hd'],
            'drm'      => (bool) $row['drm'],
            // Delivered over the internet rather than purely over the air. Separate
            // from protection: a station can be one, the other, both or neither.
            'broadband' => (bool) ($row['broadband'] ?? false),
            'atsc3'     => true,
            // What disables Watch in the page, which is what an encrypted station deserves.
            'encrypted'  => (bool) $row['drm'],
            'videoCodec' => $row['video_codec'],
            'audioCodec' => $row['audio_codec'],
            'source'     => (string) ($row['source'] ?? self::ATSC3_SOURCE_LINEUP),
            // Where its media is served, when the broadcast says so. Only some ATSC 3.0
            // services carry their media over the internet; the rest have none.
            'streamUrl' => $row['stream_url'] ?? null,
            // The station's own interactive application, where one is reachable. Worth
            // having even for an encrypted station that cannot be played here at all: the
            // application draws its programming from the broadcaster's broadband service
            // rather than from the air, so it is the only way those stations can be
            // watched. Null unless something has found the address and stored it.
            'appUrl' => $row['app_url'] ?? null,
            // Where the device serves the station as DASH segments, which firmware
            // 20261223 added. An encrypted station's picture and sound are useless from
            // here, but its caption track is carried in the clear, so this is what makes
            // the words readable when nothing else about the station is.
            'dashUrl' => $row['dash_url'] ?? null,
            'events'  => [],
        ], $statement === false ? [] : $statement->fetchAll());
    }

    /**
     * Store the programme listings an ATSC 3.0 service announces about itself.
     *
     * Kept apart from `events`, which hangs off `channels` by foreign key and so can only
     * describe a channel a tuner can reach. These stations are never in that table, and
     * are keyed by their virtual number instead.
     *
     * Rows are replaced one at a time rather than cleared per station: the announcement
     * arrives in pieces, and a reading that recovers less than the one before it should
     * refresh what it saw without erasing what it missed.
     *
     * @param list<array<string, mixed>> $events virtual, eventId, start, duration, title, rating, description
     * @return int events stored
     */
    public function saveAtsc3Events(string $device, array $events): int
    {
        $now   = time();
        $saved = 0;

        $this->transaction(function () use ($device, $events, $now, &$saved): void {
            $insert = $this->db->prepare(
                'INSERT OR REPLACE INTO atsc3_events
                    (device, virtual, event_id, start, duration, title, rating, description, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );

            foreach ($events as $event) {
                $insert->execute([
                    $device,
                    (string) $event['virtual'],
                    (int) $event['eventId'],
                    (int) $event['start'],
                    (int) $event['duration'],
                    (string) $event['title'],
                    $event['rating'] ?? null,
                    $event['description'] ?? null,
                    $now,
                ]);
                $saved++;
            }
        });

        return $saved;
    }

    /**
     * Store captions read off an ATSC 3.0 station.
     *
     * Encrypted stations are the reason this table exists. Their video and audio cannot be
     * played here, but their caption track is carried in the clear, so what was said is
     * recoverable even though the picture is not.
     *
     * A cue is keyed by its own content rather than by when it was stored, so reading the
     * same stretch of air twice stores it once.
     *
     * @param list<array{text: string, begin: ?float, end: ?float, at: int, region: ?string}> $cues
     * @return int cues stored that were not already there
     */
    public function saveAtsc3Captions(string $device, string $virtual, array $cues): int
    {
        $now   = time();
        $saved = 0;

        $this->transaction(function () use ($device, $virtual, $cues, $now, &$saved): void {
            $existing = $this->db->prepare(
                'SELECT 1 FROM atsc3_captions WHERE device = ? AND virtual = ? AND cue_key = ?'
            );
            $insert = $this->db->prepare(
                'INSERT INTO atsc3_captions (device, virtual, cue_key, at, begin_ms, end_ms, text, updated_at)
                 VALUES (:device, :virtual, :key, :at, :begin, :end, :text, :now)
                 ON CONFLICT (device, virtual, cue_key) DO UPDATE SET
                    end_ms = MAX(COALESCE(end_ms, 0), COALESCE(excluded.end_ms, 0)),
                    updated_at = excluded.updated_at'
            );

            foreach ($cues as $cue) {
                $text = trim((string) $cue['text']);

                if ($text === '') {
                    continue;
                }

                $begin = $cue['begin'] === null ? null : (int) round($cue['begin'] * 1000);
                $end   = $cue['end'] === null ? null : (int) round($cue['end'] * 1000);
                $at    = (int) $cue['at'];
                $key   = self::captionKey($begin, $at, $text);

                $existing->execute([$device, $virtual, $key]);
                $isNew = $existing->fetchColumn() === false;

                $insert->execute([
                    'device'  => $device,
                    'virtual' => $virtual,
                    'key'     => $key,
                    'at'      => $at,
                    'begin'   => $begin,
                    'end'     => $end,
                    'text'    => $text,
                    'now'     => $now,
                ]);

                $saved += $isNew ? 1 : 0;
            }
        });

        return $saved;
    }

    /**
     * What a cue is, as far as storing it twice is concerned.
     *
     * The station's media clock is the better half of the key: it is linear and survives a
     * reread, where the moment a cue reached us does not. A cue with no time of its own
     * falls back to when it arrived, which at least keeps one reading from duplicating
     * itself.
     */
    private static function captionKey(?int $beginMs, int $at, string $text): string
    {
        return substr(sha1(($beginMs ?? "at:$at") . '|' . $text), 0, 20);
    }

    /**
     * Captions stored for a station, oldest first, within a window.
     *
     * @return list<array{at: int, begin: ?float, end: ?float, text: string}>
     */
    public function getAtsc3Captions(string $device, string $virtual, int $since = 0, int $limit = 500): array
    {
        // The two lines of one caption share a start to the millisecond, so time alone
        // leaves them tied and a tie comes back in whatever order the table pleases --
        // which read as the second line first. rowid breaks it by the order they were
        // stored, which is the order they were spoken. An update keeps a row's rowid, so
        // re-reading the same air does not shuffle it.
        $statement = $this->db->prepare(
            'SELECT at, begin_ms, end_ms, text FROM atsc3_captions
             WHERE device = ? AND virtual = ? AND at >= CAST(? AS INTEGER)
             ORDER BY at DESC, begin_ms DESC, rowid DESC LIMIT CAST(? AS INTEGER)'
        );
        $statement->execute([$device, $virtual, $since, max(1, min(5000, $limit))]);

        // Taken newest first so a limit keeps the most recent, then turned back around so
        // a transcript reads downwards.
        return array_reverse(array_map(static fn (array $row): array => [
            'at' => (int) $row['at'],
            // Milliseconds on the way in, seconds on the way out, and a float either way:
            // a whole number of seconds divides to an int otherwise.
            'begin' => $row['begin_ms'] === null ? null : (float) $row['begin_ms'] / 1000,
            'end'   => $row['end_ms'] === null ? null : (float) $row['end_ms'] / 1000,
            'text'  => (string) $row['text'],
        ], $statement->fetchAll()));
    }

    /**
     * How much has been captured per station, for a page that has to say whether there is
     * anything to read.
     *
     * @return array<string, array{cues: int, first: int, last: int}> keyed by virtual channel
     */
    public function getAtsc3CaptionSummary(?string $device = null): array
    {
        $sql = 'SELECT virtual, COUNT(*) AS cues, MIN(at) AS first, MAX(at) AS last FROM atsc3_captions';

        if ($device !== null) {
            $sql .= ' WHERE device = ?';
        }

        $statement = $this->db->prepare($sql . ' GROUP BY virtual');
        $statement->execute($device === null ? [] : [$device]);

        $summary = [];

        foreach ($statement->fetchAll() as $row) {
            $summary[(string) $row['virtual']] = [
                'cues'  => (int) $row['cues'],
                'first' => (int) $row['first'],
                'last'  => (int) $row['last'],
            ];
        }

        return $summary;
    }

    /**
     * Drop captions older than a point in time.
     *
     * Spoken text accumulates far faster than programme listings do, so this is the one
     * table that would grow without bound if nothing swept it.
     */
    public function pruneAtsc3Captions(int $before): int
    {
        $statement = $this->db->prepare('DELETE FROM atsc3_captions WHERE at < CAST(? AS INTEGER)');
        $statement->execute([$before]);

        return $statement->rowCount();
    }

    /**
     * Store the guide read from one physical channel's tables.
     *
     * Events replace whatever the channel had in the time span they cover, so schedule
     * changes and cancellations propagate.
     *
     * @param list<array<string, mixed>> $vctChannels JsonRenderer "channels" entries
     * @return array{channels: int, events: int}
     */
    public function saveChannelGuide(string $device, int $physical, ?int $tsid, array $vctChannels): array
    {
        $now    = time();
        $counts = ['channels' => 0, 'events' => 0];

        $this->transaction(function () use ($device, $physical, $tsid, $vctChannels, $now, &$counts): void {
            $upsert = $this->db->prepare(
                'INSERT INTO channels (device, physical, program, virtual, name, tsid, source_id, audio, updated_at)
                 VALUES (:device, :physical, :program, :virtual, :name, :tsid, :source, :audio, :now)
                 ON CONFLICT (device, physical, program) DO UPDATE SET
                    virtual = excluded.virtual, name = excluded.name, tsid = excluded.tsid,
                    source_id = excluded.source_id, audio = excluded.audio, updated_at = excluded.updated_at'
            );
            $find        = $this->db->prepare('SELECT id FROM channels WHERE device = ? AND physical = ? AND program = ?');
            $clearWindow = $this->db->prepare('DELETE FROM events WHERE channel_id = ? AND start >= ? AND start < ?');
            $insertEvent = $this->db->prepare(
                'INSERT OR REPLACE INTO events (channel_id, event_id, start, duration, title, rating, description, source, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, \'psip\', ?)'
            );

            foreach ($vctChannels as $vct) {
                if (!empty($vct['hidden']) || (int) $vct['programNumber'] === 0) {
                    continue;
                }

                // The programme's audio tracks, in the order the multiplex carries them, so
                // live playback can offer a second language without asking the tuner again.
                $audio = self::audioTracks($vct['streams'] ?? []);

                $upsert->execute([
                    'device'   => $device,
                    'physical' => $physical,
                    'program'  => (int) $vct['programNumber'],
                    'virtual'  => (string) $vct['channel'],
                    'name'     => (string) $vct['name'],
                    'tsid'     => $tsid,
                    'source'   => (int) $vct['sourceId'],
                    'audio'    => $audio === [] ? null : json_encode($audio),
                    'now'      => $now,
                ]);
                $find->execute([$device, $physical, (int) $vct['programNumber']]);
                $channelId = (int) $find->fetchColumn();
                $counts['channels']++;

                $events = array_map(fn (array $event) => ['start' => strtotime((string) $event['start'])] + $event, $vct['events'] ?? []);

                if ($events === []) {
                    continue;
                }

                $clearWindow->execute([
                    $channelId,
                    min(array_column($events, 'start')),
                    max(array_map(fn (array $event) => $event['start'] + (int) $event['durationSeconds'], $events)),
                ]);

                foreach ($events as $event) {
                    $insertEvent->execute([
                        $channelId,
                        (int) $event['eventId'],
                        $event['start'],
                        (int) $event['durationSeconds'],
                        (string) $event['title'],
                        $event['rating'],
                        $event['description'],
                        $now,
                    ]);
                    $counts['events']++;
                }
            }
        });

        return $counts;
    }

    /**
     * Channels with the events overlapping [$from, $to).
     *
     * @return list<array<string, mixed>>
     */
    public function getGuide(int $from, int $to, ?string $device = null): array
    {
        // PDO binds parameters as text, and SQLite ranks any text above any number when the
        // other side is an expression rather than a column, hence the casts.
        $events = $this->db->prepare(
            'SELECT event_id, start, duration, title, rating, description, source,
                    programme_id, episode, sub_title, original_air_date, is_repeat FROM events
             WHERE channel_id = ? AND start < CAST(? AS INTEGER) AND start + duration > CAST(? AS INTEGER) ORDER BY start'
        );

        $guide = [];

        foreach ($this->getLineup($device) as $channel) {
            $events->execute([$channel['id'], $to, $from]);
            $channel['events'] = array_map(fn (array $event) => [
                'eventId'     => (int) $event['event_id'],
                'start'       => (int) $event['start'],
                'duration'    => (int) $event['duration'],
                'title'       => $event['title'],
                'rating'      => $event['rating'],
                'description' => $event['description'],
                // Where it came from, said the way the page says it rather than the way the
                // table stores it. Anything the air carried is simply the guide.
                'source' => ($event['source'] ?? 'psip') === 'xmltv' ? self::SOURCE_ONLINE : self::SOURCE_BROADCAST,
                // Which showing of a programme this is. A broadcast says none of it; where
                // these are filled in at all, the online guide is what filled them.
                'programmeId'     => $event['programme_id'] ?? null,
                'episode'         => $event['episode'] ?? null,
                'subTitle'        => $event['sub_title'] ?? null,
                'originalAirDate' => isset($event['original_air_date']) ? (int) $event['original_air_date'] : null,
                'repeat'          => (bool) ($event['is_repeat'] ?? false),
            ], $events->fetchAll());
            $guide[] = $channel;
        }

        // A service that announces a guide about itself is described by it, which is the
        // only way an encrypted station says what it is showing. Only when it announces
        // none does the channel a hundred below stand in, which it can because the two
        // simulcast the same programmes. A service with neither stays empty.
        $byVirtual = [];

        foreach ($guide as $channel) {
            $byVirtual[$channel['virtual']] = $channel['events'];
        }

        $announced = $this->db->prepare(
            'SELECT event_id, start, duration, title, rating, description FROM atsc3_events
             WHERE device = ? AND virtual = ? AND start < CAST(? AS INTEGER) AND start + duration > CAST(? AS INTEGER)
             ORDER BY start'
        );

        // What each service announces about itself, kept under the number of the channel it
        // simulcasts. Gathered before the borrowing below, so a service that announced
        // nothing and took its counterpart's listings cannot lend them straight back and
        // have that counterpart credit its own words to it.
        $announcements = [];

        foreach ($this->getAtsc3Lineup($device) as $channel) {
            $announced->execute([$channel['device'], $channel['virtual'], $to, $from]);
            $own = array_map(fn (array $event) => [
                'eventId'     => (int) $event['event_id'],
                'start'       => (int) $event['start'],
                'duration'    => (int) $event['duration'],
                'title'       => $event['title'],
                'rating'      => $event['rating'],
                'description' => $event['description'],
                // A service announcing itself is the air speaking. Where it announces
                // nothing and borrows from the channel below, what it borrows keeps
                // whatever that was, which may well be the online guide.
                'source' => self::SOURCE_BROADCAST,
                // An ATSC 3.0 service announcing itself says no more about which episode it
                // is than any other broadcast does.
                'programmeId'     => null,
                'episode'         => null,
                'subTitle'        => null,
                'originalAirDate' => null,
                'repeat'          => false,
            ], $announced->fetchAll());

            $counterpart = self::atsc3Counterpart((string) $channel['virtual']);

            if ($own !== [] && $counterpart !== null) {
                $announcements[$counterpart] = ['virtual' => (string) $channel['virtual'], 'events' => $own];
            }

            if ($own === []) {
                $own = $counterpart === null ? [] : ($byVirtual[$counterpart] ?? []);
            }

            $channel['events'] = $own;
            $guide[]           = $channel;
        }

        $guide = self::describeFromSimulcast($guide, $announcements);

        usort($guide, fn (array $a, array $b) => [$a['device'], self::virtualKey($a['virtual'])] <=> [$b['device'], self::virtualKey($b['virtual'])]);

        return $guide;
    }

    /**
     * Describe a programme from the service that simulcasts it, when the channel itself
     * says nothing about it.
     *
     * Some stations describe their programmes only on their ATSC 3.0 number: WTVJ carries a
     * synopsis for showings on 106.1 and none whatever on 6.1, so the same programme is
     * described under one number and bare under the other. The schedules are the same, so
     * the description fits -- but it remains a claim about what 106.1 announced rather than
     * anything 6.1 broadcast, and `descriptionFrom` carries that so the page can say so
     * instead of passing the words off as the channel's own.
     *
     * Matched on start and title together. The two feeds drift -- ten showings against nine
     * in the same window, observed -- and hanging a synopsis on the wrong programme would be
     * worse than leaving it bare.
     *
     * @param list<array<string, mixed>> $guide
     * @param array<string, array{virtual: string, events: list<array<string, mixed>>}> $announcements
     * @return list<array<string, mixed>>
     */
    private static function describeFromSimulcast(array $guide, array $announcements): array
    {
        foreach ($guide as $index => $channel) {
            if ($channel['atsc3'] ?? false) {
                continue;
            }

            $offer = $announcements[(string) ($channel['virtual'] ?? '')] ?? null;

            if ($offer === null) {
                continue;
            }

            $described = [];

            foreach ($offer['events'] as $event) {
                if (($event['description'] ?? '') !== '') {
                    $described[$event['start'] . '|' . $event['title']] = (string) $event['description'];
                }
            }

            if ($described === []) {
                continue;
            }

            $guide[$index]['events'] = array_map(static function (array $event) use ($described, $offer): array {
                // Whatever the channel says for itself wins; this only fills a silence.
                if (($event['description'] ?? '') !== '') {
                    return $event;
                }

                $key = $event['start'] . '|' . $event['title'];

                if (!isset($described[$key])) {
                    return $event;
                }

                $event['description']     = $described[$key];
                $event['descriptionFrom'] = $offer['virtual'];

                return $event;
            }, $channel['events']);
        }

        return $guide;
    }

    /**
     * @return array{first: ?int, last: ?int} earliest start and latest end of stored events
     */
    public function getDataRange(?string $device = null): array
    {
        $sql = 'SELECT MIN(e.start) AS first, MAX(e.start + e.duration) AS last FROM events e';

        if ($device !== null) {
            $statement = $this->db->prepare("$sql JOIN channels c ON c.id = e.channel_id WHERE c.device = ?");
            $statement->execute([$device]);
        } else {
            $statement = $this->db->query($sql);
        }

        $row = $statement->fetch() ?: [];

        return [
            'first' => isset($row['first']) ? (int) $row['first'] : null,
            'last'  => isset($row['last']) ? (int) $row['last'] : null,
        ];
    }

    /**
     * Delete events that ended before $before and were not refreshed since
     * $untouchedSince. Events a collection just stored stay even when old, which keeps
     * the guide of a replayed recording (see tools/fake-hdhomerun.php) usable.
     */
    public function pruneEvents(int $before, int $untouchedSince): int
    {
        $statement = $this->db->prepare('DELETE FROM events WHERE start + duration < CAST(? AS INTEGER) AND updated_at < CAST(? AS INTEGER)');
        $statement->execute([$before, $untouchedSince]);

        return $statement->rowCount();
    }

    /**
     * Mark which of a device's channels are high definition.
     *
     * Kept apart from saving a lineup because the flag comes from the device rather than
     * the broadcast, and costs one request: a guide update can refresh it without the
     * channel scan that a lineup needs.
     *
     * @param array<string, bool> $hdByVirtual virtual channel number to whether it is HD
     * @return int channels whose flag changed
     */
    public function setHdFlags(string $device, array $hdByVirtual): int
    {
        if ($hdByVirtual === []) {
            return 0;
        }

        $update  = $this->db->prepare('UPDATE channels SET hd = ? WHERE device = ? AND virtual = ? AND hd != ?');
        $changed = 0;

        foreach ($hdByVirtual as $virtual => $isHd) {
            $flag = $isHd ? 1 : 0;
            $update->execute([$flag, $device, (string) $virtual, $flag]);
            $changed += $update->rowCount();
        }

        return $changed;
    }

    /**
     * Remember a device somebody added by address, so every browser sees it and not just
     * the one it was typed into.
     */
    /**
     * Remember that a programme has no picture, so it is not looked up again every time the
     * guide refreshes. A channel showing "Paid Programming" all afternoon is the reason.
     */
    public function rememberArtworkMiss(string $key, string $title): void
    {
        $statement = $this->db->prepare(
            'INSERT INTO artwork_misses (key, title, checked_at) VALUES (?, ?, ?)
             ON CONFLICT (key) DO UPDATE SET title = excluded.title, checked_at = excluded.checked_at'
        );
        $statement->execute([$key, $title, time()]);
    }

    /**
     * Whether a programme was looked up and not found since $since. A miss is not forever:
     * something missing today may be added later.
     */
    public function artworkMissedRecently(string $key, int $since): bool
    {
        $statement = $this->db->prepare('SELECT checked_at FROM artwork_misses WHERE key = ?');
        $statement->execute([$key]);
        $checked = $statement->fetchColumn();

        return $checked !== false && (int) $checked >= $since;
    }

    /**
     * Every programme title in the guide, so artwork can be fetched for what is on.
     *
     * @return list<string>
     */
    public function eventTitles(?string $device = null): array
    {
        $statement = $device === null
            ? $this->db->query('SELECT DISTINCT title FROM events')
            : $this->db->prepare('SELECT DISTINCT e.title FROM events e JOIN channels c ON c.id = e.channel_id WHERE c.device = ?');

        if ($device !== null) {
            $statement->execute([$device]);
        }

        return array_values(array_filter(array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN))));
    }

    public function addDevice(string $host): void
    {
        $statement = $this->db->prepare('INSERT OR IGNORE INTO devices (host, added_at) VALUES (?, ?)');
        $statement->execute([$host, time()]);
    }

    /**
     * @return string[] addresses, oldest first
     */
    public function getDevices(): array
    {
        $statement = $this->db->query('SELECT host FROM devices ORDER BY added_at');

        return $statement === false ? [] : array_column($statement->fetchAll(), 'host');
    }

    public function removeDevice(string $host): bool
    {
        $statement = $this->db->prepare('DELETE FROM devices WHERE host = ?');
        $statement->execute([$host]);

        return $statement->rowCount() > 0;
    }

    public function startRun(string $device, string $kind): int
    {
        $this->db->prepare('INSERT INTO runs (device, kind, started_at) VALUES (?, ?, ?)')->execute([$device, $kind, time()]);

        return (int) $this->db->lastInsertId();
    }

    public function finishRun(int $id, int $channels, int $events, ?string $error = null): void
    {
        $this->db->prepare('UPDATE runs SET finished_at = ?, channels = ?, events = ?, error = ? WHERE id = ?')
            ->execute([time(), $channels, $events, $error, $id]);
    }

    /**
     * @return list<array<string, mixed>> newest first
     */
    public function getRecentRuns(int $limit = 10, ?string $device = null, ?string $kind = null): array
    {
        $where  = [];
        $params = [];

        if ($device !== null) {
            $where[]  = 'device = ?';
            $params[] = $device;
        }

        if ($kind !== null) {
            $where[]  = 'kind = ?';
            $params[] = $kind;
        }

        $statement = $this->db->prepare(
            'SELECT * FROM runs' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' ORDER BY id DESC LIMIT ' . max(1, $limit)
        );
        $statement->execute($params);

        return array_map(fn (array $run) => [
            'id'         => (int) $run['id'],
            'device'     => $run['device'],
            'kind'       => $run['kind'],
            'startedAt'  => (int) $run['started_at'],
            'finishedAt' => $run['finished_at'] === null ? null : (int) $run['finished_at'],
            'channels'   => $run['channels'] === null ? null : (int) $run['channels'],
            'events'     => $run['events'] === null ? null : (int) $run['events'],
            'error'      => $run['error'],
        ], $statement->fetchAll());
    }

    private function migrate(): void
    {
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS channels (
                id INTEGER PRIMARY KEY,
                device TEXT NOT NULL,
                physical INTEGER NOT NULL,
                program INTEGER NOT NULL,
                virtual TEXT NOT NULL,
                name TEXT NOT NULL,
                tsid INTEGER,
                source_id INTEGER,
                encrypted INTEGER NOT NULL DEFAULT 0,
                hd INTEGER NOT NULL DEFAULT 0,
                audio TEXT,
                updated_at INTEGER NOT NULL,
                UNIQUE (device, physical, program)
            );
            CREATE TABLE IF NOT EXISTS events (
                channel_id INTEGER NOT NULL REFERENCES channels (id) ON DELETE CASCADE,
                event_id INTEGER NOT NULL,
                start INTEGER NOT NULL,
                duration INTEGER NOT NULL,
                title TEXT NOT NULL,
                rating TEXT,
                description TEXT,
                source TEXT NOT NULL DEFAULT "psip",
                updated_at INTEGER NOT NULL,
                PRIMARY KEY (channel_id, event_id, start)
            );
            CREATE INDEX IF NOT EXISTS events_by_time ON events (start);
            CREATE TABLE IF NOT EXISTS runs (
                id INTEGER PRIMARY KEY,
                device TEXT NOT NULL,
                kind TEXT NOT NULL,
                started_at INTEGER NOT NULL,
                finished_at INTEGER,
                channels INTEGER,
                events INTEGER,
                error TEXT
            );
            CREATE TABLE IF NOT EXISTS artwork_misses (
                key TEXT PRIMARY KEY,
                title TEXT NOT NULL,
                checked_at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS atsc3_channels (
                device TEXT NOT NULL,
                virtual TEXT NOT NULL,
                name TEXT NOT NULL,
                video_codec TEXT,
                audio_codec TEXT,
                drm INTEGER NOT NULL DEFAULT 0,
                broadband INTEGER NOT NULL DEFAULT 0,
                stream_url TEXT,
                hd INTEGER NOT NULL DEFAULT 0,
                source TEXT NOT NULL DEFAULT \'lineup\',
                updated_at INTEGER NOT NULL,
                UNIQUE (device, virtual)
            );
            CREATE TABLE IF NOT EXISTS atsc3_events (
                device TEXT NOT NULL,
                virtual TEXT NOT NULL,
                event_id INTEGER NOT NULL,
                start INTEGER NOT NULL,
                duration INTEGER NOT NULL,
                title TEXT NOT NULL,
                rating TEXT,
                description TEXT,
                updated_at INTEGER NOT NULL,
                PRIMARY KEY (device, virtual, start)
            );
            CREATE INDEX IF NOT EXISTS atsc3_events_by_time ON atsc3_events (start);
            CREATE TABLE IF NOT EXISTS atsc3_captions (
                device TEXT NOT NULL,
                virtual TEXT NOT NULL,
                cue_key TEXT NOT NULL,
                at INTEGER NOT NULL,
                begin_ms INTEGER,
                end_ms INTEGER,
                text TEXT NOT NULL,
                updated_at INTEGER NOT NULL,
                PRIMARY KEY (device, virtual, cue_key)
            );
            CREATE INDEX IF NOT EXISTS atsc3_captions_by_time ON atsc3_captions (at);
            CREATE TABLE IF NOT EXISTS devices (
                host TEXT PRIMARY KEY,
                added_at INTEGER NOT NULL
            );'
        );

        // "IF NOT EXISTS" leaves a table that already exists alone, so a column added
        // after the first release has to be added by hand.
        $this->addMissingColumns('channels', ['hd' => 'INTEGER NOT NULL DEFAULT 0', 'audio' => 'TEXT']);

        // Where an event came from. Everything written before this column existed was read
        // off the air, which is what the default says.
        $this->addMissingColumns('events', ['source' => "TEXT NOT NULL DEFAULT 'psip'"]);

        // What a broadcast cannot say about a showing: which episode it is, when it first
        // aired, and whether it is a repeat. Only the online guide knows, and it tells us
        // even about showings it does not otherwise describe.
        $this->addMissingColumns('events', [
            'programme_id'      => 'TEXT',
            'episode'           => 'TEXT',
            'sub_title'         => 'TEXT',
            'original_air_date' => 'INTEGER',
            'is_repeat'         => 'INTEGER NOT NULL DEFAULT 0',
        ]);
        // Where the device serves the station as DASH segments. Only firmware 20261223 and
        // later offers one, and only for ATSC 3.0, which is why it can be absent.
        $this->addMissingColumns('atsc3_channels', [
            'source'     => "TEXT NOT NULL DEFAULT 'lineup'",
            'broadband'  => 'INTEGER NOT NULL DEFAULT 0',
            'stream_url' => 'TEXT',
            'app_url'    => 'TEXT',
            'dash_url'   => 'TEXT',
        ]);
    }

    /**
     * Put an online guide underneath what the air already said, and nowhere else.
     *
     * Nine of this market's channels broadcast no guide at all, and nothing can be done
     * about that from here -- a station that sends no EIT sends none. SiliconDust publishes
     * a guide for them, and this writes it in, but only where the broadcast is silent: an
     * event read off the air is left exactly as it is.
     *
     * The rule is coverage, not equality. An online programme is skipped when any broadcast
     * event overlaps the time it claims, because two guides rarely agree on a start to the
     * second and the air is the one to believe. So a channel with PSIP keeps PSIP and gains
     * only the hours beyond where PSIP stops; a channel with none gets the lot.
     *
     * @param array<string, list<array{start: int, duration: int, title: string, description: ?string, rating: ?string}>> $byChannel keyed by virtual channel number
     * @return array{channels: int, added: int, skipped: int}
     */
    public function fillGapsFromXmltv(string $device, array $byChannel, int $now): array
    {
        $counts = ['channels' => 0, 'added' => 0, 'identified' => 0, 'skipped' => 0];

        $this->transaction(function () use ($device, $byChannel, $now, &$counts): void {
            $channels = $this->db->prepare('SELECT id, virtual FROM channels WHERE device = ?');
            $channels->execute([$device]);

            // Only what this guide is allowed to replace: its own last writing, from now
            // on. Yesterday's filler is left where it is, beside the broadcast's own past.
            $forget = $this->db->prepare("DELETE FROM events WHERE channel_id = ? AND source = 'xmltv' AND start >= CAST(? AS INTEGER)");

            // Cast for the same reason getGuide() does: PDO binds these as text, and SQLite
            // ranks any text above any number, so an uncast comparison here finds no overlap
            // at all and the filler writes straight over the broadcast.
            $overlapping = $this->db->prepare(
                "SELECT event_id, start, duration FROM events
                 WHERE channel_id = ? AND source = 'psip'
                   AND start < CAST(? AS INTEGER) AND start + duration > CAST(? AS INTEGER)"
            );

            // Where the broadcast describes a showing the online guide does not replace it,
            // but it still knows which episode that showing is and the broadcast never does.
            // So the listing is left alone and only its identity is written in.
            $identify = $this->db->prepare(
                'UPDATE events SET programme_id = ?, episode = ?, sub_title = ?,
                        original_air_date = ?, is_repeat = ?
                 WHERE channel_id = ? AND event_id = ? AND start = CAST(? AS INTEGER)'
            );

            $insert = $this->db->prepare(
                "INSERT OR REPLACE INTO events
                    (channel_id, event_id, start, duration, title, rating, description,
                     programme_id, episode, sub_title, original_air_date, is_repeat, source, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'xmltv', ?)"
            );

            foreach ($channels->fetchAll() as $channel) {
                $programmes = $byChannel[(string) $channel['virtual']] ?? null;

                if ($programmes === null) {
                    continue;
                }

                $counts['channels']++;
                $forget->execute([(int) $channel['id'], $now]);

                foreach ($programmes as $programme) {
                    if ($programme['start'] + $programme['duration'] <= $now) {
                        continue;
                    }

                    $overlapping->execute([
                        (int) $channel['id'],
                        $programme['start'] + $programme['duration'],
                        $programme['start'],
                    ]);
                    $broadcast = $overlapping->fetchAll();

                    if ($broadcast !== []) {
                        $same = self::sameShowing($programme, $broadcast);

                        if ($same !== null) {
                            $identify->execute([
                                $programme['programmeId'] ?? null,
                                $programme['episode'] ?? null,
                                $programme['subTitle'] ?? null,
                                $programme['originalAirDate'] ?? null,
                                ($programme['repeat'] ?? false) ? 1 : 0,
                                (int) $channel['id'],
                                (int) $same['event_id'],
                                (int) $same['start'],
                            ]);
                            $counts['identified']++;
                        }

                        $counts['skipped']++;

                        continue;
                    }

                    $insert->execute([
                        (int) $channel['id'],
                        self::xmltvEventId($programme['start'], $programme['title']),
                        $programme['start'],
                        $programme['duration'],
                        $programme['title'],
                        $programme['rating'],
                        $programme['description'],
                        $programme['programmeId'] ?? null,
                        $programme['episode'] ?? null,
                        $programme['subTitle'] ?? null,
                        $programme['originalAirDate'] ?? null,
                        ($programme['repeat'] ?? false) ? 1 : 0,
                        $now,
                    ]);
                    $counts['added']++;
                }
            }
        });

        return $counts;
    }

    /**
     * Which broadcast event, if any, is the same showing as this online programme.
     *
     * The two guides do not agree to the second -- one says a programme starts at 03:34 and
     * the other 03:35 -- so they are matched by how much of each lies inside the other.
     * Most of both, and it is the same showing. That rules out the case this has to get
     * right: an online guide listing two hours of film where the broadcast lists four
     * half-hour programmes, where the overlap is all of each half hour and a quarter of the
     * film, and calling any of them the same showing would label three programmes wrongly.
     *
     * @param array{start: int, duration: int} $programme
     * @param list<array<string, mixed>>       $broadcast
     * @return array<string, mixed>|null
     */
    private static function sameShowing(array $programme, array $broadcast): ?array
    {
        $best = null;
        $most = 0.0;
        $ends = $programme['start'] + $programme['duration'];

        foreach ($broadcast as $event) {
            $start    = (int) $event['start'];
            $duration = (int) $event['duration'];
            $overlap  = min($ends, $start + $duration) - max($programme['start'], $start);

            if ($overlap <= 0 || $duration <= 0 || $programme['duration'] <= 0) {
                continue;
            }

            $share = min($overlap / $duration, $overlap / $programme['duration']);

            if ($share >= 0.7 && $share > $most) {
                $best = $event;
                $most = $share;
            }
        }

        return $best;
    }

    /**
     * An identifier for a programme that was never given one.
     *
     * Negative, so it can never be mistaken for a broadcast event id, which is sixteen bits
     * and always positive. Derived from the programme rather than counted out, so the same
     * showing keeps the same number when the guide is fetched again and the page does not
     * see every programme replaced by a stranger.
     */
    private static function xmltvEventId(int $start, string $title): int
    {
        return -1 - (int) (crc32($start . '|' . $title) % 2_000_000_000);
    }

    /**
     * @param array<string, string> $columns column name to its SQLite type
     */
    private function addMissingColumns(string $table, array $columns): void
    {
        $statement = $this->db->query("PRAGMA table_info($table)");
        $existing  = $statement === false ? [] : array_column($statement->fetchAll(), 'name');

        foreach ($columns as $name => $type) {
            if (!in_array($name, $existing, true)) {
                $this->db->exec("ALTER TABLE $table ADD COLUMN $name $type");
            }
        }
    }

    private function transaction(callable $work): void
    {
        $this->db->beginTransaction();

        try {
            $work();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function castChannel(array $row): array
    {
        return [
            'id'        => (int) $row['id'],
            'device'    => $row['device'],
            'physical'  => (int) $row['physical'],
            'program'   => (int) $row['program'],
            'virtual'   => $row['virtual'],
            'name'      => $row['name'],
            'tsid'      => $row['tsid'] === null ? null : (int) $row['tsid'],
            'sourceId'  => $row['source_id'] === null ? null : (int) $row['source_id'],
            'encrypted' => (bool) $row['encrypted'],
            'hd'        => (bool) ($row['hd'] ?? false),
            'audio'     => is_string($row['audio'] ?? null) ? (json_decode($row['audio'], true) ?: []) : [],
            'updatedAt' => (int) $row['updated_at'],
        ];
    }

    /**
     * The audio streams of a programme, as the analyser rendered them.
     *
     * The layout comes from the bitstream itself ("48 kHz, 5.1 (3/2 + LFE), bsid 6"), so
     * a player can say 5.1 or Stereo rather than a track number. Everything is converted
     * to stereo for browsers, which is why the playlist cannot be asked instead.
     *
     * @param list<array<string, mixed>> $streams every elementary stream of the programme
     * @return list<array{language: ?string, name: ?string, channels: ?string}>
     */
    private static function audioTracks(array $streams): array
    {
        $audio = [];

        foreach ($streams as $stream) {
            if (stripos((string) ($stream['typeName'] ?? ''), 'audio') !== false) {
                $audio[] = [
                    'language' => $stream['language'] ?? null,
                    'name'     => $stream['typeName'] ?? null,
                    'channels' => self::channelLabel((string) ($stream['bitstream'] ?? '')),
                ];
            }
        }

        return $audio;
    }

    /**
     * The "5.1" or "2.0" part of an AC-3 summary, when it says one.
     */
    private static function channelLabel(string $bitstream): ?string
    {
        return preg_match('/(\d+\.\d+)/', $bitstream, $match) === 1 ? $match[1] : null;
    }

    /**
     * Sort key for "4.10" after "4.9".
     *
     * @return int[]
     */
    private static function virtualKey(string $virtual): array
    {
        return array_map('intval', explode('.', $virtual)) + [0, 0];
    }
}
