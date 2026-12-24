<?php

declare(strict_types=1);

namespace Foxws\Media\Delivery\Concerns;

use Foxws\Media\Delivery\Codecs;
use Foxws\Media\Delivery\DirectStream;
use Foxws\Media\Delivery\Marker;
use Foxws\Media\Delivery\Segment;
use Foxws\Media\Delivery\Subtitle;
use Foxws\Media\Delivery\Track;
use Foxws\Media\Encoding\Rendition;
use Foxws\Media\Exceptions\SegmentNotFoundException;
use Foxws\Media\Filesystem\Media;
use Foxws\Media\Probe\AudioStream;
use InvalidArgumentException;

/**
 * Builds the HLS playlists of a direct stream: master, media, subtitle and image playlists.
 *
 * @mixin DirectStream
 */
trait BuildsHlsPlaylists
{
    /**
     * The HLS media playlist of a subtitle track: one segment with the whole WebVTT file.
     *
     * @throws SegmentNotFoundException
     */
    public function subtitlePlaylist(int $subtitle, string $url): string
    {
        $this->subtitleFor($subtitle);
        $duration = $this->duration();

        return implode("\n", [
            '#EXTM3U',
            '#EXT-X-VERSION:3',
            '#EXT-X-TARGETDURATION:'.(int) ceil($duration),
            '#EXT-X-MEDIA-SEQUENCE:0',
            '#EXT-X-PLAYLIST-TYPE:VOD',
            ...$this->programDateTime(),
            '#EXTINF:'.number_format($duration, 6, '.', '').',',
            $url,
            '#EXT-X-ENDLIST',
        ])."\n";
    }

    /**
     * The HLS image media playlist of the thumbnails: one entry per sheet, with its grid in #EXT-X-TILES.
     *
     * @param  callable(int): string  $sheetUrl  Receives a sheet's index and returns its URL.
     *
     * @throws SegmentNotFoundException
     */
    public function thumbnailPlaylist(callable $sheetUrl): string
    {
        $thumbnails = $this->thumbnails() ?? throw SegmentNotFoundException::noThumbnails();
        $longest = max([0.0, ...array_map($thumbnails->sheetDuration(...), array_keys($thumbnails->sprites))]);

        $lines = [
            '#EXTM3U',
            '#EXT-X-VERSION:7',
            '#EXT-X-TARGETDURATION:'.(int) ceil($longest),
            '#EXT-X-MEDIA-SEQUENCE:0',
            '#EXT-X-PLAYLIST-TYPE:VOD',
            '#EXT-X-IMAGES-ONLY',
            ...$this->programDateTime(),
        ];

        foreach (array_keys($thumbnails->sprites) as $sheet) {
            $lines[] = '#EXTINF:'.number_format($thumbnails->sheetDuration($sheet), 6, '.', '').',';
            $lines[] = "#EXT-X-TILES:RESOLUTION={$thumbnails->width}x{$thumbnails->height},LAYOUT={$thumbnails->columns}x{$thumbnails->rows},DURATION=".number_format($thumbnails->interval, 3, '.', '');
            $lines[] = $sheetUrl($sheet);
        }

        $lines[] = '#EXT-X-ENDLIST';

        return implode("\n", $lines)."\n";
    }

