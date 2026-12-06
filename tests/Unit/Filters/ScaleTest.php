<?php

declare(strict_types=1);

use Foxws\Media\Filters\FilterType;
use Foxws\Media\Filters\Scale;

it('scales to a size and keeps the aspect ratio for a missing side', function () {
    expect((string) Scale::to(width: 1280))->toBe('scale=1280:-2')
        ->and((string) Scale::to(height: 720))->toBe('scale=-2:720')
        ->and((string) Scale::to(640, 360))->toBe('scale=640:360');
});

it('fits inside a box with letterboxing', function () {
    expect((string) Scale::fit(1080, 1920))
        ->toBe('scale=1080:1920:force_original_aspect_ratio=decrease,pad=1080:1920:(ow-iw)/2:(oh-ih)/2:color=black,setsar=1');
});

it('fills a box and crops the overflow', function () {
    expect((string) Scale::fill(1080, 1920))
        ->toBe('scale=1080:1920:force_original_aspect_ratio=increase,crop=1080:1920,setsar=1');
});

it('fits on a blurred background', function () {
    expect((string) Scale::fitOnBlur(1080, 1920))->toBe(implode(';', [
        'split[blur_background][blur_foreground]',
        '[blur_background]scale=270:480:force_original_aspect_ratio=increase,crop=270:480,setsar=1,boxblur=10:1,lutyuv=y=val*0.5,scale=1080:1920[blur_blurred]',
        "[blur_foreground]scale='trunc(iw*(min(1080/iw,1920/ih)*1+max(1080/iw,1920/ih)*0)/2)*2':'trunc(ih*(min(1080/iw,1920/ih)*1+max(1080/iw,1920/ih)*0)/2)*2'[blur_fitted]",
        '[blur_blurred][blur_fitted]overlay=(W-w)/2:(H-h)/2,setsar=1',
    ]));
});

it('zooms from fitting towards filling the frame and dims the background', function () {
    expect((string) Scale::fitOnBlur(1080, 1920, zoom: 35, brightness: 0.25))
        ->toContain('lutyuv=y=val*0.25', 'min(1080/iw,1920/ih)*0.65+max(1080/iw,1920/ih)*0.35');
});

it('rejects a blurred background it cannot make', function (int $width, int $height, int $zoom, float $brightness, string $message) {
    expect(fn () => Scale::fitOnBlur($width, $height, $zoom, $brightness))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'tiny frame' => [16, 1920, 0, 0.5, 'at least 32×32'],
    'zoom below 0' => [1080, 1920, -1, 0.5, 'between 0 and 100'],
    'zoom above 100' => [1080, 1920, 101, 0.5, 'between 0 and 100'],
    'brightness above 1' => [1080, 1920, 0, 1.5, 'between 0 and 1'],
]);

it('is a video filter', function () {
    expect(Scale::to(1280)->type())->toBe(FilterType::Video);
});
