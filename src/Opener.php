<?php

declare(strict_types=1);

namespace Foxws\Media;

use Foxws\Media\Delivery\DirectStream;
use Foxws\Media\Delivery\IndexStore;
use Foxws\Media\Delivery\KeyframeIndex;
use Foxws\Media\Delivery\KeyframeIndexer;
use Foxws\Media\Delivery\Playability;
use Foxws\Media\Delivery\Segment;
use Foxws\Media\Encoding\Format;
use Foxws\Media\Encoding\HardwareAcceleration;
use Foxws\Media\Encoding\Ladder;
use Foxws\Media\Encoding\VideoCodec;
use Foxws\Media\Exceptions\InvalidMediaException;
use Foxws\Media\Exceptions\MediaNotFoundException;
use Foxws\Media\FFMpeg\Clip;
use Foxws\Media\FFMpeg\FFMpegBuilder;
use Foxws\Media\FFMpeg\LoudnessMeter;
use Foxws\Media\FFMpeg\Output;
use Foxws\Media\FFMpeg\Scene;
use Foxws\Media\FFMpeg\SceneDetector;
use Foxws\Media\FFMpeg\Thumbnails;
use Foxws\Media\Filesystem\Disk;
use Foxws\Media\Filesystem\Media;
use Foxws\Media\Filesystem\TemporaryDirectories;
use Foxws\Media\Filters\Custom;
use Foxws\Media\Filters\LoudnessMeasurement;
use Foxws\Media\Filters\Scale;
use Foxws\Media\Http\DynamicDASHManifest;
use Foxws\Media\Http\DynamicHLSPlaylist;
use Foxws\Media\Packaging\PackagingBuilder;
use Foxws\Media\Probe\Probe;
use Foxws\Media\Probe\Prober;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;

/**
 * One or more opened media files on a disk. Packages add their own tools with macros, e.g.
 * Opener::macro('encoder', fn () => new EncoderBuilder($this)).
 */
class Opener
{
    use Macroable;

    /** @var array<string, Media> */
    protected array $media = [];

    /** @var array<string, Probe> */
    protected array $probes = [];

    /** @var array<string, list<Scene>> */
    protected array $scenes = [];

    /** @var array<string, LoudnessMeasurement> */
    protected array $loudness = [];

    /** @var array<string, KeyframeIndex> */
    protected array $keyframes = [];

    protected bool $rememberProbes = false;

    public function __construct(
        protected Disk $disk,
        protected TemporaryDirectories $directories,
        protected Prober $prober,
    ) {}

    public function fromDisk(Disk|Filesystem|string $disk): static
    {
        $this->disk = Disk::make($disk);

        return $this;
    }

    /**
     * @param  string|list<string>  ...$paths
     */
    public function open(string|array ...$paths): static
    {
        foreach (array_merge(...array_map(fn (string|array $path): array => (array) $path, $paths)) as $path) {
            $this->media[$path] = $this->makeMedia($this->disk, $path);
        }

        return $this;
    }

    /**
     * A file on any disk, set up like the opened files, e.g. a watermark image or a subtitle file.
     */
    public function makeMedia(Disk $disk, string $path): Media
    {
        return new Media($disk, $path, $this->directories);
    }

    /**
     * The disk media is opened from.
     */
    public function disk(): Disk
    {
        return $this->disk;
    }

    /**
     * @return list<string>
     */
    public function paths(): array
    {
        return array_keys($this->media);
    }

    /**
     * @return list<Media>
     *
     * @throws MediaNotFoundException
     */
    public function media(): array
    {
        return $this->media !== [] ? array_values($this->media) : throw MediaNotFoundException::noPaths();
    }

    /**
     * An opened file (the first one by default).
     *
     * @throws MediaNotFoundException
     */
    public function mediaFor(?string $path = null): Media
    {
        return $path !== null
            ? ($this->media[$path] ?? throw MediaNotFoundException::unreadable($path))
            : $this->media()[0];
    }

