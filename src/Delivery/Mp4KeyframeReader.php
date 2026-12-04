<?php

declare(strict_types=1);

namespace Foxws\Media\Delivery;

use Generator;

/**
 * Reads the keyframe timestamps of an MP4 or MOV file from the sample tables in its moov box,
 * without reading the media data, so indexing a large file reads a few megabytes instead of all
 * of it. The timestamps are what ffprobe reports as packet pts_time: decode time plus composition
 * offset, moved by the edit list. Returns null for files it can't read exactly like ffprobe
 * (fragmented files, several video tracks, complex edit lists, open-GOP sample groups), so the
 * indexer lists the packets with ffprobe instead.
 *
 * @internal
 */
final class Mp4KeyframeReader
{
    /**
     * The largest moov box that is read into memory. A two-hour video with B-frames has about 2 MB.
     */
    public const int MAX_MOOV_SIZE = 256 * 1024 * 1024;

    /**
     * The most samples that are read into memory, about 9 hours at 60 frames per second. Counts
     * come from the file, so a small one can claim billions.
     */
    public const int MAX_SAMPLES = 2_000_000;

    /**
     * The most table entries unpacked at once, so a large table never sits in memory as an array.
     */
    protected const int ENTRIES_PER_READ = 8192;

    /**
     * The most child boxes read from one box; real files have a few dozen.
     */
    protected const int MAX_BOXES = 10_000;

    /**
     * What editStart() returns for a track without an edit list.
     */
    protected const int NO_EDIT_LIST = -1;

    /**
     * Top-level boxes an MP4 or MOV file can start with; anything else isn't one.
     */
    protected const array TOP_LEVEL_BOXES = ['ftyp', 'moov', 'mdat', 'free', 'skip', 'wide', 'pnot', 'uuid', 'meta', 'pdin'];

    /**
     * @return list<float>|null Keyframe timestamps in seconds, ascending, or null to list packets instead.
     */
    public static function read(string $path): ?array
    {
        $moov = self::moov($path);

        return $moov !== null ? self::keyframes($moov) : null;
    }

