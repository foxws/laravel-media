<?php

declare(strict_types=1);

namespace Foxws\Media\Delivery\Concerns;

use Foxws\Media\Delivery\CommonEncryption;
use Foxws\Media\Delivery\DirectStream;
use Foxws\Media\Delivery\EncodedRendition;
use Foxws\Media\Delivery\FragmentedMp4;
use Foxws\Media\Delivery\LookAheadStrategy;
use Foxws\Media\Delivery\PackageSegments;
use Foxws\Media\Delivery\Segment;
use Foxws\Media\Delivery\Subtitle;
use Foxws\Media\Delivery\Track;
use Foxws\Media\Encoding\Ladder;
use Foxws\Media\Encoding\Rendition;
use Foxws\Media\Encryption\EncryptionKey;
use Foxws\Media\Exceptions\InvalidMediaException;
use Foxws\Media\Exceptions\SegmentNotFoundException;
use Foxws\Media\Exceptions\SegmentNotReadyException;
use Foxws\Media\Executables\Executable;
use Foxws\Media\Filesystem\Disk;
use Foxws\Media\Filesystem\Media;
use Foxws\Media\Filters\Number;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Packages the segments of a direct stream when they are first requested, or ahead of that, and keeps them and their encrypted copies on the cache disk.
 *
 * @mixin DirectStream
 */
trait PackagesSegments
{
    /**
     * The path of a segment on the cache disk, packaging it first if it isn't cached yet: MPEG-TS
     * with video and audio, or fragmented MP4 with one track. Packaging runs under a lock, so
     * concurrent requests for the same segment package it once. Requests for a rendition stop waiting
     * after media.delivery.rendition_lock_wait seconds, and other requests after lock_timeout.
     *
     * @throws SegmentNotFoundException
     * @throws SegmentNotReadyException
     * @throws InvalidMediaException
     */
    public function segment(int $variant, int $index, ?Track $track = null, int $stream = 0): string
    {
        $path = $this->segmentPathFor($variant, $index, $track, $stream);

        if ($this->cacheDisk()->exists($path)) {
            return $path;
        }

        return $this->packageSegment($variant, $index, $track, $stream, $path, $path);
    }

    /**
     * Package a segment under its lock, unless the file that's needed from it got written meanwhile.
     *
     * @param  string  $needed  The segment's own path, or that of the initialization segment written with it.
     *
     * @throws SegmentNotFoundException
     * @throws SegmentNotReadyException
     * @throws InvalidMediaException
     */
    protected function packageSegment(int $variant, int $index, ?Track $track, int $stream, string $path, string $needed): string
    {
        $media = $this->media($variant);
        $rendition = $this->rendition($variant);
        $segment = $this->segments($variant)[$index];

        if ($track !== null) {
            $this->ensureTrack($variant, $track, $stream);
        }

        if ($rendition === null) {
            $this->ensureStreamable($media, $track, $stream);
        }

        $timeout = Config::integer('media.delivery.lock_timeout', 120);
        $wait = Config::get('media.delivery.rendition_lock_wait');

        try {
            return Cache::lock("media:segment:{$path}", $timeout)
                ->block($rendition !== null && is_numeric($wait) ? (int) $wait : $timeout, function () use ($media, $segment, $path, $needed, $track, $stream, $rendition): string {
                    // Another request may have packaged it while this one waited for the lock.
                    if (! $this->cacheDisk()->exists($needed)) {
                        $track !== null ? $this->packageFragment($media, $segment, $track, $stream, $path, $rendition) : $this->package($media, $segment, $path);
                    }

                    return $path;
                });
        } catch (LockTimeoutException) {
            throw SegmentNotReadyException::for($variant, $index);
        }
    }

    /**
     * Where a segment is cached, whether it's packaged yet or not.
     *
     * @throws SegmentNotFoundException
     */
    protected function segmentPathFor(int $variant, int $index, ?Track $track = null, int $stream = 0): string
    {
        $rendition = $this->rendition($variant);
        $segment = $this->segments($variant)[$index] ?? throw SegmentNotFoundException::for($variant, $index);

        if ($rendition !== null && ($track !== Track::Video || $stream !== 0)) {
            throw SegmentNotFoundException::forTrack($variant, $track?->name($stream) ?? 'ts');
        }

        $this->ensureSelected($variant, $track, $stream);

        return $this->segmentPath($this->media($variant), $segment, $track, $stream, $rendition);
    }