    /**
     * Probe an opened file (the first one by default). Results are cached on this opener, and in
     * the media.delivery.index_store per file version after rememberProbes().
     *
     * @throws MediaNotFoundException
     */
    public function probe(?string $path = null): Probe
    {
        $media = $this->mediaFor($path);

        return $this->probes[$media->path()] ??= $this->rememberProbes ? $this->rememberedProbe($media) : $this->prober->probe($media);
    }

    /**
     * Keep probes in the media.delivery.index_store per file version, like keyframe indexes, so
     * later requests for the same files don't run ffprobe again. stream() turns this on.
     */
    public function rememberProbes(bool $remember = true): static
    {
        $this->rememberProbes = $remember;

        return $this;
    }

    /**
     * Probe every opened file, keyed by path.
     *
     * @return array<string, Probe>
     */
    public function probeAll(): array
    {
        $probes = [];

        foreach ($this->paths() as $path) {
            $probes[$path] = $this->probe($path);
        }

        return $probes;
    }

    /**
     * Build an ffmpeg command with the opened files as inputs.
     */
    public function ffmpeg(): FFMpegBuilder
    {
        return app(FFMpegBuilder::class, ['opener' => $this]);
    }

    /**
     * Encode the (first) opened file into every rendition of the ladder that fits its size, in one
     * ffmpeg run with an output per rendition, e.g. ladder(Ladder::standard())->toDisk('renditions')->save().
     * The output paths replace {height} and {bitrate} in the pattern. A ladder aligned to the source
     * gets keyframes where the source's segments start, from its keyframe index. Sources the GPU
     * can't decode are decoded on the CPU and uploaded to it.
     *
     * @throws InvalidMediaException
     */
    public function ladder(Ladder $ladder, string $path = '{height}p.mp4'): FFMpegBuilder
    {
        $probe = $this->probe();
        $source = $probe->videoStream() ?? throw InvalidMediaException::noVideo($this->mediaFor()->path());
        $hardware = $ladder->acceleration()->orCpu();
        $ladder = $ladder->hardware($hardware)->hardwareDecoding($ladder->hardwareDecoding && $hardware->canDecode($this->mediaFor(), $source));

        if ($ladder->alignToSource) {
            $start = (float) $probe->format()->get('start_time', 0);
            $ladder = $ladder->keyframesAt(array_map(fn (Segment $segment): float => $segment->start - $start, $this->keyframes()->segments($ladder->interval())));
        }

        $builder = $this->ffmpeg()->addInputArgs($ladder->inputArguments());

        foreach ($ladder->for($source) as $rendition) {
            $builder->addOutput(
                strtr($path, ['{height}' => (string) $rendition->height, '{bitrate}' => (string) $rendition->bitrate]),
                fn (Output $output): Output => $output
                    ->map('0:v:0', '0:a:0?')
                    ->addFilter($ladder->scale($rendition, $source))
                    ->inFormat($ladder->format($rendition)),
            );
        }

        return $builder;
    }

    /**
     * Whether browsers can play an opened file (the first one by default) through a direct stream,
     * by the codecs in media.playback.
     */
    public function playability(?string $path = null): Playability
    {
        return new Playability($this->probe($path));
    }

    /**
     * Copy the (first) opened file with every stream browsers can't play re-encoded, see
     * playability(), on the CPU when media.playback.hardware's GPU can't be opened. Text subtitles are kept in containers other than MP4 and MOV, which can't
     * carry them as they are, so an MKV output keeps every stream. Audio only writes just the
     * audio streams, to stream next to the untouched file with tracksFrom(), when its video plays.
     *
     * @throws InvalidMediaException
     */
    public function makePlayable(string $path, bool $audioOnly = false): FFMpegBuilder
    {
        $playability = $this->playability();

        if ($audioOnly && $playability->needsVideoEncoding()) {
            throw InvalidMediaException::videoNotPlayable($this->mediaFor()->path());
        }

        $subtitles = ! $audioOnly && ! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['mp4', 'm4v', 'mov'], true);
        $maps = $audioOnly ? ['0:a'] : ['0:V:0?', '0:a?', ...($subtitles ? ['0:s?'] : [])];
        $hardware = ! $audioOnly && $playability->needsVideoEncoding() ? $playability->hardware()->orCpu() : HardwareAcceleration::None;
        $upload = $hardware->upload();

