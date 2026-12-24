<?php

declare(strict_types=1);

namespace Foxws\Media\Delivery\Concerns;

use Foxws\Media\Delivery\Codecs;
use Foxws\Media\Delivery\DirectStream;
use Foxws\Media\Delivery\FragmentedMp4;
use Foxws\Media\Delivery\Marker;
use Foxws\Media\Delivery\Segment;
use Foxws\Media\Delivery\Subtitle;
use Foxws\Media\Delivery\Track;
use Foxws\Media\Exceptions\SegmentNotFoundException;
use Foxws\Media\FFMpeg\ThumbnailsResult;
use Foxws\Media\Probe\AudioStream;
use Foxws\Media\Probe\VideoStream;
use InvalidArgumentException;

/**
 * Builds the DASH manifest of a direct stream.
 *
 * @mixin DirectStream
 */
trait BuildsDashManifest
{
    /**
     * A static DASH manifest with fragmented MP4 segments: one video representation per file with video,
     * and the audio of the first file with audio. Every segment is listed, so each URL can be signed.
     *
     * @param  callable(int, Track, int): string  $initUrl  Receives the variant's index, the track and its stream, and returns the URL of the initialization segment.
     * @param  callable(Segment, int, Track, int): string  $segmentUrl  Receives the segment, the variant's index, the track and its stream, and returns its URL.
     * @param  (callable(int): string)|null  $subtitleUrl  Receives a subtitle track's index and returns the URL of its WebVTT file. Required with subtitles.
     * @param  (callable(int): string)|null  $thumbnailUrl  Receives a sprite sheet's index and returns its URL. Required with thumbnails.
     *
     * @throws InvalidArgumentException
     */
    public function dashManifest(callable $initUrl, callable $segmentUrl, ?callable $subtitleUrl = null, ?callable $thumbnailUrl = null): string
    {
        $this->ensureOneKey();

        if ($this->subtitles() !== [] && $subtitleUrl === null) {
            throw new InvalidArgumentException('Streams with subtitles need the URLs of their WebVTT files.');
        }

        $duration = $this->duration();
        $sets = [];

        if (($videos = $this->videoVariants()) !== []) {
            foreach ([...$videos, ...$this->renditionVariants()] as $variant) {
                $this->ensureEncryptable($variant, Track::Video);
            }

            $representations = array_map(fn (int $variant): string => $this->representation($variant, Track::Video, $initUrl, $segmentUrl), [...$videos, ...$this->renditionVariants()]);

            $sets[] = implode("\n", ['    <AdaptationSet id="0" contentType="video" mimeType="video/mp4" startWithSAP="1">', ...$this->contentProtection(), ...$representations, '    </AdaptationSet>']);
        }

        $trickSet = null;

        if ($this->trickPlay && $videos !== []) {
            $representations = array_map(fn (int $variant): string => $this->representation($variant, Track::IFrames, $initUrl, $segmentUrl), $videos);

            $trickSet = implode("\n", [
                '    <AdaptationSet id="{id}" contentType="video" mimeType="video/mp4" startWithSAP="1">',
                '      <EssentialProperty schemeIdUri="http://dashif.org/guidelines/trickmode" value="0"/>',
                ...$this->contentProtection(),
                ...$representations,
                '    </AdaptationSet>',
            ]);
        }

        if (($audio = $this->audioVariant()) !== null) {
            $streams = $this->audioStreams($audio);
            $labels = count($streams) > 1 ? $this->audioLabels($streams) : [];
            $default = $this->defaultAudioStream($audio);

            foreach ($streams as $position => $stream) {
                $this->ensureEncryptable($audio, Track::Audio, $position);

                $lang = $stream->language !== null && $stream->language !== 'und' ? ' lang="'.$this->xml($stream->language).'"' : '';

                $sets[] = implode("\n", [
                    '    <AdaptationSet id="'.($position + 1).'" contentType="audio" mimeType="audio/mp4"'.$lang.' startWithSAP="1">',
                    ...(isset($labels[$position]) ? ['      <Label>'.$this->xml($labels[$position]).'</Label>', '      <Role schemeIdUri="urn:mpeg:dash:role:2011" value="'.($position === $default ? 'main' : 'alternate').'"/>'] : []),
                    ...$this->contentProtection(),
                    $this->representation($audio, Track::Audio, $initUrl, $segmentUrl, $position),
                    '    </AdaptationSet>',
                ]);
            }
        }

        // Video is set 0 and audio starts at 1, so the ids of the other sets follow the audio sets.
        $offset = 1 + max(1, $audio !== null ? count($this->audioStreams($audio)) : 0);

        // Text sets point straight at the WebVTT file, without SegmentBase, which players load as one segment.
        foreach ($this->subtitles() as $index => $subtitle) {
            $sets[] = implode("\n", [
                '    <AdaptationSet id="'.($offset + $index).'" contentType="text" mimeType="text/vtt"'.($subtitle->language !== null && $subtitle->language !== 'und' ? ' lang="'.$this->xml($subtitle->language).'"' : '').'>',
                '      <Label>'.$this->xml($subtitle->label).'</Label>',
                '      <Role schemeIdUri="urn:mpeg:dash:role:2011" value="subtitle"/>',
                '      <Representation id="text-'.$index.'" bandwidth="256">',
                '        <BaseURL>'.$this->xml($subtitleUrl !== null ? $subtitleUrl($index) : '').'</BaseURL>',
                '      </Representation>',
                '    </AdaptationSet>',
            ]);
        }

        if (($thumbnails = $this->thumbnails()) !== null) {
            $sets[] = $this->thumbnailAdaptationSet(
                $thumbnails,
                $offset + count($this->subtitles()),
                $thumbnailUrl ?? throw new InvalidArgumentException('Streams with thumbnails need the URLs of their sprite sheets.'),
            );
        }

        if ($trickSet !== null) {
            $sets[] = str_replace('{id}', (string) ($offset + count($this->subtitles()) + ($this->thumbnails() !== null ? 1 : 0)), $trickSet);
        }

        return implode("\n", [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<MPD xmlns="urn:mpeg:dash:schema:mpd:2011"'.($this->keys !== null ? ' xmlns:cenc="urn:mpeg:cenc:2013" xmlns:dashif="https://dashif.org/CPS"' : '').' profiles="urn:mpeg:dash:profile:isoff-main:2011" type="static" mediaPresentationDuration="'.$this->isoDuration($duration).'" minBufferTime="'.$this->isoDuration($this->targetDuration()).'">',
            '  <Period id="0" start="PT0S">',
            ...$this->eventStreams(),
            ...$sets,
            '  </Period>',
            '</MPD>',
        ])."\n";
    }