    /**
     * The path of a track's initialization segment on the cache disk. It's written with every
     * segment of the track, so the first segment is packaged when it isn't cached yet.
     *
     * @throws SegmentNotFoundException
     * @throws InvalidMediaException
     */
    public function initSegment(int $variant, Track $track, int $stream = 0): string
    {
        $this->ensureSelected($variant, $track, $stream);

        $media = $this->media($variant);
        $path = $this->initPath($media, $track, $stream, $this->rendition($variant));

        if (! $this->cacheDisk()->exists($path)) {
            // Not segment(), which stops at a cached segment 0, while its init segment can be gone.
            $this->packageSegment($variant, 0, $track, $stream, $this->segmentPathFor($variant, 0, $track, $stream), $path);
        }

        return $path;
    }

    /**
     * A response for a track's initialization segment, served like segmentResponse().
     *
     * @throws SegmentNotFoundException
     * @throws InvalidMediaException
     */
    public function initSegmentResponse(int $variant, Track $track, int $stream = 0): Response
    {
        $path = $this->keys !== null ? $this->encryptedInitSegment($variant, $track, $stream) : $this->initSegment($variant, $track, $stream);

        $this->packageAhead($variant, 1, $track, $stream);

        return $this->fileResponse($path, $track->contentType(), encrypted: $this->keys !== null);
    }

    /**
     * The bytes of a track's initialization segment, marked as encrypted when the stream is.
     *
     * @throws SegmentNotFoundException
     * @throws InvalidMediaException
     */
    public function initSegmentContents(int $variant, Track $track, int $stream = 0): string
    {
        $path = $this->keys !== null ? $this->encryptedInitSegment($variant, $track, $stream) : $this->initSegment($variant, $track, $stream);

        return (string) $this->cacheDisk()->get($path);
    }

    /**
     * A response for a segment: a redirect to a temporary URL when the cache disk provides them
     * (e.g. S3), otherwise the file itself. Encrypted streams always respond with the segment,
     * encrypted with the key of its rotation period, or with Common Encryption when fragmented.
     *
     * @throws SegmentNotFoundException
     * @throws InvalidMediaException
     */
    public function segmentResponse(int $variant, int $index, ?Track $track = null, int $stream = 0): Response
    {
        $path = $this->keys !== null ? $this->encryptedSegment($variant, $index, $track, $stream) : $this->segment($variant, $index, $track, $stream);

        $this->packageAhead($variant, $index + 1, $track, $stream);

        return $this->fileResponse($path, $track?->contentType() ?? 'video/mp2t', encrypted: $this->keys !== null);
    }

    /**
     * The bytes of a segment, encrypted when the stream is: with AES-128 for MPEG-TS, or with Common
     * Encryption for a fragmented track.
     *
     * @throws SegmentNotFoundException
     * @throws InvalidMediaException
     */
    public function segmentContents(int $variant, int $index, ?Track $track = null, int $stream = 0): string
    {
        $path = $this->keys !== null ? $this->encryptedSegment($variant, $index, $track, $stream) : $this->segment($variant, $index, $track, $stream);

        return (string) $this->cacheDisk()->get($path);
    }

    /**
     * The path of a segment encrypted with its key on the cache disk, encrypting the cached segment
     * the first time: whole with AES-128 for MPEG-TS, or with Common Encryption for a fragmented
     * track. The result only depends on the segment and the key, so it's kept per key.
     *
     * @throws SegmentNotFoundException
     * @throws InvalidMediaException
     */
    protected function encryptedSegment(int $variant, int $index, ?Track $track = null, int $stream = 0): string
    {
        if ($track !== null) {
            $this->ensureOneKey();
            $this->ensureEncryptable($variant, $track, $stream);
        }

        $key = $track !== null ? $this->key() : $this->key($this->period($index));
        $path = $this->encryptedPath($this->segmentPathFor($variant, $index, $track, $stream), $key);

        if (! $this->cacheDisk()->exists($path)) {
            $content = (string) $this->cacheDisk()->get($this->segment($variant, $index, $track, $stream));

            $this->putCached($path, $track !== null
                ? CommonEncryption::segment((string) $this->cacheDisk()->get($this->initSegment($variant, $track, $stream)), $content, $key, "{$variant}|{$track->name($stream)}|{$index}")
                : $this->encrypt($content, $index));
        }

        return $path;
    }

