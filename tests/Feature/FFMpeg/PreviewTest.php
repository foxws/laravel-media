<?php

declare(strict_types=1);

use Foxws\Media\Encoding\Format;
use Foxws\Media\Exceptions\InvalidMediaException;
use Foxws\Media\Executables\Executable;
use Foxws\Media\Facades\Media;
use Foxws\Media\FFMpeg\Clip;
use Foxws\Media\FFMpeg\Scene;
use Foxws\Media\Testing\FakeProbe;
use Illuminate\Support\Facades\Storage;

/**
 * The -ss and -t pairs of every input.
 *
 * @param  list<string>  $arguments
 * @return list<array{string, string}>
 */
function previewCuts(array $arguments): array
{
    $cuts = [];

    foreach ($arguments as $index => $argument) {
        if ($argument === '-ss') {
            $cuts[] = [$arguments[$index + 1], $arguments[$index + 3]];
        }
    }

    return $cuts;
}

it('joins evenly spaced moments into a silent, looping webp', function () {
    fakeProbes(['video.mp4' => videoProbe(duration: 60)]);
    Storage::fake('videos');

    $arguments = Media::fromDisk('videos')->open('video.mp4')->preview()->arguments('preview.webp');
    $graph = $arguments[array_search('-filter_complex', $arguments, true) + 1];

    expect(previewCuts($arguments))->toBe([['4.5', '1'], ['14.5', '1'], ['24.5', '1'], ['34.5', '1'], ['44.5', '1'], ['54.5', '1']])
        ->and($graph)->toContain('setpts=PTS-STARTPTS,fps=12[v0]', 'concat=n=6:v=1:a=0[joined]', '[joined]scale=480:-2[v]')
        ->not->toContain('[a0]')
        ->and($arguments)->toContain('-an', 'libwebp_anim', '-loop')
        ->not->toContain('[a]');
});

it('shows fewer moments of a video too short for them all', function () {
    fakeProbes(['video.mp4' => videoProbe(duration: 2.5)]);
    Storage::fake('videos');

    $arguments = Media::fromDisk('videos')->open('video.mp4')->preview(6, duration: 1)->arguments('preview.webp');

    expect(previewCuts($arguments))->toBe([['0.125', '1'], ['1.375', '1']]);
});

it('shows the whole video when it is shorter than a moment', function () {
    fakeProbes(['video.mp4' => videoProbe(duration: 0.5)]);
    Storage::fake('videos');

    $arguments = Media::fromDisk('videos')->open('video.mp4')->preview(6, duration: 1)->arguments('preview.webp');

    expect(previewCuts($arguments))->toBe([['0', '0.5']]);
});

it('shows the given clips and scenes, with scenes cut to the duration', function () {
    fakeProbes(['video.mp4' => videoProbe()]);
    Storage::fake('videos');

    $arguments = Media::fromDisk('videos')->open('video.mp4')
        ->preview([Clip::make(3, 5), new Scene(10, 30, 0.6)], duration: 1.5)
        ->arguments('preview.webp');

    expect(previewCuts($arguments))->toBe([['3', '2'], ['10', '1.5']]);
});

it('makes a gif with its own palette', function () {
    fakeProbes(['video.mp4' => videoProbe()]);
    Storage::fake('videos');

    $arguments = Media::fromDisk('videos')->open('video.mp4')
        ->preview(3, width: 320, fps: 10, format: Format::gif())
        ->arguments('preview.gif');

    expect($arguments[array_search('-filter_complex', $arguments, true) + 1])
        ->toEndWith('[joined]scale=320:-2,split[palette_input][palette_frames];[palette_input]palettegen=stats_mode=diff[palette];[palette_frames][palette]paletteuse=dither=bayer:bayer_scale=5[v]')
        ->and($arguments)->toContain('-c:v', 'gif', '-an');
});

it('saves the preview like any export', function () {
    Media::fake(['video.mp4' => FakeProbe::video(duration: 30)]);
    Storage::fake('previews');

    $result = Media::fromDisk('previews')->open('video.mp4')->preview()->toDisk('previews')->save('videos/1.webp');

    expect($result->paths())->toBe(['videos/1.webp']);
    Media::assertRan(Executable::FFMpeg, fn (array $arguments): bool => in_array('libwebp_anim', $arguments, true));
});

it('needs a duration to space the moments', function () {
    fakeProbes(['video.mp4' => videoProbe(duration: 0)]);
    Storage::fake('videos');

    Media::fromDisk('videos')->open('video.mp4')->preview()->arguments('preview.webp');
})->throws(InvalidMediaException::class, 'duration of video.mp4 is unknown');

it('rejects previews it cannot make', function (int $clips, float $duration, int $width, float $fps) {
    fakeProbes(['video.mp4' => videoProbe()]);
    Storage::fake('videos');

    Media::fromDisk('videos')->open('video.mp4')->preview($clips, $duration, $width, $fps);
})->throws(InvalidArgumentException::class)->with([
    'no moments' => [0, 1.0, 480, 12],
    'no duration' => [6, 0.0, 480, 12],
    'no width' => [6, 1.0, 0, 12],
    'no frame rate' => [6, 1.0, 480, 0],
]);
