<?php

declare(strict_types=1);

namespace Foxws\Media\FFMpeg;

use Closure;
use Foxws\Media\Concerns\HasContext;
use Foxws\Media\Concerns\HasSaveCallbacks;
use Foxws\Media\Concerns\ReportsProgress;
use Foxws\Media\Encoding\Format;
use Foxws\Media\Encoding\VideoCodec;
use Foxws\Media\Exceptions\InvalidFormatException;
use Foxws\Media\Exceptions\InvalidMediaException;
use Foxws\Media\Filesystem\Disk;
use Foxws\Media\Filters\Custom;
use Foxws\Media\Filters\Number;
use Foxws\Media\Filters\Scale;
use Foxws\Media\Filters\Tonemap;
use Foxws\Media\Opener;
use Illuminate\Contracts\Filesystem\Filesystem;
use InvalidArgumentException;

/**
 * Samples a video into sprite sheets of thumbnails with a WebVTT file that
 * points at each thumbnail, as used by video players for seek previews.
 */
class Thumbnails
{
    use HasContext;
    use HasSaveCallbacks;
    use ReportsProgress;

    /**
     * The most thumbnails one video is sampled into. Durations come from the file's header.
     */
    public const int MAX_THUMBNAILS = 100_000;

    protected ?float $every = null;

    protected int $count = 100;

    protected float $minimumInterval = 1.0;

    protected int $width = 160;

    protected int $height = 90;

    protected int $columns = 10;

    protected int $rows = 10;

    protected string $extension = 'jpg';

    protected ?int $quality = null;

    protected ?Disk $targetDisk = null;

    protected ?string $visibility = null;

    protected ?int $timeout = null;

    protected ?int $idleTimeout = null;

    protected ?Closure $urlResolver = null;

    protected ?Tonemap $toneMap;

    protected bool $keyframesOnly = false;

    public function __construct(protected Opener $opener)
    {
        $this->toneMap = new Tonemap;
    }

    /**
     * HDR videos are tone mapped to SDR by default, so thumbnails aren't washed out. Only the
     * sampled frames are tone mapped, which is much cheaper than mapping the whole video.
     * Pass another tone map to change the algorithm, or null to keep the source colours.
     */
    public function toneMap(?Tonemap $toneMap): static
    {
        $this->toneMap = $toneMap;

        return $this;
    }

    /**
     * Decode only the keyframes, which is often 10 to 50 times faster on long videos. Each
     * thumbnail then shows the last keyframe at or before its time, so when keyframes are further
     * apart than the interval, neighbouring thumbnails can repeat.
     */
    public function keyframesOnly(bool $keyframesOnly = true): static
    {
        $this->keyframesOnly = $keyframesOnly;

        return $this;
    }

    /**
     * Take a thumbnail every given number of seconds.
     */
    public function every(float $seconds): static
    {
        if ($seconds <= 0) {
            throw new InvalidArgumentException('The thumbnail interval must be greater than zero.');
        }

        $this->every = $seconds;

        return $this;
    }

    /**
     * Spread about this many thumbnails over the video (the default is 100), never closer
     * together than the minimum interval in seconds, so short videos don't repeat frames.
     */
    public function count(int $amount, float $minimumInterval = 1.0): static
    {
        if ($amount < 1) {
            throw new InvalidArgumentException('The thumbnail count must be at least one.');
        }

        $this->every = null;
        $this->count = $amount;
        $this->minimumInterval = $minimumInterval;

        return $this;
    }

    /**
     * The size of each thumbnail. Videos are letterboxed to keep their aspect ratio.
     */
    public function size(int $width, int $height): static
    {
        $this->width = $width;
        $this->height = $height;

        return $this;
    }

    /**
     * How many thumbnails each sprite sheet holds. More thumbnails continue on another sheet.
     */
    public function grid(int $columns, int $rows): static
    {
        $this->columns = max(1, $columns);
        $this->rows = max(1, $rows);

        return $this;
    }