    /**
     * The path of a track's initialization segment marked as encrypted, kept per key like the segments.
     *
     * @throws SegmentNotFoundException
     * @throws InvalidMediaException
     */
    protected function encryptedInitSegment(int $variant, Track $track, int $stream = 0): string
    {
        $this->ensureOneKey();
        $this->ensureSelected($variant, $track, $stream);
        $this->ensureEncryptable($variant, $track, $stream);

        $key = $this->key();
        $path = $this->encryptedPath($this->initPath($this->media($variant), $track, $stream, $this->rendition($variant)), $key);

        if (! $this->cacheDisk()->exists($path)) {
            $this->putCached($path, CommonEncryption::init((string) $this->cacheDisk()->get($this->initSegment($variant, $track, $stream)), $key));
        }

        return $path;
    }

    /**
     * Where the encrypted copy of a cached file is kept: next to it, in a directory named by a hash of
     * the key, which can't be turned back into the key. The hash includes a version of the encryption,
     * so copies made by an older one aren't served.
     */
    protected function encryptedPath(string $path, EncryptionKey $key): string
    {
        return dirname($path).'/encrypted-'.substr(hash('sha256', self::ENCRYPTION_VERSION."|{$key->key}|{$key->keyId}"), 0, 32).'/'.basename($path);
    }

    /**
     * Write a file to the cache disk through a temporary directory, so requests never read it half written.
     */
    protected function putCached(string $path, string $content): void
    {
        $directory = $this->directories->create();

        try {
            file_put_contents($directory->path(basename($path)), $content);

            $this->exporter->export($directory->path(), $this->cacheDisk(), dirname($path), move: true);
        } finally {
            $directory->delete();
        }
    }

    /**
     * Package the look-ahead number of segments from the given one that aren't cached yet, in a
     * queued PackageSegments job or after the response. Streams whose disks can't be named in a
     * job, or whose queue runs synchronously, use the response instead.
     *
     * @throws SegmentNotFoundException
     */
    public function packageAhead(int $variant, int $from, ?Track $track = null, int $stream = 0): void
    {
        $count = $this->lookAhead ?? Config::integer('media.delivery.look_ahead', 0);
        $strategy = $this->lookAheadStrategy ?? LookAheadStrategy::tryFrom((string) Config::get('media.delivery.look_ahead_via'));

        if ($count < 1 || $strategy === null) {
            return;
        }

        $media = $this->media($variant);
        $rendition = $this->rendition($variant);
        $missing = [];

        foreach (array_slice($this->segments($variant), max(0, $from), $count) as $segment) {
            if (! $this->cacheDisk()->exists($this->segmentPath($media, $segment, $track, $stream, $rendition))) {
                $missing[] = $segment->index;
            }
        }

        if ($missing === []) {
            return;
        }

        // A job per segment, so the overlapping windows of consecutive requests are queued once each.
        if ($strategy === LookAheadStrategy::Queue && $this->canQueue($media)) {
            $connection = Config::get('media.delivery.look_ahead_connection');
            $queue = Config::get('media.delivery.look_ahead_queue');

            foreach ($missing as $index) {
                // Not Bus::dispatch(), which doesn't take the lock of unique jobs.
                dispatch(
                    new PackageSegments($media->disk()->name(), $media->path(), [$index], $track, $this->targetDuration(), $this->cacheDisk()->name(), $stream, ...$this->renditionJob($variant))
                        ->onConnection(is_string($connection) ? $connection : null)
                        ->onQueue(is_string($queue) ? $queue : null),
                );
            }

            return;
        }

        defer(function () use ($variant, $missing, $track, $stream): void {
            foreach ($missing as $index) {
                try {
                    $this->segment($variant, $index, $track, $stream);
                } catch (Throwable $exception) {
                    report($exception);

                    return;
                }
            }
        });
    }