    /**
     * One EventStream per marker class, with the times in milliseconds from the start of the Period.
     *
     * @return list<string>
     */
    protected function eventStreams(): array
    {
        $classes = [];

        foreach ($this->markers() as $index => $marker) {
            $duration = $marker->duration() !== null ? ' duration="'.(int) round($marker->duration() * 1000).'"' : '';
            $event = '      <Event id="'.$index.'" presentationTime="'.(int) round($marker->start * 1000).'"'.$duration;

            $classes[$marker->class][] = $marker->title !== null ? $event.'>'.$this->xml($marker->title).'</Event>' : $event.'/>';
        }

        $lines = [];

        foreach ($classes as $class => $events) {
            $lines[] = '    <EventStream schemeIdUri="'.Marker::SCHEME.'" value="'.$this->xml((string) $class).'" timescale="1000">';
            $lines = [...$lines, ...$events];
            $lines[] = '    </EventStream>';
        }

        return $lines;
    }

    /**
     * A DASH image adaptation set with the DASH-IF thumbnail tile property, listing every sheet.
     *
     * @param  callable(int): string  $thumbnailUrl
     */
    protected function thumbnailAdaptationSet(ThumbnailsResult $thumbnails, int $id, callable $thumbnailUrl): string
    {
        $timeline = [];
        $start = 0;

        foreach (array_keys($thumbnails->sprites) as $sheet) {
            $duration = (int) round($thumbnails->sheetDuration($sheet) * 1000);
            $last = array_key_last($timeline);

            if ($last !== null && $timeline[$last]['d'] === $duration) {
                $timeline[$last]['r']++;
            } else {
                $timeline[] = ['t' => $start, 'd' => $duration, 'r' => 0];
            }

            $start += $duration;
        }

        return implode("\n", [
            '    <AdaptationSet id="'.$id.'" contentType="image" mimeType="'.$this->imageType($thumbnails).'">',
            '      <Representation id="thumbnails" bandwidth="'.$this->thumbnailBandwidth($thumbnails).'" width="'.($thumbnails->width * $thumbnails->columns).'" height="'.($thumbnails->height * $thumbnails->rows).'">',
            '        <EssentialProperty schemeIdUri="http://dashif.org/thumbnail_tile" value="'.$thumbnails->columns.'x'.$thumbnails->rows.'"/>',
            '        <SegmentList timescale="1000">',
            '          <SegmentTimeline>',
            ...array_map(fn (array $s): string => '            <S t="'.$s['t'].'" d="'.$s['d'].'"'.($s['r'] > 0 ? ' r="'.$s['r'].'"' : '').'/>', $timeline),
            '          </SegmentTimeline>',
            ...array_map(fn (int $sheet): string => '          <SegmentURL media="'.$this->xml($thumbnailUrl($sheet)).'"/>', array_keys($thumbnails->sprites)),
            '        </SegmentList>',
            '      </Representation>',
            '    </AdaptationSet>',
        ]);
    }