    /**
     * Walk the top-level boxes by their headers until the moov box, and read only that one.
     */
    protected static function moov(string $path): ?string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        try {
            return self::findMoov($handle, (int) filesize($path));
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     */
    protected static function findMoov(mixed $handle, int $fileSize): ?string
    {
        $offset = 0;

        while (fseek($handle, $offset) === 0) {
            $header = fread($handle, 16);

            if ($header === false || strlen($header) < 8) {
                return null;
            }

            /** @var array{1: int} $size */
            $size = unpack('N', $header);
            $type = substr($header, 4, 4);
            $boxSize = $size[1];
            $headerSize = 8;

            if (! in_array($type, self::TOP_LEVEL_BOXES, true)) {
                return null;
            }

            if ($boxSize === 1) {
                if (strlen($header) < 16) {
                    return null;
                }

                /** @var array{1: int} $largeSize */
                $largeSize = unpack('J', $header, 8);
                $boxSize = $largeSize[1];
                $headerSize = 16;
            }

            if ($type === 'moov') {
                if ($boxSize === 0) {
                    $boxSize = $fileSize - $offset;
                }

                if ($boxSize <= $headerSize || $boxSize > self::MAX_MOOV_SIZE || fseek($handle, $offset + $headerSize) !== 0) {
                    return null;
                }

                $moov = stream_get_contents($handle, $boxSize - $headerSize);

                return is_string($moov) && strlen($moov) === $boxSize - $headerSize ? $moov : null;
            }

            // A box reaching the end of the file leaves no room for a moov box, and adding a 64-bit
            // size that's larger than that could overflow.
            if ($boxSize < $headerSize || $boxSize >= $fileSize - $offset) {
                return null;
            }

            $offset += $boxSize;
        }

        return null;
    }

    /**
     * @return list<float>|null
     */
    protected static function keyframes(string $moov): ?array
    {
        $boxes = self::children($moov, 0, strlen($moov));

        if (isset($boxes['mvex'])) {
            return null;
        }

        $videoTracks = array_values(array_filter(
            self::all($moov, 0, strlen($moov), 'trak'),
            fn (array $trak): bool => self::handler($moov, $trak) === 'vide',
        ));

        if (count($videoTracks) !== 1) {
            return null;
        }

        return self::trackKeyframes($moov, $videoTracks[0]);
    }

    /**
     * @param  array{0: int, 1: int}  $trak
     * @return list<float>|null
     */
    protected static function trackKeyframes(string $moov, array $trak): ?array
    {
        $mdia = self::children($moov, ...$trak)['mdia'] ?? null;
        $minf = $mdia !== null ? self::children($moov, ...$mdia)['minf'] ?? null : null;
        $stbl = $minf !== null ? self::children($moov, ...$minf)['stbl'] ?? null : null;
        $mdhd = $mdia !== null ? self::children($moov, ...$mdia)['mdhd'] ?? null : null;

        if ($stbl === null || $mdhd === null) {
            return null;
        }

        $tables = self::children($moov, ...$stbl);

        // Each starts with its version, flags and entry count, or is at least as long as that.
        foreach (array_filter([$mdhd, $tables['stts'] ?? null, $tables['stss'] ?? null, $tables['ctts'] ?? null]) as [$start, $end]) {
            if ($end - $start < 8) {
                return null;
            }
        }

        $timescale = self::timescale($moov, $mdhd);

        // Without a sync sample table, or with an empty one, ffmpeg falls back on parsing the
        // bitstream, and open-GOP random access points mark more samples as keyframes.
        if ($timescale === null || ! isset($tables['stts'], $tables['stss']) || self::hasRandomAccessGroups($moov, $stbl)) {
            return null;
        }

        $editStart = self::editStart($moov, $trak);

        if ($editStart === null) {
            return null;
        }

        $sync = self::syncSamples($moov, $tables['stss']);
        $times = self::presentationTimes($moov, $tables['stts'], $tables['ctts'] ?? null);

        if ($sync === [] || $times === null) {
            return null;
        }

        // With an edit list, ffmpeg moves the timestamps so the first sample presented in the
        // edit starts at zero. Without one, it keeps them as they are.
        $offset = $editStart === self::NO_EDIT_LIST ? 0 : self::firstPresentedAt($times, $editStart);

        $keyframes = [];

        foreach ($sync as $sample) {
            if (! isset($times[$sample - 1])) {
                return null;
            }

            $keyframes[] = round(($times[$sample - 1] - $offset) / $timescale, 6);
        }

        sort($keyframes);

        return array_values(array_unique($keyframes, SORT_REGULAR));
    }

    /**
     * The media time a single normal edit starts the track at, NO_EDIT_LIST without an edit list,
     * or null for edit lists ffprobe treats in more complex ways (empty edits, several edits,
     * other rates).
     *
     * @param  array{0: int, 1: int}  $trak
     */
    protected static function editStart(string $moov, array $trak): ?int
    {
        $edts = self::children($moov, ...$trak)['edts'] ?? null;
        $elst = $edts !== null ? self::children($moov, ...$edts)['elst'] ?? null : null;

        if ($elst === null) {
            return self::NO_EDIT_LIST;
        }

        [$start, $end] = $elst;

        if ($end - $start < 8) {
            return null;
        }

        $version = ord($moov[$start]);
        /** @var array{1: int} $count */
        $count = unpack('N', $moov, $start + 4);

        if ($count[1] !== 1) {
            return null;
        }

        $entry = $start + 8;

        if ($entry + ($version === 1 ? 20 : 12) > $elst[1]) {
            return null;
        }

        /** @var array{duration: int, time: int, rate: int} $values */
        $values = unpack($version === 1 ? 'Jduration/Jtime/Nrate' : 'Nduration/Ntime/Nrate', $moov, $entry);

        // 64-bit values come out signed already; 32-bit ones are signed by hand.
        $time = $version === 1 || $values['time'] < 0x80000000 ? $values['time'] : $values['time'] - 0x100000000;

        return $time >= 0 && $values['rate'] === 0x00010000 ? $time : null;
    }

    /**
     * The earliest presentation time at or after the start of the edit, or the start itself when
     * no sample is presented in the edit.
     *
     * @param  list<int>  $times
     */
    protected static function firstPresentedAt(array $times, int $editStart): int
    {
        $first = null;

        foreach ($times as $time) {
            if ($time >= $editStart && ($first === null || $time < $first)) {
                $first = $time;
            }
        }

        return $first ?? $editStart;
    }

    /**
     * Each sample's presentation time in the media timescale: its decode time from stts plus its
     * composition offset from ctts. Both tables are read entry by entry in one pass into one list,
     * since a long video has a ctts entry for nearly every sample.
     *
     * @param  array{0: int, 1: int}  $stts
     * @param  array{0: int, 1: int}|null  $ctts
     * @return list<int>|null
     */
    protected static function presentationTimes(string $moov, array $stts, ?array $ctts): ?array
    {
        $decoding = self::entryCount($moov, $stts);
        $composition = $ctts !== null ? self::entryCount($moov, $ctts) : 0;

        if ($decoding === null || $composition === null) {
            return null;
        }

        $offsets = self::entries($moov, $ctts ?? $stts, $composition);
        $remaining = 0;
        $offset = 0;
        $times = [];
        $time = 0;

        foreach (self::entries($moov, $stts, $decoding) as [$count, $delta]) {
            if (count($times) + $count > self::MAX_SAMPLES) {
                return null;
            }

            for ($i = 0; $i < $count; $i++) {
                while ($remaining === 0 && $offsets->valid()) {
                    [$remaining, $offset] = $offsets->current();
                    $offset = $offset >= 0x80000000 ? $offset - 0x100000000 : $offset;
                    $offsets->next();
                }

                $times[] = $time + ($remaining > 0 ? $offset : 0);
                $remaining = max($remaining - 1, 0);
                $time += $delta;
            }
        }

        // Composition offsets for samples that don't exist mean the tables don't agree.
        for (; $offsets->valid(); $offsets->next()) {
            $remaining += $offsets->current()[0];
        }

        return $remaining === 0 ? $times : null;
    }

    /**
     * The 1-based numbers of the sync samples (keyframes).
     *
     * @param  array{0: int, 1: int}  $stss
     * @return list<int>
     */
    protected static function syncSamples(string $moov, array $stss): array
    {
        [$start, $end] = $stss;
        /** @var array{1: int} $count */
        $count = unpack('N', $moov, $start + 4);
        $length = min($count[1], intdiv($end - $start - 8, 4));

        if ($length <= 0 || $length > self::MAX_SAMPLES) {
            return [];
        }

        $samples = [];

        for ($read = 0; $read < $length; $read += self::ENTRIES_PER_READ) {
            $chunk = min(self::ENTRIES_PER_READ, $length - $read);

            /** @var array<int, int> $values */
            $values = unpack("N{$chunk}", $moov, $start + 8 + $read * 4);

            array_push($samples, ...$values);
        }

        return $samples;
    }

    /**
     * The number of entries in an stts or ctts table, or null when there are too many to read.
     *
     * @param  array{0: int, 1: int}  $box
     */
    protected static function entryCount(string $moov, array $box): ?int
    {
        [$start, $end] = $box;
        /** @var array{1: int} $count */
        $count = unpack('N', $moov, $start + 4);
        $length = min($count[1], intdiv($end - $start - 8, 8));

        return $length <= self::MAX_SAMPLES ? max($length, 0) : null;
    }

    /**
     * The (count, value) pairs of an stts or ctts table, unpacked a chunk at a time.
     *
     * @param  array{0: int, 1: int}  $box
     * @return Generator<int, array{0: int, 1: int}>
     */
    protected static function entries(string $moov, array $box, int $length): Generator
    {
        for ($read = 0; $read < $length; $read += self::ENTRIES_PER_READ) {
            $chunk = min(self::ENTRIES_PER_READ, $length - $read);

            /** @var array<int, int> $values */
            $values = unpack('N'.($chunk * 2), $moov, $box[0] + 8 + $read * 8);

            for ($i = 1; $i < $chunk * 2; $i += 2) {
                yield [$values[$i], $values[$i + 1]];
            }
        }
    }

    /**
     * Whether the sample tables group samples as random access points, which ffmpeg marks as
     * keyframes on top of the sync samples, e.g. the open-GOP CRA frames of HEVC.
     *
     * @param  array{0: int, 1: int}  $stbl
     */
    protected static function hasRandomAccessGroups(string $moov, array $stbl): bool
    {
        foreach (self::all($moov, $stbl[0], $stbl[1], 'sbgp') as [$start]) {
            if (in_array(substr($moov, $start + 4, 4), ['rap ', 'sync'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The timescale of an mdhd box, in units per second.
     *
     * @param  array{0: int, 1: int}  $box
     */
    protected static function timescale(string $moov, array $box): ?int
    {
        [$start] = $box;
        $position = $start + (ord($moov[$start]) === 1 ? 20 : 12);

        if ($position + 4 > strlen($moov)) {
            return null;
        }

        /** @var array{1: int} $timescale */
        $timescale = unpack('N', $moov, $position);

        return $timescale[1] > 0 ? $timescale[1] : null;
    }

    /**
     * The handler type of a track: "vide", "soun", "subt", "text" and so on.
     *
     * @param  array{0: int, 1: int}  $trak
     */
    protected static function handler(string $moov, array $trak): ?string
    {
        $mdia = self::children($moov, ...$trak)['mdia'] ?? null;
        $hdlr = $mdia !== null ? self::children($moov, ...$mdia)['hdlr'] ?? null : null;

        return $hdlr !== null ? substr($moov, $hdlr[0] + 8, 4) : null;
    }

    /**
     * The first child box of each type, as the start and end of its content.
     *
     * @return array<string, array{0: int, 1: int}>
     */
    protected static function children(string $data, int $start, int $end): array
    {
        $children = [];

        foreach (self::boxes($data, $start, $end) as [$type, $contentStart, $contentEnd]) {
            $children[$type] ??= [$contentStart, $contentEnd];
        }

        return $children;
    }

    /**
     * Every child box of the type, as the start and end of its content.
     *
     * @return list<array{0: int, 1: int}>
     */
    protected static function all(string $data, int $start, int $end, string $type): array
    {
        $boxes = [];

        foreach (self::boxes($data, $start, $end) as [$boxType, $contentStart, $contentEnd]) {
            if ($boxType === $type) {
                $boxes[] = [$contentStart, $contentEnd];
            }
        }

        return $boxes;
    }

    /**
     * @return list<array{0: string, 1: int, 2: int}>
     */
    protected static function boxes(string $data, int $start, int $end): array
    {
        $boxes = [];
        $offset = $start;

        while ($offset + 8 <= $end && count($boxes) < self::MAX_BOXES) {
            /** @var array{1: int} $size */
            $size = unpack('N', $data, $offset);
            $type = substr($data, $offset + 4, 4);
            $boxSize = $size[1];
            $headerSize = 8;

            if ($boxSize === 1 && $offset + 16 <= $end) {
                /** @var array{1: int} $largeSize */
                $largeSize = unpack('J', $data, $offset + 8);
                $boxSize = $largeSize[1];
                $headerSize = 16;
            } elseif ($boxSize === 0) {
                $boxSize = $end - $offset;
            }

            if ($boxSize < $headerSize || $offset + $boxSize > $end) {
                break;
            }

            $boxes[] = [$type, $offset + $headerSize, $offset + $boxSize];
            $offset += $boxSize;
        }

        return $boxes;
    }
}
