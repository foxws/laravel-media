<?php

declare(strict_types=1);

namespace Foxws\Media\Delivery;

use Closure;
use Foxws\Media\Delivery\Concerns\BuildsDashManifest;
use Foxws\Media\Delivery\Concerns\BuildsHlsPlaylists;
use Foxws\Media\Delivery\Concerns\PackagesSegments;
use Foxws\Media\Encoding\HardwareAcceleration;
use Foxws\Media\Encoding\Ladder;
use Foxws\Media\Encoding\Rendition;
use Foxws\Media\Encoding\VideoCodec;
use Foxws\Media\Encryption\EncryptionKey;
use Foxws\Media\Exceptions\InvalidMediaException;
use Foxws\Media\Exceptions\SegmentNotFoundException;
use Foxws\Media\FFMpeg\Scene;
use Foxws\Media\FFMpeg\ThumbnailsResult;
use Foxws\Media\Filesystem\Disk;
use Foxws\Media\Filesystem\Exporter;
use Foxws\Media\Filesystem\Media;
use Foxws\Media\Filesystem\TemporaryDirectories;
use Foxws\Media\Filters\Number;
use Foxws\Media\Opener;
use Foxws\Media\Probe\AudioStream;
use Foxws\Media\Probe\Probe;
use Foxws\Media\Process\Runner;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streams the opened files as HLS or DASH straight from where they're stored, like nginx-vod-module:
 * playlists are built from the keyframe index, and each segment is copied into MPEG-TS, or into
 * fragmented MP4 per track, the first time it's requested, then kept on a cache disk. Every opened
 * file is one variant.
 */
class DirectStream
{
    use BuildsDashManifest;
    use BuildsHlsPlaylists;
    use PackagesSegments;

    /**
     * Bump when encrypted segments change, e.g. their IVs.
     */
    protected const int ENCRYPTION_VERSION = 2;

    protected ?float $segmentDuration = null;

    protected ?Disk $cacheDisk = null;

    /** @var (Closure(int): EncryptionKey)|null */
    protected ?Closure $keys = null;

    /** @var (Closure(int, int): string)|null */
    protected ?Closure $keyUrl = null;

    /** @var (Closure(): string)|null */
    protected ?Closure $licenseUrl = null;

    protected ?int $rotateEvery = null;

    protected bool $fragmented = false;

    /** @var list<Subtitle> */
    protected array $externalSubtitles = [];

    protected bool $embeddedSubtitles = false;

    /** @var list<Subtitle>|null */
    protected ?array $subtitles = null;

    /** @var ThumbnailsResult|(Closure(): ?ThumbnailsResult)|null */
    protected ThumbnailsResult|Closure|null $thumbnails = null;

    /** @var list<list<Marker>|(Closure(): list<Marker>)> */
    protected array $markers = [];

    protected bool $chapters = false;

    protected bool $trickPlay = false;

    /** @var list<int|string>|null */
    protected ?array $audioSelection = null;

    /** @var list<string>|null */
    protected ?array $chapterClasses = ['chapter'];

    protected ?string $chapterGapTitle = null;

    protected ?int $lookAhead = null;

    protected ?LookAheadStrategy $lookAheadStrategy = null;

    /** @var array{video: list<int>, audio: int|null}|null */
    protected ?array $tracks = null;

    protected ?Ladder $renditionLadder = null;

    /** @var list<EncodedRendition>|null */
    protected ?array $encodedRenditions = null;

    public function __construct(
        protected Opener $opener,
        protected Runner $runner,
        protected TemporaryDirectories $directories,
        protected Exporter $exporter,
    ) {}

    /**
     * The target segment length in seconds, instead of media.delivery.segment_duration.
     */
    public function segmentDuration(float $seconds): static
    {
        $this->segmentDuration = $seconds;

        return $this;
    }

    /**
     * The disk segments are cached on, instead of media.delivery.cache_disk.
     */
    public function toCache(Disk|Filesystem|string $disk): static
    {
        $this->cacheDisk = Disk::make($disk);

        return $this;
    }