    /**
     * The ContentProtection descriptors of an encrypted adaptation set: Common Encryption with the key
     * ID, and ClearKey with the license URL when there is one. Without it, players need the key in
     * their ClearKey configuration.
     *
     * @return list<string>
     */
    protected function contentProtection(): array
    {
        if ($this->keys === null) {
            return [];
        }

        $clearKey = '      <ContentProtection schemeIdUri="urn:uuid:e2719d58-a985-b3c9-781a-b030af78d30e" value="ClearKey1.0"';

        return [
            '      <ContentProtection schemeIdUri="urn:mpeg:dash:mp4protection:2011" value="cenc" cenc:default_KID="'.$this->key()->keyIdUuid().'"/>',
            ...($this->licenseUrl !== null
                ? [$clearKey.'>', '        <dashif:Laurl>'.$this->xml(($this->licenseUrl)()).'</dashif:Laurl>', '      </ContentProtection>']
                : [$clearKey.'/>']),
        ];
    }

    /**
     * A DASH representation of a track, with its segments listed on a millisecond timeline.
     *
     * @param  callable(int, Track, int): string  $initUrl
     * @param  callable(Segment, int, Track, int): string  $segmentUrl
     */
    protected function representation(int $variant, Track $track, callable $initUrl, callable $segmentUrl, int $stream = 0): string
    {
        $probe = $this->probe($variant);
        $probed = (($track->isVideo() ? $probe->videoStreams() : $probe->audioStreams())[$stream] ?? null) ?? throw SegmentNotFoundException::forTrack($variant, $track->name($stream));
        $codecs = $track->isVideo() ? Codecs::video($probed) : Codecs::audio($probed);
        $segments = $this->segments($variant);
        $offset = FragmentedMp4::TIMESTAMP_OFFSET * 1000;

        $attributes = array_filter([
            'id' => "{$track->name($stream)}-{$variant}",
            'codecs' => $codecs,
            'bandwidth' => (string) match ($track) {
                Track::Audio => $probed->bitRate ?? 128000,
                Track::IFrames => $this->iFrameBandwidth($variant),
                Track::Video => $this->variantBandwidth($variant),
            },
            'width' => $probed instanceof VideoStream && $probed->width !== null ? (string) $probed->width : null,
            'height' => $probed instanceof VideoStream && $probed->height !== null ? (string) $probed->height : null,
            'frameRate' => $track === Track::Video && $probed instanceof VideoStream && preg_match('#^[1-9]\d*(/[1-9]\d*)?$#', (string) $probed->get('avg_frame_rate')) === 1 ? (string) $probed->get('avg_frame_rate') : null,
            'audioSamplingRate' => $probed instanceof AudioStream && $probed->sampleRate !== null ? (string) $probed->sampleRate : null,
            'maxPlayoutRate' => $track === Track::IFrames ? (string) $this->iFramePlayoutRate() : null,
            'codingDependency' => $track === Track::IFrames ? 'false' : null,
        ]);

        $timeline = [];

        foreach ($segments as $segment) {
            $start = (int) round($segment->start * 1000);
            $duration = (int) round($segment->end() * 1000) - $start;
            $last = array_key_last($timeline);

            if ($last !== null && $timeline[$last]['d'] === $duration) {
                $timeline[$last]['r']++;
            } else {
                $timeline[] = ['t' => $start + $offset, 'd' => $duration, 'r' => 0];
            }
        }

        $lines = [
            '      <Representation '.implode(' ', array_map(fn (string $key, string $value): string => "{$key}=\"{$this->xml($value)}\"", array_keys($attributes), $attributes)).'>',
            '        <SegmentList timescale="1000" presentationTimeOffset="'.$offset.'">',
            '          <Initialization sourceURL="'.$this->xml($initUrl($variant, $track, $stream)).'"/>',
            '          <SegmentTimeline>',
            ...array_map(fn (array $s): string => '            <S t="'.$s['t'].'" d="'.$s['d'].'"'.($s['r'] > 0 ? ' r="'.$s['r'].'"' : '').'/>', $timeline),
            '          </SegmentTimeline>',
            ...array_map(fn (Segment $segment): string => '          <SegmentURL media="'.$this->xml($segmentUrl($segment, $variant, $track, $stream)).'"/>', $segments),
            '        </SegmentList>',
            '      </Representation>',
        ];

        return implode("\n", $lines);
    }

    /**
     * The playback rate the I-frames are meant for: showing one per second, with one per segment.
     */
    protected function iFramePlayoutRate(): int
    {
        return max(1, (int) round($this->targetDuration()));
    }

    protected function isoDuration(float $seconds): string
    {
        return 'PT'.number_format($seconds, 3, '.', '').'S';
    }

    protected function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
    }
}