    /**
     * Package the first look-ahead segments of every track in the DASH manifest, so playback can
     * start from the cache.
     *
     * @throws SegmentNotFoundException
     */
    public function packageStart(): void
    {
        foreach ($this->videoVariants() as $variant) {
            $this->packageAhead($variant, 0, Track::Video);
        }

        if (($audio = $this->audioVariant()) !== null) {
            $this->packageAhead($audio, 0, Track::Audio, $this->defaultAudioStream($audio));
        }
    }

    /**
     * Whether a job can open the media and the cache disk by name, on a queue that doesn't run
     * the job straight away.
     */
    protected function canQueue(Media $media): bool
    {
        $connection = Config::get('media.delivery.look_ahead_connection') ?? Config::get('queue.default');

        return Config::has('filesystems.disks.'.$media->disk()->name())
            && Config::has('filesystems.disks.'.$this->cacheDisk()->name())
            && is_string($connection)
            && Config::get("queue.connections.{$connection}.driver") !== 'sync';
    }

    /**
     * AES-128-CBC with PKCS#7 padding, as HLS defines it. Playlists leave out the IV, so players use the
     * segment's media sequence number as a 16-byte big-endian IV, and the sequence starts at zero.
     */
    protected function encrypt(string $segment, int $index): string
    {
        $iv = str_pad(pack('J', $index), 16, "\0", STR_PAD_LEFT);

        return openssl_encrypt($segment, 'aes-128-cbc', $this->key($this->period($index))->binary(), OPENSSL_RAW_DATA, $iv)
            ?: throw new InvalidArgumentException('The segment could not be encrypted.');
    }

    protected function package(Media $media, Segment $segment, string $path): void
    {
        $directory = $this->directories->create();

        try {
            $this->runner->run(Executable::FFMpeg, [
                '-y',
                '-hide_banner',
                '-nostdin',
                '-loglevel', Config::string('media.ffmpeg_log_level', 'error'),
                '-ss', Number::format($segment->start),
                '-t', Number::format($segment->duration),
                '-copyts',
                ...$media->inputArguments(),
                '-i', $media->inputPath(),
                '-map', '0:v:0?',
                '-map', '0:a:0?',
                '-c', 'copy',
                '-muxdelay', '0',
                '-muxpreload', '0',
                '-f', 'mpegts',
                $directory->path(basename($path)),
            ]);

            $this->exporter->export($directory->path(), $this->cacheDisk(), dirname($path), move: true);
        } finally {
            $directory->delete();
        }
    }

    /**
     * Copy one track of a segment into a fragmented MP4 file, then split it into the media segment
     * and the track's initialization segment. Timestamps are kept (-copyts) and shifted by the same
     * offset in every segment, so segments muxed one at a time line up as if muxed in one run.
     *
     * @throws InvalidMediaException
     */
    protected function packageFragment(Media $media, Segment $segment, Track $track, int $stream, string $path, ?EncodedRendition $rendition = null): void
    {
        $directory = $this->directories->create();
        $output = $directory->path('fragment.mp4');

        $codec = $rendition !== null
            ? $rendition->outputArguments($segment->start)
            : [
                ...($track === Track::IFrames ? ['-frames:v', '1'] : []),
                '-c', 'copy',
                ...($track->isVideo() && $this->opener->probe($media->path())->videoStream()?->codecName === 'hevc' ? ['-tag:v', 'hvc1'] : []),
            ];

        try {
            $this->runner->run(Executable::FFMpeg, [
                '-y',
                '-hide_banner',
                '-nostdin',
                '-loglevel', Config::string('media.ffmpeg_log_level', 'error'),
                ...($rendition?->inputArguments() ?? []),
                '-ss', Number::format($segment->start),
                '-t', Number::format($segment->duration),
                '-copyts',
                ...$media->inputArguments(),
                '-i', $media->inputPath(),
                '-map', $track->map($stream),
                ...$codec,
                '-output_ts_offset', (string) FragmentedMp4::TIMESTAMP_OFFSET,
                '-avoid_negative_ts', 'disabled',
                '-use_editlist', '0',
                '-movflags', '+frag_keyframe+empty_moov+default_base_moof+frag_discont',
                '-fflags', '+bitexact',
                '-f', 'mp4',
                $output,
            ]);

            $parts = FragmentedMp4::split((string) file_get_contents($output));
            unlink($output);

            file_put_contents($directory->path(basename($path)), $parts['media']);

            // Every fragment of a track carries the same initialization segment, so it's written once.
            if (! $this->cacheDisk()->exists($this->initPath($media, $track, $stream, $rendition))) {
                file_put_contents($directory->path('init.mp4'), $parts['init']);
            }

            $this->exporter->export($directory->path(), $this->cacheDisk(), dirname($path), move: true);
        } finally {
            $directory->delete();
        }
    }