    /**
     * Package this many segments after each requested one ahead of time, instead of
     * media.delivery.look_ahead; 0 turns it off. Without a strategy, media.delivery.look_ahead_via
     * picks one.
     */
    public function lookAhead(int $segments, ?LookAheadStrategy $strategy = null): static
    {
        $this->lookAhead = max(0, $segments);
        $this->lookAheadStrategy = $strategy;

        return $this;
    }

    /**
     * Serve HLS with fragmented MP4 (CMAF) segments instead of MPEG-TS: video and audio become separate
     * tracks, shared with dashManifest(), and the audio of the first file with audio is the audio rendition.
     * Route::mediaStream() picks the format per route, so only call this when serving playlists yourself.
     */
    public function fragmented(bool $fragmented = true): static
    {
        $this->fragmented = $fragmented;

        return $this;
    }

    /**
     * Pick which variants give the video tracks of fragmented streams and which one gives the shared
     * audio track, instead of every variant with video and the first one with audio.
     *
     * @param  list<int>  $videoVariants
     */
    public function tracksFrom(array $videoVariants, ?int $audioVariant): static
    {
        $this->tracks = ['video' => $videoVariants, 'audio' => $audioVariant];

        return $this;
    }

    /**
     * Offer smaller H.264 variants of the source video, the ladder's renditions below its size,
     * encoded one segment at a time when first requested and then cached like the others. They're
     * encoded with the ladder's hardware, or media.delivery.hardware, on the CPU when its GPU can't
     * be opened, and decoded on the CPU when it can't decode the source. They line up with the source's segments, so players switch between them, and the source stays
     * the top variant. Fragmented streams only; trick play stays on the source.
     *
     * @throws InvalidArgumentException
     */
    public function withRenditions(?Ladder $ladder): static
    {
        if ($ladder !== null && $ladder->codec !== VideoCodec::H264) {
            throw new InvalidArgumentException('Renditions encoded on request are H.264.');
        }

        $this->renditionLadder = $ladder;
        $this->encodedRenditions = null;

        return $this;
    }

    /**
     * The renditions encoded on request, smallest last, leaving out those at least as large as the source.
     *
     * @return list<EncodedRendition>
     */
    public function renditions(): array
    {
        if ($this->encodedRenditions !== null) {
            return $this->encodedRenditions;
        }

        $variant = $this->renditionLadder !== null ? ($this->videoVariants()[0] ?? null) : null;
        $source = $variant !== null ? $this->opener->probe($this->media($variant)->path())->videoStream() : null;

        if ($this->renditionLadder === null || $source === null) {
            return $this->encodedRenditions = [];
        }

        $sides = array_filter([$source->width, $source->height], fn (?int $side): bool => $side !== null && $side > 0);
        $shortSide = $sides !== [] ? min($sides) : 0;

        $hardware = ($this->renditionLadder->hardware ?? HardwareAcceleration::forDelivery())->orCpu();
        $ladder = $this->renditionLadder->hardware($hardware)
            ->hardwareDecoding($this->renditionLadder->hardwareDecoding && $hardware->canDecode($this->media($variant), $source));

        return $this->encodedRenditions = array_values(array_map(
            fn (Rendition $rendition): EncodedRendition => new EncodedRendition($ladder, $rendition, $source),
            array_filter($ladder->for($source), fn (Rendition $rendition): bool => $rendition->height < $shortSide),
        ));
    }

    public function isFragmented(): bool
    {
        return $this->fragmented;
    }

    /**
     * Add a WebVTT subtitle file, from the disk the media was opened from unless another is given.
     */
    public function withSubtitles(string $path, ?string $language = null, ?string $label = null, Disk|Filesystem|string|null $disk = null): static
    {
        $this->externalSubtitles[] = new Subtitle(
            label: $label ?? $language ?? 'Subtitles '.(count($this->externalSubtitles) + 1),
            language: $language,
            disk: $disk !== null ? Disk::make($disk) : $this->opener->disk(),
            path: $path,
        );

        $this->subtitles = null;

        return $this;
    }