    /**
     * Write JPEG (quality 1-31, lower is better) or WebP (quality 0-100, higher is better) sheets.
     *
     * @throws InvalidArgumentException
     */
    public function format(string $extension, ?int $quality = null): static
    {
        if (! in_array($extension, ['jpg', 'webp'], true)) {
            throw new InvalidArgumentException("Thumbnail sheets can be jpg or webp, not [{$extension}].");
        }

        [$name, $min, $max] = $extension === 'jpg' ? ['JPEG', 1, 31] : ['WebP', 0, 100];

        if ($quality !== null && ($quality < $min || $quality > $max)) {
            throw InvalidFormatException::invalidQuality($name, $quality, $min, $max);
        }

        $this->extension = $extension;
        $this->quality = $quality;

        return $this;
    }

    public function toDisk(Disk|Filesystem|string $disk): static
    {
        $this->targetDisk = Disk::make($disk);

        return $this;
    }

    public function withVisibility(string $visibility): static
    {
        $this->visibility = $visibility;

        return $this;
    }

    /**
     * The maximum seconds ffmpeg may run, instead of the configured media.timeout.
     */
    public function timeout(int $seconds): static
    {
        $this->timeout = $seconds;

        return $this;
    }

    /**
     * The seconds ffmpeg may write no progress. ffmpeg writes nothing until the first sheet
     * is full (columns × rows × the interval of video decoded), so sheets don't use the
     * configured media.idle_timeout; allow at least that long when you set one here.
     */
    public function idleTimeout(int $seconds): static
    {
        $this->idleTimeout = $seconds;

        return $this;
    }

    /**
     * Resolve the image URL written in each cue, from a sprite sheet's path on the target disk.
     * By default cues use the sheet's file name, relative to the WebVTT file.
     *
     * @param  callable(string): string  $resolver
     */
    public function withUrl(callable $resolver): static
    {
        $this->urlResolver = $resolver(...);

        return $this;
    }

    /**
     * The seconds between thumbnails for the given duration.
     */
    public function interval(float $duration): float
    {
        return $this->every ?? max($this->minimumInterval, $duration / $this->count);
    }

    /**
     * Sample the video and save the sheets as "{$name}_001.jpg" etc. with "{$name}.vtt" next to them.
     *
     * @throws InvalidMediaException
     */
    public function save(string $name): ThumbnailsResult
    {
        $source = $this->opener->paths()[0] ?? '';
        $probe = $this->opener->probe();
        $duration = $probe->duration();

        if (! $probe->hasVideo()) {
            throw InvalidMediaException::noVideo($source);
        }

        if ($duration <= 0) {
            throw InvalidMediaException::unknownDuration($source);
        }

        $this->runBeforeSavingCallbacks();

        $interval = $this->interval($duration);

        if ($duration / $interval > self::MAX_THUMBNAILS) {
            throw InvalidMediaException::tooLong($duration, $interval, self::MAX_THUMBNAILS);
        }

        $count = (int) ceil($duration / $interval);
        [$columns, $rows] = $this->fittedGrid($count);
        $sheets = (int) ceil($count / ($columns * $rows));

        $exported = $this->opener->ffmpeg()
            ->when($this->keyframesOnly, fn (FFMpegBuilder $builder) => $builder->addInputArgs(['-skip_frame', 'nokey']))
            ->map('0:v:0')
            ->addFilter(...array_values(array_filter([
                Custom::video('fps=1/'.Number::format($interval)),
                $probe->videoStream()?->isHdr() === true ? $this->toneMap : null,
                Scale::fit($this->width, $this->height),
                Custom::video("tile={$columns}x{$rows}"),
            ])))
            ->inFormat($this->sheetFormat($sheets))
            ->toDisk($this->disk())
            ->when($this->visibility !== null, fn (FFMpegBuilder $builder) => $builder->withVisibility((string) $this->visibility))
            ->withContext($this->context)
            ->when($this->timeout !== null, fn (FFMpegBuilder $builder) => $builder->timeout((int) $this->timeout))
            ->when(
                $this->idleTimeout !== null,
                fn (FFMpegBuilder $builder) => $builder->idleTimeout((int) $this->idleTimeout),
                fn (FFMpegBuilder $builder) => $builder->withoutIdleTimeout(),
            )
            ->when($this->reportsProgress(), fn (FFMpegBuilder $builder) => $builder->onProgress($this->reportProgress(...)))
            ->save("{$name}_%03d.{$this->extension}");

        $sprites = array_map(fn (int $sheet): string => $this->sheetPath($name, $sheet), range(1, $sheets));
        $sprites = array_values(array_intersect($sprites, $exported->paths()));

        $vtt = "{$name}.vtt";

        $this->disk()->put($vtt, $this->webVtt($name, $duration, $interval, $count), $this->visibility !== null ? ['visibility' => $this->visibility] : []);

        $result = new ThumbnailsResult($this->disk(), $sprites, $vtt, $interval, $count, $columns, $rows, $this->width, $this->height);

        $this->runAfterSavingCallbacks($result);

        return $result;
    }

