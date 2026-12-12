<?php

declare(strict_types=1);

use Foxws\Media\Encoding\Format;
use Foxws\Media\Encoding\HardwareAcceleration;
use Foxws\Media\Encoding\PixelFormat;
use Foxws\Media\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\Config;

it('builds the ffmpeg output arguments for h264', function () {
    expect(Format::h264(crf: 20, preset: 'slow')->toArguments())->toBe([
        '-c:v', 'libx264', '-crf', '20', '-preset', 'slow',
        '-c:a', 'aac',
        '-pix_fmt', 'yuv420p', '-movflags', '+faststart',
        '-f', 'mp4',
    ]);
});

it('uses constant quality for vp9 by setting the bitrate to zero', function () {
    expect(Format::vp9(crf: 31)->toArguments())->toBe(['-c:v', 'libvpx-vp9', '-crf', '31', '-b:v', '0', '-c:a', 'libopus', '-f', 'webm']);
});

it('targets a video bitrate with a maximum rate and buffer size', function () {
    $format = Format::h264()->bitrate(2500, max: 3000, buffer: 6000);

    expect($format->toArguments())->toContain('-b:v', '2500k', '-maxrate', '3000k', '-bufsize', '6000k')
        ->and(array_slice($format->toArguments(), 6, 6))->toBe(['-b:v', '2500k', '-maxrate', '3000k', '-bufsize', '6000k']);
});

it('sets the audio bitrate, channels and sample rate', function () {
    $format = Format::h264()->audioBitrate(128)->audioChannels(2)->sampleRate(48000);

    expect(array_slice($format->toArguments(), 6, 8))->toBe(['-c:a', 'aac', '-b:a', '128k', '-ac', '2', '-ar', '48000']);
});

it('changes the quality and preset', function () {
    expect(Format::av1()->crf(35)->preset(6)->toArguments())->toBe([
        '-c:v', 'libsvtav1', '-crf', '35', '-preset', '6', '-c:a', 'libopus', '-movflags', '+faststart', '-f', 'mp4',
    ]);
});

it('writes audio only files', function (Format $format, array $arguments) {
    expect($format->toArguments())->toBe($arguments);
})->with([
    'aac' => [Format::aac(), ['-vn', '-c:a', 'aac', '-b:a', '160k', '-sn', '-f', 'ipod']],
    'mp3' => [Format::mp3(256), ['-vn', '-c:a', 'libmp3lame', '-b:a', '256k', '-sn', '-f', 'mp3']],
    'opus' => [Format::opus(), ['-vn', '-c:a', 'libopus', '-b:a', '128k', '-sn', '-f', 'opus']],
    'flac' => [Format::flac(), ['-vn', '-c:a', 'flac', '-sn', '-f', 'flac']],
]);

it('drops video, audio or subtitle streams', function () {
    expect(Format::h264()->withoutVideo()->toArguments())->toBe(['-vn', '-c:a', 'aac', '-movflags', '+faststart', '-f', 'mp4'])
        ->and(Format::h264()->withoutAudio()->toArguments())->toBe(['-c:v', 'libx264', '-crf', '23', '-preset', 'medium', '-an', '-pix_fmt', 'yuv420p', '-movflags', '+faststart', '-f', 'mp4'])
        ->and(Format::copy('mp4')->withoutSubtitles()->toArguments())->toBe(['-c:v', 'copy', '-c:a', 'copy', '-sn', '-f', 'mp4']);
});

it('drops video and audio when converting subtitles to webvtt', function () {
    expect(Format::webVtt()->toArguments())->toBe(['-vn', '-an', '-f', 'webvtt']);
});

it('copies streams without re-encoding', function () {
    expect(Format::copy('matroska')->toArguments())->toBe(['-c:v', 'copy', '-c:a', 'copy', '-f', 'matroska']);
});

it('returns changed copies and leaves the original format alone', function () {
    $format = Format::h264();

    $changed = $format->bitrate(1000)->withArguments(['-g', '48'])->twoPass();

    expect($changed->passes)->toBe(2)
        ->and($changed->toArguments())->toContain('-g', '-b:v')
        ->and($format->passes)->toBe(1)
        ->and($format->toArguments())->not->toContain('-g')
        ->not->toContain('-b:v');
});

it('encodes on a gpu with the codec\'s hardware encoder and the crf as its quality', function () {
    expect(Format::h264(crf: 20, preset: 'slow')->forHardware(HardwareAcceleration::Vaapi)->toArguments())->toBe([
        '-c:a', 'aac',
        '-c:v', 'h264_vaapi', '-rc_mode', 'CQP', '-qp', '20',
        '-movflags', '+faststart',
        '-f', 'mp4',
    ])
        ->and(Format::hevc()->forHardware(HardwareAcceleration::Nvenc)->toArguments())
        ->toContain('hevc_nvenc', '-cq', '28', '-pix_fmt', 'yuv420p', '-tag:v', 'hvc1');
});