    /**
     * Also offer the text subtitle streams of the first opened file (SubRip, MP4 text, ASS, ...),
     * converted to WebVTT when first requested. Bitmap subtitles are left out.
     */
    public function withEmbeddedSubtitles(bool $embedded = true): static
    {
        $this->embeddedSubtitles = $embedded;
        $this->subtitles = null;

        return $this;
    }

    /**
     * The subtitle tracks: the added files first, then the embedded streams.
     *
     * @return list<Subtitle>
     */
    public function subtitles(): array
    {
        if ($this->subtitles !== null) {
            return $this->subtitles;
        }

        $subtitles = $this->externalSubtitles;

        if ($this->embeddedSubtitles) {
            foreach ($this->probe(0)->subtitleStreams() as $stream) {
                if (TextSubtitleCodec::supports($stream->codecName)) {
                    $subtitles[] = new Subtitle(
                        label: $stream->tags['title'] ?? $stream->language ?? 'Subtitles '.(count($subtitles) + 1),
                        language: $stream->language,
                        stream: $stream->index,
                    );
                }
            }
        }

        return $this->subtitles = $subtitles;
    }

    /**
     * The WebVTT content of a subtitle track. Embedded streams are converted once, under a lock,
     * and cached on the cache disk. Every embedded stream that isn't cached yet is converted in
     * the same ffmpeg run, since each run reads through the whole file.
     *
     * @throws SegmentNotFoundException
     */
    public function subtitle(int $subtitle): string
    {
        $track = $this->subtitleFor($subtitle);

        if (! $track->isEmbedded()) {
            return $track->disk?->get((string) $track->path) ?? throw SegmentNotFoundException::forSubtitle($subtitle);
        }

        $media = $this->media(0);
        $directory = $this->cachePrefix($media, withDuration: false).'/subtitles';
        $path = "{$directory}/{$track->stream}.vtt";

        if (! $this->cacheDisk()->exists($path)) {
            Cache::lock("media:segment:{$directory}", Config::integer('media.delivery.lock_timeout', 120))
                ->block(Config::integer('media.delivery.lock_timeout', 120), function () use ($media, $directory, $path): void {
                    if (! $this->cacheDisk()->exists($path)) {
                        $this->convertSubtitles($media, $directory);
                    }
                });
        }

        return (string) $this->cacheDisk()->get($path);
    }

    /**
     * A WebVTT response for a subtitle track. HLS players line up cues with the media through an
     * X-TIMESTAMP-MAP header, so pass the timestamp offset of the segments the playlist uses:
     * 0 for MPEG-TS, FragmentedMp4::TIMESTAMP_OFFSET for fragmented MP4, and null for DASH.
     *
     * @throws SegmentNotFoundException
     */
    public function subtitleResponse(int $subtitle, ?float $timestampOffset = null): Response
    {
        return new Response($this->subtitleContents($subtitle, $timestampOffset), 200, [
            'Content-Type' => 'text/vtt; charset=utf-8',
            'Cache-Control' => 'private, max-age='.Config::integer('media.delivery.url_lifetime', 3600),
        ]);
    }

    /**
     * The WebVTT content of a subtitle track, mapped onto segment timestamps when an offset is given,
     * as subtitleResponse() serves it.
     */
    public function subtitleContents(int $subtitle, ?float $timestampOffset = null): string
    {
        $content = $this->subtitle($subtitle);

        if ($timestampOffset === null) {
            return $content;
        }

        $map = 'X-TIMESTAMP-MAP=MPEGTS:'.(int) round($timestampOffset * 90000).',LOCAL:00:00:00.000';
        $content = (string) preg_replace('/^X-TIMESTAMP-MAP=.*\R/m', '', $content);

        return str_starts_with(ltrim($content, "\u{FEFF}"), 'WEBVTT')
            ? (string) preg_replace('/^\x{FEFF}?(WEBVTT[^\r\n]*)/u', "\$1\n{$map}", $content, 1)
            : "WEBVTT\n{$map}\n\n{$content}";
    }

