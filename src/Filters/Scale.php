<?php

declare(strict_types=1);

namespace Foxws\Media\Filters;

use InvalidArgumentException;

/**
 * Resize the video, keeping the aspect ratio unless both sides are given.
 */
final readonly class Scale implements Filter
{
    protected function __construct(protected string $filter) {}

    /**
     * Scale to the given width and/or height. A missing side follows the
     * aspect ratio, rounded to an even number as most encoders require.
     */
    public static function to(?int $width = null, ?int $height = null): self
    {
        return new self(sprintf('scale=%d:%d', $width ?? -2, $height ?? -2));
    }

    /**
     * Fit inside the box and pad the rest (letterboxing), so the output is exactly width × height.
     */
    public static function fit(int $width, int $height, string $color = 'black'): self
    {
        return new self(sprintf(
            'scale=%1$d:%2$d:force_original_aspect_ratio=decrease,pad=%1$d:%2$d:(ow-iw)/2:(oh-ih)/2:color=%3$s,setsar=1',
            $width,
            $height,
            Color::validate($color),
        ));
    }

    /**
     * Fill the box and crop the overflow, so the output is exactly width × height.
     */
    public static function fill(int $width, int $height): self
    {
        return new self(sprintf(
            'scale=%1$d:%2$d:force_original_aspect_ratio=increase,crop=%1$d:%2$d,setsar=1',
            $width,
            $height,
        ));
    }

    /**
     * Fit inside the box on a blurred, darkened copy of the picture, so the output is exactly
     * width × height, e.g. a landscape video in a vertical 1080×1920 reel. The zoom (0-100) decides how
     * much of the frame the picture fills: 0 shows the whole picture like fit(), 100 fills the frame
     * like fill(), and in between it grows towards the edges and crops what overflows. The background
     * is blurred at a quarter of the size, which is much faster and looks the same.
     *
     * @param  float  $brightness  How bright the background stays (0-1), so it doesn't compete with the picture.
     *
     * @throws InvalidArgumentException
     */
    public static function fitOnBlur(int $width, int $height, int $zoom = 0, float $brightness = 0.5): self
    {
        if ($width < 32 || $height < 32) {
            throw new InvalidArgumentException("A blurred background needs a frame of at least 32×32, not [{$width}×{$height}].");
        }

        if ($zoom < 0 || $zoom > 100) {
            throw new InvalidArgumentException("The zoom must be between 0 and 100, not [{$zoom}].");
        }

        if ($brightness < 0 || $brightness > 1) {
            throw new InvalidArgumentException('The brightness must be between 0 and 1, not ['.Number::format($brightness).'].');
        }

        return new self(implode(';', [
            'split[blur_background][blur_foreground]',
            sprintf(
                '[blur_background]%s,boxblur=10:1,lutyuv=y=val*%s,scale=%d:%d[blur_blurred]',
                self::fill(intdiv($width, 8) * 2, intdiv($height, 8) * 2),
                Number::format($brightness),
                $width,
                $height,
            ),
            sprintf(
                "[blur_foreground]scale='trunc(iw*(%1\$s)/2)*2':'trunc(ih*(%1\$s)/2)*2'[blur_fitted]",
                sprintf(
                    'min(%1$d/iw,%2$d/ih)*%3$s+max(%1$d/iw,%2$d/ih)*%4$s',
                    $width,
                    $height,
                    Number::format(1 - $zoom / 100, 2),
                    Number::format($zoom / 100, 2),
                ),
            ),
            '[blur_blurred][blur_fitted]overlay=(W-w)/2:(H-h)/2,setsar=1',
        ]));
    }

    public function type(): FilterType
    {
        return FilterType::Video;
    }

    public function __toString(): string
    {
        return $this->filter;
    }
}
