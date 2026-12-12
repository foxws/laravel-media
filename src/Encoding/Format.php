<?php

declare(strict_types=1);

namespace Foxws\Media\Encoding;

use Foxws\Media\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * The output settings for an encode: container, codecs, rate control and stream selection.
 */
final readonly class Format
{
    /**
     * @param  int|null  $videoBitrate  Target video bitrate in kbit/s.
     * @param  int|null  $maxVideoBitrate  Maximum video bitrate in kbit/s.
     * @param  int|null  $bufferSize  Rate control buffer size in kbit.
     * @param  int|null  $audioBitrate  Audio bitrate in kbit/s.
     * @param  string|null  $pixelFormat  The ffmpeg pixel format of the encoded video, e.g. "yuv420p".
     * @param  list<string>  $arguments  Extra output arguments, placed after the generated ones.
     */
    public function __construct(
        public ?string $container = null,
        public ?VideoCodec $videoCodec = null,
        public ?AudioCodec $audioCodec = null,
        public ?int $crf = null,
        public string|int|null $preset = null,
        public ?int $videoBitrate = null,
        public ?int $maxVideoBitrate = null,
        public ?int $bufferSize = null,
        public ?int $audioBitrate = null,
        public ?int $audioChannels = null,
        public ?int $sampleRate = null,
        public ?string $pixelFormat = null,
        public int $passes = 1,
        public bool $withoutVideo = false,
        public bool $withoutAudio = false,
        public bool $withoutSubtitles = false,
        public array $arguments = [],
    ) {}

    /**
     * Copy the streams without re-encoding.
     */
    public static function copy(?string $container = null): self
    {
        return new self($container, VideoCodec::Copy, AudioCodec::Copy);
    }

    public static function h264(int $crf = 23, string $preset = 'medium'): self
    {
        return new self('mp4', VideoCodec::H264, AudioCodec::Aac, crf: $crf, preset: $preset, pixelFormat: PixelFormat::Yuv420p->value, arguments: ['-movflags', '+faststart']);
    }

    public static function hevc(int $crf = 28, string $preset = 'medium'): self
    {
        return new self('mp4', VideoCodec::Hevc, AudioCodec::Aac, crf: $crf, preset: $preset, arguments: ['-tag:v', 'hvc1', '-movflags', '+faststart']);
    }

    public static function av1(int $crf = 30, int $preset = 8): self
    {
        return new self('mp4', VideoCodec::Av1, AudioCodec::Opus, crf: $crf, preset: $preset, arguments: ['-movflags', '+faststart']);
    }

    /**
     * VP9 in constant quality mode. Add bitrate() for constrained quality.
     */
    public static function vp9(int $crf = 32): self
    {
        return new self('webm', VideoCodec::Vp9, AudioCodec::Opus, crf: $crf, videoBitrate: 0);
    }

    /**
     * AAC audio in an M4A container.
     */
    public static function aac(int $bitrate = 160): self
    {
        return new self('ipod', audioCodec: AudioCodec::Aac, audioBitrate: $bitrate, withoutVideo: true, withoutSubtitles: true);
    }

    public static function mp3(int $bitrate = 192): self
    {
        return new self('mp3', audioCodec: AudioCodec::Mp3, audioBitrate: $bitrate, withoutVideo: true, withoutSubtitles: true);
    }

    public static function opus(int $bitrate = 128): self
    {
        return new self('opus', audioCodec: AudioCodec::Opus, audioBitrate: $bitrate, withoutVideo: true, withoutSubtitles: true);
    }

    public static function flac(): self
    {
        return new self('flac', audioCodec: AudioCodec::Flac, withoutVideo: true, withoutSubtitles: true);
    }

    /**
     * Convert subtitles to WebVTT.
     */
    public static function webVtt(): self
    {
        return new self('webvtt', withoutVideo: true, withoutAudio: true);
    }

    /**
     * A single JPEG image, such as a thumbnail or storyboard (quality 1-31, lower is better).
     *
     * @throws InvalidFormatException
     */
    public static function jpeg(int $quality = 2): self
    {
        if ($quality < 1 || $quality > 31) {
            throw InvalidFormatException::invalidQuality('JPEG', $quality, 1, 31);
        }

        return new self('image2', arguments: ['-q:v', (string) $quality], withoutAudio: true);
    }

    /**
     * A looping animated WebP without audio, such as a preview (quality 0-100, higher is better).
     *
     * @throws InvalidFormatException
     */
    public static function webp(int $quality = 75): self
    {
        if ($quality < 0 || $quality > 100) {
            throw InvalidFormatException::invalidQuality('WebP', $quality, 0, 100);
        }

        return new self('webp', VideoCodec::AnimatedWebP, arguments: ['-quality', (string) $quality, '-loop', '0'], withoutAudio: true);
    }

    /**
     * A looping GIF without audio. Opener::preview() adds a palette for the best colours.
     */
    public static function gif(): self
    {
        return new self('gif', VideoCodec::Gif, arguments: ['-loop', '0'], withoutAudio: true);
    }

    /**
     * Constant quality: lower is better quality and larger files.
     */
    public function crf(int $crf): self
    {
        return $this->with(['crf' => $crf]);
    }

    /**
     * The encoder speed preset, e.g. "slow" for libx264 or 6 for libsvtav1.
     */
    public function preset(string|int $preset): self
    {
        return $this->with(['preset' => $preset]);
    }

    /**
     * Target a video bitrate in kbit/s, optionally capped by a maximum rate and buffer size.
     * Combined with crf(), encoders that support it (such as libvpx-vp9) use constrained quality.
     */
    public function bitrate(int $kbps, ?int $max = null, ?int $buffer = null): self
    {
        return $this->with(['videoBitrate' => $kbps, 'maxVideoBitrate' => $max, 'bufferSize' => $buffer]);
    }

    /**
     * The audio bitrate in kbit/s.
     */
    public function audioBitrate(int $kbps): self
    {
        return $this->with(['audioBitrate' => $kbps]);
    }

    public function audioChannels(int $channels): self
    {
        return $this->with(['audioChannels' => $channels]);
    }

    /**
     * The pixel format of the encoded video, replacing the preset's, e.g. PixelFormat::Yuv420p10le
     * for 10-bit HEVC or "yuv444p". forHardware() replaces it with what the GPU encoder takes.
     */
    public function pixelFormat(PixelFormat|string $format): self
    {
        return $this->with(['pixelFormat' => $format instanceof PixelFormat ? $format->value : $format]);
    }

    /**
     * The audio sample rate in Hz.
     */
    public function sampleRate(int $hertz): self
    {
        return $this->with(['sampleRate' => $hertz]);
    }

    /**
     * Encode in two passes, to hit the target bitrate more closely. Needs bitrate()
     * and a codec that supports it (libx264 or libvpx-vp9).
     */
    public function twoPass(): self
    {
        return $this->with(['passes' => 2]);
    }

    /**
     * @param  list<string>  $arguments
     */
    public function withArguments(array $arguments): self
    {
        return $this->with(['arguments' => [...$this->arguments, ...$arguments]]);
    }

    public function withoutVideo(): self
    {
        return $this->with(['withoutVideo' => true, 'videoCodec' => null]);
    }

    public function withoutAudio(): self
    {
        return $this->with(['withoutAudio' => true, 'audioCodec' => null]);
    }

    public function withoutSubtitles(): self
    {
        return $this->with(['withoutSubtitles' => true]);
    }

    /**
     * Whether the video is encoded, rather than copied or left out.
     */
    public function encodesVideo(): bool
    {
        return ! $this->withoutVideo && $this->videoCodec !== null && $this->videoCodec !== VideoCodec::Copy;
    }

    /**
     * The format encoded on a GPU, with the codec's hardware encoder. The CRF becomes the encoder's
     * constant quality unless a bitrate is set, and the preset is left to the encoder. Every pixel format
     * is replaced, also one passed to withArguments(), as frames reach VAAPI and Quick Sync on the GPU,
     * and NVENC takes 8-bit 4:2:0.
     *
     * @throws InvalidArgumentException
     */
    public function forHardware(HardwareAcceleration $hardware): self
    {
        $codec = $this->videoCodec;

        if ($hardware === HardwareAcceleration::None || $codec === null || ! $this->encodesVideo()) {
            return $this;
        }

        return $this->with([
            'videoCodec' => null,
            'crf' => null,
            'preset' => null,
            'pixelFormat' => $hardware === HardwareAcceleration::Nvenc ? PixelFormat::Yuv420p->value : null,
            'arguments' => [
                '-c:v', $hardware->encoder($codec),
                ...($this->crf !== null && $this->videoBitrate === null ? $hardware->quality($this->crf) : []),
                ...$this->argumentsWithout('-pix_fmt'),
            ],
        ]);
    }

    /**
     * The ffmpeg output arguments for this format.
     *
     * @return list<string>
     */
    public function toArguments(): array
    {
        return [
            ...$this->videoArguments(),
            ...$this->audioArguments(),
            ...($this->withoutSubtitles ? ['-sn'] : []),
            ...$this->threadArguments(),
            ...($this->pixelFormat !== null && ! $this->withoutVideo ? ['-pix_fmt', $this->pixelFormat] : []),
            ...$this->arguments,
            ...($this->container !== null ? ['-f', $this->container] : []),
        ];
    }

    /**
     * The configured number of encoder threads, 0 to let each encoder pick, or nothing to leave it
     * to ffmpeg. Stream copies encode nothing, so they get none.
     *
     * @return list<string>
     *
     * @throws InvalidFormatException
     */
    protected function threadArguments(): array
    {
        $threads = Config::get('media.threads');

        if ($threads === null || $threads === '' || ($this->videoCodec === VideoCodec::Copy && $this->audioCodec === AudioCodec::Copy)) {
            return [];
        }

        if (filter_var($threads, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            throw InvalidFormatException::invalidThreads($threads);
        }

        return ['-threads', (string) $threads];
    }

    /**
     * @return list<string>
     */
    protected function videoArguments(): array
    {
        if ($this->withoutVideo) {
            return ['-vn'];
        }

        return [
            ...($this->videoCodec !== null ? ['-c:v', $this->videoCodec->value] : []),
            ...($this->crf !== null ? ['-crf', (string) $this->crf] : []),
            ...($this->preset !== null ? ['-preset', (string) $this->preset] : []),
            ...($this->videoBitrate !== null ? ['-b:v', $this->kilobits($this->videoBitrate)] : []),
            ...($this->maxVideoBitrate !== null ? ['-maxrate', $this->kilobits($this->maxVideoBitrate)] : []),
            ...($this->bufferSize !== null ? ['-bufsize', $this->kilobits($this->bufferSize)] : []),
        ];
    }

    /**
     * @return list<string>
     */
    protected function audioArguments(): array
    {
        if ($this->withoutAudio) {
            return ['-an'];
        }

        return [
            ...($this->audioCodec !== null ? ['-c:a', $this->audioCodec->value] : []),
            ...($this->audioBitrate !== null ? ['-b:a', $this->kilobits($this->audioBitrate)] : []),
            ...($this->audioChannels !== null ? ['-ac', (string) $this->audioChannels] : []),
            ...($this->sampleRate !== null ? ['-ar', (string) $this->sampleRate] : []),
        ];
    }

    /**
     * The extra arguments without every occurrence of the given option and its value.
     *
     * @return list<string>
     */
    protected function argumentsWithout(string $option): array
    {
        $arguments = [];

        for ($index = 0, $count = count($this->arguments); $index < $count; $index++) {
            if ($this->arguments[$index] === $option) {
                $index++;

                continue;
            }

            $arguments[] = $this->arguments[$index];
        }

        return $arguments;
    }

    protected function kilobits(int $kbps): string
    {
        return $kbps === 0 ? '0' : "{$kbps}k";
    }

    /**
     * A copy with the given properties changed.
     *
     * @param  array<string, mixed>  $changes
     */
    protected function with(array $changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
    }
}