    /**
     * Offer sprite sheets made with thumbnails() as an image track, for seek previews from the
     * manifest. Make them ahead, e.g. in the job that stores the video, and keep the result with
     * toArray(); sampling a whole video is too slow for a request. A closure is called the first
     * time a playlist, manifest or sheet needs them, so segment requests don't look them up.
     *
     * @param  ThumbnailsResult|(Closure(): ?ThumbnailsResult)|null  $thumbnails
     */
    public function withThumbnails(ThumbnailsResult|Closure|null $thumbnails): static
    {
        $this->thumbnails = $thumbnails;

        return $this;
    }

    public function thumbnails(): ?ThumbnailsResult
    {
        if ($this->thumbnails instanceof Closure) {
            $this->thumbnails = ($this->thumbnails)();
        }

        return $this->thumbnails;
    }

    /**
     * A response for a sprite sheet: a redirect to a temporary URL when its disk provides them, otherwise the file.
     *
     * @throws SegmentNotFoundException
     */
    public function thumbnailResponse(int $sheet): Response
    {
        $thumbnails = $this->thumbnails() ?? throw SegmentNotFoundException::noThumbnails();
        $path = $thumbnails->sprites[$sheet] ?? throw SegmentNotFoundException::forSheet($sheet);

        return $this->fileResponse($path, $this->imageType($thumbnails), $thumbnails->disk);
    }

    /**
     * Which audio streams of the audio variant CMAF and DASH offer, each as an audio track players
     * can pick by language: their positions among the file's audio streams (0 for the first) or
     * their languages, e.g. [0] or ['eng', 'jpn']. Null offers every stream fragmented MP4 can carry.
     * MPEG-TS segments always carry the first.
     *
     * @param  list<int|string>|null  $streams
     */
    public function withAudioStreams(?array $streams): static
    {
        $this->audioSelection = $streams;

        return $this;
    }

    /**
     * Offer an I-frame playlist per video variant in the CMAF master playlist, and a trick mode
     * adaptation set in the DASH manifest, so players can show frames while fast-forwarding or
     * scrubbing. Their segments hold only the keyframe each video segment starts with.
     */
    public function withTrickPlay(bool $trickPlay = true): static
    {
        $this->trickPlay = $trickPlay;

        return $this;
    }

    /**
     * Offer named time ranges, like an intro or the credits, as #EXT-X-DATERANGE tags in the HLS media
     * playlists and as Events in the DASH manifest. A closure is called the first time a playlist,
     * manifest or the chapter track needs them, so segment requests don't look them up.
     *
     * @param  list<Marker>|(Closure(): list<Marker>)  $markers
     */
    public function withMarkers(array|Closure $markers): static
    {
        $this->markers[] = $markers;

        return $this;
    }

    /**
     * Offer the chapters of the first opened file as markers of the class "chapter".
     */
    public function withChapters(bool $chapters = true): static
    {
        $this->chapters = $chapters;

        return $this;
    }

    /**
     * Offer scenes as markers of the class "scene". Detect them ahead with scenes(), e.g. in the job
     * that stores the video, and keep them with toArray(); detection decodes the whole video.
     *
     * @param  list<Scene>  $scenes
     */
    public function withScenes(array $scenes): static
    {
        return $this->withMarkers(array_map(Marker::fromScene(...), $scenes));
    }

    /**
     * The markers of the stream, chapters included, in order of their start.
     *
     * @return list<Marker>
     */
    public function markers(): array
    {
        $markers = [];

        foreach ($this->markers as $position => $added) {
            if ($added instanceof Closure) {
                $added = $this->markers[$position] = $added();
            }

            array_push($markers, ...$added);
        }

        if ($this->chapters && ($path = $this->opener->paths()[0] ?? null) !== null) {
            $markers = [...array_map(Marker::fromChapter(...), $this->opener->probe($path)->chapters()), ...$markers];
        }

        usort($markers, fn (Marker $a, Marker $b): int => $a->start <=> $b->start);

        return $markers;
    }