    /**
     * The master playlist, listing every opened file as a variant. Fragmented streams list the video
     * track of every file with video, and the audio track of the first file with audio as the audio rendition.
     *
     * @param  callable(int, Track|null, int): string  $playlistUrl  Receives the variant's index, its track (null for MPEG-TS) and the track's stream, and returns its media playlist URL.
     * @param  (callable(int): string)|null  $subtitleUrl  Receives a subtitle track's index and returns its media playlist URL. Required with subtitles.
     * @param  (callable(): string)|null  $thumbnailUrl  Returns the URL of the thumbnails' image playlist. Required with thumbnails.
     *
     * @throws InvalidArgumentException
     */
    public function masterPlaylist(callable $playlistUrl, ?callable $subtitleUrl = null, ?callable $thumbnailUrl = null): string
    {
        $subtitles = $this->subtitleRenditions($subtitleUrl);
        $group = $subtitles !== [] ? 'subtitles' : null;
        $images = $this->imageStream($thumbnailUrl);

        if (! $this->fragmented) {
            $lines = ['#EXTM3U', '#EXT-X-VERSION:3', '#EXT-X-INDEPENDENT-SEGMENTS', ...$subtitles];

            foreach (array_keys($this->opener->paths()) as $variant) {
                $lines[] = $this->streamInf($variant, Codecs::for($this->probe($variant)), subtitleGroup: $group);
                $lines[] = $playlistUrl($variant, null, 0);
            }

            return implode("\n", [...$lines, ...$images])."\n";
        }

        $this->ensureOneKey();

        $lines = ['#EXTM3U', '#EXT-X-VERSION:7', '#EXT-X-INDEPENDENT-SEGMENTS', ...$subtitles];
        $audio = $this->audioVariant();
        $audioCodec = $audio !== null ? Codecs::audio($this->probe($audio)->audioStream() ?? throw SegmentNotFoundException::for($audio, 0)) : null;
        $videos = $this->videoVariants();

        if ($audio !== null && $videos !== []) {
            $streams = $this->audioStreams($audio);
            $default = $this->defaultAudioStream($audio);
            $audioCodec = Codecs::join(array_values(array_unique(array_map(fn (AudioStream $stream): ?string => Codecs::audio($stream), $streams))));

            foreach ($this->audioLabels($streams) as $position => $label) {
                $language = $streams[$position]->language;

                $lines[] = '#EXT-X-MEDIA:TYPE=AUDIO,GROUP-ID="audio",NAME="'.$this->quoted($label).'"'
                    .($language !== null && $language !== 'und' ? ',LANGUAGE="'.$this->quoted($language).'"' : '')
                    .',DEFAULT='.($position === $default ? 'YES' : 'NO').',AUTOSELECT=YES,URI="'.$playlistUrl($audio, Track::Audio, $position).'"';
            }
        }

        foreach ([...$videos, ...$this->renditionVariants()] as $variant) {
            $video = $this->probe($variant)->videoStream();
            $codecs = Codecs::join([$video !== null ? Codecs::video($video) : null, ...($audio !== null ? [$audioCodec] : [])]);

            $lines[] = $this->streamInf($variant, $codecs, $audio !== null ? 'audio' : null, $group);
            $lines[] = $playlistUrl($variant, Track::Video, 0);
        }

        if ($videos === [] && $audio !== null) {
            $lines[] = $this->streamInf($audio, $audioCodec, subtitleGroup: $group);
            $lines[] = $playlistUrl($audio, Track::Audio, $this->defaultAudioStream($audio));
        }

        foreach ($this->trickPlay ? $videos : [] as $variant) {
            $lines[] = $this->iFrameStreamInf($variant, $playlistUrl($variant, Track::IFrames, 0));
        }

        return implode("\n", [...$lines, ...$images])."\n";
    }