    /**
     * Where a segment is cached: per file version, so a changed file gets new segments.
     */
    protected function segmentPath(Media $media, Segment $segment, ?Track $track = null, int $stream = 0, ?EncodedRendition $rendition = null): string
    {
        return $track !== null
            ? "{$this->cachePrefix($media)}/{$this->trackDirectory($track, $stream, $rendition)}/{$segment->index}.m4s"
            : "{$this->cachePrefix($media)}/{$segment->index}.ts";
    }

    protected function initPath(Media $media, Track $track, int $stream = 0, ?EncodedRendition $rendition = null): string
    {
        return "{$this->cachePrefix($media)}/{$this->trackDirectory($track, $stream, $rendition)}/init.mp4";
    }

    /**
     * A track's directory in the cache, below the rendition's when it's encoded on request.
     */
    protected function trackDirectory(Track $track, int $stream, ?EncodedRendition $rendition): string
    {
        return $rendition !== null ? "renditions/{$rendition->key()}/{$track->name($stream)}" : $track->name($stream);
    }

    protected function cachePrefix(Media $media, bool $withDuration = true): string
    {
        $prefix = trim(Config::string('media.delivery.cache_path', 'media-segments'), '/');
        $duration = $withDuration ? '/'.Number::format($this->targetDuration()) : '';

        return ltrim("{$prefix}/{$media->versionKey()}{$duration}", '/');
    }

    /**
     * Convert the embedded text subtitle streams that aren't cached yet to WebVTT on the cache
     * disk, in one ffmpeg run with an output per stream.
     */
    protected function convertSubtitles(Media $media, string $path): void
    {
        $streams = array_values(array_filter(
            array_map(fn (Subtitle $subtitle): ?int => $subtitle->stream, $this->subtitles()),
            fn (?int $stream): bool => $stream !== null && ! $this->cacheDisk()->exists("{$path}/{$stream}.vtt"),
        ));

        if ($streams === []) {
            return;
        }

        $directory = $this->directories->create();

        try {
            $this->runner->run(Executable::FFMpeg, [
                '-y',
                '-hide_banner',
                '-nostdin',
                '-loglevel', Config::string('media.ffmpeg_log_level', 'error'),
                ...$media->inputArguments(),
                '-i', $media->inputPath(),
                ...array_merge(...array_map(fn (int $stream): array => [
                    '-map', "0:{$stream}",
                    '-c:s', 'webvtt',
                    '-f', 'webvtt',
                    $directory->path("{$stream}.vtt"),
                ], $streams)),
            ]);

            $this->exporter->export($directory->path(), $this->cacheDisk(), $path, move: true);
        } finally {
            $directory->delete();
        }
    }

    /**
     * The arguments that let a look-ahead job encode a rendition: the ladder, and the rendition's
     * variant in a stream of the source alone.
     *
     * @return array{renditions?: Ladder, variant?: int}
     */
    protected function renditionJob(int $variant): array
    {
        $rendition = $this->rendition($variant);

        if ($rendition === null || $this->renditionLadder === null) {
            return [];
        }

        return ['renditions' => $this->renditionLadder, 'variant' => 1 + (int) array_search($rendition, $this->renditions(), true)];
    }
}
