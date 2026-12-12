<?php

declare(strict_types=1);

namespace Foxws\Media\Exceptions;

use Foxws\Media\Encoding\VideoCodec;
use InvalidArgumentException;

class InvalidFormatException extends InvalidArgumentException
{
    public static function twoPassUnsupported(?VideoCodec $codec): self
    {
        return new self(sprintf(
            'Two-pass encoding is supported for libx264 and libvpx-vp9, not [%s].',
            $codec->value ?? 'no video',
        ));
    }

    public static function twoPassWithOutputs(): self
    {
        return new self('Two-pass encoding writes a single output, so it can\'t be combined with addOutput().');
    }

    public static function twoPassOnHardware(): self
    {
        return new self('Two-pass encoding runs on the CPU, so it can\'t be combined with hardware().');
    }

    public static function twoPassWithoutBitrate(): self
    {
        return new self('Two-pass encoding needs a target bitrate. Call bitrate() on the format.');
    }

    public static function invalidQuality(string $format, int $quality, int $min, int $max): self
    {
        return new self("The {$format} quality must be between {$min} and {$max}, not [{$quality}].");
    }

    public static function invalidThreads(mixed $threads): self
    {
        return new self(sprintf(
            'The media.threads setting must be 0 or a positive number of threads, not [%s].',
            is_scalar($threads) ? $threads : get_debug_type($threads),
        ));
    }
}