    /**
     * The media playlist of a variant, or of one of its tracks when the stream is fragmented or a track is given, with one entry per segment.
     *
     * @param  callable(Segment, int, Track|null, int): string  $segmentUrl  Receives the segment, the variant's index, the track (null for MPEG-TS) and its stream, and returns its URL.
     * @param  Track|null  $track  The track of a fragmented stream; defaults to the variant's video, or its audio.
     * @param  (callable(int, Track, int): string)|null  $initUrl  Receives the variant's index, the track and its stream, and returns the URL of the initialization segment. Required for fragmented streams.
     * @param  int  $stream  The position of the track's stream among the file's streams of its type, e.g. 1 for the second audio stream.
     *
     * @throws SegmentNotFoundException
     * @throws InvalidArgumentException
     */
    public function mediaPlaylist(int $variant, callable $segmentUrl, ?Track $track = null, ?callable $initUrl = null, int $stream = 0): string
    {
        $map = null;

        if ($this->fragmented || $track !== null) {
            $this->ensureOneKey();

            $track ??= $this->probe($variant)->hasVideo() ? Track::Video : Track::Audio;
            $this->ensureTrack($variant, $track, $stream);
            $this->ensureSelected($variant, $track, $stream);
            $this->ensureEncryptable($variant, $track, $stream);

            $map = $initUrl !== null
                ? $initUrl($variant, $track, $stream)
                : throw new InvalidArgumentException('Fragmented streams need the URL of the initialization segment.');
        }

        $keyUrl = $this->keys !== null
            ? $this->keyUrl ?? throw new InvalidArgumentException('Encrypted streams need a key URL. Pass one to withEncryption() or keyUrlsUsing().')
            : null;

        $index = $this->index($variant);
        $segments = $index->segments($this->targetDuration());

        $lines = [
            '#EXTM3U',
            '#EXT-X-VERSION:'.($map !== null ? 7 : 3),
            '#EXT-X-TARGETDURATION:'.(int) ceil($index->longestSegment($this->targetDuration())),
            '#EXT-X-MEDIA-SEQUENCE:0',
            '#EXT-X-PLAYLIST-TYPE:VOD',
        ];

        if ($map !== null) {
            $lines[] = $track === Track::IFrames ? '#EXT-X-I-FRAMES-ONLY' : '#EXT-X-INDEPENDENT-SEGMENTS';

            // Players read the key ID from the initialization segment and use the key as a ClearKey.
            if ($keyUrl !== null) {
                $lines[] = '#EXT-X-KEY:METHOD=SAMPLE-AES-CTR,URI="'.$keyUrl(0, $variant).'",KEYFORMAT="identity",KEYFORMATVERSIONS="1"';
            }

            $lines[] = '#EXT-X-MAP:URI="'.$map.'"';
        }

        $lines = [...$lines, ...$this->dateRanges()];
        $period = null;

        foreach ($segments as $segment) {
            if ($map === null && $keyUrl !== null && $period !== $this->period($segment->index)) {
                $period = $this->period($segment->index);

                $lines[] = '#EXT-X-KEY:METHOD=AES-128,URI="'.$keyUrl($period, $variant).'"';
            }

            $lines[] = '#EXTINF:'.number_format($segment->duration, 6, '.', '').',';
            $lines[] = $segmentUrl($segment, $variant, $map !== null ? $track : null, $stream);
        }

        $lines[] = '#EXT-X-ENDLIST';

        return implode("\n", $lines)."\n";
    }

    /**
     * The #EXT-X-MEDIA lines of the subtitle tracks.
     *
     * @param  (callable(int): string)|null  $subtitleUrl
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    protected function subtitleRenditions(?callable $subtitleUrl): array
    {
        $lines = [];

        foreach ($this->subtitles() as $index => $subtitle) {
            if ($subtitleUrl === null) {
                throw new InvalidArgumentException('Streams with subtitles need the URLs of their playlists.');
            }

            $lines[] = '#EXT-X-MEDIA:TYPE=SUBTITLES,GROUP-ID="subtitles",NAME="'.$this->quoted($subtitle->label).'"'
                .($subtitle->language !== null && $subtitle->language !== 'und' ? ',LANGUAGE="'.$this->quoted($subtitle->language).'"' : '')
                .',DEFAULT=NO,AUTOSELECT=YES,URI="'.$subtitleUrl($index).'"';
        }

        return $lines;
    }

    /**
     * Anchors the playlist at the epoch, so marker dates map to seconds of the stream. Only added with
     * markers, since #EXT-X-DATERANGE needs it.
     *
     * @return list<string>
     */
    protected function programDateTime(): array
    {
        return $this->markers() !== [] ? ['#EXT-X-PROGRAM-DATE-TIME:'.$this->date(0.0)] : [];
    }