    /**
     * Which markers the chapter track lists: those of the given classes, or every marker with null.
     * With a gap title, the gaps between them and after the last one get a cue with that title.
     *
     * @param  list<string>|null  $classes
     */
    public function chapterTrackFrom(?array $classes = ['chapter'], ?string $gapTitle = null): static
    {
        $this->chapterClasses = $classes;
        $this->chapterGapTitle = $gapTitle;

        return $this;
    }

    /**
     * The chapters as a WebVTT track, from the markers chapterTrackFrom() selects, which are the
     * chapters of withChapters() by default.
     */
    public function chapterTrack(): ChapterTrack
    {
        $markers = array_filter($this->markers(), fn (Marker $marker): bool => $this->chapterClasses === null || in_array($marker->class, $this->chapterClasses, true));

        return new ChapterTrack(array_values($markers), $this->duration(), $this->chapterGapTitle);
    }

    /**
     * @throws SegmentNotFoundException
     */
    public function chapterTrackResponse(): Response
    {
        $track = $this->chapterTrack();

        if ($track->isEmpty()) {
            throw SegmentNotFoundException::noChapters();
        }

        return new Response($track->toWebVtt(), 200, [
            'Content-Type' => 'text/vtt; charset=utf-8',
            'Cache-Control' => 'private, max-age='.Config::integer('media.delivery.url_lifetime', 3600),
        ]);
    }

    /**
     * Encrypt segments as they're served; the cached segments stay unencrypted, so they can be served
     * with any key, and each is encrypted once per key into a copy next to it. MPEG-TS segments are
     * encrypted whole with AES-128, and HLS players fetch the key from the key URL (keyResponse()). Fragmented MP4 segments use Common Encryption (cenc) with one
     * key: CMAF playlists fetch it from the key URL too, and DASH players request it as a ClearKey
     * license from the license URL (licenseResponse()). Route::mediaStream() sets both URLs itself.
     *
     * @param  EncryptionKey|callable(int): EncryptionKey  $key  A key, or a resolver that receives the rotation period,
     *                                                           e.g. fn (int $period) => EncryptionKey::derive($secret, "video:1:{$period}").
     * @param  (callable(int, int): string)|null  $keyUrl  Receives the rotation period and the variant, and returns the key's URL.
     * @param  int|null  $rotateEvery  Use a new key every this many segments; null for one key per playlist.
     */
    public function withEncryption(EncryptionKey|callable $key, ?callable $keyUrl = null, ?int $rotateEvery = null): static
    {
        if ($rotateEvery !== null && $rotateEvery < 1) {
            throw new InvalidArgumentException('Keys must rotate after at least one segment.');
        }

        $this->keys = $key instanceof EncryptionKey ? fn (): EncryptionKey => $key : $key(...);
        $this->keyUrl = $keyUrl !== null ? $keyUrl(...) : null;
        $this->rotateEvery = $rotateEvery;

        return $this;
    }

    /**
     * Where players fetch the keys of an encrypted stream.
     *
     * @param  callable(int, int): string  $keyUrl  Receives the rotation period and the variant, and returns the key's URL.
     */
    public function keyUrlsUsing(callable $keyUrl): static
    {
        $this->keyUrl = $keyUrl(...);

        return $this;
    }

    /**
     * Where DASH players request the ClearKey license of an encrypted stream.
     *
     * @param  callable(): string  $licenseUrl
     */
    public function licenseUrlUsing(callable $licenseUrl): static
    {
        $this->licenseUrl = $licenseUrl(...);

        return $this;
    }

    public function isEncrypted(): bool
    {
        return $this->keys !== null;
    }

    /**
     * The key of a rotation period.
     *
     * @throws InvalidArgumentException
     */
    public function key(int $period = 0): EncryptionKey
    {
        if ($this->keys === null) {
            throw new InvalidArgumentException('This stream is not encrypted. Call withEncryption() first.');
        }

        return ($this->keys)($period);
    }