it('replaces the pixel format of the preset', function (PixelFormat|string $format, string $value) {
    expect(Format::h264()->pixelFormat($format)->toArguments())->toBe([
        '-c:v', 'libx264', '-crf', '23', '-preset', 'medium',
        '-c:a', 'aac',
        '-pix_fmt', $value, '-movflags', '+faststart',
        '-f', 'mp4',
    ]);
})->with([
    'enum' => [PixelFormat::Yuv420p10le, 'yuv420p10le'],
    'string' => ['yuv444p', 'yuv444p'],
]);

it('replaces every pixel format with the one the gpu encoder takes', function () {
    $format = Format::hevc()->pixelFormat(PixelFormat::Yuv420p10le)->withArguments(['-pix_fmt', 'yuv420p10le', '-g', '48']);

    expect($format->forHardware(HardwareAcceleration::Nvenc)->toArguments())->toBe([
        '-c:a', 'aac',
        '-pix_fmt', 'yuv420p',
        '-c:v', 'hevc_nvenc', '-rc', 'vbr', '-cq', '28', '-b:v', '0',
        '-tag:v', 'hvc1', '-movflags', '+faststart', '-g', '48',
        '-f', 'mp4',
    ])
        ->and($format->forHardware(HardwareAcceleration::Vaapi)->toArguments())->not->toContain('-pix_fmt');
});

it('keeps a bitrate on a gpu instead of constant quality', function () {
    $arguments = Format::av1()->bitrate(3000)->forHardware(HardwareAcceleration::Qsv)->toArguments();

    expect($arguments)->toContain('av1_qsv', '-b:v', '3000k')
        ->not->toContain('-global_quality', '-crf', '-preset');
});

it('leaves formats alone that do not encode video', function (Format $format) {
    expect($format->encodesVideo())->toBeFalse()
        ->and($format->forHardware(HardwareAcceleration::Vaapi))->toBe($format);
})->with([
    'copy' => [Format::copy('mp4')],
    'audio' => [Format::aac()],
    'image' => [Format::jpeg()],
    'without video' => [Format::h264()->withoutVideo()],
]);

it('keeps the cpu encoder without hardware', function () {
    $format = Format::h264();

    expect($format->encodesVideo())->toBeTrue()
        ->and($format->forHardware(HardwareAcceleration::None))->toBe($format);
});

it('rejects an image quality out of range', function (Closure $format, string $message) {
    expect($format)->toThrow(InvalidFormatException::class, $message);
})->with([
    'jpeg too low' => [fn () => Format::jpeg(0), 'JPEG quality must be between 1 and 31, not [0]'],
    'jpeg too high' => [fn () => Format::jpeg(32), 'JPEG quality must be between 1 and 31, not [32]'],
    'webp too low' => [fn () => Format::webp(-1), 'WebP quality must be between 0 and 100, not [-1]'],
    'webp too high' => [fn () => Format::webp(101), 'WebP quality must be between 0 and 100, not [101]'],
]);

it('passes the configured number of encoder threads before the extra arguments', function (int|string $threads) {
    Config::set('media.threads', $threads);

    expect(Format::h264()->toArguments())->toBe([
        '-c:v', 'libx264', '-crf', '23', '-preset', 'medium',
        '-c:a', 'aac',
        '-threads', (string) $threads,
        '-pix_fmt', 'yuv420p', '-movflags', '+faststart',
        '-f', 'mp4',
    ]);
})->with([0, 4, '8']);

it('leaves the threads to ffmpeg when none are configured', function (?string $threads) {
    Config::set('media.threads', $threads);

    expect(Format::h264()->toArguments())->not->toContain('-threads');
})->with([null, '']);

it('passes no threads to stream copies', function () {
    Config::set('media.threads', 4);

    expect(Format::copy('mp4')->toArguments())->not->toContain('-threads');
});

it('rejects a number of threads that is not 0 or positive', function (int|string $threads) {
    Config::set('media.threads', $threads);

    Format::h264()->toArguments();
})->with([-1, 'auto', '1.5'])->throws(InvalidFormatException::class, 'The media.threads setting must be 0 or a positive number of threads');

it('writes looping animations without audio', function () {
    expect(Format::webp()->toArguments())->toBe(['-c:v', 'libwebp_anim', '-an', '-quality', '75', '-loop', '0', '-f', 'webp'])
        ->and(Format::webp(quality: 60)->toArguments())->toContain('60')
        ->and(Format::gif()->toArguments())->toBe(['-c:v', 'gif', '-an', '-loop', '0', '-f', 'gif']);
});