    /**
     * The #EXT-X-DATERANGE lines of the markers, after the #EXT-X-PROGRAM-DATE-TIME they're relative to.
     *
     * @return list<string>
     */
    protected function dateRanges(): array
    {
        $lines = $this->programDateTime();

        foreach ($this->markers() as $index => $marker) {
            $attributes = [
                'ID' => '"'.$this->quoted("{$marker->class}-{$index}").'"',
                'CLASS' => '"'.$this->quoted($marker->class).'"',
                'START-DATE' => '"'.$this->date($marker->start).'"',
                'DURATION' => $marker->duration() !== null ? number_format($marker->duration(), 3, '.', '') : null,
                'X-TITLE' => $marker->title !== null ? '"'.$this->quoted($marker->title).'"' : null,
            ];

            $attributes = array_filter($attributes, fn (?string $value): bool => $value !== null);

            $lines[] = '#EXT-X-DATERANGE:'.implode(',', array_map(fn (string $key, string $value): string => "{$key}={$value}", array_keys($attributes), $attributes));
        }

        return $lines;
    }

    /**
     * An ISO 8601 date the given seconds after the epoch.
     */
    protected function date(float $seconds): string
    {
        $milliseconds = (int) round($seconds * 1000);

        return gmdate('Y-m-d\\TH:i:s', intdiv($milliseconds, 1000)).sprintf('.%03dZ', $milliseconds % 1000);
    }

    /**
     * A value for a quoted-string attribute, which can't hold double quotes, line breaks or other
     * control characters. Titles and languages come from the files, so this is all that keeps
     * them from adding lines to a playlist.
     */
    protected function quoted(string $value): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', str_replace('"', "'", $value));
    }

    /**
     * The #EXT-X-IMAGE-STREAM-INF line of the thumbnails, with the size of a whole sheet.
     *
     * @param  (callable(): string)|null  $thumbnailUrl
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    protected function imageStream(?callable $thumbnailUrl): array
    {
        $thumbnails = $this->thumbnails();

        if ($thumbnails === null) {
            return [];
        }

        if ($thumbnailUrl === null) {
            throw new InvalidArgumentException('Streams with thumbnails need the URL of their image playlist.');
        }

        return [sprintf(
            '#EXT-X-IMAGE-STREAM-INF:BANDWIDTH=%d,RESOLUTION=%dx%d,CODECS="%s",URI="%s"',
            $this->thumbnailBandwidth($thumbnails),
            $thumbnails->width * $thumbnails->columns,
            $thumbnails->height * $thumbnails->rows,
            $thumbnails->extension() === 'webp' ? 'webp' : 'jpeg',
            $thumbnailUrl(),
        )];
    }

    /**
     * An #EXT-X-STREAM-INF line with the variant's bandwidth, resolution, frame rate and codecs.
     */
    protected function streamInf(int $variant, ?string $codecs, ?string $audioGroup = null, ?string $subtitleGroup = null): string
    {
        $video = $this->probe($variant)->videoStream();

        $attributes = array_filter([
            'BANDWIDTH' => (string) $this->variantBandwidth($variant),
            'RESOLUTION' => $video?->width !== null && $video->height !== null ? "{$video->width}x{$video->height}" : null,
            'FRAME-RATE' => $video?->frameRate !== null ? number_format($video->frameRate, 3, '.', '') : null,
            'CODECS' => $codecs !== null ? "\"{$codecs}\"" : null,
            'AUDIO' => $audioGroup !== null ? "\"{$audioGroup}\"" : null,
            'SUBTITLES' => $subtitleGroup !== null ? "\"{$subtitleGroup}\"" : null,
        ]);

        return '#EXT-X-STREAM-INF:'.implode(',', array_map(fn (string $key, string $value): string => "{$key}={$value}", array_keys($attributes), $attributes));
    }

    /**
     * An #EXT-X-I-FRAME-STREAM-INF line for the I-frame playlist of a video variant.
     */
    protected function iFrameStreamInf(int $variant, string $url): string
    {
        $video = $this->probe($variant)->videoStream();

        $attributes = array_filter([
            'BANDWIDTH' => (string) $this->iFrameBandwidth($variant),
            'RESOLUTION' => $video?->width !== null && $video->height !== null ? "{$video->width}x{$video->height}" : null,
            'CODECS' => $video !== null ? '"'.Codecs::video($video).'"' : null,
            'URI' => "\"{$url}\"",
        ]);

        return '#EXT-X-I-FRAME-STREAM-INF:'.implode(',', array_map(fn (string $key, string $value): string => "{$key}={$value}", array_keys($attributes), $attributes));
    }
}