    /**
     * The raw key of a rotation period, as HLS players fetch it from the key URL. Authorize the request first.
     */
    public function keyResponse(int $period = 0): Response
    {
        return new Response($this->key($period)->binary(), 200, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * The ClearKey license of an encrypted fragmented stream: its key as a JSON Web Key Set, for any
     * license request. Authorize the request first.
     */
    public function licenseResponse(): Response
    {
        return new JsonResponse(['keys' => [$this->key()->toJsonWebKey()], 'type' => 'temporary'], 200, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * The segments of a variant.
     *
     * @return list<Segment>
     *
     * @throws SegmentNotFoundException
     */
    public function segments(int $variant): array
    {
        return $this->index($variant)->segments($this->targetDuration());
    }

    /**
     * Probe and index every opened file and convert the embedded subtitles before the stream is
     * first requested, e.g. in a queued job after an upload, so playback doesn't wait for ffprobe
     * to read through the files. Call packageStart() too to package the first segments.
     *
     * @throws SegmentNotFoundException
     */
    public function warm(): static
    {
        foreach (array_keys($this->opener->paths()) as $variant) {
            $this->index($variant);
        }

        foreach ($this->subtitles() as $subtitle => $track) {
            if ($track->isEmbedded()) {
                $this->subtitle($subtitle);
            }
        }

        return $this;
    }

    /**
     * A file from a disk: a redirect to a temporary URL when the disk provides them, the file itself
     * from a local disk, with an ETag and range support (and X-Sendfile when the application trusts
     * it), or streamed from other disks. Only the viewer may cache them, as streams are authorized or
     * signed per request. Encrypted files are never redirected to.
     */
    protected function fileResponse(string $path, string $contentType, ?Disk $disk = null, bool $encrypted = false): Response
    {
        $disk ??= $this->cacheDisk();
        $lifetime = Config::integer('media.delivery.url_lifetime', 3600);

        if (! $encrypted && ! $disk->isLocal() && $disk->providesTemporaryUrls()) {
            return new RedirectResponse($disk->temporaryUrl($path, now()->addSeconds($lifetime)));
        }

        $headers = [
            'Content-Type' => $contentType,
            'Cache-Control' => $encrypted ? "private, max-age={$lifetime}" : "private, max-age={$lifetime}, immutable",
        ];

        if (! $disk->isLocal()) {
            return $disk->filesystem()->response($path, basename($path), $headers);
        }

        $response = new BinaryFileResponse($disk->path($path), 200, $headers, public: false);
        $file = $response->getFile();

        $response->setEtag(hash('xxh128', implode('|', [$path, $file->getSize(), $file->getMTime()])));

        $request = app()->bound('request') ? app('request') : null;

        if ($request instanceof Request) {
            $response->isNotModified($request);
        }

        return $response;
    }

    protected function period(int $index): int
    {
        return $this->rotateEvery !== null ? intdiv($index, $this->rotateEvery) : 0;
    }

    public function cacheDisk(): Disk
    {
        return $this->cacheDisk ??= Disk::make(Config::string('media.delivery.cache_disk', 'local'));
    }

    /**
     * @throws SegmentNotFoundException
     */
    protected function subtitleFor(int $subtitle): Subtitle
    {
        return $this->subtitles()[$subtitle] ?? throw SegmentNotFoundException::forSubtitle($subtitle);
    }

    /**
     * An estimate of the sheets' bandwidth in bits per second, at about half a bit per pixel.
     */
    protected function thumbnailBandwidth(ThumbnailsResult $thumbnails): int
    {
        $bits = $thumbnails->width * $thumbnails->height * $thumbnails->perSheet() / 2;

        return (int) ceil($bits / max(1.0, $thumbnails->perSheet() * $thumbnails->interval));
    }

    protected function imageType(ThumbnailsResult $thumbnails): string
    {
        return $thumbnails->extension() === 'webp' ? 'image/webp' : 'image/jpeg';
    }

    /**
     * The longest duration of the opened files.
     */
    protected function duration(): float
    {
        return max([0.0, ...array_map(fn (string $path): float => $this->opener->probe($path)->duration(), $this->opener->paths())]);
    }

    /**
     * @throws InvalidMediaException
     */
    protected function ensureStreamable(Media $media, ?Track $track = null, int $stream = 0): void
    {
        $probe = $this->opener->probe($media->path());

        $streams = match ($track) {
            null => [$probe->videoStream(), $probe->audioStream()],
            Track::Video, Track::IFrames => [$probe->videoStreams()[$stream] ?? null],
            Track::Audio => [$probe->audioStreams()[$stream] ?? null],
        };

        foreach ($streams as $stream) {
            if ($stream === null) {
                continue;
            }

            if ($track === null && ! TransportStreamCodec::supports($stream->codecName)) {
                throw InvalidMediaException::notStreamable($media->path(), (string) $stream->codecName);
            }

            if ($track !== null && ! FragmentedMp4Codec::supports($stream->codecName)) {
                throw InvalidMediaException::notFragmentable($media->path(), (string) $stream->codecName);
            }
        }
    }

    /**
     * @throws SegmentNotFoundException
     */
    protected function ensureTrack(int $variant, Track $track, int $stream = 0): void
    {
        $probe = $this->probe($variant);

        if ((($track->isVideo() ? $probe->videoStreams() : $probe->audioStreams())[$stream] ?? null) === null) {
            throw SegmentNotFoundException::forTrack($variant, $track->name($stream));
        }
    }

    /**
     * Audio streams left out by withAudioStreams() aren't served either, as their URLs are guessable.
     *
     * @throws SegmentNotFoundException
     */
    protected function ensureSelected(int $variant, ?Track $track, int $stream): void
    {
        if ($this->audioSelection === null || $track !== Track::Audio) {
            return;
        }

        if (! array_key_exists($stream, $this->audioStreams($variant))) {
            throw SegmentNotFoundException::forTrack($variant, $track->name($stream));
        }
    }

    /**
     * Fragmented MP4 segments name their key in the initialization segment, which every segment of a track shares.
     *
     * @throws InvalidArgumentException
     */
    protected function ensureOneKey(): void
    {
        if ($this->keys !== null && $this->rotateEvery !== null) {
            throw new InvalidArgumentException('Fragmented MP4 and DASH streams are encrypted with one key. Rotate keys with MPEG-TS segments only.');
        }
    }

    /**
     * @throws InvalidMediaException
     */
    protected function ensureEncryptable(int $variant, Track $track, int $stream = 0): void
    {
        $probe = $this->probe($variant);
        $codec = (($track->isVideo() ? $probe->videoStreams() : $probe->audioStreams())[$stream] ?? null)?->codecName;

        if ($this->keys !== null && FragmentedMp4Codec::tryFrom((string) $codec)?->isEncryptable() === false) {
            throw InvalidMediaException::notEncryptable((string) $codec);
        }
    }

    /**
     * The variants with video, for the video tracks of fragmented streams.
     *
     * @return list<int>
     */
    protected function videoVariants(): array
    {
        if ($this->tracks !== null) {
            return $this->tracks['video'];
        }

        return array_values(array_filter(array_keys($this->opener->paths()), fn (int $variant): bool => $this->probe($variant)->hasVideo()));
    }

    /**
     * The variants of the renditions encoded on request, numbered after the opened files.
     *
     * @return list<int>
     */
    protected function renditionVariants(): array
    {
        $first = count($this->opener->paths());

        return array_keys(array_fill($first, count($this->renditions()), true));
    }

    protected function rendition(int $variant): ?EncodedRendition
    {
        $position = $variant - count($this->opener->paths());

        return $position >= 0 ? $this->renditions()[$position] ?? null : null;
    }

    /**
     * The first variant with audio, whose audio track all video tracks of a fragmented stream share.
     */
    protected function audioVariant(): ?int
    {
        if ($this->tracks !== null) {
            return $this->tracks['audio'];
        }

        foreach (array_keys($this->opener->paths()) as $variant) {
            if ($this->probe($variant)->hasAudio()) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * The audio streams a variant offers as audio tracks, keyed by their position among its audio
     * streams. Streams fragmented MP4 can't carry are left out, unless none is left.
     *
     * @return array<int, AudioStream>
     *
     * @throws SegmentNotFoundException
     */
    protected function audioStreams(int $variant): array
    {
        $all = $this->probe($variant)->audioStreams();

        $streams = array_filter($all, fn (AudioStream $stream, int $position): bool => FragmentedMp4Codec::supports($stream->codecName)
            && ($this->audioSelection === null
                || in_array($position, $this->audioSelection, true)
                || ($stream->language !== null && in_array($stream->language, $this->audioSelection, true))), ARRAY_FILTER_USE_BOTH);

        return $streams !== [] ? $streams : array_slice($all, 0, 1, true);
    }

    /**
     * The position of the audio stream players start with: the one marked as default, or the first.
     *
     * @throws SegmentNotFoundException
     */
    protected function defaultAudioStream(int $variant): int
    {
        $streams = $this->audioStreams($variant);

        foreach ($streams as $position => $stream) {
            if ((int) $stream->get('disposition.default', 0) === 1) {
                return $position;
            }
        }

        return array_key_first($streams) ?? 0;
    }

    /**
     * A unique name per audio stream: its title, its language, or its number.
     *
     * @param  array<int, AudioStream>  $streams
     * @return array<int, string>
     */
    protected function audioLabels(array $streams): array
    {
        $labels = [];

        foreach ($streams as $position => $stream) {
            $label = $stream->tags['title'] ?? ($stream->language !== null && $stream->language !== 'und' ? $stream->language : null) ?? (count($streams) > 1 ? 'Audio '.($position + 1) : 'Audio');

            $labels[$position] = in_array($label, $labels, true) ? "{$label} ".($position + 1) : $label;
        }

        return $labels;
    }

    /**
     * @throws SegmentNotFoundException
     */
    protected function probe(int $variant): Probe
    {
        return $this->rendition($variant)?->probe() ?? $this->opener->probe($this->media($variant)->path());
    }

    /**
     * An estimate of the bandwidth of a variant's I-frames: a tenth of the variant's, as a keyframe
     * per segment is far smaller than the segment but larger than its other frames.
     */
    protected function iFrameBandwidth(int $variant): int
    {
        return max(1, intdiv($this->variantBandwidth($variant), 10));
    }

    /**
     * @throws SegmentNotFoundException
     */
    protected function index(int $variant): KeyframeIndex
    {
        return $this->opener->keyframes($this->media($variant)->path());
    }

    /**
     * The opened file of a variant, which is the source for renditions encoded on request.
     *
     * @throws SegmentNotFoundException
     */
    protected function media(int $variant): Media
    {
        if ($this->rendition($variant) !== null) {
            return $this->media($this->videoVariants()[0]);
        }

        $path = $this->opener->paths()[$variant] ?? throw SegmentNotFoundException::for($variant, 0);

        return $this->opener->mediaFor($path);
    }

    /**
     * The variant's bandwidth in bits per second: the peak bitrate of a rendition encoded on request,
     * or the measured bitrate of a file with some headroom.
     */
    protected function variantBandwidth(int $variant): int
    {
        $rendition = $this->rendition($variant);

        return $rendition !== null ? $rendition->rendition->peakBitrate() * 1000 : $this->bandwidth($this->probe($variant));
    }

    /**
     * A file's bandwidth in bits per second, from the container's bit rate or its size and duration.
     */
    protected function bandwidth(Probe $probe): int
    {
        $bitRate = $probe->format()->bitRate
            ?? ($probe->format()->size !== null && $probe->duration() > 0 ? (int) ($probe->format()->size * 8 / $probe->duration()) : null);

        return (int) ceil(($bitRate ?? 0) * 1.1);
    }

    protected function targetDuration(): float
    {
        return $this->segmentDuration ?? Config::float('media.delivery.segment_duration', 6.0);
    }
}