        return $this->ffmpeg()
            ->addInputArgs($hardware->uploadArguments())
            ->addOutput($path, fn (Output $output): Output => $output
                ->map(...$maps)
                ->addFilter(...($upload !== null ? [$upload] : []))
                ->inFormat($playability->format($audioOnly, $hardware)));
    }

    /**
     * The keyframes of an opened file (the first one by default), cached on this opener and in
     * the media.delivery.index_store per file version, to split it into copyable segments.
     */
    public function keyframes(?string $path = null): KeyframeIndex
    {
        $media = $this->mediaFor($path);
        $probe = $this->probe($media->path());

        return $this->keyframes[$media->path()] ??= KeyframeIndexer::make()->index($media, $probe->duration(), $probe->hasVideo());
    }

    /**
     * Stream the opened files as HLS straight from where they're stored, packaging each segment
     * when it's first requested. Every opened file is one variant, e.g. renditions of one video.
     */
    public function stream(): DirectStream
    {
        return app(DirectStream::class, ['opener' => $this->rememberProbes()]);
    }

    protected function rememberedProbe(Media $media): Probe
    {
        return Probe::fromArray(app(IndexStore::class)->remember($media, 'probe', fn (): array => $this->prober->probe($media)->raw));
    }

    /**
     * Find the scenes of an opened video (the first one by default), split where the
     * picture changes by at least the threshold (0-1). Results are cached on this opener.
     *
     * @return list<Scene>
     */
    public function scenes(float $threshold = 0.3, ?string $path = null): array
    {
        $media = $this->mediaFor($path);

        return $this->scenes[$media->path().'@'.$threshold] ??= SceneDetector::make()->detect(
            $media,
            $this->probe($media->path())->duration(),
            $threshold,
        );
    }

    /**
     * Measure the loudness of an audio stream of an opened file (the first one by default), the first
     * pass of two-pass normalisation: pass it to Loudnorm::withMeasurement() for the second.
     * It measures the whole stream, so measure the clip itself when only part is exported.
     * Results are cached on this opener.
     *
     * @param  int  $audioStream  The position of the audio stream among the audio streams, from 0.
     */
    public function loudness(int $audioStream = 0, ?string $path = null): LoudnessMeasurement
    {
        $media = $this->mediaFor($path);

        return $this->loudness[$media->path().'@'.$audioStream] ??= LoudnessMeter::make()->measure($media, $audioStream);
    }

    /**
     * Package the opened, already-encoded files into DASH and HLS.
     */
    public function package(): PackagingBuilder
    {
        return app(PackagingBuilder::class, ['opener' => $this]);
    }

    /**
     * Package the video and audio of every opened file into an HLS playlist (master.m3u8).
     */
    public function exportAsHLS(string $playlist = 'master.m3u8'): PackagingBuilder
    {
        return $this->package()->addStreamsFrom()->withHlsPlaylist($playlist)->forVod();
    }

    /**
     * Package the video and audio of every opened file into a DASH manifest (manifest.mpd).
     */
    public function exportAsDASH(string $manifest = 'manifest.mpd'): PackagingBuilder
    {
        return $this->package()->addStreamsFrom()->withDashManifest($manifest)->forVod();
    }

    /**
     * Package the video and audio of every opened file into both HLS and DASH, from the same segments.
     */
    public function exportAsStreams(string $playlist = 'master.m3u8', string $manifest = 'manifest.mpd'): PackagingBuilder
    {
        return $this->package()->addStreamsFrom()->withHlsPlaylist($playlist)->withDashManifest($manifest)->forVod();
    }

    /**
     * Rewrite the opened HLS playlist (the first opened path) per request, e.g. to sign its URIs.
     */
    public function hlsPlaylist(): DynamicHLSPlaylist
    {
        return new DynamicHLSPlaylist($this->disk)->open($this->mediaFor()->path());
    }

    /**
     * Rewrite the opened DASH manifest (the first opened path) per request, e.g. to sign its URIs.
     */
    public function dashManifest(): DynamicDASHManifest
    {
        return new DynamicDASHManifest($this->disk)->open($this->mediaFor()->path());
    }

    /**
     * A short, silent, looping preview of the (first) opened video, e.g. to play when hovering its
     * thumbnail: evenly spaced moments, or the given clips or scenes, joined into an animated WebP,
     * or a GIF with Format::gif(). Save it like any export: preview()->toDisk('previews')->save('1.webp').
     *
     * @param  int|list<Clip|Scene>  $clips  How many evenly spaced moments, or the clips or scenes to show.
     * @param  float  $duration  Seconds of each moment, and the most of each scene.
     *
     * @throws InvalidArgumentException
     * @throws InvalidMediaException
     */
    public function preview(int|array $clips = 6, float $duration = 1.0, int $width = 480, float $fps = 12, ?Format $format = null): FFMpegBuilder
    {
        if ($duration <= 0 || $width < 2 || $fps <= 0) {
            throw new InvalidArgumentException('A preview needs a positive duration, width and frame rate.');
        }

        $format ??= Format::webp();

        $cuts = is_int($clips)
            ? $this->previewMoments($clips, $duration)
            : array_map(fn (Clip|Scene $clip): Clip => $clip instanceof Scene ? $clip->toClip($duration) : $clip, $clips);

        return $this->ffmpeg()
            ->clips($cuts, fps: $fps)
            ->addFilter(Scale::to($width))
            ->when($format->videoCodec === VideoCodec::Gif, fn (FFMpegBuilder $builder): FFMpegBuilder => $builder->addFilter(Custom::video(
                'split[palette_input][palette_frames];[palette_input]palettegen=stats_mode=diff[palette];[palette_frames][palette]paletteuse=dither=bayer:bayer_scale=5',
            )))
            ->inFormat($format);
    }

    /**
     * Evenly spaced clips of the (first) opened video, each in the middle of an equal part of it,
     * fewer when the video is too short for them all.
     *
     * @return list<Clip>
     *
     * @throws InvalidArgumentException
     * @throws InvalidMediaException
     */
    protected function previewMoments(int $count, float $duration): array
    {
        if ($count < 1) {
            throw new InvalidArgumentException("A preview needs at least one moment, not [{$count}].");
        }

        $length = $this->probe()->duration();

        if ($length <= 0) {
            throw InvalidMediaException::unknownDuration($this->mediaFor()->path());
        }

        $duration = min($duration, $length);
        $count = max(1, min($count, (int) floor($length / $duration)));
        $part = $length / $count;

        return array_map(function (int $index) use ($part, $duration, $length): Clip {
            $from = min(max(0.0, $part * ($index + 0.5) - $duration / 2), $length - $duration);

            return Clip::make(round($from, 3), round($from + $duration, 3));
        }, range(0, $count - 1));
    }

    /**
     * Sample the first opened video into thumbnail sprite sheets with a WebVTT file.
     */
    public function thumbnails(): Thumbnails
    {
        return new Thumbnails($this);
    }

    /**
     * Delete local copies made of files on remote disks.
     */
    public function cleanupTemporaryFiles(): void
    {
        foreach ($this->media as $media) {
            $media->cleanup();
        }
    }
}
