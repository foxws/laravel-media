<?php

declare(strict_types=1);

namespace Foxws\Media\Tests\Fixtures;

use League\Flysystem\Config;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToCreateDirectory;

/**
 * A local adapter whose first directory creation loses a race with another worker, which has
 * created the parent directory but not yet the directory itself.
 */
class RacingLocalAdapter extends LocalFilesystemAdapter
{
    private bool $raced = false;

    public function __construct(private readonly string $root)
    {
        parent::__construct($root);
    }

    public function createDirectory(string $path, Config $config): void
    {
        if (! $this->raced) {
            $this->raced = true;

            @mkdir($this->root.'/'.dirname($path), 0755, true);

            throw UnableToCreateDirectory::atLocation($path, 'mkdir(): File exists');
        }

        parent::createDirectory($path, $config);
    }
}