    /**
     * The WebVTT cues, each pointing at a tile of a sprite sheet with a media fragment.
     */
    public function webVtt(string $name, float $duration, float $interval, int $count): string
    {
        [$columns, $rows] = $this->fittedGrid($count);
        $perSheet = $columns * $rows;
        $cues = ['WEBVTT'];

        for ($index = 0; $index < $count; $index++) {
            $tile = $index % $perSheet;
            $sheet = $this->sheetPath($name, intdiv($index, $perSheet) + 1);

            $cues[] = sprintf(
                "%s --> %s\n%s#xywh=%d,%d,%d,%d",
                $this->timestamp($index * $interval),
                $this->timestamp(min(($index + 1) * $interval, $duration)),
                $this->urlResolver !== null ? ($this->urlResolver)($sheet) : basename($sheet),
                ($tile % $columns) * $this->width,
                intdiv($tile, $columns) * $this->height,
                $this->width,
                $this->height,
            );
        }

        return implode("\n\n", $cues)."\n";
    }

    /**
     * The grid of the sheets: the configured one, or, when every thumbnail fits on one sheet, only
     * as many columns and rows as they fill, so short videos don't get sheets that are mostly empty.
     *
     * @return array{int, int}
     */
    protected function fittedGrid(int $count): array
    {
        if ($count >= $this->columns * $this->rows) {
            return [$this->columns, $this->rows];
        }

        $columns = max(1, min($this->columns, $count));

        return [$columns, max(1, (int) ceil($count / $columns))];
    }

    protected function sheetFormat(int $sheets): Format
    {
        $arguments = $this->extension === 'webp'
            ? ['-c:v', VideoCodec::WebP->value, '-quality', (string) ($this->quality ?? 80)]
            : ['-q:v', (string) ($this->quality ?? 4)];

        return new Format('image2', withoutAudio: true, withoutSubtitles: true, arguments: [...$arguments, '-frames:v', (string) $sheets]);
    }

    protected function sheetPath(string $name, int $sheet): string
    {
        return sprintf('%s_%03d.%s', $name, $sheet, $this->extension);
    }

    protected function disk(): Disk
    {
        return $this->targetDisk ?? $this->opener->disk();
    }

    protected function timestamp(float $seconds): string
    {
        $milliseconds = (int) round($seconds * 1000);

        return sprintf(
            '%02d:%02d:%02d.%03d',
            intdiv($milliseconds, 3_600_000),
            intdiv($milliseconds % 3_600_000, 60_000),
            intdiv($milliseconds % 60_000, 1000),
            $milliseconds % 1000,
        );
    }
}
